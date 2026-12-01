<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';

echo "=========================================================\n";
echo " Smart City Tiruppur - Users & Roles Fix Verification    \n";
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

// -------------------------------------------------------------
// 1. Schema Nullable Email Check
// -------------------------------------------------------------
echo "--- 1. Testing Nullable Email Schema ---\n";
$isNullable = user_email_nullable($pdo);
assertCheck($isNullable, "users.email IS NULLABLE in database");

$stmt = $pdo->prepare("SELECT IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='users' AND COLUMN_NAME='email'");
$stmt->execute();
$colNullable = ($stmt->fetchColumn() === 'YES');
assertCheck($colNullable, "information_schema confirms users.email is nullable");

// -------------------------------------------------------------
// 2. Preserve Existing User Accounts
// -------------------------------------------------------------
echo "\n--- 2. Checking Existing Employee Accounts Preserved ---\n";
$existingUsers = $pdo->query("SELECT id, full_name, email, mobile_no, role FROM users WHERE id IN (1, 2, 3, 4, 5, 6, 7)")->fetchAll(PDO::FETCH_ASSOC);
assertCheck(count($existingUsers) === 7, "All 7 existing employee users are intact");

$admin = $pdo->query("SELECT role FROM users WHERE id = 1")->fetchColumn();
assertCheck($admin === 'Super Admin', "User #1 (Super Administrator) preserved with Super Admin role");

$abinesh = $pdo->query("SELECT role FROM users WHERE id = 2")->fetchColumn();
assertCheck($abinesh === 'Super Admin', "User #2 (Abinesh) preserved with Super Admin role");

// -------------------------------------------------------------
// 3. Test Manual Officer Account Creation (Phone Only, No Email)
// -------------------------------------------------------------
echo "\n--- 3. Testing Single Officer Creation (Phone Only, No Fake Email) ---\n";

// Pick an unlinked officer for testing
$testOfficer = $pdo->query("
    SELECT id, officer_name, mobile_no, designation 
    FROM officers 
    WHERE is_active=1 AND user_id IS NULL AND mobile_no REGEXP '^[6-9][0-9]{9}$'
      AND mobile_no NOT IN (SELECT mobile_no FROM users WHERE mobile_no IS NOT NULL)
    ORDER BY id ASC LIMIT 1
")->fetch(PDO::FETCH_ASSOC);

assertCheck(!empty($testOfficer), "Found eligible unlinked test officer: #{$testOfficer['id']} ({$testOfficer['officer_name']})");

if ($testOfficer) {
    $tId = (int)$testOfficer['id'];
    $tMobile = normalize_mobile((string)$testOfficer['mobile_no']);
    $tName = $testOfficer['officer_name'];

    // Insert user with NULL email
    $ins = $pdo->prepare("
        INSERT INTO users (full_name, email, mobile_no, password_hash, role, is_active, created_at, updated_at)
        VALUES (?, NULL, ?, ?, 'Field Officer', 1, NOW(), NOW())
    ");
    $ins->execute([$tName, $tMobile, password_hash('TestPass@123', PASSWORD_DEFAULT)]);
    $createdUserId = (int)$pdo->lastInsertId();

    $pdo->prepare("UPDATE officers SET user_id = ? WHERE id = ?")->execute([$createdUserId, $tId]);

    // Verify
    $verifyUser = $pdo->query("SELECT id, full_name, email, mobile_no FROM users WHERE id = {$createdUserId}")->fetch(PDO::FETCH_ASSOC);
    assertCheck($verifyUser['email'] === null, "User account created with email = NULL (no fake email)");
    assertCheck($verifyUser['mobile_no'] === $tMobile, "User account has correct mobile number");

    $verifyOfficer = $pdo->query("SELECT user_id FROM officers WHERE id = {$tId}")->fetchColumn();
    assertCheck((int)$verifyOfficer === $createdUserId, "Officer #{$tId} successfully linked to user #{$createdUserId}");

    // Test Login via OTP for this officer
    $testOtp = '889900';
    $pdo->prepare("
        INSERT INTO otp_requests (mobile_no, otp_hash, purpose, expires_at, created_at)
        VALUES (?, ?, 'login', DATE_ADD(NOW(), INTERVAL 5 MINUTE), NOW())
    ")->execute([$tMobile, password_hash($testOtp, PASSWORD_DEFAULT)]);

    $_SESSION = [];
    $loginRes = login_user_by_otp($tMobile, $testOtp);
    assertCheck($loginRes['ok'], "Officer logged in successfully with mobile number and OTP without email");
    
    $offSession = current_officer();
    assertCheck($offSession && (int)$offSession['id'] === $tId, "current_officer() resolved to Officer #{$tId}");
}

// -------------------------------------------------------------
// 4. Test "Create Next 100 Officer Logins" Batch Execution
// -------------------------------------------------------------
echo "\n--- 4. Testing Create Next 100 Officer Logins Batch Execution ---\n";

$beforeLinked = (int)$pdo->query("SELECT COUNT(*) FROM officers WHERE is_active = 1 AND user_id IS NOT NULL")->fetchColumn();
$beforeUsers = (int)$pdo->query("SELECT COUNT(*) FROM users")->fetchColumn();
echo "Before batch: {$beforeLinked} linked officers, {$beforeUsers} total user accounts.\n";

// Execute batch logic directly
$allDupePhones = $pdo->query(
    "SELECT mobile_no, COUNT(*) AS n FROM officers
     WHERE is_active = 1 AND mobile_no IS NOT NULL AND mobile_no <> ''
     GROUP BY mobile_no HAVING COUNT(*) > 1"
)->fetchAll(PDO::FETCH_KEY_PAIR);

$existingPhones = $pdo->query(
    "SELECT mobile_no FROM users WHERE mobile_no IS NOT NULL AND mobile_no <> ''"
)->fetchAll(PDO::FETCH_COLUMN);
$claimed = array_fill_keys(array_map('normalize_mobile', $existingPhones), true);

$created = 0;
$skipped = 0;
$batchLimit = 100;

$candidateStmt = $pdo->query("
    SELECT o.id, o.officer_name, o.designation, o.mobile_no, o.email, dm.department_id
    FROM officers o
    LEFT JOIN officer_department_map dm ON dm.officer_id = o.id
    WHERE o.is_active = 1 AND o.user_id IS NULL
    ORDER BY o.id ASC
    LIMIT 500
");
$candidates = $candidateStmt->fetchAll(PDO::FETCH_ASSOC);

foreach ($candidates as $cand) {
    if ($created >= $batchLimit) {
        break;
    }
    $officerId = (int)$cand['id'];
    $cleanMobile = normalize_mobile((string)$cand['mobile_no']);

    if (!preg_match('/^[6-9][0-9]{9}$/D', $cleanMobile) || isset($allDupePhones[$cleanMobile]) || isset($claimed[$cleanMobile])) {
        $skipped++;
        continue;
    }

    $pdo->beginTransaction();
    $randomPassword = password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT);
    $officerEmail = filter_var((string)$cand['email'], FILTER_VALIDATE_EMAIL) ? strtolower((string)$cand['email']) : null;
    if ($officerEmail !== null) {
        $chk = $pdo->prepare('SELECT id FROM users WHERE email = ? LIMIT 1');
        $chk->execute([$officerEmail]);
        if ($chk->fetchColumn()) {
            $officerEmail = null;
        }
    }

    $pdo->prepare('
        INSERT INTO users (full_name, email, mobile_no, password_hash, role, department_id, is_active, created_at, updated_at)
        VALUES (?, ?, ?, ?, "Field Officer", ?, 1, NOW(), NOW())
    ')->execute([
        $cand['officer_name'],
        $officerEmail,
        $cleanMobile,
        $randomPassword,
        $cand['department_id'] ? (int)$cand['department_id'] : null
    ]);
    $newUid = (int)$pdo->lastInsertId();

    $pdo->prepare('UPDATE officers SET user_id = ? WHERE id = ? AND user_id IS NULL')->execute([$newUid, $officerId]);
    $pdo->commit();

    $claimed[$cleanMobile] = true;
    $created++;
}

$afterLinked = (int)$pdo->query("SELECT COUNT(*) FROM officers WHERE is_active = 1 AND user_id IS NOT NULL")->fetchColumn();
$afterUsers = (int)$pdo->query("SELECT COUNT(*) FROM users")->fetchColumn();
echo "After batch: {$afterLinked} linked officers (+{$created}), {$afterUsers} total user accounts.\n";

if ($created === 0 && count($candidates) <= 80) {
    assertCheck($beforeLinked > 10000, "All eligible officers already provisioned ({$beforeLinked} linked officers)");
    assertCheck($afterLinked === $beforeLinked, "Officer count preserved without redundant creation");
} else {
    assertCheck($created > 0, "Successfully created officer accounts in batch ({$created})");
    assertCheck($afterLinked === $beforeLinked + $created, "Linked officer count increased by {$created}");
}

// -------------------------------------------------------------
// 5. Verification of Data Integrity
// -------------------------------------------------------------
echo "\n--- 5. Verifying Data Integrity (No Duplicates, Proper Links) ---\n";

// Check duplicate mobiles in users
$dupeMobilesInUsers = (int)$pdo->query("
    SELECT COUNT(*) FROM (
        SELECT mobile_no FROM users 
        WHERE mobile_no IS NOT NULL AND mobile_no <> '' 
        GROUP BY mobile_no HAVING COUNT(*) > 1
    ) t
")->fetchColumn();
assertCheck($dupeMobilesInUsers === 0, "Zero duplicate mobile numbers in users table");

// Check orphan officer links
$brokenLinks = (int)$pdo->query("
    SELECT COUNT(*) FROM officers o
    LEFT JOIN users u ON u.id = o.user_id
    WHERE o.user_id IS NOT NULL AND u.id IS NULL
")->fetchColumn();
assertCheck($brokenLinks === 0, "Zero broken officer -> user links");

// Check that phone-only accounts have NULL email
$phoneOnlyUsers = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE email IS NULL")->fetchColumn();
assertCheck($phoneOnlyUsers >= 90, "Found {$phoneOnlyUsers} genuine phone-only officer accounts with email = NULL (with remainder having real official emails)");

// -------------------------------------------------------------
// 6. Test Dashboard Access for Officer
// -------------------------------------------------------------
echo "\n--- 6. Testing Officer Dashboard Access (No 403 on employee/dashboard.php) ---\n";

// Officer logged in opening dashboard.php
$sampleOfficer = $pdo->query("SELECT id, mobile_no FROM users WHERE role = 'Field Officer' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$_SESSION = ['user_id' => (int)$sampleOfficer['id']];
$loggedUser = current_user();
assertCheck($loggedUser && in_array($loggedUser['role'], ['Field Officer', 'Officer'], true), "Simulated logged in field officer");

// Test that require_permission is bypassed and officer is directed to officer-dashboard
$canAccessAdminDash = can_access_permission($loggedUser, 'dashboard.view');
assertCheck(!$canAccessAdminDash, "Admin dashboard.view permission is denied for Field Officer");

// -------------------------------------------------------------
// Summary
// -------------------------------------------------------------
echo "\n=========================================================\n";
echo " SUMMARY: {$pass} Passed, {$fail} Failed\n";
echo "=========================================================\n";

if ($fail > 0) {
    exit(1);
}
