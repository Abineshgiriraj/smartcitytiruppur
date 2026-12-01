<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/officer-reconciliation.php';

echo "=========================================================\n";
echo " Smart City Tiruppur - Officer Reconciliation & Phone Audit\n";
echo "=========================================================\n\n";

$pdo = db();

// 1. Audit Data Function
echo "--- 1. Testing get_officer_phone_audit_data() ---\n";
$audit = get_officer_phone_audit_data($pdo);
assert($audit['total_active_officers'] === 123, "Active verified officers must be 123");
assert($audit['matched_count'] === 123, "All 123 active officers must be phone-matched to login");
assert($audit['phone_mismatches_count'] === 0, "Zero phone mismatches in current state");
assert($audit['unlinked_officers_count'] === 0, "Zero unlinked active officers");
echo " [PASS] Total active officers: {$audit['total_active_officers']}\n";
echo " [PASS] Phone matched: {$audit['matched_count']}\n";
echo " [PASS] Phone mismatches: {$audit['phone_mismatches_count']}\n";

// 2. Identity Disambiguation Check: Mr. ANITHA (#4) vs Mrs. ANITHARANEE R.T (#109893)
echo "\n--- 2. Verifying Identity Disambiguation (Anitha Accounts vs Engineering) ---\n";
$anithaAcc = $pdo->query("SELECT o.id, o.officer_name, o.designation, o.mobile_no, o.user_id, u.full_name as u_name FROM officers o LEFT JOIN users u ON u.id = o.user_id WHERE o.id = 4")->fetch(PDO::FETCH_ASSOC);
$anithaEng = $pdo->query("SELECT o.id, o.officer_name, o.designation, o.mobile_no, o.user_id, u.full_name as u_name FROM officers o LEFT JOIN users u ON u.id = o.user_id WHERE o.id = 109893")->fetch(PDO::FETCH_ASSOC);

assert($anithaAcc && $anithaAcc['officer_name'] === 'Mr. ANITHA' && $anithaAcc['mobile_no'] === '8122377977', "Mr. ANITHA (#4) retains distinct identity and phone");
assert($anithaEng && $anithaEng['officer_name'] === 'Mrs. ANITHARANEE R.T' && $anithaEng['mobile_no'] === '8438078548', "Mrs. ANITHARANEE (#109893) retains distinct identity and phone");
assert($anithaAcc['user_id'] !== $anithaEng['user_id'], "User IDs are strictly separated");
echo " [PASS] Mr. ANITHA (#4): Phone {$anithaAcc['mobile_no']} (User #{$anithaAcc['user_id']})\n";
echo " [PASS] Mrs. ANITHARANEE R.T (#109893): Phone {$anithaEng['mobile_no']} (User #{$anithaEng['user_id']})\n";

// 3. Conflict Prevention on Phone Update
echo "\n--- 3. Testing Conflict Prevention during Phone Update ---\n";
$superAdmin = $pdo->query("SELECT id FROM users WHERE role = 'Super Admin' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$adminId = (int)$superAdmin['id'];

// Try to assign phone 8438078548 (belonging to officer 109893) to officer 4
$conflictRes = update_officer_phone_verified($pdo, 4, '8438078548', $adminId);
assert($conflictRes['ok'] === false, "Must block duplicate phone assignment across officers");
assert(strpos($conflictRes['message'], 'Conflict') !== false, "Message must mention conflict");
echo " [PASS] Successfully blocked conflicting phone assignment: {$conflictRes['message']}\n";

// Try invalid phone
$invalidRes = update_officer_phone_verified($pdo, 4, '12345', $adminId);
assert($invalidRes['ok'] === false, "Must reject invalid phone number");
echo " [PASS] Successfully rejected invalid phone format: {$invalidRes['message']}\n";

// 4. Safe Phone Update & Rollback Verification
echo "\n--- 4. Testing Safe Atomic Phone Update and Reversal ---\n";
$testOfficer = $pdo->query("SELECT o.id, o.officer_name, o.mobile_no, o.user_id FROM officers o WHERE o.id = 4")->fetch(PDO::FETCH_ASSOC);
$originalPhone = $testOfficer['mobile_no'];
$tempPhone = '9876543210';

// Update to temp phone
$updRes = update_officer_phone_verified($pdo, 4, $tempPhone, $adminId);
assert($updRes['ok'] === true, "Valid phone update must succeed");
$checkAfter = $pdo->query("SELECT o.mobile_no as o_phone, u.mobile_no as u_phone FROM officers o JOIN users u ON u.id = o.user_id WHERE o.id = 4")->fetch(PDO::FETCH_ASSOC);
assert($checkAfter['o_phone'] === $tempPhone && $checkAfter['u_phone'] === $tempPhone, "Both officers and users table synchronized");
echo " [PASS] Atomically updated Officer #4 and User #10 to {$tempPhone}\n";

// Revert back to original phone
$revRes = update_officer_phone_verified($pdo, 4, $originalPhone, $adminId);
assert($revRes['ok'] === true, "Revert must succeed");
$checkRevert = $pdo->query("SELECT o.mobile_no as o_phone, u.mobile_no as u_phone FROM officers o JOIN users u ON u.id = o.user_id WHERE o.id = 4")->fetch(PDO::FETCH_ASSOC);
assert($checkRevert['o_phone'] === $originalPhone && $checkRevert['u_phone'] === $originalPhone, "Reverted back to original phone");
echo " [PASS] Atomically reverted Officer #4 and User #10 back to {$originalPhone}\n";

echo "\n=========================================================\n";
echo " ALL TESTS PASSED (100%)\n";
echo "=========================================================\n";
