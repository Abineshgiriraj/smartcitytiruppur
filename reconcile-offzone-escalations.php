<?php
declare(strict_types=1);

/**
 * Transactional Off-Zone Escalation Correction Tool (LOCAL ONLY — Task 2).
 *
 * Repairs pre-v2 cross-zone AEE/EE escalations executed before ward-scope tightening,
 * WITHOUT deleting existing complaint_escalations rows, WITHOUT restarting escalation
 * levels, and WITHOUT resetting SLA due_at deadlines.
 *
 * Usage:
 *   Dry run (default): php reconcile-offzone-escalations.php --expect-db=smartcitytiruppur
 *   Manifest execute : php reconcile-offzone-escalations.php --execute --expect-db=smartcitytiruppur --approval-ref=OFFZONE-FIX-2026-12-07 --approved-manifest=offzone_manifest.csv
 *   Single complaint : php reconcile-offzone-escalations.php --execute --expect-db=smartcitytiruppur --approval-ref=OFFZONE-FIX-2026-12-07 --complaint-id=12345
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
 * Inspect an escalated complaint's latest transition for off-zone AEE/EE assignment.
 */
function evaluate_offzone_escalation(
    PDO $pdo,
    array $escRow,
    ?int $approvedTargetOfficerId = null,
    ?int $expectedWrongOfficerId = null
): array
{
    $cid = (int)$escRow['complaint_id'];
    $levelNo = (int)$escRow['level_no'];
    $toOfficerId = (int)$escRow['officer_id'];

    $c = $pdo->prepare(
        'SELECT id, reference_no, status, is_deleted, assigned_officer_id, department_id, category_id, zone_id, ward_id, due_at
         FROM complaints WHERE id = ? LIMIT 1'
    );
    $c->execute([$cid]);
    $comp = $c->fetch(PDO::FETCH_ASSOC);
    if (!$comp || (int)$comp['is_deleted'] !== 0) {
        return ['status' => 'SKIP_DELETED', 'reason' => 'Complaint missing or deleted'];
    }
    if (in_array(strtolower(trim((string)$comp['status'])), ['closed', 'resolved', 'rejected', 'completed'], true)) {
        return ['status' => 'SKIP_CLOSED', 'reason' => 'Complaint closed/resolved since escalation'];
    }

    $maxLevel = (int)$pdo->query("SELECT COALESCE(MAX(level_no),1) FROM complaint_escalations WHERE complaint_id={$cid}")->fetchColumn();
    if ($maxLevel > $levelNo) {
        return ['status' => 'SKIP_FURTHER_ESCALATED', 'reason' => "Already escalated further to Level {$maxLevel}"];
    }

    $deptId = (int)$comp['department_id'];
    $catId  = (int)$comp['category_id'];
    $wardId = (int)$comp['ward_id'];

    $cands = pdf_routing_candidates($pdo, $catId, $levelNo, $deptId, $wardId);
    if (!$cands) {
        return ['status' => 'NO_VERIFIED_TARGET', 'reason' => "No strict zone-verified candidate for Dept {$deptId} Stage {$levelNo}"];
    }
    $validIds = array_map(static fn(array $r): int => (int)$r['id'], $cands);
    $curAssigned = (int)($comp['assigned_officer_id'] ?? 0);

    if (in_array($curAssigned, $validIds, true)) {
        return ['status' => 'ALREADY_CORRECTED', 'reason' => "Current officer #{$curAssigned} is already zone-verified"];
    }

    // A reconciliation must not overwrite a changed current assignment.
    if ($expectedWrongOfficerId !== null && $curAssigned !== $expectedWrongOfficerId) {
        return ['status' => 'MANIFEST_STALE_OFFICER', 'reason' => "Expected current officer #{$expectedWrongOfficerId}, found #{$curAssigned}"];
    }

    // A reviewed manifest pins a destination, not a mutable workload rank.
    // Revalidate that destination against the same strict routing candidates.
    // Do NOT fall back to another officer when the approved one is ineligible.
    if ($approvedTargetOfficerId !== null) {
        $winner = null;
        foreach ($cands as $candidate) {
            if ((int)$candidate['id'] === $approvedTargetOfficerId) {
                $winner = $candidate;
                break;
            }
        }
        if ($winner === null) {
            return [
                'status' => 'MANIFEST_TARGET_NOT_AUTHORIZED',
                'reason' => "Approved officer #{$approvedTargetOfficerId} is no longer in strict candidates [" . implode(',', $validIds) . ']',
            ];
        }
    } else {
        $winner = pdf_pick_least_loaded_officer($pdo, $cands);
        if (!$winner) {
            return ['status' => 'NO_VERIFIED_TARGET', 'reason' => 'No candidate returned by least-loaded selector'];
        }
    }

    return [
        'status' => 'CORRECTION_READY',
        'complaint_id' => $cid,
        'reference_no' => (string)$comp['reference_no'],
        'level_no' => $levelNo,
        'wrong_officer_id' => $toOfficerId,
        'target_officer_id' => (int)$winner['id'],
        'target_officer_name' => (string)$winner['officer_name'],
        'target_designation' => (string)$winner['designation'],
        'reason' => "Off-zone officer #{$toOfficerId} outside strict zone candidates [" . implode(',', $validIds) . ']',
    ];
}

/**
 * Execute approved off-zone officer correction WITHOUT deleting complaint_escalations or resetting SLA/level.
 */
function apply_offzone_escalation_correction(
    PDO $pdo,
    array $escRow,
    int $targetOfficerId,
    string $approvalRef,
    ?int $expectedWrongOfficerId = null,
    ?int $expectedLevelNo = null
): bool {
    $cid = (int)$escRow['complaint_id'];
    $ownTx = !$pdo->inTransaction();
    if ($ownTx) {
        $pdo->beginTransaction();
    }
    try {
        $lock = $pdo->prepare('SELECT id, assigned_officer_id, status, due_at FROM complaints WHERE id = ? FOR UPDATE');
        $lock->execute([$cid]);
        $fresh = $lock->fetch(PDO::FETCH_ASSOC);
        if (!$fresh) {
            throw new RuntimeException("Complaint #{$cid} missing");
        }
        if ($expectedLevelNo !== null && (int)$escRow['level_no'] !== $expectedLevelNo) {
            throw new RuntimeException("Stale level for #{$cid}: expected {$expectedLevelNo}, found {$escRow['level_no']}");
        }
        // Recheck the latest escalation under the complaint row lock.
        $latestStmt = $pdo->prepare(
            'SELECT ce.id AS esc_id, ce.complaint_id, ce.level_no, ce.officer_id, ce.escalated_at
             FROM complaint_escalations ce WHERE ce.complaint_id = ?
             ORDER BY ce.level_no DESC, ce.id DESC LIMIT 1 FOR UPDATE'
        );
        $latestStmt->execute([$cid]);
        $latest = $latestStmt->fetch(PDO::FETCH_ASSOC);
        if (!$latest || (int)$latest['level_no'] !== (int)$escRow['level_no']
            || (int)$latest['officer_id'] !== (int)$escRow['officer_id']
            || (isset($escRow['esc_id']) && (int)$latest['esc_id'] !== (int)$escRow['esc_id'])) {
            throw new RuntimeException("Stale escalation record for #{$cid}");
        }
        $eval = evaluate_offzone_escalation($pdo, $latest, $targetOfficerId, $expectedWrongOfficerId);
        if ($eval['status'] === 'ALREADY_CORRECTED') {
            if ($ownTx) $pdo->commit();
            return false;
        }
        if ($expectedWrongOfficerId !== null && (int)$fresh['assigned_officer_id'] !== $expectedWrongOfficerId) {
            throw new RuntimeException("Stale officer for #{$cid}: expected #{$expectedWrongOfficerId}, live #{$fresh['assigned_officer_id']}");
        }
        if ($eval['status'] !== 'CORRECTION_READY' || (int)$eval['target_officer_id'] !== $targetOfficerId) {
            throw new RuntimeException("Cannot apply off-zone correction to #{$cid}: " . ($eval['reason'] ?? $eval['status']));
        }

        $now = date('Y-m-d H:i:s');
        $oldOfficer = (int)$fresh['assigned_officer_id'];

        $pdo->prepare(
            'UPDATE complaint_assignments SET is_current = 0, unassigned_at = ? WHERE complaint_id = ? AND is_current = 1'
        )->execute([$now, $cid]);

        $pdo->prepare(
            'INSERT INTO complaint_assignments (complaint_id, officer_id, assigned_by, assigned_at, is_current)
             VALUES (?, ?, NULL, ?, 1)'
        )->execute([$cid, $targetOfficerId, $now]);

        // Preserve level_no, complaint_escalations history, and original due_at deadline
        $pdo->prepare(
            'UPDATE complaints SET assigned_officer_id = ?, updated_at = ? WHERE id = ?'
        )->execute([$targetOfficerId, $now, $cid]);

        $remark = sprintf(
            'Verified off-zone escalation correction [%s]: Level %d holder Officer #%d -> Officer #%d (%s); original escalation record, level, and deadline (%s) preserved.',
            $approvalRef,
            (int)$eval['level_no'],
            $oldOfficer,
            $targetOfficerId,
            $eval['target_officer_name'],
            (string)($fresh['due_at'] ?? 'N/A')
        );
        $pdo->prepare(
            'INSERT INTO complaint_status_history (complaint_id, old_status, new_status, remarks, changed_by, changed_at)
             VALUES (?, ?, ?, ?, NULL, ?)'
        )->execute([$cid, (string)$fresh['status'], (string)$fresh['status'], $remark, $now]);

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
 * Load approved off-zone manifest from CSV or JSON.
 */
function load_approved_offzone_manifest(string $path): array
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
            if (!is_array($row) || empty($row['complaint_id']) || empty($row['target_officer_id'])) continue;
            $items[] = [
                'complaint_id' => (int)$row['complaint_id'],
                'target_officer_id' => (int)$row['target_officer_id'],
                'expected_level_no' => isset($row['level_no']) && $row['level_no'] !== '' ? (int)$row['level_no'] : null,
                'expected_wrong_officer_id' => isset($row['wrong_officer_id']) && $row['wrong_officer_id'] !== '' ? (int)$row['wrong_officer_id'] : null,
            ];
        }
        return $items;
    }
    $fh = fopen($path, 'rb');
    if ($fh === false) throw new RuntimeException("Unable to open CSV manifest: {$path}");
    $headers = fgetcsv($fh);
    if (!$headers) { fclose($fh); throw new RuntimeException("Empty CSV manifest: {$path}"); }
    $headers[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string)$headers[0]);
    $idx = array_flip(array_map('trim', $headers));
    if (!isset($idx['complaint_id'], $idx['target_officer_id'])) {
        fclose($fh);
        throw new RuntimeException("CSV manifest must contain 'complaint_id' and 'target_officer_id' columns.");
    }
    while (($row = fgetcsv($fh)) !== false) {
        $cid = (int)($row[$idx['complaint_id']] ?? 0);
        $tid = (int)($row[$idx['target_officer_id']] ?? 0);
        if ($cid <= 0 || $tid <= 0) continue;
        $items[] = [
            'complaint_id' => $cid,
            'target_officer_id' => $tid,
            'expected_level_no' => isset($idx['level_no']) && ($row[$idx['level_no']] ?? '') !== '' ? (int)$row[$idx['level_no']] : null,
            'expected_wrong_officer_id' => isset($idx['wrong_officer_id']) && ($row[$idx['wrong_officer_id']] ?? '') !== '' ? (int)$row[$idx['wrong_officer_id']] : null,
        ];
    }
    fclose($fh);
    return $items;
}

if (realpath(__FILE__) === realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? ''))) {
    $execute = false;
    $expected = null;
    $approvalRef = '';
    $complaintIdFilter = null;
    $manifestPath = null;

    foreach (array_slice($argv, 1) as $arg) {
        if ($arg === '--execute') { $execute = true; continue; }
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

    if ($execute) {
        // Use the same advisory lock as the escalation worker.
        if ((int)$pdo->query("SELECT GET_LOCK('smartcity_pdf_escalation', 0)")->fetchColumn() !== 1) {
            fwrite(STDERR, "Execution blocked: escalation/reconciliation worker holds the lock.\n");
            exit(2);
        }
        register_shutdown_function(static function () use ($pdo): void {
            try { $pdo->query("SELECT RELEASE_LOCK('smartcity_pdf_escalation')"); }
            catch (Throwable $ignored) { /* Connection close also releases the lock. */ }
        });
    }

    if ($manifestPath !== null) {
        $manifest = load_approved_offzone_manifest($manifestPath);
        $counts = [];
        $applied = 0;
        $rejected = 0;
        foreach ($manifest as $item) {
            $cid = (int)$item['complaint_id'];
            if ($complaintIdFilter !== null && $cid !== $complaintIdFilter) continue;
            $escStmt = $pdo->prepare(
                'SELECT ce.id AS esc_id, ce.complaint_id, ce.level_no, ce.officer_id, ce.escalated_at
                 FROM complaint_escalations ce
                 WHERE ce.complaint_id = ?
                 ORDER BY ce.level_no DESC, ce.id DESC LIMIT 1'
            );
            $escStmt->execute([$cid]);
            $escRow = $escStmt->fetch(PDO::FETCH_ASSOC);
            if (!$escRow) {
                $rejected++;
                $counts['MANIFEST_NO_ESCALATION'] = ($counts['MANIFEST_NO_ESCALATION'] ?? 0) + 1;
                echo "[MANIFEST_REJECT] #{$cid}: no escalation record\n";
                continue;
            }
            if ($item['expected_level_no'] !== null && (int)$escRow['level_no'] !== (int)$item['expected_level_no']) {
                $rejected++;
                $counts['MANIFEST_STALE_LEVEL'] = ($counts['MANIFEST_STALE_LEVEL'] ?? 0) + 1;
                echo "[MANIFEST_REJECT] #{$cid}: expected L{$item['expected_level_no']}, live L{$escRow['level_no']}\n";
                continue;
            }
            $eval = evaluate_offzone_escalation($pdo, $escRow, (int)$item['target_officer_id'], $item['expected_wrong_officer_id']);
            $st = $eval['status'];
            if ($st === 'ALREADY_CORRECTED') {
                $counts[$st] = ($counts[$st] ?? 0) + 1;
                continue;
            }
            if ($st !== 'CORRECTION_READY' || (int)($eval['target_officer_id'] ?? 0) !== (int)$item['target_officer_id']) {
                $rejected++;
                $counts['MANIFEST_MISMATCH_OR_BLOCKED'] = ($counts['MANIFEST_MISMATCH_OR_BLOCKED'] ?? 0) + 1;
                echo "[MANIFEST_REJECT] #{$cid}: status={$st} evaluated_target=" . ($eval['target_officer_id'] ?? 'NONE') . " manifest_target={$item['target_officer_id']}\n";
                continue;
            }
            $counts[$st] = ($counts[$st] ?? 0) + 1;
            echo sprintf("[%s] #%d (%s) L%d off=%d -> target=%d (%s)\n",
                $st, $cid, $eval['reference_no'] ?? '', (int)$escRow['level_no'],
                (int)$escRow['officer_id'], (int)$item['target_officer_id'], $eval['reason']);
            if ($execute) {
                if (apply_offzone_escalation_correction(
                    $pdo, $escRow, (int)$item['target_officer_id'], $approvalRef,
                    $item['expected_wrong_officer_id'], $item['expected_level_no']
                )) {
                    $applied++;
                }
            }
        }
        echo ($execute ? '[EXECUTE]' : '[DRY RUN]') . ' Manifest Off-zone summary: ' . json_encode($counts) . " | applied={$applied} | rejected={$rejected}\n";
        exit(0);
    }

    $sql = "SELECT ce.id AS esc_id, ce.complaint_id, ce.level_no, ce.officer_id, ce.escalated_at
            FROM complaint_escalations ce
            WHERE ce.escalated_at >= '2026-12-07'";
    $params = [];
    if ($complaintIdFilter !== null) {
        $sql .= ' AND ce.complaint_id = ?';
        $params[] = $complaintIdFilter;
    }
    $sql .= ' ORDER BY ce.id ASC';
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    $counts = [];
    $applied = 0;
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $eval = evaluate_offzone_escalation($pdo, $row);
        $st = $eval['status'];
        if ($st === 'ALREADY_CORRECTED') {
            continue;
        }
        $counts[$st] = ($counts[$st] ?? 0) + 1;
        echo sprintf("[%s] #%d (%s) L%d off=%d -> target=%s (%s)\n",
            $st, (int)$row['complaint_id'], $eval['reference_no'] ?? '', (int)$row['level_no'],
            (int)$row['officer_id'], (string)($eval['target_officer_id'] ?? 'NONE'), $eval['reason']);
        if ($execute && $st === 'CORRECTION_READY') {
            if (apply_offzone_escalation_correction($pdo, $row, (int)$eval['target_officer_id'], $approvalRef)) {
                $applied++;
            }
        }
    }
    echo ($execute ? '[EXECUTE]' : '[DRY RUN]') . ' Off-zone summary: ' . json_encode($counts) . " | applied={$applied}\n";
}
