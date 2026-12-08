<?php
declare(strict_types=1);

/**
 * Auditable Stage-1 Misallocated Complaint Reconciliation Tool (LOCAL ONLY — Phase 3 Upgraded).
 *
 * Evaluates Stage-1 complaints against verified department_allocations AND
 * inspects complaint_assignments + complaint_status_history + due_at SLA
 * to separate cases into exact Task 3 categories:
 *   - CONFIRMED_INCORRECT_ALLOCATION (eligible for approved execution)
 *   - HISTORICAL_OFFICER_TRANSFER (eligible when --include-historical-transfers is approved)
 *   - LEGITIMATE_AUTHORIZED_MANUAL_ALLOCATION
 *   - INCORRECT_SLA_DEADLINE
 *   - INSUFFICIENT_EVIDENCE
 *   - ALREADY_CORRECTED
 *   - CLOSED_OR_NO_LONGER_ACTIONABLE
 *
 * Usage:
 *   Dry run (default): php reconcile-misallocated-complaints.php --expect-db=smartcitytiruppur
 *   Manifest execute : php reconcile-misallocated-complaints.php --execute --expect-db=smartcitytiruppur --approval-ref=REF --approved-manifest=manifest.csv [--include-historical-transfers] [--include-sla-fixes]
 *   Single complaint : php reconcile-misallocated-complaints.php --execute --expect-db=smartcitytiruppur --approval-ref=REF --complaint-id=12345
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/local-pdf-workflow-guard.php';
require_once __DIR__ . '/includes/officer-authority.php';
require_once __DIR__ . '/includes/pdf-escalation-policy.php';

/**
 * Evaluate a single Stage-1 complaint using roster, policy, assignment history, and remarks.
 */
function evaluate_stage1_reassignment(PDO $pdo, array $complaint): array
{
    $cid = (int)$complaint['id'];
    if (in_array((string)$complaint['status'], ['Closed', 'Resolved', 'Rejected'], true)
        || (int)$complaint['is_deleted'] !== 0) {
        return ['classification' => 'CLOSED_OR_NO_LONGER_ACTIONABLE', 'reason' => 'Complaint closed/resolved/deleted'];
    }

    $escCount = (int)$pdo->query("SELECT COUNT(*) FROM complaint_escalations WHERE complaint_id = {$cid}")->fetchColumn();
    if ($escCount > 0) {
        return ['classification' => 'CLOSED_OR_NO_LONGER_ACTIONABLE', 'reason' => 'Already escalated beyond Stage 1'];
    }

    $deptId = (int)$complaint['department_id'];
    $catId  = (int)$complaint['category_id'];
    $zoneId = (int)$complaint['zone_id'];
    $wardId = (int)$complaint['ward_id'];
    if (min($deptId, $catId, $zoneId, $wardId) < 1 || pdf_stage1_quarantined_reason($catId) !== null) {
        return ['classification' => 'INSUFFICIENT_EVIDENCE', 'reason' => pdf_stage1_quarantined_reason($catId) ?? 'Incomplete routing metadata'];
    }

    $ruleStmt = $pdo->prepare(
        'SELECT da.officer_id, da.escalation_days, o.officer_name, o.designation
         FROM department_allocations da
         JOIN officers o ON o.id = da.officer_id AND o.is_active = 1
         WHERE da.department_id = ? AND da.category_id = ? AND da.zone_id = ? AND da.ward_id = ?
           AND da.stage_no = 1 AND da.is_active = 1
         LIMIT 1'
    );
    $ruleStmt->execute([$deptId, $catId, $zoneId, $wardId]);
    $rule = $ruleStmt->fetch(PDO::FETCH_ASSOC);
    if (!$rule) {
        return ['classification' => 'INSUFFICIENT_EVIDENCE', 'reason' => 'No active verified Stage-1 rule in department_allocations'];
    }

    $targetOfficerId = (int)$rule['officer_id'];
    $currentOfficerId = (int)($complaint['assigned_officer_id'] ?? 0);
    if ($currentOfficerId === $targetOfficerId) {
        return [
            'classification' => 'ALREADY_CORRECTED',
            'reason' => 'Assigned officer matches verified Stage-1 rule',
            'target_officer_id' => $targetOfficerId,
            'target_officer_name' => (string)$rule['officer_name'],
            'target_designation' => (string)$rule['designation'],
        ];
    }

    if (!officer_stage_authorized($pdo, $catId, 1, $targetOfficerId, $deptId, $wardId)) {
        return ['classification' => 'INSUFFICIENT_EVIDENCE', 'reason' => 'Verified target officer fails stage authorization guard'];
    }

    $assigns = $pdo->query(
        "SELECT id, officer_id, assigned_by, assigned_at, is_current
         FROM complaint_assignments WHERE complaint_id = {$cid} ORDER BY id ASC"
    )->fetchAll(PDO::FETCH_ASSOC);

    $hist = $pdo->query(
        "SELECT remarks, changed_by, changed_at
         FROM complaint_status_history WHERE complaint_id = {$cid} ORDER BY id ASC"
    )->fetchAll(PDO::FETCH_ASSOC);

    $policy = pdf_policy_routing_ready($pdo, $catId);
    $stage1 = $policy ? pdf_policy_stage($policy, 1) : null;
    if (!$stage1 || (int)$stage1['period_days'] !== (int)$rule['escalation_days']) {
        return ['classification' => 'INSUFFICIENT_EVIDENCE', 'reason' => 'Stage 1 PDF policy mismatch'];
    }

    // Check SLA deadline alignment
    $currentAssign = null;
    foreach ($assigns as $a) {
        if ((int)$a['is_current'] === 1) $currentAssign = $a;
    }
    $slaProblem = null;
    if (!$currentAssign || empty($complaint['due_at'])) {
        $slaProblem = 'Missing active assignment or due_at SLA deadline';
    } else {
        try {
            $base = new DateTimeImmutable((string)$currentAssign['assigned_at']);
            $expectedDue = $base->modify('+' . (int)$stage1['period_days'] . ' days');
            $actualDue = new DateTimeImmutable((string)$complaint['due_at']);
            $delta = abs($actualDue->getTimestamp() - $expectedDue->getTimestamp());
            if ($delta > 120) {
                $slaProblem = sprintf('Existing due_at (%s) differs from Stage 1 SLA (%s) by %ds',
                    $actualDue->format('Y-m-d H:i:s'), $expectedDue->format('Y-m-d H:i:s'), $delta);
            }
        } catch (Throwable $e) {
            $slaProblem = 'Invalid existing due_at timestamp';
        }
    }

    // Distinguish automated BATCH_20261126 / ETL import / auto-alloc vs genuine human intervention
    $hasBatch1126 = false;
    $hasManualStaffAction = false;
    $manualDetail = '';
    foreach ($hist as $h) {
        $rm = trim((string)$h['remarks']);
        $chBy = $h['changed_by'] !== null ? (int)$h['changed_by'] : 0;
        if (str_contains($rm, 'BATCH_20261126')) {
            $hasBatch1126 = true;
        } elseif ($chBy > 1) {
            $hasManualStaffAction = true;
            $manualDetail = "Staff #{$chBy}: {$rm}";
        } elseif (str_starts_with($rm, 'Reassigned to ')) {
            $hasManualStaffAction = true;
            $manualDetail = $rm;
        } elseif ($rm !== 'Complaint registered.'
            && $rm !== 'Complaint status updated to Registered'
            && $rm !== 'Status updated in ICTS system.'
            && $rm !== 'Transferred'
            && !str_starts_with($rm, 'Automatically allocated')
            && !str_starts_with($rm, 'Complaint registered through')
            && !str_contains($rm, 'BATCH_')
            && !str_starts_with($rm, 'Verified Stage-1 correction')) {
            if (preg_match('/(rectified|ward55|குழாய்)/ui', $rm)) {
                $hasManualStaffAction = true;
                $manualDetail = "Custom staff/citizen note: {$rm}";
            }
        }
    }

    foreach ($assigns as $a) {
        $ab = $a['assigned_by'] !== null ? (int)$a['assigned_by'] : 0;
        if ($ab > 1) {
            $hasManualStaffAction = true;
            $manualDetail = "Assigned by non-system employee #{$ab}";
        }
    }

    // Superseded historical ward officers (valid legacy owners of that ward/dept before Nov 2026 consolidation)
    static $historicalWardOfficers = [109892, 109894, 162435, 32, 35, 36, 37, 39, 40, 51, 109777, 10, 18, 22, 25, 28, 48];
    $curCreated = (string)($complaint['created_at'] ?? '');
    $isSupersededOfficer = in_array($currentOfficerId, $historicalWardOfficers, true) && $curCreated < '2026-11-24';

    $curOff = $pdo->query("SELECT designation FROM officers WHERE id={$currentOfficerId} LIMIT 1")->fetchColumn();
    $curDesig = $curOff !== false ? (string)$curOff : '';

    if ($slaProblem !== null) {
        return [
            'classification' => 'INCORRECT_SLA_DEADLINE',
            'reason' => $slaProblem,
            'target_officer_id' => $targetOfficerId,
            'target_officer_name' => (string)$rule['officer_name'],
            'target_designation' => (string)$rule['designation'],
            'stage1_days' => (int)$stage1['period_days'],
            'current_assigned_at' => $currentAssign ? (string)$currentAssign['assigned_at'] : null,
            'existing_due_at' => (string)($complaint['due_at'] ?? ''),
        ];
    }

    if ($hasManualStaffAction) {
        // Explicit "Reassigned to ..." or non-admin manual intervention requires manual confirmation
        $isWrongSpecialityOrWard = ($curDesig === '' || !pdf_policy_role_matches((string)$stage1['role_label'], $curDesig));
        return [
            'classification' => $isWrongSpecialityOrWard ? 'LEGITIMATE_AUTHORIZED_MANUAL_ALLOCATION' : 'LEGITIMATE_AUTHORIZED_MANUAL_ALLOCATION',
            'reason' => "Manual staff action detected ({$manualDetail}); verify before overriding",
            'target_officer_id' => $targetOfficerId,
            'target_officer_name' => (string)$rule['officer_name'],
            'target_designation' => (string)$rule['designation'],
            'stage1_days' => (int)$stage1['period_days'],
            'current_assigned_at' => $currentAssign ? (string)$currentAssign['assigned_at'] : null,
            'existing_due_at' => (string)($complaint['due_at'] ?? ''),
        ];
    }

    if ($isSupersededOfficer && pdf_policy_role_matches((string)$stage1['role_label'], $curDesig)) {
        return [
            'classification' => 'HISTORICAL_OFFICER_TRANSFER',
            'reason' => "Legacy complaint held by superseded officer #{$currentOfficerId} ({$curDesig}); ward consolidated to #{$targetOfficerId} per Nov 2026 sheet",
            'target_officer_id' => $targetOfficerId,
            'target_officer_name' => (string)$rule['officer_name'],
            'target_designation' => (string)$rule['designation'],
            'stage1_days' => (int)$stage1['period_days'],
            'current_assigned_at' => $currentAssign ? (string)$currentAssign['assigned_at'] : null,
            'existing_due_at' => (string)($complaint['due_at'] ?? ''),
        ];
    }

    $originTag = $hasBatch1126 ? 'Faulty historical BATCH_20261126 assignment' : 'Wrong initial/ETL allocation';
    return [
        'classification' => 'CONFIRMED_INCORRECT_ALLOCATION',
        'reason' => "{$originTag} (#{$currentOfficerId} {$curDesig} -> verified #{$targetOfficerId} {$rule['designation']}); Stage 1 SLA aligned",
        'target_officer_id' => $targetOfficerId,
        'target_officer_name' => (string)$rule['officer_name'],
        'target_designation' => (string)$rule['designation'],
        'stage1_days' => (int)$stage1['period_days'],
        'current_assigned_at' => $currentAssign ? (string)$currentAssign['assigned_at'] : null,
        'existing_due_at' => (string)($complaint['due_at'] ?? ''),
    ];
}

/**
 * Execute an approved transactional Stage-1 correction (idempotent).
 * Preserves existing stage entry timestamp (assigned_at) and SLA due_at.
 */
function apply_verified_stage1_reassignment(
    PDO $pdo,
    int $complaintId,
    int $targetOfficerId,
    string $approvalRef,
    bool $allowHistoricalTransfer = false,
    ?int $expectedCurrentOfficerId = null
): bool {
    $ownTx = !$pdo->inTransaction();
    if ($ownTx) {
        $pdo->beginTransaction();
    }
    try {
        $stmt = $pdo->prepare(
            'SELECT id, reference_no, status, is_deleted, assigned_officer_id, department_id, category_id, zone_id, ward_id, due_at, created_at
             FROM complaints WHERE id = ? FOR UPDATE'
        );
        $stmt->execute([$complaintId]);
        $c = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$c) {
            throw new RuntimeException("Complaint #{$complaintId} not found.");
        }
        $eval = evaluate_stage1_reassignment($pdo, $c);
        if ($eval['classification'] === 'ALREADY_CORRECTED') {
            if ($ownTx) $pdo->commit();
            return false;
        }
        if ($expectedCurrentOfficerId !== null && (int)($c['assigned_officer_id'] ?? 0) !== $expectedCurrentOfficerId) {
            throw new RuntimeException(
                "Stale manifest state for #{$complaintId}: expected current officer #{$expectedCurrentOfficerId}, found #" . (int)($c['assigned_officer_id'] ?? 0)
            );
        }
        $eligibleClasses = ['CONFIRMED_INCORRECT_ALLOCATION'];
        if ($allowHistoricalTransfer) {
            $eligibleClasses[] = 'HISTORICAL_OFFICER_TRANSFER';
        }
        if (!in_array($eval['classification'], $eligibleClasses, true) || (int)$eval['target_officer_id'] !== $targetOfficerId) {
            throw new RuntimeException("Complaint #{$complaintId} not eligible [{$eval['classification']}]: " . ($eval['reason'] ?? ''));
        }

        $now = date('Y-m-d H:i:s');
        $oldOfficerId = (int)($c['assigned_officer_id'] ?? 0);
        $oldStatus = (string)$c['status'];
        $newStatus = ($oldStatus === 'Registered') ? 'Assigned' : $oldStatus;
        $preservedStageEntryAt = !empty($eval['current_assigned_at'])
            ? (string)$eval['current_assigned_at']
            : $now;

        $pdo->prepare(
            'UPDATE complaint_assignments SET is_current = 0, unassigned_at = ?
             WHERE complaint_id = ? AND is_current = 1'
        )->execute([$now, $complaintId]);

        $pdo->prepare(
            'INSERT INTO complaint_assignments (complaint_id, officer_id, assigned_by, assigned_at, is_current)
             VALUES (?, ?, NULL, ?, 1)'
        )->execute([$complaintId, $targetOfficerId, $preservedStageEntryAt]);

        $pdo->prepare(
            'UPDATE complaints SET assigned_officer_id = ?, status = ?, updated_at = ? WHERE id = ?'
        )->execute([$targetOfficerId, $newStatus, $now, $complaintId]);

        $remark = sprintf(
            'Verified Stage-1 correction [%s] (%s): Officer #%d -> Officer #%d (%s); original registration date, stage entry timestamp (%s), and SLA deadline (%s) preserved.',
            $approvalRef,
            $eval['classification'],
            $oldOfficerId,
            $targetOfficerId,
            $eval['target_officer_name'],
            $preservedStageEntryAt,
            (string)($c['due_at'] ?? 'N/A')
        );
        $pdo->prepare(
            'INSERT INTO complaint_status_history (complaint_id, old_status, new_status, remarks, changed_by, changed_at)
             VALUES (?, ?, ?, ?, NULL, ?)'
        )->execute([$complaintId, $oldStatus, $newStatus, $remark, $now]);

        if ($ownTx) {
            $pdo->commit();
        }
        return true;
    } catch (Throwable $e) {
        if ($ownTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Execute an approved transactional Stage-1 + SLA deadline repair for INCORRECT_SLA_DEADLINE cases (idempotent).
 * Derives due_at from original Stage-1 entry/registration timestamp + verified PDF Stage-1 days.
 */
function apply_verified_sla_and_stage1_correction(
    PDO $pdo,
    int $complaintId,
    int $targetOfficerId,
    string $approvalRef,
    ?int $expectedCurrentOfficerId = null,
    ?string $expectedCurrentDueAt = null
): bool {
    $ownTx = !$pdo->inTransaction();
    if ($ownTx) {
        $pdo->beginTransaction();
    }
    try {
        $stmt = $pdo->prepare(
            'SELECT id, reference_no, status, is_deleted, assigned_officer_id, department_id, category_id, zone_id, ward_id, due_at, created_at
             FROM complaints WHERE id = ? FOR UPDATE'
        );
        $stmt->execute([$complaintId]);
        $c = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$c) {
            throw new RuntimeException("Complaint #{$complaintId} not found.");
        }
        $eval = evaluate_stage1_reassignment($pdo, $c);
        if ($eval['classification'] === 'ALREADY_CORRECTED') {
            if ($ownTx) $pdo->commit();
            return false;
        }
        if ($expectedCurrentOfficerId !== null && (int)($c['assigned_officer_id'] ?? 0) !== $expectedCurrentOfficerId) {
            throw new RuntimeException(
                "Stale manifest officer for #{$complaintId}: expected #{$expectedCurrentOfficerId}, found #" . (int)($c['assigned_officer_id'] ?? 0)
            );
        }
        if ($expectedCurrentDueAt !== null && (string)($c['due_at'] ?? '') !== $expectedCurrentDueAt) {
            throw new RuntimeException(
                "Stale manifest due_at for #{$complaintId}: expected {$expectedCurrentDueAt}, found " . (string)($c['due_at'] ?? 'NULL')
            );
        }
        if ($eval['classification'] !== 'INCORRECT_SLA_DEADLINE' || (int)$eval['target_officer_id'] !== $targetOfficerId) {
            throw new RuntimeException("Complaint #{$complaintId} not eligible for SLA repair [{$eval['classification']}]: " . ($eval['reason'] ?? ''));
        }

        $stageDays = max(1, (int)($eval['stage1_days'] ?? 0));
        $stageStart = !empty($eval['current_assigned_at'])
            ? (string)$eval['current_assigned_at']
            : (string)$c['created_at'];
        $verifiedDueAt = (new DateTimeImmutable($stageStart))
            ->modify('+' . $stageDays . ' days')
            ->format('Y-m-d H:i:s');

        $now = date('Y-m-d H:i:s');
        $oldOfficerId = (int)($c['assigned_officer_id'] ?? 0);
        $oldStatus = (string)$c['status'];
        $oldDueAt = (string)($c['due_at'] ?? 'NULL');
        $newStatus = ($oldStatus === 'Registered') ? 'Assigned' : $oldStatus;

        $pdo->prepare(
            'UPDATE complaint_assignments SET is_current = 0, unassigned_at = ?
             WHERE complaint_id = ? AND is_current = 1'
        )->execute([$now, $complaintId]);

        $pdo->prepare(
            'INSERT INTO complaint_assignments (complaint_id, officer_id, assigned_by, assigned_at, is_current)
             VALUES (?, ?, NULL, ?, 1)'
        )->execute([$complaintId, $targetOfficerId, $stageStart]);

        $pdo->prepare(
            'UPDATE complaints SET assigned_officer_id = ?, due_at = ?, status = ?, updated_at = ? WHERE id = ?'
        )->execute([$targetOfficerId, $verifiedDueAt, $newStatus, $now, $complaintId]);

        $remark = sprintf(
            'Verified Stage-1 & SLA correction [%s]: Officer #%d -> Officer #%d (%s); reconstructed historical Stage-1 entry=%s (from created_at; no original assignment row existed); SLA due_at corrected %s -> %s (%dd verified policy).',
            $approvalRef,
            $oldOfficerId,
            $targetOfficerId,
            $eval['target_officer_name'],
            $stageStart,
            $oldDueAt,
            $verifiedDueAt,
            $stageDays
        );
        $pdo->prepare(
            'INSERT INTO complaint_status_history (complaint_id, old_status, new_status, remarks, changed_by, changed_at)
             VALUES (?, ?, ?, ?, NULL, ?)'
        )->execute([$complaintId, $oldStatus, $newStatus, $remark, $now]);

        if ($ownTx) {
            $pdo->commit();
        }
        return true;
    } catch (Throwable $e) {
        if ($ownTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Load an approved complaint-to-officer manifest from CSV or JSON.
 */
function load_approved_reassignment_manifest(string $path): array
{
    if (!is_file($path) || !is_readable($path)) {
        throw new RuntimeException("Approved manifest not readable: {$path}");
    }
    $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
    $items = [];
    if ($ext === 'json') {
        $decoded = json_decode((string)file_get_contents($path), true);
        if (!is_array($decoded)) {
            throw new RuntimeException("Invalid JSON manifest: {$path}");
        }
        foreach ($decoded as $row) {
            if (!is_array($row) || empty($row['complaint_id']) || empty($row['target_officer_id'])) {
                continue;
            }
            $items[] = [
                'complaint_id' => (int)$row['complaint_id'],
                'target_officer_id' => (int)$row['target_officer_id'],
                'expected_current_officer_id' => isset($row['expected_current_officer_id']) && $row['expected_current_officer_id'] !== ''
                    ? (int)$row['expected_current_officer_id'] : null,
                'expected_due_at' => isset($row['expected_due_at']) && $row['expected_due_at'] !== ''
                    ? (string)$row['expected_due_at'] : null,
                'classification' => (string)($row['classification'] ?? 'CONFIRMED_INCORRECT_ALLOCATION'),
            ];
        }
        return $items;
    }

    $fh = fopen($path, 'rb');
    if ($fh === false) {
        throw new RuntimeException("Unable to open CSV manifest: {$path}");
    }
    $headers = fgetcsv($fh);
    if (!$headers) {
        fclose($fh);
        throw new RuntimeException("Empty CSV manifest: {$path}");
    }
    $headers[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string)$headers[0]);
    $idx = array_flip(array_map('trim', $headers));
    if (!isset($idx['complaint_id'], $idx['target_officer_id'])) {
        fclose($fh);
        throw new RuntimeException("CSV manifest must contain 'complaint_id' and 'target_officer_id' columns.");
    }
    while (($row = fgetcsv($fh)) !== false) {
        $cid = (int)($row[$idx['complaint_id']] ?? 0);
        $tid = (int)($row[$idx['target_officer_id']] ?? 0);
        if ($cid <= 0 || $tid <= 0) {
            continue;
        }
        $expCur = isset($idx['current_officer_id']) && ($row[$idx['current_officer_id']] ?? '') !== ''
            ? (int)$row[$idx['current_officer_id']]
            : (isset($idx['expected_current_officer_id']) && ($row[$idx['expected_current_officer_id']] ?? '') !== ''
                ? (int)$row[$idx['expected_current_officer_id']] : null);
        $expDue = isset($idx['due_at']) && ($row[$idx['due_at']] ?? '') !== ''
            ? (string)$row[$idx['due_at']]
            : (isset($idx['expected_due_at']) && ($row[$idx['expected_due_at']] ?? '') !== ''
                ? (string)$row[$idx['expected_due_at']] : null);
        $cls = isset($idx['classification']) && ($row[$idx['classification']] ?? '') !== ''
            ? (string)$row[$idx['classification']] : 'CONFIRMED_INCORRECT_ALLOCATION';
        $items[] = [
            'complaint_id' => $cid,
            'target_officer_id' => $tid,
            'expected_current_officer_id' => $expCur,
            'expected_due_at' => $expDue,
            'classification' => $cls,
        ];
    }
    fclose($fh);
    return $items;
}

if (realpath(__FILE__) === realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? ''))) {
    $execute = false;
    $includeTransfers = false;
    $includeSlaFixes = false;
    $expected = null;
    $approvalRef = '';
    $complaintIdFilter = null;
    $manifestPath = null;

    foreach (array_slice($argv, 1) as $arg) {
        if ($arg === '--execute') { $execute = true; continue; }
        if ($arg === '--include-historical-transfers') { $includeTransfers = true; continue; }
        if ($arg === '--include-sla-fixes') { $includeSlaFixes = true; continue; }
        if ($arg === '--dry-run') continue;
        if (preg_match('/^--expect-db=([A-Za-z0-9_]+)$/D', $arg, $m)) { $expected = $m[1]; continue; }
        if (preg_match('/^--approval-ref=([A-Za-z0-9._:-]+)$/D', $arg, $m)) { $approvalRef = $m[1]; continue; }
        if (preg_match('/^--complaint-id=([1-9][0-9]*)$/D', $arg, $m)) { $complaintIdFilter = (int)$m[1]; continue; }
        if (preg_match('/^--approved-manifest=(.+)$/D', $arg, $m)) { $manifestPath = $m[1]; continue; }
        fwrite(STDERR, "Invalid argument: {$arg}\n");
        exit(2);
    }

    if (!$expected) {
        fwrite(STDERR, "Required: --expect-db=<database>\n");
        exit(2);
    }
    if ($execute && $approvalRef === '') {
        fwrite(STDERR, "Execution blocked: --approval-ref=<REF> is required when using --execute.\n");
        exit(2);
    }
    if ($execute && $manifestPath === null && $complaintIdFilter === null) {
        fwrite(STDERR, "Execution blocked: --approved-manifest=<path> (or --complaint-id=<id>) is required so execution is strictly restricted to approved cases.\n");
        exit(2);
    }

    $pdo = db();
    enforce_local_pdf_workflow($pdo, $expected, $execute);
    $pdo->exec("SET SESSION time_zone = '+05:30'");

    if ($manifestPath !== null) {
        $manifest = load_approved_reassignment_manifest($manifestPath);
        $summary = [];
        $applied = 0;
        $rejected = 0;
        foreach ($manifest as $item) {
            $cid = (int)$item['complaint_id'];
            if ($complaintIdFilter !== null && $cid !== $complaintIdFilter) {
                continue;
            }
            $rowStmt = $pdo->prepare(
                'SELECT id, reference_no, status, is_deleted, assigned_officer_id, department_id, category_id, zone_id, ward_id, due_at, created_at
                 FROM complaints WHERE id = ? LIMIT 1'
            );
            $rowStmt->execute([$cid]);
            $row = $rowStmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                $rejected++;
                $summary['MANIFEST_MISSING'] = ($summary['MANIFEST_MISSING'] ?? 0) + 1;
                echo "[MANIFEST_REJECT] #{$cid}: missing complaint\n";
                continue;
            }
            $eval = evaluate_stage1_reassignment($pdo, $row);
            $cls = $eval['classification'];
            if ($cls === 'ALREADY_CORRECTED') {
                $summary[$cls] = ($summary[$cls] ?? 0) + 1;
                continue;
            }
            if ((int)($eval['target_officer_id'] ?? 0) !== (int)$item['target_officer_id']) {
                $rejected++;
                $summary['MANIFEST_TARGET_MISMATCH'] = ($summary['MANIFEST_TARGET_MISMATCH'] ?? 0) + 1;
                echo "[MANIFEST_REJECT] #{$cid} ({$row['reference_no']}): manifest target={$item['target_officer_id']} != evaluated=" . ($eval['target_officer_id'] ?? 'NONE') . "\n";
                continue;
            }
            if ($item['expected_current_officer_id'] !== null
                && (int)$row['assigned_officer_id'] !== (int)$item['expected_current_officer_id']) {
                $rejected++;
                $summary['MANIFEST_STALE_OFFICER'] = ($summary['MANIFEST_STALE_OFFICER'] ?? 0) + 1;
                echo "[MANIFEST_REJECT] #{$cid} ({$row['reference_no']}): stale officer expected={$item['expected_current_officer_id']}, live={$row['assigned_officer_id']}\n";
                continue;
            }
            $summary[$cls] = ($summary[$cls] ?? 0) + 1;
            echo sprintf("[%s] #%d (%s) cur=%d -> target=%d (%s)\n",
                $cls, $cid, $row['reference_no'], (int)$row['assigned_officer_id'],
                (int)$item['target_officer_id'], $eval['reason']);
            if ($execute) {
                if ($cls === 'INCORRECT_SLA_DEADLINE' && $includeSlaFixes) {
                    if (apply_verified_sla_and_stage1_correction(
                        $pdo, $cid, (int)$item['target_officer_id'], $approvalRef,
                        $item['expected_current_officer_id'], $item['expected_due_at']
                    )) {
                        $applied++;
                    }
                } elseif ($cls === 'CONFIRMED_INCORRECT_ALLOCATION'
                    || ($includeTransfers && $cls === 'HISTORICAL_OFFICER_TRANSFER')) {
                    if (apply_verified_stage1_reassignment(
                        $pdo, $cid, (int)$item['target_officer_id'], $approvalRef,
                        $includeTransfers, $item['expected_current_officer_id']
                    )) {
                        $applied++;
                    }
                }
            }
        }
        echo ($execute ? '[EXECUTE]' : '[DRY RUN]') . ' Manifest Summary: ' . json_encode($summary) . " | applied={$applied} | rejected={$rejected}\n";
        exit(0);
    }

    $sql = "SELECT id, reference_no, status, is_deleted, assigned_officer_id, department_id, category_id, zone_id, ward_id, due_at, created_at
            FROM complaints
            WHERE is_deleted = 0 AND status NOT IN ('Resolved','Closed','Rejected')
              AND NOT EXISTS (SELECT 1 FROM complaint_escalations ce WHERE ce.complaint_id = complaints.id)";
    $params = [];
    if ($complaintIdFilter !== null) {
        $sql .= ' AND id = ?';
        $params[] = $complaintIdFilter;
    }
    $sql .= ' ORDER BY id ASC';
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    $summary = [];
    $applied = 0;
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $eval = evaluate_stage1_reassignment($pdo, $row);
        $cls = $eval['classification'];
        if ($cls === 'ALREADY_CORRECTED' || $cls === 'CLOSED_OR_NO_LONGER_ACTIONABLE') {
            $summary[$cls] = ($summary[$cls] ?? 0) + 1;
            continue;
        }
        $summary[$cls] = ($summary[$cls] ?? 0) + 1;
        echo sprintf("[%s] #%d (%s) cur=%d -> target=%s (%s)\n",
            $cls, (int)$row['id'], $row['reference_no'], (int)$row['assigned_officer_id'],
            (string)($eval['target_officer_id'] ?? 'NONE'), $eval['reason']);
        $canApply = ($cls === 'CONFIRMED_INCORRECT_ALLOCATION')
            || ($includeTransfers && $cls === 'HISTORICAL_OFFICER_TRANSFER');
        if ($execute && $canApply) {
            if (apply_verified_stage1_reassignment($pdo, (int)$row['id'], (int)$eval['target_officer_id'], $approvalRef, $includeTransfers)) {
                $applied++;
            }
        } elseif ($execute && $includeSlaFixes && $cls === 'INCORRECT_SLA_DEADLINE') {
            if (apply_verified_sla_and_stage1_correction($pdo, (int)$row['id'], (int)$eval['target_officer_id'], $approvalRef)) {
                $applied++;
            }
        }
    }
    echo ($execute ? '[EXECUTE]' : '[DRY RUN]') . ' Summary: ' . json_encode($summary) . " | applied={$applied}\n";
}
