<?php
declare(strict_types=1);

/**
 * Shared read-only feedback classification, analysis, and repository queries.
 * Treats all stored database content strictly as untrusted data.
 */

function feedback_classification_labels(): array
{
    return [
        'genuine' => 'Genuine feedback',
        'confirmed_testing' => 'Confirmed testing',
        'security_payload' => 'Confirmed security-testing payload',
        'spam_bot' => 'Confirmed spam or bot submission',
        'duplicate_import' => 'Confirmed duplicate import',
        'manual_review' => 'Requires manual review',
        'unmatched' => 'Unmatched historical record',
    ];
}

/**
 * Verified developer/test review IDs identified in raw_reviewandrating during
 * historical testing sessions (complaints 16299 & 4556 + unmatched 11111).
 *
 * @return int[]
 */
function feedback_known_test_legacy_review_ids(): array
{
    return [
        10823, 10824, 10832, 10833, 10834, 10835, 10836, 10837,
        10844, 10847, 10848, 10849, 10850, 10851, 10852, 10853,
        10854, 10855, 10856, 10867, 10868, 10869, 10870,
    ];
}

/**
 * Known ambiguous single-word/punctuation remarks in raw_reviewandrating
 * mapped strictly to their IDs so genuine Tamil/short reviews are untouched.
 *
 * @return array<int, string>
 */
function feedback_known_manual_review_legacy_ids(): array
{
    return [
        39 => 'Ambiguous gibberish remark ("Affgfdd") on matched complaint #1018',
        155 => 'Single-character remark ("X") on matched complaint #2894',
        10482 => 'Dots-only remark (".....") on matched complaint #7431',
        10618 => 'Question-marks-only remark ("????????????") — likely legacy encoding loss on matched complaint #10467',
        10840 => 'Placeholder remark ("Hi") submitted during 2024-06-03 test session on complaint #9876',
        10845 => 'Random consonant string ("Bnhh") submitted during 2024-06-03 test session on complaint #1987',
    ];
}

/**
 * Classifies one row from the `feedback` table (optionally joined with `raw_userfeedback`).
 */
function feedback_classify_native_row(array $row, array &$seenCitizenSignatures = []): array
{
    $id = (int)($row['id'] ?? 0);
    $name = (string)($row['raw_name'] ?? $row['name'] ?? '');
    $phone = (string)($row['raw_phone'] ?? $row['mobile_no'] ?? '');
    $email = (string)($row['raw_email'] ?? $row['email'] ?? '');
    $text = (string)($row['raw_comment'] ?? $row['feedback_text'] ?? '');
    $all = $name . "\n" . $phone . "\n" . $email . "\n" . $text;

    $labels = feedback_classification_labels();

    $hasScannerEmail = stripos($email, 'testing@example.com') !== false
        || stripos($email, 'sample@email.tst') !== false;
    $hasScannerName = stripos($name, 'pHqghUme') !== false
        || stripos($name, 'HfjNUlY') !== false
        || stripos($name, 'RDFYjolf') !== false;
    $hasAspNetProbe = $name === '1d3d2d231d2dd4'
        || $email === '1d3d2d231d2dd4'
        || strpos($text, 'ctl00$cphBody$') !== false;
    $hasScannerPhone = trim($phone) === '5556660606' && (trim($text) === '' || preg_match('/^[\W\d]{1,12}$/', trim($text)));

    if ($hasScannerEmail || $hasScannerName || $hasAspNetProbe || $hasScannerPhone) {
        if (preg_match('/(WAITFOR\s+DELAY|DBMS_PIPE\.RECEIVE_MESSAGE|sysdate\(\)|PG_SLEEP|\bXOR\(|select\s+|union\s+|sleep\(\d+\)|from\s+dual)/i', $all)) {
            $reason = 'Automated scanner SQL injection probe';
            $sub = 'sql_injection';
        } elseif (preg_match('/(<script|onerror=|onload=|alert\(|javascript:|bxss\.me|onmouseover|svg\/onload|prompt\(|confirm\()/i', $all)) {
            $reason = 'Automated scanner XSS / OOB callback probe';
            $sub = 'xss_probe';
        } elseif (preg_match('/(response\.write\(|print\(md5|base64_decode\(|\$\{[^}]*\+\d+|nslookup\s+-q=|\|\|echo\b|&echo\b|\|echo\b|\{\{.*?\}\}|eval\()/i', $all)) {
            $reason = 'Automated scanner command / code / template injection probe';
            $sub = 'command_ssti_injection';
        } elseif (preg_match('/(\.\.[\\\\\/]|\/etc\/passwd|\/etc\/shells|win\.ini|boot\.ini|BITSADMIN\.exe|file:\/\/\/|WEB-INF|system32)/i', $all)) {
            $reason = 'Automated scanner path traversal / local file read probe';
            $sub = 'path_traversal';
        } elseif ($hasAspNetProbe || stripos($all, 'frmFeedBack.aspx') !== false) {
            $reason = 'Automated scanner ASP.NET control / ViewState / route probe';
            $sub = 'aspnet_probe';
        } else {
            $reason = 'Automated security scanner form fuzzing baseline (testing@example.com / pHqghUme / HfjNUlY / RDFYjolf / 5556660606)';
            $sub = 'scanner_fuzz';
        }

        return [
            'category' => 'security_payload',
            'label' => $labels['security_payload'],
            'sub_category' => $sub,
            'reason' => $reason,
            'proposed_action' => 'remove',
        ];
    }

    // Confirmed manual developer tests (e.g. post-migration verification submissions)
    $trimLowerText = mb_strtolower(trim($text), 'UTF-8');
    $trimPhone = normalize_mobile($phone);
    if (($id === 43138 || $id === 43139) || (in_array($trimLowerText, ['test', 'testing', 'testing123'], true) && $trimPhone === '7094569940')) {
        return [
            'category' => 'confirmed_testing',
            'label' => $labels['confirmed_testing'],
            'sub_category' => 'developer_test',
            'reason' => !empty($row['complaint_id'])
                ? 'Developer test submission linked to test complaint ID #' . (int)$row['complaint_id'] . ' (text: "' . trim($text) . '")'
                : 'Developer test submission via feedback form (name: "' . trim($name) . '", text: "' . trim($text) . '")',
            'proposed_action' => 'remove',
        ];
    }

    // Automated crypto/phishing & SEO link spam bots
    $isCryptoBot = (bool)preg_match(
        '/(carrotquest|telegra\.ph|graph\.org|\bBTC\b|\bUSDT\b|\bUSDC\b|bitcoin|Coinbase|Binance|Free Spins|Free Gift|Free Bitcoin|Free Cash|iPhone 16|deposit available|payment available|credit available|tabiboba|ixiacapital|cncdost|apollobulk|compoende|resumereset|journal-archiveuromedica|graficamassoni|motorolapromociones|linkspree|warmenhancements|perfectbrands|polymyositisresearch|liniivideo|advodocs|jetroom|myxa\.cc|racetrack\.top|\?hs=[0-9a-f]{16,})/i',
        $name . ' ' . $text
    );
    $isSpellBot = stripos($text, 'spellingreport.com') !== false || stripos($text, 'spellalerts.com') !== false;

    if ($isCryptoBot || $isSpellBot) {
        return [
            'category' => 'spam_bot',
            'label' => $labels['spam_bot'],
            'sub_category' => $isSpellBot ? 'seo_link_spam' : 'crypto_phishing_bot',
            'reason' => $isSpellBot
                ? 'Automated SEO / spelling-checker link spam with blank or synthetic phone'
                : 'Automated cryptocurrency / phishing bot (foreign 12-digit phone, disposable domain email, phishing URL)',
            'proposed_action' => 'remove',
        ];
    }

    // Encoding-corrupted question marks only -> Manual review (never auto-delete citizen record)
    $trimText = trim($text);
    if ($trimText === '' || preg_match('/^[\?\s\.!]+$/', $trimText)) {
        return [
            'category' => 'manual_review',
            'label' => $labels['manual_review'],
            'sub_category' => 'encoding_corrupted_or_empty',
            'reason' => 'Only punctuation/question marks ("' . mb_substr($trimText, 0, 30) . '") — likely legacy UTF-8/Tamil encoding loss',
            'proposed_action' => 'review',
        ];
    }

    // Exact repeated citizen submissions (multi-clicks from old portal)
    $sig = trim($phone) . '|' . mb_strtolower(preg_replace('/\s+/', ' ', $trimText), 'UTF-8');
    if (isset($seenCitizenSignatures[$sig])) {
        return [
            'category' => 'manual_review',
            'label' => $labels['manual_review'],
            'sub_category' => 'citizen_repeated_submission',
            'reason' => 'Exact repeated submission with identical phone and message as ID #' . $seenCitizenSignatures[$sig] . ' (retaining or deduplicating requires review)',
            'proposed_action' => 'review',
        ];
    }
    $seenCitizenSignatures[$sig] = $id;

    return [
        'category' => 'genuine',
        'label' => $labels['genuine'],
        'sub_category' => 'verified_citizen',
        'reason' => 'Verified genuine citizen feedback',
        'proposed_action' => 'keep',
    ];
}

/**
 * Classifies one row from `raw_reviewandrating` joined to verified `complaints` + `raw_complaints`.
 */
function feedback_classify_legacy_review_row(array $row, array &$seenReviewSignatures = []): array
{
    $rid = (int)($row['ReviewandRatingID'] ?? 0);
    $cid = (int)($row['ComplaintID'] ?? 0);
    $rem = trim((string)($row['Remarks'] ?? ''));
    $rat = trim((string)($row['Rating'] ?? ''));
    $matched = !empty($row['matched_complaint']);
    $labels = feedback_classification_labels();

    if (!$matched) {
        return [
            'category' => 'unmatched',
            'label' => $labels['unmatched'],
            'sub_category' => 'missing_complaint',
            'reason' => $cid === 11111
                ? 'Unmatched developer test ComplaintID=11111 (UserAccountID=11111)'
                : 'No verified matching complaint in raw_complaints / active complaints',
            'proposed_action' => 'exclude',
        ];
    }

    if (in_array($rid, feedback_known_test_legacy_review_ids(), true) || (int)($row['UserAccountID'] ?? 0) === 11111) {
        return [
            'category' => 'confirmed_testing',
            'label' => $labels['confirmed_testing'],
            'sub_category' => 'legacy_developer_test',
            'reason' => 'Confirmed historical test review entry ("' . mb_substr($rem, 0, 40) . '")',
            'proposed_action' => 'exclude',
        ];
    }

    $manualMap = feedback_known_manual_review_legacy_ids();
    $dupKey = $cid . '|' . $rat . '|' . mb_strtolower($rem, 'UTF-8');
    if (isset($seenReviewSignatures[$dupKey])) {
        return [
            'category' => 'manual_review',
            'label' => $labels['manual_review'],
            'sub_category' => 'duplicate_legacy_review',
            'reason' => 'Exact repeated review (ComplaintID + Rating + Remarks) matching ReviewandRatingID #' . $seenReviewSignatures[$dupKey],
            'proposed_action' => 'review',
        ];
    }
    $seenReviewSignatures[$dupKey] = $rid;

    if (isset($manualMap[$rid])) {
        return [
            'category' => 'manual_review',
            'label' => $labels['manual_review'],
            'sub_category' => 'ambiguous_remarks',
            'reason' => $manualMap[$rid],
            'proposed_action' => 'review',
        ];
    }

    return [
        'category' => 'genuine',
        'label' => $labels['genuine'],
        'sub_category' => 'verified_complaint_review',
        'reason' => 'Verified historical complaint review (ComplaintID + ReferenceNo matched)',
        'proposed_action' => 'keep',
    ];
}

/**
 * Returns IDs excluded in feedback_historical_exclusions when that table exists.
 *
 * @return array{raw_userfeedback: array<int, true>, raw_reviewandrating: array<int, true>}
 */
function feedback_excluded_legacy_ids(PDO $pdo): array
{
    static $cache = null;
    if ($cache !== null) {
        return $cache;
    }

    $result = ['raw_userfeedback' => [], 'raw_reviewandrating' => []];
    try {
        $rows = $pdo->query('SELECT source_table, source_id FROM feedback_historical_exclusions')->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $tbl = (string)$r['source_table'];
            if (isset($result[$tbl])) {
                $result[$tbl][(int)$r['source_id']] = true;
            }
        }
    } catch (Throwable $e) {
        // Table not yet created during dry-run phase; return empty exclusion map.
    }

    $cache = $result;
    return $result;
}

/**
 * Fetches and classifies the unified active + verified historical complaint feedback dataset,
 * computes summary metrics, applies filters/search, and returns the requested page slice.
 */
function feedback_query_unified(PDO $pdo, array $filters, int $page, int $perPage): array
{
    $excluded = feedback_excluded_legacy_ids($pdo);

    // 1. Load native/imported `feedback` rows alongside `raw_userfeedback` un-truncated fields & linked complaint ref
    $nativeRows = $pdo->query("
        SELECT f.id, f.name, f.mobile_no, f.email, f.complaint_id, f.rating, f.feedback_text, f.is_read, f.created_at,
               c.reference_no,
               ruf.UserFeedBackID, ruf.UserName AS raw_name, ruf.PhoneNo AS raw_phone, ruf.EmailID AS raw_email, ruf.Comment AS raw_comment
        FROM feedback f
        LEFT JOIN raw_userfeedback ruf ON ruf.UserFeedBackID = f.id
        LEFT JOIN complaints c ON c.id = f.complaint_id
        ORDER BY f.id ASC
    ")->fetchAll(PDO::FETCH_ASSOC);

    // 2. Load verified historical complaint reviews from `raw_reviewandrating`
    $legacyReviews = $pdo->query("
        SELECT r.ReviewandRatingID, r.UserAccountID, r.ComplaintID, r.Rating, r.EntryDate, r.Remarks,
               c.id AS matched_complaint, c.reference_no, c.citizen_name, c.mobile_no, c.email
        FROM raw_reviewandrating r
        JOIN complaints c ON c.id = r.ComplaintID AND c.is_deleted = 0
        WHERE EXISTS (
            SELECT 1 FROM raw_complaints rc
            WHERE rc.ComplaintID = c.id AND rc.ComplaintReferenceNo = c.reference_no
        )
        ORDER BY r.ReviewandRatingID ASC
    ")->fetchAll(PDO::FETCH_ASSOC);

    $unified = [];
    $summary = [
        'total_genuine' => 0,
        'complaint_feedback' => 0,
        'website_feedback' => 0,
        'unread_feedback' => 0,
        'requires_review' => 0,
        'proposed_removal' => 0,
        'total_active_rows' => 0,
    ];

    $seenNative = [];
    foreach ($nativeRows as $r) {
        $cls = feedback_classify_native_row($r, $seenNative);
        $isOldPortal = $r['UserFeedBackID'] !== null;
        $isComplaint = $r['complaint_id'] !== null;
        $isRead = (int)$r['is_read'] === 1;
        $cat = $cls['category'];

        $item = [
            'uid' => 'fb_' . (int)$r['id'],
            'record_source' => 'feedback',
            'id' => (int)$r['id'],
            'created_at' => (string)$r['created_at'],
            'sort_ts' => strtotime((string)$r['created_at']) ?: 0,
            'name' => trim((string)($r['raw_name'] ?? $r['name'] ?? '')),
            'mobile_no' => trim((string)($r['raw_phone'] ?? $r['mobile_no'] ?? '')),
            'email' => trim((string)($r['raw_email'] ?? $r['email'] ?? '')),
            'feedback_text' => (string)($r['raw_comment'] ?? $r['feedback_text'] ?? ''),
            'complaint_id' => $r['complaint_id'] !== null ? (int)$r['complaint_id'] : null,
            'reference_no' => $r['reference_no'] !== null ? (string)$r['reference_no'] : '',
            'type_key' => $isComplaint ? 'complaint' : 'website',
            'portal_key' => $isOldPortal ? 'old' : 'new',
            'rating' => $r['rating'] !== null ? (int)$r['rating'] : null,
            'is_read' => $isRead,
            'can_mark_read' => !$isRead,
            'category' => $cat,
            'category_label' => $cls['label'],
            'classification_reason' => $cls['reason'],
        ];

        $summary['total_active_rows']++;
        if (!$isRead) {
            $summary['unread_feedback']++;
        }
        if ($cat === 'genuine') {
            $summary['total_genuine']++;
            if ($isComplaint) {
                $summary['complaint_feedback']++;
            } else {
                $summary['website_feedback']++;
            }
        } elseif ($cat === 'manual_review') {
            $summary['requires_review']++;
            if ($isComplaint) {
                $summary['complaint_feedback']++;
            } else {
                $summary['website_feedback']++;
            }
        } elseif (in_array($cat, ['confirmed_testing', 'security_payload', 'spam_bot', 'duplicate_import'], true)) {
            $summary['proposed_removal']++;
        }

        $unified[] = $item;
    }

    $seenLegacy = [];
    foreach ($legacyReviews as $r) {
        $rid = (int)$r['ReviewandRatingID'];
        if (isset($excluded['raw_reviewandrating'][$rid])) {
            continue;
        }
        $cls = feedback_classify_legacy_review_row($r, $seenLegacy);
        $cat = $cls['category'];
        if ($cat === 'unmatched' || $cat === 'confirmed_testing') {
            // Keep historical verified/review entries active; count/filter confirmed legacy test separately
            $entryDt = ($r['EntryDate'] && strtotime((string)$r['EntryDate']) > strtotime('2000-01-01'))
                ? (string)$r['EntryDate']
                : '';
            $item = [
                'uid' => 'rr_' . $rid,
                'record_source' => 'raw_reviewandrating',
                'id' => $rid,
                'created_at' => $entryDt,
                'sort_ts' => $entryDt !== '' ? (strtotime($entryDt) ?: 0) : 0,
                'name' => trim((string)($r['citizen_name'] ?? 'Citizen')),
                'mobile_no' => trim((string)($r['mobile_no'] ?? '')),
                'email' => trim((string)($r['email'] ?? '')),
                'feedback_text' => trim((string)($r['Remarks'] ?? '')),
                'complaint_id' => (int)$r['ComplaintID'],
                'reference_no' => (string)$r['reference_no'],
                'type_key' => 'complaint',
                'portal_key' => 'old',
                'rating' => in_array(trim((string)($r['Rating'] ?? '')), ['1', '2', '3', '4', '5'], true)
                    ? (int)trim((string)$r['Rating'])
                    : null,
                'is_read' => true,
                'can_mark_read' => false,
                'category' => $cat,
                'category_label' => $cls['label'],
                'classification_reason' => $cls['reason'],
            ];
            $summary['total_active_rows']++;
            $summary['proposed_removal']++;
            $unified[] = $item;
            continue;
        }

        $entryDt = ($r['EntryDate'] && strtotime((string)$r['EntryDate']) > strtotime('2000-01-01'))
            ? (string)$r['EntryDate']
            : '';
        $ratStr = trim((string)($r['Rating'] ?? ''));
        $rating = in_array($ratStr, ['1', '2', '3', '4', '5'], true) ? (int)$ratStr : null;

        $item = [
            'uid' => 'rr_' . $rid,
            'record_source' => 'raw_reviewandrating',
            'id' => $rid,
            'created_at' => $entryDt,
            'sort_ts' => $entryDt !== '' ? (strtotime($entryDt) ?: 0) : 0,
            'name' => trim((string)($r['citizen_name'] ?? 'Citizen')),
            'mobile_no' => trim((string)($r['mobile_no'] ?? '')),
            'email' => trim((string)($r['email'] ?? '')),
            'feedback_text' => trim((string)($r['Remarks'] ?? '')),
            'complaint_id' => (int)$r['ComplaintID'],
            'reference_no' => (string)$r['reference_no'],
            'type_key' => 'complaint',
            'portal_key' => 'old',
            'rating' => $rating,
            'is_read' => true,
            'can_mark_read' => false,
            'category' => $cat,
            'category_label' => $cls['label'],
            'classification_reason' => $cls['reason'],
        ];

        $summary['total_active_rows']++;
        $summary['complaint_feedback']++;
        if ($cat === 'genuine') {
            $summary['total_genuine']++;
        } elseif ($cat === 'manual_review') {
            $summary['requires_review']++;
        }

        $unified[] = $item;
    }

    // Apply filters
    $typeFilter = (string)($filters['type'] ?? 'all');
    $portalFilter = (string)($filters['portal'] ?? 'all');
    $statusFilter = (string)($filters['status'] ?? 'all');
    $ratingFilter = (string)($filters['rating'] ?? 'all');
    $classFilter = (string)($filters['classification'] ?? 'all');
    $search = mb_strtolower(trim((string)($filters['q'] ?? '')), 'UTF-8');

    $filtered = array_values(array_filter($unified, static function (array $item) use (
        $typeFilter,
        $portalFilter,
        $statusFilter,
        $ratingFilter,
        $classFilter,
        $search
    ): bool {
        if ($typeFilter !== 'all' && $item['type_key'] !== $typeFilter) {
            return false;
        }
        if ($portalFilter !== 'all' && $item['portal_key'] !== $portalFilter) {
            return false;
        }
        if ($statusFilter === 'read' && !$item['is_read']) {
            return false;
        }
        if ($statusFilter === 'unread' && $item['is_read']) {
            return false;
        }
        if ($ratingFilter === 'none') {
            if ($item['rating'] !== null) {
                return false;
            }
        } elseif (in_array($ratingFilter, ['1', '2', '3', '4', '5'], true)) {
            if ((int)($item['rating'] ?? 0) !== (int)$ratingFilter) {
                return false;
            }
        }

        if ($classFilter === 'genuine') {
            if ($item['category'] !== 'genuine') {
                return false;
            }
        } elseif ($classFilter === 'clean') {
            if (!in_array($item['category'], ['genuine', 'manual_review'], true)) {
                return false;
            }
        } elseif ($classFilter === 'review') {
            if ($item['category'] !== 'manual_review') {
                return false;
            }
        } elseif ($classFilter === 'flagged') {
            if (!in_array($item['category'], ['confirmed_testing', 'security_payload', 'spam_bot', 'duplicate_import'], true)) {
                return false;
            }
        }

        if ($search !== '') {
            $haystack = mb_strtolower(
                $item['reference_no'] . ' ' . $item['name'] . ' ' . $item['mobile_no'] . ' ' . $item['email'] . ' ' . $item['feedback_text'],
                'UTF-8'
            );
            if (mb_strpos($haystack, $search, 0, 'UTF-8') === false) {
                return false;
            }
        }

        return true;
    }));

    // Order: Unread first, then newest timestamp DESC, then ID DESC
    usort($filtered, static function (array $a, array $b): int {
        if ($a['is_read'] !== $b['is_read']) {
            return $a['is_read'] ? 1 : -1;
        }
        if ($a['sort_ts'] !== $b['sort_ts']) {
            return $b['sort_ts'] <=> $a['sort_ts'];
        }
        return $b['id'] <=> $a['id'];
    });

    $totalMatching = count($filtered);
    $totalPages = max(1, (int)ceil($totalMatching / $perPage));
    $safePage = min(max(1, $page), $totalPages);
    $offset = ($safePage - 1) * $perPage;
    $pageItems = array_slice($filtered, $offset, $perPage);

    return [
        'items' => $pageItems,
        'total_matching' => $totalMatching,
        'total_pages' => $totalPages,
        'page' => $safePage,
        'per_page' => $perPage,
        'offset' => $offset,
        'summary' => $summary,
    ];
}
