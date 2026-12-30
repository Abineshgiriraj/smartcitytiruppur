<?php
declare(strict_types=1);

require_once __DIR__ . '/complaint-submission-source.php';
require_once __DIR__ . '/complaint-reference.php';

/**
 * Create a new SmartCity complaint, allocate its TCGRP reference_no, save attachments,
 * assign Stage-1 officer (with intake fallback), record activity, and queue registration SMS.
 *
 * MUST be called inside an active PDO transaction owned by the caller so caller-specific
 * atomic steps (OTP consumption, idempotency link insertion) share the exact same unit of work.
 *
 * @param PDO   $pdo
 * @param array $input        Validated complaint payload
 * @param array $validFiles   Pre-validated attachment descriptors
 * @param array &$writtenFiles Out-parameter receiving written attachment paths for rollback cleanup
 * @return array{complaint_id:int, reference_no:string, initial_officer_id:int, assigned_to_intake:bool, assigned_officer:?array}
 */
function create_smartcity_complaint(PDO $pdo, array $input, array $validFiles = [], array &$writtenFiles = []): array
{
    if (!$pdo->inTransaction()) {
        throw new LogicException('Complaint creation requires an active database transaction.');
    }

    $categoryId = (int) ($input['category_id'] ?? 0);
    $wardId = (int) ($input['ward_id'] ?? 0);
    $zoneId = (int) ($input['zone_id'] ?? 0);
    $expectedDepartmentId = isset($input['department_id']) ? (int) $input['department_id'] : 0;

    $categoryStmt = $pdo->prepare(
        'SELECT cc.id, cc.department_id, cc.sla_days FROM complaint_categories cc
         JOIN departments d ON d.id = cc.department_id AND d.is_active = 1
         WHERE cc.id = ? AND cc.is_active = 1 LIMIT 1'
    );
    $categoryStmt->execute([$categoryId]);
    $category = $categoryStmt->fetch();

    if (!$category) {
        throw new RuntimeException('The selected complaint category is invalid.');
    }

    $departmentId = (int) $category['department_id'];
    if ($expectedDepartmentId > 0 && $departmentId !== $expectedDepartmentId) {
        throw new RuntimeException('The selected category does not belong to the selected department.');
    }

    $dueDate = date('Y-m-d H:i:s', strtotime('+' . (int) $category['sla_days'] . ' days'));
    $name = (string) ($input['citizen_name'] ?? '');
    $mobile = (string) ($input['mobile_no'] ?? '');
    $email = $input['email'] ?? null;
    $emailVal = is_string($email) && $email !== '' ? $email : null;
    $communicationAddress = (string) ($input['communication_address'] ?? '');
    $locationAddress = (string) ($input['location_address'] ?? $communicationAddress);
    $landmark = (string) ($input['landmark'] ?? $locationAddress);
    $doorNo = (string) ($input['door_no'] ?? '');
    $assessmentNo = $input['assessment_no'] ?? null;
    $assessmentVal = is_string($assessmentNo) && $assessmentNo !== '' ? $assessmentNo : null;
    $latitude = $input['latitude'] ?? null;
    $latVal = is_string($latitude) && $latitude !== '' ? $latitude : null;
    $longitude = $input['longitude'] ?? null;
    $lonVal = is_string($longitude) && $longitude !== '' ? $longitude : null;
    $description = (string) ($input['description'] ?? '');
    $submissionSource = (string) ($input['source'] ?? 'Website');
    $submissionSourceDetail = $input['submission_source_detail'] ?? null;
    $historyRemarks = (string) ($input['history_remarks'] ?? 'Complaint registered through the public website.');

    // Check if description has Tamil script
    $hasTamil = (bool) preg_match('/[\x{0B80}-\x{0BFF}]/u', $description);
    $descEnglish = $description;
    $descTamil = $hasTamil ? $description : null;

    $insert = $pdo->prepare(
        'INSERT INTO complaints
         (reference_no, citizen_name, mobile_no, email, communication_address, street_id, ward_id, zone_id,
          door_no, location_address, landmark, latitude, longitude, assessment_no, department_id, category_id, description_tamil,
          description_english, status, source, due_at, created_at, updated_at)
         VALUES (NULL, ?, ?, ?, ?, NULL, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())'
    );
    $insert->execute([
        $name,
        $mobile,
        $emailVal,
        $communicationAddress,
        $wardId,
        $zoneId,
        $doorNo,
        $locationAddress,
        $landmark,
        $latVal,
        $lonVal,
        $assessmentVal,
        $departmentId,
        $categoryId,
        $descTamil,
        $descEnglish,
        'Registered',
        $submissionSource,
        $dueDate,
    ]);

    $complaintId = (int) $pdo->lastInsertId();
    // Keep public and detail-free registrations backward-compatible while
    // requiring the additive migration for any supplied staff metadata.
    if ($submissionSourceDetail !== null) {
        if (!complaint_submission_detail_column_ready($pdo)) {
            throw new RuntimeException('Submission source detail storage is not installed. Apply the submission source migration before saving this detail.');
        }
        $pdo->prepare('UPDATE complaints SET submission_source_detail=? WHERE id=?')
            ->execute([$submissionSourceDetail, $complaintId]);
    }

    // Detect legacy BEFORE INSERT triggers
    $insertCheck = $pdo->prepare(
        'SELECT assigned_officer_id, status FROM complaints WHERE id = ? LIMIT 1'
    );
    $insertCheck->execute([$complaintId]);
    $insertedState = $insertCheck->fetch(PDO::FETCH_ASSOC);
    if (!$insertedState || $insertedState['assigned_officer_id'] !== null
        || $insertedState['status'] !== 'Registered') {
        throw new RuntimeException(
            'Unsafe database-side auto-assignment detected. Ask an administrator to review the complaint insertion trigger.'
        );
    }

    $reference = allocate_tcgrp_reference($pdo, $zoneId, $wardId);

    $pdo->prepare('UPDATE complaints SET reference_no = ? WHERE id = ?')
        ->execute([$reference, $complaintId]);

    $pdo->prepare(
        'INSERT INTO complaint_status_history
         (complaint_id, old_status, new_status, remarks, changed_by)
         VALUES (?, NULL, ?, ?, NULL)'
    )->execute([$complaintId, 'Registered', $historyRemarks]);

    // Save attachments
    $uploadDirectory = __DIR__ . '/../storage/uploads/complaints/' . $complaintId . '/';
    if ($validFiles && !is_dir($uploadDirectory) && !mkdir($uploadDirectory, 0755, true) && !is_dir($uploadDirectory)) {
        throw new RuntimeException('Unable to create the attachment directory.');
    }

    foreach ($validFiles as $file) {
        $storedName = bin2hex(random_bytes(16)) . '.' . $file['extension'];
        $target = $uploadDirectory . $storedName;

        $moved = (!empty($file['compressed']) || !empty($file['copy']) || (PHP_SAPI === 'cli' && file_exists($file['tmp_name'])))
            ? copy($file['tmp_name'], $target)
            : move_uploaded_file($file['tmp_name'], $target);

        if (!$moved) {
            throw new RuntimeException('Unable to store an attachment.');
        }
        $writtenFiles[] = $target;

        $relativePath = 'storage/uploads/complaints/' . $complaintId . '/' . $storedName;
        $pdo->prepare(
            'INSERT INTO complaint_attachments
             (complaint_id, file_path, original_name, mime_type, file_size)
             VALUES (?, ?, ?, ?, ?)'
        )->execute([
            $complaintId,
            $relativePath,
            $file['original_name'],
            $file['mime_type'],
            $file['size'],
        ]);
    }

    // Automatic allocation following PDF policy
    $assignedToIntake = false;
    $initialOfficer = assign_officer_for_complaint($complaintId, $departmentId, $categoryId, $wardId, $zoneId);
    if ($initialOfficer === null) {
        $initialOfficer = assign_complaint_to_intake($complaintId, $departmentId, $categoryId, $wardId, $zoneId);
        $assignedToIntake = ($initialOfficer !== null);
    }

    if ($initialOfficer === null) {
        throw new RuntimeException(
            'No eligible departmental or central intake officer is configured. Please contact the complaint administrator.'
        );
    }

    $assignedOfficer = get_assigned_officer_for_complaint($complaintId);

    // Keep the complaint and its original staff attribution atomic.
    $actor = $input['actor'] ?? null;
    $registrationChannel = (string) ($input['registration_channel'] ?? 'Citizen');
    $pdo->prepare(
        'INSERT INTO complaint_registration_activity
            (complaint_id, registered_by_user_id, registered_by_name, registered_by_role,
             registration_channel, submission_source, registered_at)
         SELECT id, ?, ?, ?, ?, ?, created_at FROM complaints WHERE id = ?'
    )->execute([
        is_array($actor) ? (int) $actor['id'] : null,
        is_array($actor) ? ($actor['full_name'] ?? null) : null,
        is_array($actor) ? ($actor['role'] ?? null) : null,
        $registrationChannel,
        $submissionSource,
        $complaintId,
    ]);

    require_once __DIR__ . '/complaint-sms.php';
    scsms_capture($pdo, $complaintId, 'registration', 1, (int) $initialOfficer);

    return [
        'complaint_id' => $complaintId,
        'reference_no' => $reference,
        'initial_officer_id' => (int) $initialOfficer,
        'assigned_to_intake' => $assignedToIntake,
        'assigned_officer' => $assignedOfficer,
    ];
}
