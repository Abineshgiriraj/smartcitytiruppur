<?php
declare(strict_types=1);

/**
 * Feedback Audit, Safe Archive/Cleanup, and Rollback CLI Tool.
 *
 * Usage:
 *   php bin/feedback-audit-tool.php --dry-run [--json-out=path]
 *   php bin/feedback-audit-tool.php --apply --confirm
 *   php bin/feedback-audit-tool.php --rollback --batch=BATCH_ID
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI access only.\n");
}

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/feedback-analysis.php';

$options = getopt('', ['dry-run', 'apply', 'confirm', 'rollback', 'batch:', 'json-out:']);
$isApply = array_key_exists('apply', $options);
$isRollback = array_key_exists('rollback', $options);
$isConfirm = array_key_exists('confirm', $options);
$batchArg = isset($options['batch']) ? trim((string)$options['batch']) : '';
$jsonOut = isset($options['json-out']) ? trim((string)$options['json-out']) : '';

$pdo = db();

if ($isRollback) {
    if ($batchArg === '') {
        fwrite(STDERR, "ERROR: --batch=BATCH_ID is required for --rollback.\n");
        exit(1);
    }

    $archivedStmt = $pdo->prepare(
        'SELECT * FROM feedback_cleanup_archive WHERE batch_id = ? AND restored_at IS NULL ORDER BY original_id ASC'
    );
    $archivedStmt->execute([$batchArg]);
    $archivedRows = $archivedStmt->fetchAll(PDO::FETCH_ASSOC);
    if (!$archivedRows) {
        fwrite(STDERR, "ERROR: No active unrestored archive records found for batch '{$batchArg}'.\n");
        exit(1);
    }

    $pdo->beginTransaction();
    try {
        $restoreStmt = $pdo->prepare(
            'INSERT INTO feedback (id, name, mobile_no, email, complaint_id, rating, feedback_text, is_read, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
               name = VALUES(name),
               mobile_no = VALUES(mobile_no),
               email = VALUES(email),
               complaint_id = VALUES(complaint_id),
               rating = VALUES(rating),
               feedback_text = VALUES(feedback_text),
               is_read = VALUES(is_read),
               created_at = VALUES(created_at)'
        );
        foreach ($archivedRows as $row) {
            $restoreStmt->execute([
                (int)$row['original_id'],
                $row['name'],
                $row['mobile_no'],
                $row['email'],
                $row['complaint_id'] !== null ? (int)$row['complaint_id'] : null,
                $row['rating'] !== null ? (int)$row['rating'] : null,
                $row['feedback_text'],
                (int)$row['is_read'],
                $row['created_at'],
            ]);
        }

        $pdo->prepare('UPDATE feedback_cleanup_archive SET restored_at = NOW() WHERE batch_id = ? AND restored_at IS NULL')
            ->execute([$batchArg]);
        $pdo->prepare('DELETE FROM feedback_historical_exclusions WHERE batch_id = ?')
            ->execute([$batchArg]);

        $pdo->commit();
        echo "Rollback completed for batch '{$batchArg}': restored " . count($archivedRows) . " rows to feedback.\n";
        exit(0);
    } catch (Throwable $e) {
        $pdo->rollBack();
        fwrite(STDERR, "Rollback FAILED: " . $e->getMessage() . "\n");
        exit(1);
    }
}

// Always perform the full read-only classification audit first
$tableCounts = [
    'feedback' => (int)$pdo->query('SELECT COUNT(*) FROM feedback')->fetchColumn(),
    'raw_reviewandrating' => (int)$pdo->query('SELECT COUNT(*) FROM raw_reviewandrating')->fetchColumn(),
    'raw_userfeedback' => (int)$pdo->query('SELECT COUNT(*) FROM raw_userfeedback')->fetchColumn(),
    'userfeedback' => (int)$pdo->query('SELECT COUNT(*) FROM userfeedback')->fetchColumn(),
];

$nativeRows = $pdo->query("
    SELECT f.id, f.name, f.mobile_no, f.email, f.complaint_id, f.rating, f.feedback_text, f.is_read, f.created_at,
           ruf.UserFeedBackID, ruf.UserName AS raw_name, ruf.PhoneNo AS raw_phone, ruf.EmailID AS raw_email, ruf.Comment AS raw_comment
    FROM feedback f
    LEFT JOIN raw_userfeedback ruf ON ruf.UserFeedBackID = f.id
    ORDER BY f.id ASC
")->fetchAll(PDO::FETCH_ASSOC);

$nativeCounts = [
    'genuine' => 0,
    'confirmed_testing' => 0,
    'security_payload' => 0,
    'spam_bot' => 0,
    'duplicate_import' => 0,
    'manual_review' => 0,
];
$nativeSubCounts = [];
$proposedRemoveNative = [];
$manualReviewNative = [];
$seenCitizen = [];

foreach ($nativeRows as $r) {
    $cls = feedback_classify_native_row($r, $seenCitizen);
    $cat = $cls['category'];
    $nativeCounts[$cat] = ($nativeCounts[$cat] ?? 0) + 1;
    $subKey = $cat . ':' . $cls['sub_category'];
    $nativeSubCounts[$subKey] = ($nativeSubCounts[$subKey] ?? 0) + 1;

    if ($cls['proposed_action'] === 'remove') {
        $proposedRemoveNative[] = [
            'id' => (int)$r['id'],
            'classification' => $cat,
            'sub_category' => $cls['sub_category'],
            'reason' => $cls['reason'],
            'row' => $r,
        ];
    } elseif ($cat === 'manual_review') {
        $manualReviewNative[] = [
            'id' => (int)$r['id'],
            'sub_category' => $cls['sub_category'],
            'reason' => $cls['reason'],
            'name' => trim((string)$r['name']),
            'mobile_no' => trim((string)$r['mobile_no']),
            'preview' => mb_substr(trim((string)$r['feedback_text']), 0, 90, 'UTF-8'),
        ];
    }
}

$legacyRevRows = $pdo->query("
    SELECT r.*, rc.ComplaintReferenceNo,
           CASE WHEN c.id IS NOT NULL AND c.is_deleted = 0 AND rc.ComplaintID IS NOT NULL AND rc.ComplaintReferenceNo = c.reference_no
                THEN c.id ELSE NULL END AS matched_complaint
    FROM raw_reviewandrating r
    LEFT JOIN raw_complaints rc ON rc.ComplaintID = r.ComplaintID
    LEFT JOIN complaints c ON c.id = r.ComplaintID
    ORDER BY r.ReviewandRatingID ASC
")->fetchAll(PDO::FETCH_ASSOC);

$legacyCounts = [
    'genuine' => 0,
    'confirmed_testing' => 0,
    'manual_review' => 0,
    'unmatched' => 0,
];
$proposedExcludeLegacy = [];
$manualReviewLegacy = [];
$seenRev = [];

foreach ($legacyRevRows as $r) {
    $cls = feedback_classify_legacy_review_row($r, $seenRev);
    $cat = $cls['category'];
    $legacyCounts[$cat] = ($legacyCounts[$cat] ?? 0) + 1;

    if ($cls['proposed_action'] === 'exclude') {
        $proposedExcludeLegacy[] = [
            'id' => (int)$r['ReviewandRatingID'],
            'classification' => $cat,
            'sub_category' => $cls['sub_category'],
            'reason' => $cls['reason'],
        ];
    } elseif ($cat === 'manual_review') {
        $manualReviewLegacy[] = [
            'id' => (int)$r['ReviewandRatingID'],
            'sub_category' => $cls['sub_category'],
            'reason' => $cls['reason'],
            'complaint_id' => (int)$r['ComplaintID'],
            'reference_no' => $r['ComplaintReferenceNo'],
            'rating' => $r['Rating'],
            'remarks' => $r['Remarks'],
        ];
    }
}

// Reconcile 643 raw_userfeedback vs feedback diffs
$reconDiffs = $pdo->query("
    SELECT
        COUNT(*) AS raw_total,
        SUM(f.id IS NOT NULL) AS matched_by_id,
        SUM(COALESCE(f.name,'') = COALESCE(ruf.UserName,'')
            AND COALESCE(f.mobile_no,'') = COALESCE(ruf.PhoneNo,'')
            AND COALESCE(f.email,'') = COALESCE(ruf.EmailID,'')
            AND COALESCE(f.feedback_text,'') = COALESCE(ruf.Comment,'')) AS exact_content_matches,
        SUM(COALESCE(f.name,'') != COALESCE(ruf.UserName,'')
            OR COALESCE(f.mobile_no,'') != COALESCE(ruf.PhoneNo,'')
            OR COALESCE(f.email,'') != COALESCE(ruf.EmailID,'')
            OR COALESCE(f.feedback_text,'') != COALESCE(ruf.Comment,'')) AS content_diffs,
        SUM(CHAR_LENGTH(COALESCE(ruf.UserName,'')) > 250) AS name_truncated_250,
        SUM(CHAR_LENGTH(COALESCE(ruf.PhoneNo,'')) > 15) AS phone_truncated_15,
        SUM(TRIM(COALESCE(ruf.PhoneNo,'')) = '' AND COALESCE(f.mobile_no,'') = '9999999999') AS blank_phone_sentinel
    FROM raw_userfeedback ruf
    LEFT JOIN feedback f ON f.id = ruf.UserFeedBackID
")->fetch(PDO::FETCH_ASSOC);

$report = [
    'generated_at' => date('c'),
    'mode' => ($isApply && $isConfirm) ? 'APPLY' : 'DRY_RUN',
    'table_counts' => $tableCounts,
    'feedback_classification' => $nativeCounts,
    'feedback_subcategories' => $nativeSubCounts,
    'feedback_proposed_removal_count' => count($proposedRemoveNative),
    'feedback_expected_remaining' => $tableCounts['feedback'] - count($proposedRemoveNative),
    'feedback_proposed_removal_ids' => array_column($proposedRemoveNative, 'id'),
    'feedback_manual_review' => $manualReviewNative,
    'raw_reviewandrating_classification' => $legacyCounts,
    'raw_reviewandrating_proposed_exclude_count' => count($proposedExcludeLegacy),
    'raw_reviewandrating_proposed_excludes' => $proposedExcludeLegacy,
    'raw_reviewandrating_manual_review_count' => count($manualReviewLegacy),
    'raw_userfeedback_reconciliation' => $reconDiffs,
];

if ($jsonOut !== '') {
    $compactForJson = $report;
    $compactForJson['feedback_proposed_removals'] = array_map(
        static fn(array $x): array => [
            'id' => $x['id'],
            'classification' => $x['classification'],
            'sub_category' => $x['sub_category'],
            'reason' => $x['reason'],
        ],
        $proposedRemoveNative
    );
    file_put_contents($jsonOut, json_encode($compactForJson, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
}

echo "=== SMART CITY TIRUPPUR — FEEDBACK AUDIT (" . $report['mode'] . ") ===\n";
echo "Table counts:\n";
foreach ($tableCounts as $t => $cnt) {
    echo sprintf("  %-24s : %d\n", $t, $cnt);
}
echo "\nActive `feedback` classification ({$tableCounts['feedback']} rows):\n";
foreach ($nativeCounts as $k => $v) {
    echo sprintf("  %-24s : %d\n", $k, $v);
}
echo "  Proposed removal count   : " . $report['feedback_proposed_removal_count'] . "\n";
echo "  Expected remaining rows  : " . $report['feedback_expected_remaining'] . "\n";

echo "\nHistorical `raw_reviewandrating` classification ({$tableCounts['raw_reviewandrating']} rows):\n";
foreach ($legacyCounts as $k => $v) {
    echo sprintf("  %-24s : %d\n", $k, $v);
}
echo "  Excluded from active UI  : " . $report['raw_reviewandrating_proposed_exclude_count'] . "\n";

echo "\n`raw_userfeedback` vs `feedback` reconciliation:\n";
print_r($reconDiffs);

if (!$isApply) {
    echo "\nDRY-RUN complete. No database records were modified.\n";
    echo "To apply after approval: php bin/feedback-audit-tool.php --apply --confirm\n";
    exit(0);
}

if (!$isConfirm) {
    fwrite(STDERR, "\nABORTED: --apply requires explicit --confirm flag.\n");
    exit(1);
}

// Create archive & exclusion tables if not exist BEFORE transaction (DDL auto-commits in MariaDB)
$schemaSql = file_get_contents(__DIR__ . '/../database/feedback_cleanup_schema.sql');
if ($schemaSql === false) {
    fwrite(STDERR, "ERROR: Missing database/feedback_cleanup_schema.sql\n");
    exit(1);
}
$pdo->exec($schemaSql);

$batchId = 'fb_clean_' . date('Ymd_His') . '_' . bin2hex(random_bytes(3));
$pdo->beginTransaction();
try {
    $archStmt = $pdo->prepare(
        'INSERT INTO feedback_cleanup_archive
         (batch_id, original_id, name, mobile_no, email, complaint_id, rating, feedback_text, is_read, created_at,
          classification, sub_category, removal_reason, raw_userfeedback_id, raw_name_snapshot, raw_phone_snapshot)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $exclStmt = $pdo->prepare(
        'INSERT INTO feedback_historical_exclusions
         (source_table, source_id, classification, reason, batch_id)
         VALUES (?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE classification = VALUES(classification), reason = VALUES(reason), batch_id = VALUES(batch_id)'
    );

    $deleteIds = [];
    foreach ($proposedRemoveNative as $item) {
        $r = $item['row'];
        $id = (int)$item['id'];
        $deleteIds[] = $id;

        $archStmt->execute([
            $batchId,
            $id,
            (string)$r['name'],
            (string)$r['mobile_no'],
            $r['email'],
            $r['complaint_id'] !== null ? (int)$r['complaint_id'] : null,
            $r['rating'] !== null ? (int)$r['rating'] : null,
            (string)$r['feedback_text'],
            (int)$r['is_read'],
            (string)$r['created_at'],
            $item['classification'],
            $item['sub_category'],
            $item['reason'],
            $r['UserFeedBackID'] !== null ? (int)$r['UserFeedBackID'] : null,
            $r['raw_name'],
            $r['raw_phone'],
        ]);

        if ($r['UserFeedBackID'] !== null) {
            $exclStmt->execute([
                'raw_userfeedback',
                (int)$r['UserFeedBackID'],
                $item['classification'],
                $item['reason'],
                $batchId,
            ]);
        }
    }

    foreach ($proposedExcludeLegacy as $leg) {
        $exclStmt->execute([
            'raw_reviewandrating',
            (int)$leg['id'],
            $leg['classification'],
            $leg['reason'],
            $batchId,
        ]);
    }

    // Delete in exact verified ID chunks inside transaction
    $deletedCount = 0;
    foreach (array_chunk($deleteIds, 500) as $chunk) {
        $placeholders = implode(',', array_fill(0, count($chunk), '?'));
        $delStmt = $pdo->prepare("DELETE FROM feedback WHERE id IN ($placeholders)");
        $delStmt->execute($chunk);
        $deletedCount += $delStmt->rowCount();
    }

    $pdo->prepare(
        'INSERT INTO audit_logs (user_id, action, entity_type, entity_id, details_json)
         VALUES (NULL, ?, ?, NULL, ?)'
    )->execute([
        'feedback_cleanup_executed',
        'feedback',
        json_encode([
            'batch_id' => $batchId,
            'deleted_feedback_rows' => $deletedCount,
            'excluded_legacy_reviews' => count($proposedExcludeLegacy),
            'remaining_feedback_rows' => $tableCounts['feedback'] - $deletedCount,
        ], JSON_THROW_ON_ERROR),
    ]);

    $pdo->commit();
    echo "\nCLEANUP APPLIED (batch_id={$batchId}):\n";
    echo "  Archived & removed from `feedback`: {$deletedCount}\n";
    echo "  Excluded `raw_reviewandrating` IDs: " . count($proposedExcludeLegacy) . "\n";
    echo "  Rollback command: php bin/feedback-audit-tool.php --rollback --batch={$batchId}\n";
} catch (Throwable $e) {
    $pdo->rollBack();
    fwrite(STDERR, "Cleanup FAILED (rolled back cleanly): " . $e->getMessage() . "\n");
    exit(1);
}
