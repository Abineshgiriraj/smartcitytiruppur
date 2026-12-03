<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/complaint-officer-access.php';
require_once __DIR__ . '/../includes/remote-attachments.php';

$user = require_login();
$isOfficer = in_array($user['role'],['Field Officer','Officer'],true);
$officerId = $isOfficer ? (int)require_officer()['officer']['id'] : 0;
if (!$isOfficer) require_permission('complaints.view');

$inlineRequested = isset($_GET['view']) && $_GET['view'] === 'inline';

$isAuthorizedForComplaint = static function (array $record) use ($user, $isOfficer, $officerId): bool {
    if (can_manage_all_complaints($user)) {
        return true;
    }
    if ($user['role'] === 'Department Head') {
        return (int)$user['department_id'] === (int)$record['department_id'];
    }
    if ($user['role'] === 'Zone Officer') {
        return (int)$user['zone_id'] === (int)$record['zone_id'];
    }
    if ($user['role'] === 'Ward Officer') {
        return (int)$user['ward_id'] === (int)$record['ward_id'];
    }
    if ($isOfficer) {
        if ($officerId > 0 && $officerId === (int)$record['assigned_officer_id']) {
            return true;
        }
        if ($officerId > 0) {
            return complaint_officer_was_assigned(
                db(), (int)$record['complaint_id'], $officerId,
                (int)($record['assigned_officer_id'] ?? 0),
                (string)$record['reference_no']
            );
        }
    }
    return false;
};

if (isset($_GET['remote'])) {
    $complaintId = (int)($_GET['complaint_id'] ?? 0);
    $requestedFile = trim((string)($_GET['file'] ?? ''));
    if ($complaintId <= 0 || $requestedFile === '') {
        http_response_code(400);
        exit('Invalid attachment request.');
    }

    $cStmt = db()->prepare(
        'SELECT id, id AS complaint_id, reference_no, department_id, zone_id, ward_id, assigned_officer_id
         FROM complaints
         WHERE id = ? AND is_deleted = 0 LIMIT 1'
    );
    $cStmt->execute([$complaintId]);
    $complaint = $cStmt->fetch();
    if (!$complaint) {
        http_response_code(404);
        exit('Attachment not found.');
    }

    if (!$isAuthorizedForComplaint($complaint)) {
        http_response_code(403);
        exit('Access denied.');
    }

    $remoteService = new RemoteAttachmentService(db());
    $resolved = $remoteService->resolveForServing($complaint, $requestedFile, true);
    if (!$resolved) {
        http_response_code(404);
        exit('Attachment file not found.');
    }

    complaint_attachment_stream_file(
        $resolved['path'],
        $resolved['mime_type'],
        $resolved['original_name'],
        $inlineRequested
    );
}

$attachmentId = (int)($_GET['id'] ?? 0);

$stmt = db()->prepare(
    'SELECT a.*, c.id AS complaint_id, c.reference_no, c.department_id, c.zone_id, c.ward_id, c.assigned_officer_id
     FROM complaint_attachments a
     JOIN complaints c ON c.id = a.complaint_id
     WHERE a.id = ? AND c.is_deleted=0 LIMIT 1'
);
$stmt->execute([$attachmentId]);
$attachment = $stmt->fetch();

if (!$attachment) {
    http_response_code(404);
    exit('Attachment not found.');
}

if (!$isAuthorizedForComplaint($attachment)) {
    http_response_code(403);
    exit('Access denied.');
}

$path = realpath(__DIR__ . '/../' . $attachment['file_path']);
$storageRoot = realpath(__DIR__ . '/../storage/uploads/complaints');

if (!$path || !$storageRoot || !str_starts_with($path, rtrim($storageRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR) || !is_file($path)) {
    http_response_code(404);
    exit('Attachment file not found.');
}

complaint_attachment_stream_file(
    $path,
    (string)$attachment['mime_type'],
    (string)$attachment['original_name'],
    $inlineRequested
);
