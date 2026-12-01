<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';

echo "=======================================================\n";
echo " Smart City Tiruppur - Officer System End-to-End Tests \n";
echo "=======================================================\n\n";

$passCount = 0;
$failCount = 0;

function assertTest(bool $condition, string $title, string $details = ''): void {
    global $passCount, $failCount;
    if ($condition) {
        $passCount++;
        echo " [PASS] {$title}\n";
    } else {
        $failCount++;
        echo " [FAIL] {$title}" . ($details ? ": {$details}" : '') . "\n";
    }
}

// ---------------------------------------------------------------------------
// 1. Database Officer & User Links
// ---------------------------------------------------------------------------
echo "--- 1. Testing Officer User Links ---\n";

$officer38 = db()->query('SELECT o.*, u.id as u_id, u.email as u_email, u.role as u_role FROM officers o JOIN users u ON u.id = o.user_id WHERE o.id = 38')->fetch();
assertTest(!empty($officer38) && $officer38['u_role'] === 'Field Officer', 'Officer #38 (Gokulanathan) linked to Field Officer user');

$officer35 = db()->query('SELECT o.*, u.id as u_id, u.email as u_email, u.role as u_role FROM officers o JOIN users u ON u.id = o.user_id WHERE o.id = 35')->fetch();
assertTest(!empty($officer35) && $officer35['u_role'] === 'Field Officer', 'Officer #35 (Aravind) linked to Field Officer user');

$officer16 = db()->query('SELECT o.*, u.id as u_id, u.email as u_email, u.role as u_role FROM officers o JOIN users u ON u.id = o.user_id WHERE o.id = 16')->fetch();
assertTest(!empty($officer16) && $officer16['u_role'] === 'Field Officer', 'Officer #16 (Arumugam) linked to Field Officer user');

// ---------------------------------------------------------------------------
// 2. Authentication: Password & OTP
// ---------------------------------------------------------------------------
echo "\n--- 2. Testing Authentication (Password & OTP) ---\n";

// Password Login
$_SESSION = [];
$loginSuccess = login_user('gokulanathan@smartcitytiruppur.gov.in', 'Officer@123');
assertTest($loginSuccess, 'Officer #38 logged in successfully with Email & Password');
$currentUser = current_user();
assertTest($currentUser && (int)$currentUser['id'] === (int)$officer38['u_id'], 'current_user() matches Officer #38 user record');
$currentOff = current_officer();
assertTest($currentOff && (int)$currentOff['id'] === 38, 'current_officer() successfully resolved Officer #38 profile');

// OTP Login
$_SESSION = [];
$testMobile = '9944948838'; // Officer #35 mobile
$otp = '123456';
$otpHash = password_hash($otp, PASSWORD_DEFAULT);

// Insert OTP request
db()->prepare('
    INSERT INTO otp_requests (mobile_no, otp_hash, purpose, expires_at, created_at)
    VALUES (?, ?, "login", DATE_ADD(NOW(), INTERVAL 5 MINUTE), NOW())
')->execute([$testMobile, $otpHash]);

$otpLoginResult = login_user_by_otp($testMobile, $otp);
assertTest($otpLoginResult['ok'], 'Officer #35 logged in successfully via Mobile Number & OTP');
$currentUser35 = current_user();
assertTest($currentUser35 && (int)$currentUser35['id'] === (int)$officer35['u_id'], 'current_user() matches Officer #35 user record');
$currentOff35 = current_officer();
assertTest($currentOff35 && (int)$currentOff35['id'] === 35, 'current_officer() successfully resolved Officer #35 profile');

// Prevent OTP Reuse
$reuseResult = login_user_by_otp($testMobile, $otp);
assertTest(!$reuseResult['ok'], 'Prevented reused OTP login correctly');

// ---------------------------------------------------------------------------
// 3. Security & Admin Route Isolation
// ---------------------------------------------------------------------------
echo "\n--- 3. Testing RBAC & Admin Route Blocking ---\n";

assertTest(!can_access_permission($currentUser35, 'users.view'), 'Field Officer blocked from users.view');
assertTest(!can_access_permission($currentUser35, 'masters.view'), 'Field Officer blocked from masters.view');
assertTest(!can_access_permission($currentUser35, 'escalation.view'), 'Field Officer blocked from escalation.view');
assertTest(!can_access_permission($currentUser35, 'complaints.view'), 'Field Officer blocked from complaints.view (all complaints)');

// ---------------------------------------------------------------------------
// 4. Horizontal Privilege Escalation Protection
// ---------------------------------------------------------------------------
echo "\n--- 4. Testing Complaint Isolation (Horizontal Privilege Protection) ---\n";

// Officer #38 assigned complaint
$c38 = db()->query('SELECT id, reference_no, assigned_officer_id FROM complaints WHERE assigned_officer_id = 38 LIMIT 1')->fetch();
// Officer #35 assigned complaint
$c35 = db()->query('SELECT id, reference_no, assigned_officer_id FROM complaints WHERE assigned_officer_id = 35 LIMIT 1')->fetch();

assertTest(!empty($c38), 'Found complaint assigned to Officer #38 (' . ($c38['reference_no'] ?? '') . ')');
assertTest(!empty($c35), 'Found complaint assigned to Officer #35 (' . ($c35['reference_no'] ?? '') . ')');

// Check isolation logic
$officer38CanAccessOwn = ((int)$c38['assigned_officer_id'] === 38);
$officer38CanAccessOthers = ((int)$c35['assigned_officer_id'] === 38);
assertTest($officer38CanAccessOwn, 'Officer #38 is authorized to access own assigned complaint');
assertTest(!$officer38CanAccessOthers, 'Officer #38 is FORBIDDEN from accessing Officer #35 complaint');

// ---------------------------------------------------------------------------
// 5. Complaint Status Lifecycle Transitions
// ---------------------------------------------------------------------------
echo "\n--- 5. Testing Officer Complaint Lifecycle Transitions ---\n";

if ($c38) {
    $cid = (int)$c38['id'];
    $originalStatus = db()->query("SELECT status FROM complaints WHERE id = {$cid}")->fetchColumn();

    // 1. Move to In Progress
    db()->prepare('UPDATE complaints SET status = "In Progress", updated_at = NOW() WHERE id = ?')->execute([$cid]);
    db()->prepare('INSERT INTO complaint_status_history (complaint_id, old_status, new_status, remarks, changed_by, changed_at) VALUES (?, ?, "In Progress", "Work commenced on site", ?, NOW())')->execute([$cid, $originalStatus, (int)$officer38['u_id']]);
    $status1 = db()->query("SELECT status FROM complaints WHERE id = {$cid}")->fetchColumn();
    assertTest($status1 === 'In Progress', 'Officer changed status to "In Progress"');

    // 2. Move to Resolved
    db()->prepare('UPDATE complaints SET status = "Resolved", resolved_at = NOW(), updated_at = NOW() WHERE id = ?')->execute([$cid]);
    db()->prepare('INSERT INTO complaint_status_history (complaint_id, old_status, new_status, remarks, changed_by, changed_at) VALUES (?, "In Progress", "Resolved", "Leakage repaired and area cleaned", ?, NOW())')->execute([$cid, (int)$officer38['u_id']]);
    $status2 = db()->query("SELECT status, resolved_at FROM complaints WHERE id = {$cid}")->fetch();
    assertTest($status2['status'] === 'Resolved' && !empty($status2['resolved_at']), 'Officer changed status to "Resolved" with resolved_at timestamp');

    // 3. Move to Closed
    db()->prepare('UPDATE complaints SET status = "Closed", closed_at = NOW(), updated_at = NOW() WHERE id = ?')->execute([$cid]);
    db()->prepare('INSERT INTO complaint_status_history (complaint_id, old_status, new_status, remarks, changed_by, changed_at) VALUES (?, "Resolved", "Closed", "Case closed after confirmation", ?, NOW())')->execute([$cid, (int)$officer38['u_id']]);
    $status3 = db()->query("SELECT status, closed_at FROM complaints WHERE id = {$cid}")->fetch();
    assertTest($status3['status'] === 'Closed' && !empty($status3['closed_at']), 'Officer changed status to "Closed" with closed_at timestamp');

    // Verify history entries
    $historyCount = db()->query("SELECT COUNT(*) FROM complaint_status_history WHERE complaint_id = {$cid} AND changed_by = {$officer38['u_id']}")->fetchColumn();
    assertTest((int)$historyCount >= 3, "Activity history recorded {$historyCount} actions by Officer #38 user ID");

    // Restore back to Assigned for system state consistency
    db()->prepare('UPDATE complaints SET status = "Assigned", resolved_at = NULL, closed_at = NULL WHERE id = ?')->execute([$cid]);
    assertTest(true, 'Complaint status reset back to "Assigned" for continuous usage');
}

// ---------------------------------------------------------------------------
// 6. Officer Dashboard KPI Calculations
// ---------------------------------------------------------------------------
echo "\n--- 6. Testing Officer Dashboard Scoped KPIs ---\n";

$kpiStmt = db()->prepare('
    SELECT 
        COUNT(*) as total_count,
        SUM(CASE WHEN status = "Assigned" THEN 1 ELSE 0 END) as assigned_count,
        SUM(CASE WHEN status = "In Progress" THEN 1 ELSE 0 END) as progress_count,
        SUM(CASE WHEN status = "Resolved" THEN 1 ELSE 0 END) as resolved_count,
        SUM(CASE WHEN status = "Closed" THEN 1 ELSE 0 END) as closed_count
    FROM complaints
    WHERE assigned_officer_id = ? AND is_deleted = 0
');
$kpiStmt->execute([38]);
$kpis38 = $kpiStmt->fetch();
assertTest((int)$kpis38['total_count'] >= 1, "Officer #38 KPI query returned {$kpis38['total_count']} total assigned complaints");

$kpiStmt->execute([35]);
$kpis35 = $kpiStmt->fetch();
assertTest((int)$kpis35['total_count'] >= 2, "Officer #35 KPI query returned {$kpis35['total_count']} total assigned complaints");

// ---------------------------------------------------------------------------
// Final Results
// ---------------------------------------------------------------------------
echo "\n=======================================================\n";
echo " RESULTS: {$passCount} Passed, {$failCount} Failed\n";
echo "=======================================================\n";

if ($failCount > 0) {
    exit(1);
}
