<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';

$pdo = db();
$passed = 0;
$failed = 0;

function t_assert(bool $cond, string $label): void
{
    global $passed, $failed;
    if ($cond) {
        echo "  [PASS] {$label}\n";
        $passed++;
    } else {
        echo "  [FAIL] {$label}\n";
        $failed++;
    }
}

$admin = $pdo->query("SELECT * FROM users WHERE role = 'Super Admin' AND is_active = 1 LIMIT 1")->fetch(PDO::FETCH_ASSOC);
t_assert($admin !== false, 'Super Admin account exists');

// Create valid PHP session for Super Admin
$sessDir = rtrim(session_save_path() ?: (ini_get('session.save_path') ?: sys_get_temp_dir()), "\\/");
$sid = bin2hex(random_bytes(16));
$csrf = bin2hex(random_bytes(32));
file_put_contents($sessDir . DIRECTORY_SEPARATOR . 'sess_' . $sid, 'user_id|i:' . (int)$admin['id'] . ';csrf_token|s:' . strlen($csrf) . ':"' . $csrf . '";');

$httpPost = static function (string $url, array $postData, string $sid): array {
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HEADER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($postData));
    curl_setopt($ch, CURLOPT_COOKIE, "PHPSESSID={$sid}");
    $raw = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $hSize = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);
    return ['status' => $status, 'headers' => substr((string)$raw, 0, $hSize), 'body' => substr((string)$raw, $hSize)];
};

$httpGet = static function (string $url, string $sid): array {
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_COOKIE, "PHPSESSID={$sid}");
    $body = (string)curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['status' => $status, 'body' => $body];
};

$baseUrl = 'http://localhost' . BASE_URL . '/employee/users.php';

echo "=== 1. Render Users Page & Verify Edit / Delete Controls ===\n";
$page = $httpGet($baseUrl . '?role_filter=all', $sid);
t_assert($page['status'] === 200, 'HTTP 200 on employee/users.php');
t_assert(strpos($page['body'], 'id="editUserModal"') !== false, 'Edit Login Account Modal present in DOM');
t_assert(strpos($page['body'], 'id="deleteUserModal"') !== false, 'Delete Login Account Modal present in DOM');
t_assert(strpos($page['body'], 'openEditUserModal(this)') !== false, 'Edit button triggers openEditUserModal');
t_assert(strpos($page['body'], 'openDeleteUserModal(this)') !== false, 'Delete button triggers openDeleteUserModal');

echo "\n=== 2. Create -> Edit -> Verify -> Delete Lifecycle Test ===\n";
$testMobile1 = '9899990001';
$testMobile2 = '9899990002';

// Ensure clean slate if prior interrupted run left test row
$pdo->prepare("DELETE FROM users WHERE mobile_no IN (?, ?)")->execute([$testMobile1, $testMobile2]);

// Create temporary Admin account
$createRes = $httpPost($baseUrl, [
    'csrf_token'    => $csrf,
    'action'        => 'create_user',
    'full_name'     => 'Temp Test User',
    'mobile_no'     => $testMobile1,
    'email'         => 'temptest.user1@example.gov.in',
    'password'      => 'TestPass#123',
    'role'          => 'Report User',
    'department_id' => '1',
], $sid);
t_assert($createRes['status'] === 302, 'Create temporary user redirects cleanly (HTTP 302)');

$created = $pdo->query("SELECT * FROM users WHERE mobile_no = '{$testMobile1}' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
t_assert($created !== false && $created['full_name'] === 'Temp Test User', 'Temporary user created in DB');
$testUserId = (int)$created['id'];

// Edit user details (name, mobile, email, role, scope, status)
$editRes = $httpPost($baseUrl, [
    'csrf_token'         => $csrf,
    'action'             => 'edit_user',
    'user_id'            => $testUserId,
    'full_name'          => 'Temp Test User Edited',
    'mobile_no'          => $testMobile2,
    'email'              => '',
    'role'               => 'Call Centre',
    'department_id'      => '2',
    'zone_id'            => '1',
    'ward_id'            => '',
    'is_active'          => '0',
    'password'           => 'NewPass#456',
    'return_role_filter' => 'all',
    'return_user_search' => $testMobile2,
], $sid);
t_assert($editRes['status'] === 302, 'Edit user redirects cleanly (HTTP 302)');
t_assert(stripos($editRes['headers'], 'role_filter=all') !== false && stripos($editRes['headers'], $testMobile2) !== false, 'Edit preserves active filter/search query');

$edited = $pdo->query("SELECT * FROM users WHERE id = {$testUserId} LIMIT 1")->fetch(PDO::FETCH_ASSOC);
t_assert($edited['full_name'] === 'Temp Test User Edited', 'Updated full_name persisted');
t_assert($edited['mobile_no'] === $testMobile2, 'Updated mobile_no persisted');
t_assert($edited['email'] === null, 'Cleared optional email saved as NULL');
t_assert($edited['role'] === 'Call Centre', 'Updated role persisted');
t_assert((int)$edited['department_id'] === 2 && (int)$edited['zone_id'] === 1, 'Updated scope persisted');
t_assert((int)$edited['is_active'] === 0, 'Updated inactive status persisted');
t_assert(password_verify('NewPass#456', (string)$edited['password_hash']), 'Updated password hash verified');

echo "\n=== 3. Self-Delete Protection & Approver FK Protection ===\n";
$selfDelRes = $httpPost($baseUrl, [
    'csrf_token' => $csrf,
    'action'     => 'delete_user',
    'user_id'    => (int)$admin['id'],
], $sid);
$selfStillExists = (bool)$pdo->query("SELECT 1 FROM users WHERE id = " . (int)$admin['id'])->fetchColumn();
t_assert($selfStillExists, 'Cannot delete currently logged-in Super Admin account');

$approverId = (int)$pdo->query("SELECT approved_by FROM officer_stage_approvals LIMIT 1")->fetchColumn();
if ($approverId > 0 && $approverId !== (int)$admin['id']) {
    $httpPost($baseUrl, [
        'csrf_token' => $csrf,
        'action'     => 'delete_user',
        'user_id'    => $approverId,
    ], $sid);
    $approverExists = (bool)$pdo->query("SELECT 1 FROM users WHERE id = {$approverId}")->fetchColumn();
    t_assert($approverExists, 'Approver user referenced by officer_stage_approvals is protected from deletion');
}

echo "\n=== 3b. Non-Super Admin (Regular Admin) Must NOT Access Edit / Delete ===\n";
$regularAdmin = $pdo->query("SELECT * FROM users WHERE role = 'Admin' AND is_active = 1 LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$tempAdminId = 0;
if (!$regularAdmin) {
    $regMobile = '9899990003';
    $pdo->prepare("DELETE FROM users WHERE mobile_no = ?")->execute([$regMobile]);
    $pdo->prepare("INSERT INTO users (full_name, mobile_no, password_hash, role, is_active, created_at, updated_at) VALUES (?, ?, ?, 'Admin', 1, NOW(), NOW())")
        ->execute(['Temp Regular Admin', $regMobile, password_hash('AdminPass#123', PASSWORD_DEFAULT)]);
    $tempAdminId = (int)$pdo->lastInsertId();
    $regularAdmin = $pdo->query("SELECT * FROM users WHERE id = {$tempAdminId}")->fetch(PDO::FETCH_ASSOC);
}

$regSid = bin2hex(random_bytes(16));
$regCsrf = bin2hex(random_bytes(32));
file_put_contents($sessDir . DIRECTORY_SEPARATOR . 'sess_' . $regSid, 'user_id|i:' . (int)$regularAdmin['id'] . ';csrf_token|s:' . strlen($regCsrf) . ':"' . $regCsrf . '";');

$regPage = $httpGet($baseUrl . '?role_filter=all', $regSid);
t_assert($regPage['status'] === 200, 'Regular Admin loads employee/users.php (HTTP 200)');
t_assert(strpos($regPage['body'], 'id="editUserModal"') === false && strpos($regPage['body'], 'id="deleteUserModal"') === false, 'Regular Admin DOM hides Edit and Delete modals');
t_assert(strpos($regPage['body'], 'openEditUserModal(this)') === false && strpos($regPage['body'], 'openDeleteUserModal(this)') === false, 'Regular Admin does not see Edit or Delete buttons');

$httpPost($baseUrl, [
    'csrf_token' => $regCsrf,
    'action'     => 'edit_user',
    'user_id'    => $testUserId,
    'full_name'  => 'Unauthorized Edit Attempt',
    'mobile_no'  => $testMobile2,
    'role'       => 'Call Centre',
], $regSid);
$afterAttempt = $pdo->query("SELECT full_name FROM users WHERE id = {$testUserId}")->fetchColumn();
t_assert($afterAttempt === 'Temp Test User Edited', 'Regular Admin cannot edit user account via direct POST');

$httpPost($baseUrl, [
    'csrf_token' => $regCsrf,
    'action'     => 'delete_user',
    'user_id'    => $testUserId,
], $regSid);
$stillThere = (bool)$pdo->query("SELECT 1 FROM users WHERE id = {$testUserId}")->fetchColumn();
t_assert($stillThere, 'Regular Admin cannot delete user account via direct POST');

@unlink($sessDir . DIRECTORY_SEPARATOR . 'sess_' . $regSid);
if ($tempAdminId > 0) {
    $pdo->prepare("DELETE FROM users WHERE id = ?")->execute([$tempAdminId]);
}

echo "\n=== 4. Delete Temporary User Account ===\n";
$delRes = $httpPost($baseUrl, [
    'csrf_token'         => $csrf,
    'action'             => 'delete_user',
    'user_id'            => $testUserId,
    'return_role_filter' => 'all',
], $sid);
t_assert($delRes['status'] === 302, 'Delete user redirects cleanly (HTTP 302)');

$afterDel = $pdo->query("SELECT 1 FROM users WHERE id = {$testUserId}")->fetchColumn();
t_assert($afterDel === false, 'Temporary user account permanently deleted from users table');

// Clean up test audit logs generated by this synthetic test user
$pdo->prepare("DELETE FROM audit_logs WHERE entity_type = 'user' AND entity_id = ?")->execute([$testUserId]);
@unlink($sessDir . DIRECTORY_SEPARATOR . 'sess_' . $sid);

echo "\n=== SUMMARY: {$passed} PASSED, {$failed} FAILED ===\n";
exit($failed > 0 ? 1 : 0);
