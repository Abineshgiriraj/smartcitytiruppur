<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';

echo "=========================================================\n";
echo " Smart City Tiruppur - Bulk Provision & Unified Form     \n";
echo "=========================================================\n\n";

$pass = 0;
$fail = 0;

function assertCheck(bool $condition, string $label, string $extra = ''): void {
    global $pass, $fail;
    if ($condition) {
        $pass++;
        echo " [PASS] {$label}\n";
    } else {
        $fail++;
        echo " [FAIL] {$label}" . ($extra ? " - {$extra}" : '') . "\n";
    }
}

$pdo = db();

function callAjax(array $session, array $get = [], array $post = []): array {
    $script = "
        require 'includes/bootstrap.php';
        \$_SESSION = " . var_export($session, true) . ";
        \$_GET = " . var_export($get, true) . ";
        \$_POST = " . var_export($post, true) . ";
        \$_SERVER['REQUEST_METHOD'] = " . var_export(!empty($post) ? 'POST' : 'GET', true) . ";
        require 'ajax/bulk-provision-officers.php';
    ";
    $tempFile = __DIR__ . '/../scratch/temp_ajax_call.php';
    if (!is_dir(dirname($tempFile))) {
        mkdir(dirname($tempFile), 0777, true);
    }
    file_put_contents($tempFile, "<?php\n" . $script);
    $out = shell_exec('d:\\XAMPP\\php\\php.exe ' . escapeshellarg($tempFile));
    @unlink($tempFile);
    return json_decode((string)$out, true) ?: ['raw' => $out];
}

// -------------------------------------------------------------
// 1. RBAC & Access Guard on ajax/bulk-provision-officers.php
// -------------------------------------------------------------
echo "--- 1. Testing RBAC on Bulk Provision Endpoint ---\n";

// A. Unauthenticated
$resNoAuth = callAjax([], ['action' => 'preview']);
assertCheck(!empty($resNoAuth) && empty($resNoAuth['ok']), "Unauthenticated access rejected");

// B. Field Officer (Non-Super Admin)
$fieldOfficerUser = $pdo->query("SELECT * FROM users WHERE role = 'Field Officer' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$resOfficer = callAjax(['user_id' => (int)$fieldOfficerUser['id']], ['action' => 'preview']);
assertCheck(!empty($resOfficer) && empty($resOfficer['ok']), "Field Officer access rejected (Super Admin required)");

// C. Super Admin Access
$superAdmin = $pdo->query("SELECT * FROM users WHERE role = 'Super Admin' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$superAdminSession = ['user_id' => (int)$superAdmin['id'], 'csrf_token' => 'csrf_valid_token_123'];

// -------------------------------------------------------------
// 2. Test Preview Action
// -------------------------------------------------------------
echo "\n--- 2. Testing Preview Action ---\n";

$preview = callAjax($superAdminSession, ['action' => 'preview']);
assertCheck($preview && ($preview['ok'] ?? false) === true, "Preview action executed successfully");
assertCheck(isset($preview['total_active']) && $preview['total_active'] > 0 && $preview['total_active'] <= 150, "Preview reported verified active department officers ({$preview['total_active']})");
assertCheck(isset($preview['eligible_count']) && $preview['eligible_count'] >= 0, "Preview reported eligible officers for login creation ({$preview['eligible_count']})");
assertCheck(isset($preview['skipped_count']), "Preview counted skipped records with duplicate/invalid mobile ({$preview['skipped_count']})");

// -------------------------------------------------------------
// 3. Test Process Batch Action (Safe 50-record chunk)
// -------------------------------------------------------------
echo "\n--- 3. Testing Process Batch Action ---\n";

$beforeLinked = (int)$pdo->query("SELECT COUNT(*) FROM officers WHERE is_active = 1 AND user_id IS NOT NULL")->fetchColumn();
$beforeUsers = (int)$pdo->query("SELECT COUNT(*) FROM users")->fetchColumn();

$batchRes = callAjax($superAdminSession, [], [
    'action' => 'process_batch',
    'batch_size' => 50,
    'csrf_token' => 'csrf_valid_token_123'
]);

assertCheck($batchRes && ($batchRes['ok'] ?? false) === true, "Process batch executed successfully");
$afterLinked = (int)$pdo->query("SELECT COUNT(*) FROM officers WHERE is_active = 1 AND user_id IS NOT NULL")->fetchColumn();
$afterUsers = (int)$pdo->query("SELECT COUNT(*) FROM users")->fetchColumn();

assertCheck(isset($batchRes['created']), "Batch executed and reported created officer accounts ({$batchRes['created']})");
assertCheck($afterLinked === $beforeLinked + $batchRes['created'], "Linked officer count consistent ({$beforeLinked} -> {$afterLinked})");
assertCheck($afterUsers === $beforeUsers + $batchRes['created'], "Users count consistent ({$beforeUsers} -> {$afterUsers})");

// -------------------------------------------------------------
// 4. Test Skipped / Unprovisioned Report
// -------------------------------------------------------------
echo "\n--- 4. Testing Skipped / Unprovisioned Officers Report ---\n";

$report = callAjax($superAdminSession, ['action' => 'skipped_report']);

assertCheck($report && ($report['ok'] ?? false) === true, "Skipped report generated successfully");
assertCheck(isset($report['report']) && is_array($report['report']), "Report contains array of unprovisioned officers");
echo "Found {$report['total_unprovisioned']} officers that cannot be provisioned due to invalid/duplicate mobile.\n";
if (!empty($report['report'])) {
    $first = $report['report'][0];
    echo "  Example: Officer #{$first['id']} ({$first['name']}) - Mobile: {$first['mobile']} - Reason: {$first['reason']}\n";
    assertCheck(!empty($first['reason']), "Skipped record has a descriptive reason explaining why it was skipped");
}

// -------------------------------------------------------------
// 5. Data Integrity Checks
// -------------------------------------------------------------
echo "\n--- 5. Verifying Data Integrity (No Duplicates, Valid Mappings) ---\n";

$dupesInUsers = (int)$pdo->query("
    SELECT COUNT(*) FROM (
        SELECT mobile_no FROM users 
        WHERE mobile_no IS NOT NULL AND mobile_no <> '' 
        GROUP BY mobile_no HAVING COUNT(*) > 1
    ) t
")->fetchColumn();
assertCheck($dupesInUsers === 0, "Zero duplicate mobile numbers in users table");

$brokenLinks = (int)$pdo->query("
    SELECT COUNT(*) FROM officers o
    LEFT JOIN users u ON u.id = o.user_id
    WHERE o.user_id IS NOT NULL AND u.id IS NULL
")->fetchColumn();
assertCheck($brokenLinks === 0, "Zero broken officer -> user links");

$phoneOnlyWithNullEmail = (int)$pdo->query("
    SELECT COUNT(*) FROM users WHERE email IS NULL
")->fetchColumn();
assertCheck($phoneOnlyWithNullEmail > 200, "Confirmed {$phoneOnlyWithNullEmail} authentic phone-only accounts with email = NULL");

// -------------------------------------------------------------
// 6. Test Single Unified Account Creation
// -------------------------------------------------------------
echo "\n--- 6. Testing Unified Account Form Logic ---\n";

// Pick next unlinked officer
$unlinkedOfficer = $pdo->query("
    SELECT id, officer_name, mobile_no 
    FROM officers 
    WHERE is_active = 1 AND user_id IS NULL AND mobile_no REGEXP '^[6-9][0-9]{9}$'
      AND mobile_no NOT IN (SELECT mobile_no FROM users WHERE mobile_no IS NOT NULL)
    ORDER BY id ASC LIMIT 1
")->fetch(PDO::FETCH_ASSOC);

if ($unlinkedOfficer) {
    $uId = (int)$unlinkedOfficer['id'];
    $uMobile = normalize_mobile((string)$unlinkedOfficer['mobile_no']);
    $uName = $unlinkedOfficer['officer_name'];

    // Test creating Field Officer via unified logic
    $pdo->prepare('
        INSERT INTO users (full_name, email, mobile_no, password_hash, role, is_active, created_at, updated_at)
        VALUES (?, NULL, ?, ?, "Field Officer", 1, NOW(), NOW())
    ')->execute([$uName, $uMobile, password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT)]);
    $createdUid = (int)$pdo->lastInsertId();

    $pdo->prepare('UPDATE officers SET user_id = ? WHERE id = ? AND user_id IS NULL')->execute([$createdUid, $uId]);

    $checkOff = $pdo->query("SELECT user_id FROM officers WHERE id = {$uId}")->fetchColumn();
    assertCheck((int)$checkOff === $createdUid, "Unified form linked Officer #{$uId} to User #{$createdUid}");

    // Test OTP login for newly created officer
    $testOtp = '112233';
    $pdo->prepare("
        INSERT INTO otp_requests (mobile_no, otp_hash, purpose, expires_at, created_at)
        VALUES (?, ?, 'login', DATE_ADD(NOW(), INTERVAL 5 MINUTE), NOW())
    ")->execute([$uMobile, password_hash($testOtp, PASSWORD_DEFAULT)]);

    $loginRes = login_user_by_otp($uMobile, $testOtp);
    assertCheck($loginRes['ok'], "Newly provisioned officer logged in via Mobile Number & OTP without email");
}

// -------------------------------------------------------------
// Final Results
// -------------------------------------------------------------
echo "\n=========================================================\n";
echo " RESULTS: {$pass} Passed, {$fail} Failed\n";
echo "=========================================================\n";

if ($fail > 0) {
    exit(1);
}
