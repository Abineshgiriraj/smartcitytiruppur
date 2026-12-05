<?php
declare(strict_types=1);

/**
 * Local verification suite for Feedback Analysis, UI Filtering/Pagination, and Submission Validation.
 */

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/feedback-analysis.php';
require_once __DIR__ . '/../includes/feedback-validation.php';

$pdo = db();
$failures = 0;

$assert = static function (bool $cond, string $label) use (&$failures): void {
    if ($cond) {
        echo "[PASS] {$label}\n";
    } else {
        echo "[FAIL] {$label}\n";
        $failures++;
    }
};

// 1. Unified repository & filter / pagination verification
$resAll = feedback_query_unified($pdo, ['type' => 'all', 'portal' => 'all', 'status' => 'all', 'rating' => 'all', 'classification' => 'all', 'q' => ''], 1, 25);
$assert(count($resAll['items']) === 25, 'Default page size 25 returns 25 rows');
$feedbackCount = (int)$pdo->query('SELECT COUNT(*) FROM feedback')->fetchColumn();
$assert($feedbackCount === 129, 'Active feedback table cleaned down to 129 rows (99 genuine + 30 manual review)');
$assert($resAll['summary']['total_genuine'] === 955, 'Total genuine count equals 955 (99 website + 856 complaint reviews)');
$assert($resAll['summary']['requires_review'] === 105, 'Requires review count equals 105 (30 website + 75 complaint)');
$assert($resAll['summary']['proposed_removal'] === 0, 'Zero flagged test/spam/scanner records remain active after cleanup');
$assert($resAll['total_matching'] === 1060, 'Unified active view shows exact 1060 genuine + review records');
$archiveCount = (int)$pdo->query('SELECT COUNT(*) FROM feedback_cleanup_archive WHERE restored_at IS NULL')->fetchColumn();
$assert($archiveCount === 3014, 'Audit archive preserves all 3014 deleted records');
$assert($resAll['summary']['complaint_feedback'] === 931, 'Verified + review complaint feedback equals 931');
$assert($resAll['summary']['website_feedback'] === 129, 'Clean + review website feedback equals 129');

foreach ([10, 25, 50, 100] as $sz) {
    $p = feedback_query_unified($pdo, ['type' => 'all', 'portal' => 'all', 'status' => 'all', 'rating' => 'all', 'classification' => 'clean', 'q' => ''], 2, $sz);
    $assert(count($p['items']) === $sz, "Server-side pagination page=2 per_page={$sz} returns {$sz} rows");
}

// Multiple complaint reviews on ref 15060 preserved
$resRef = feedback_query_unified($pdo, ['type' => 'complaint', 'portal' => 'old', 'status' => 'all', 'rating' => 'all', 'classification' => 'all', 'q' => '15060'], 1, 25);
$exact15060 = array_filter($resRef['items'], static fn(array $x): bool => $x['reference_no'] === '15060');
$assert(count($exact15060) === 4, 'Complaint ref 15060 preserves all 4 historical reviews (got ' . count($exact15060) . '; search matches=' . $resRef['total_matching'] . ')');

// Tamil Unicode search & NULL rating filter
$resTamil = feedback_query_unified($pdo, ['type' => 'all', 'portal' => 'all', 'status' => 'all', 'rating' => 'none', 'classification' => 'clean', 'q' => 'சாக்கடை'], 1, 25);
$assert($resTamil['total_matching'] >= 4, 'Tamil search with N/A rating finds genuine Tamil feedback rows');

// Empty/NULL rating filter
$resNullRating = feedback_query_unified($pdo, ['type' => 'complaint', 'portal' => 'old', 'status' => 'all', 'rating' => 'none', 'classification' => 'clean', 'q' => ''], 1, 25);
$assert($resNullRating['total_matching'] === 6, 'Complaint reviews with missing rating count equals 6');

// 2. Public & Complaint Validation Rules
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SESSION['feedback_guard']['public_feedback']['rendered_at'] = time() - 10;

$validTamil = feedback_validate_public_submission($pdo, [
    'name' => 'கார்த்திக்',
    'mobile_no' => '9842211223',
    'email' => 'karthik@example.in',
    'rating' => '5',
    'feedback' => 'தெருவிளக்கு விரைவாக சரி செய்யப்பட்டது. நன்றி!',
    'hp_website' => '',
]);
$assert(empty($validTamil['errors']), 'Accepts genuine Tamil feedback with valid Indian mobile & rating');

$invalidScanner = feedback_validate_public_submission($pdo, [
    'name' => 'pHqghUme',
    'mobile_no' => '5556660606',
    'email' => 'testing@example.com',
    'feedback' => 'response.write(9066536*9429556)',
    'hp_website' => '',
]);
$assert(count($invalidScanner['errors']) >= 3, 'Rejects scanner name, dummy phone, testing@example.com, and injection payload');

$invalidBot = feedback_validate_public_submission($pdo, [
    'name' => 'Test User',
    'mobile_no' => '9842211223',
    'email' => '',
    'feedback' => 'Get BTC now https://graph.org/test?hs=abcdef1234567890',
    'hp_website' => 'http://spam.example',
]);
$assert(!empty($invalidBot['errors']), 'Rejects honeypot-filled crypto bot submission');

$sampleComplaint = $pdo->query("SELECT id, reference_no, citizen_name, mobile_no, email, status FROM complaints WHERE status IN ('Resolved','Closed') AND is_deleted = 0 LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$_SESSION['feedback_guard']['complaint_feedback_' . (int)$sampleComplaint['id']]['rendered_at'] = time() - 10;
$unownedComplaintFb = feedback_validate_complaint_submission($pdo, $sampleComplaint, [
    'feedback_complaint_id' => $sampleComplaint['id'],
    'citizen_rating' => '5',
    'citizen_feedback' => 'Good resolution.',
    'hp_website' => '',
], false);
$assert(!empty($unownedComplaintFb['errors']), 'Blocks complaint-specific feedback when mobile ownership is not verified');

$badRatingComplaintFb = feedback_validate_complaint_submission($pdo, $sampleComplaint, [
    'feedback_complaint_id' => $sampleComplaint['id'],
    'citizen_rating' => '9',
    'citizen_feedback' => 'Good resolution.',
    'hp_website' => '',
], true);
$assert(!empty($badRatingComplaintFb['errors']), 'Rejects out-of-range rating on complaint feedback');

// 3. Authenticated HTTP verification of employee/feedback.php & public pages
$admin = $pdo->query("
    SELECT u.id, (SELECT COALESCE(MAX(al.id), 0) FROM audit_logs al WHERE al.entity_type = 'user' AND al.entity_id = u.id AND al.action = 'officer_login_contact_changed') AS contact_epoch
    FROM users u WHERE u.role = 'Super Admin' AND u.is_active = 1 LIMIT 1
")->fetch(PDO::FETCH_ASSOC);
$sessDir = ini_get('session.save_path') ?: sys_get_temp_dir();
$sid = 'testfb' . bin2hex(random_bytes(6));
$sessFile = rtrim($sessDir, '\\/') . DIRECTORY_SEPARATOR . 'sess_' . $sid;
$ep = (string)$admin['contact_epoch'];
file_put_contents($sessFile, 'user_id|i:' . (int)$admin['id'] . ';contact_epoch|s:' . strlen($ep) . ':"' . $ep . '";');

$fetch = static function (string $path, string $cookieSid): array {
    $ctx = stream_context_create(['http' => [
        'method' => 'GET',
        'header' => 'Cookie: PHPSESSID=' . $cookieSid . "\r\n",
        'ignore_errors' => true,
        'timeout' => 15,
    ]]);
    $body = file_get_contents('http://localhost/test/smartcitytiruppur/' . $path, false, $ctx);
    return [$http_response_header[0] ?? '', (string)$body];
};

try {
    foreach ([
        'employee/feedback.php' => ['table-layout: fixed', 'width: 55px', 'width: 130px', 'width: 160px', 'width: 200px', 'min-width: 260px', 'width: 120px', 'width: 85px', 'width: 90px', 'width: 100px', 'Total Genuine Feedback', 'Records Requiring Review', 'feedbackDetailModal'],
        'employee/feedback.php?type=complaint&portal=old&q=15060&per_page=10' => ['#15060', 'Total Genuine Feedback'],
        'employee/feedback.php?classification=clean&q=%E0%AE%9A%E0%AE%BE%E0%AE%95%E0%AF%8D%E0%AE%95%E0%AE%9F%E0%AF%88' => ['சாக்கடை'],
        'employee/feedback.php?rating=none&classification=clean' => ['N/A'],
    ] as $url => $needles) {
        [$status, $html] = $fetch($url, $sid);
        $assert(strpos($status, '200') !== false, "HTTP 200 on {$url}");
        foreach ($needles as $n) {
            $assert(strpos($html, $n) !== false, "Response {$url} contains '{$n}'");
        }
    }

    [$pubStatus, $pubHtml] = $fetch('feedback.php', $sid);
    $assert(strpos($pubStatus, '200') !== false && strpos($pubHtml, 'name="hp_website"') !== false, 'Public feedback.php renders HTTP 200 with bot honeypot guard');

    [$cvStatus, $cvHtml] = $fetch('complaint-view.php?reference_no=15060', $sid);
    $assert(strpos($cvStatus, '200') !== false && strpos($cvHtml, 'Verify your registered mobile number via OTP') !== false, 'Complaint view requires OTP verification before showing feedback submission form');
} finally {
    @unlink($sessFile);
}

echo "\nTotal failures: {$failures}\n";
exit($failures > 0 ? 1 : 0);
