<?php
declare(strict_types=1);
/**
 * Smart City Tiruppur - Officer & User Management Cleanup Manager
 * Supports:
 *   php tools/officer_cleanup_manager.php --dry-run
 *   php tools/officer_cleanup_manager.php --apply
 */

require_once __DIR__ . '/../includes/bootstrap.php';

$pdo = db();
$isApply = in_array('--apply', $argv, true);
$modeLabel = $isApply ? 'APPLY (LIVE EXECUTION)' : 'DRY-RUN (READ-ONLY SIMULATION)';

echo "=================================================================\n";
echo " Smart City Tiruppur - Officer & User Cleanup Manager\n";
echo " Mode: {$modeLabel}\n";
echo "=================================================================\n\n";

// -------------------------------------------------------------
// 1. Identify Authorized Officer Roster from Department Contacts
// -------------------------------------------------------------
$authSql = "
    SELECT o.id AS officer_id, o.officer_name, o.designation, o.mobile_no, o.email, o.user_id, o.is_active,
           GROUP_CONCAT(DISTINCT d.department_name ORDER BY d.department_name SEPARATOR '; ') AS departments,
           COUNT(DISTINCT odm.department_id) AS dept_count,
           COUNT(DISTINCT owm.ward_id) AS ward_count,
           COUNT(DISTINCT c.id) AS assigned_complaints,
           COUNT(DISTINCT eol.id) AS escalation_level_count
    FROM officers o
    JOIN officer_department_map odm ON odm.officer_id = o.id
    JOIN departments d ON d.id = odm.department_id AND d.is_active = 1
    LEFT JOIN officer_ward_map owm ON owm.officer_id = o.id
    LEFT JOIN complaints c ON c.assigned_officer_id = o.id
    LEFT JOIN escalation_officer_levels eol ON eol.officer_id = o.id
    GROUP BY o.id
    ORDER BY o.id ASC
";
$authorizedOfficers = $pdo->query($authSql)->fetchAll(PDO::FETCH_ASSOC);
$authOfficerIds = array_column($authorizedOfficers, 'officer_id');
$authOfficerIdMap = array_fill_keys($authOfficerIds, true);

echo "1. AUTHORIZED ROSTER ANALYSIS (from department-contacts.php):\n";
echo " - Total verified officer records in officer_department_map: " . count($authorizedOfficers) . "\n";

// Deduplication analysis by mobile number
$byMobile = [];
foreach ($authorizedOfficers as $ao) {
    $m = trim((string)$ao['mobile_no']);
    $byMobile[$m][] = $ao;
}

$duplicateOfficersToDeactivate = [];
$primaryOfficerMap = [];

foreach ($byMobile as $m => $group) {
    if (count($group) > 1) {
        echo "   [Duplicate Mobile {$m}]: " . count($group) . " officer records found:\n";
        // Pick primary: one with user_id or complaints or lower ID
        usort($group, function ($a, $b) {
            if ($a['user_id'] && !$b['user_id']) return -1;
            if (!$a['user_id'] && $b['user_id']) return 1;
            if ($a['assigned_complaints'] !== $b['assigned_complaints']) {
                return $b['assigned_complaints'] <=> $a['assigned_complaints'];
            }
            return $a['officer_id'] <=> $b['officer_id'];
        });
        $primary = $group[0];
        $primaryOfficerMap[$primary['officer_id']] = true;
        echo "     -> PRIMARY: ID {$primary['officer_id']} ({$primary['officer_name']}, Desig: {$primary['designation']}, User: #{$primary['user_id']})\n";
        for ($i = 1; $i < count($group); $i++) {
            $sec = $group[$i];
            $duplicateOfficersToDeactivate[$sec['officer_id']] = [
                'name' => $sec['officer_name'],
                'mobile' => $m,
                'primary_id' => $primary['officer_id']
            ];
            echo "     -> SECONDARY / DUPLICATE: ID {$sec['officer_id']} ({$sec['officer_name']}, Desig: {$sec['designation']}) - will be set inactive.\n";
        }
    } else {
        $primaryOfficerMap[$group[0]['officer_id']] = true;
    }
}

$activeAuthorizedIds = array_keys($primaryOfficerMap);
echo " - Unique Active Authorized Officers after deduplication: " . count($activeAuthorizedIds) . "\n";

// -------------------------------------------------------------
// 2. User Account Matching for Authorized Officers
// -------------------------------------------------------------
echo "\n2. USER ACCOUNT MATCHING FOR AUTHORIZED OFFICERS:\n";
$unlinkedAuthorized = [];
$linkedAuthorizedUsers = [];

// Specific known links
$customLinks = [
    89030 => 12419, // Shanmugavadivel -> User 12419 (SANMUGAM)
    89031 => 12418, // Hakkim -> User 12418 (HAKKIM)
];

foreach ($authorizedOfficers as $ao) {
    $oid = (int)$ao['officer_id'];
    if (!isset($primaryOfficerMap[$oid])) continue; // Skip secondary duplicate

    $userId = $ao['user_id'] ? (int)$ao['user_id'] : null;

    if (!$userId && isset($customLinks[$oid])) {
        $userId = $customLinks[$oid];
    }

    if ($userId) {
        $linkedAuthorizedUsers[$userId] = $oid;
    } else {
        $unlinkedAuthorized[$oid] = $ao;
    }
}

echo " - Authorized officers with matched user account: " . count($linkedAuthorizedUsers) . "\n";
echo " - Authorized officers awaiting user account: " . count($unlinkedAuthorized) . "\n";
foreach ($unlinkedAuthorized as $ua) {
    echo "   * ID: {$ua['officer_id']}, Name: {$ua['officer_name']}, Mobile: {$ua['mobile_no']}, Desig: {$ua['designation']}\n";
}

// -------------------------------------------------------------
// 3. Protected Administrative Accounts
// -------------------------------------------------------------
echo "\n3. PROTECTED ADMINISTRATIVE ACCOUNTS:\n";
$protectedUsers = $pdo->query("
    SELECT id, full_name, email, mobile_no, role, is_active 
    FROM users 
    WHERE role IN ('Super Admin', 'Admin', 'Commissioner')
")->fetchAll(PDO::FETCH_ASSOC);

$protectedUserIds = [];
foreach ($protectedUsers as $pu) {
    $protectedUserIds[(int)$pu['id']] = $pu;
    echo " - [PROTECTED] User #{$pu['id']}: {$pu['full_name']} (Role: {$pu['role']}, Mobile: {$pu['mobile_no']})\n";
}

// All users to keep active
$allUsersToKeepActive = array_unique(array_merge(array_keys($protectedUserIds), array_keys($linkedAuthorizedUsers)));
$allUsersToKeepActive = array_unique($allUsersToKeepActive);
echo " - Total users to keep ACTIVE: " . count($allUsersToKeepActive) . "\n";

// -------------------------------------------------------------
// 4. Unauthorized Officers & Users Deactivation Scope
// -------------------------------------------------------------
echo "\n4. DEACTIVATION SCOPE (ZERO DELETIONS - ONLY STATUS = INACTIVE):\n";

$unauthOfficersCount = (int)$pdo->query("
    SELECT COUNT(*) FROM officers 
    WHERE id NOT IN (" . implode(',', $activeAuthorizedIds) . ")
")->fetchColumn();

$unauthActiveOfficersCount = (int)$pdo->query("
    SELECT COUNT(*) FROM officers 
    WHERE is_active = 1 AND id NOT IN (" . implode(',', $activeAuthorizedIds) . ")
")->fetchColumn();

$usersToDeactivateCount = (int)$pdo->query("
    SELECT COUNT(*) FROM users 
    WHERE is_active = 1 AND id NOT IN (" . implode(',', $allUsersToKeepActive) . ")
")->fetchColumn();

echo " - Unauthorized officers to DEACTIVATE (is_active = 0): {$unauthActiveOfficersCount} (out of {$unauthOfficersCount} unverified records)\n";
echo " - Active authorized officers to RETAIN (is_active = 1): " . count($activeAuthorizedIds) . "\n";
echo " - Unauthorized user accounts to DISABLE (is_active = 0): {$usersToDeactivateCount}\n";
echo " - Authorized & protected user accounts to KEEP ACTIVE (is_active = 1): " . count($allUsersToKeepActive) . "\n";

// Check complaints integrity
$historicalComplaintsOnUnauth = (int)$pdo->query("
    SELECT COUNT(*) FROM complaints 
    WHERE assigned_officer_id IS NOT NULL 
      AND assigned_officer_id NOT IN (" . implode(',', $activeAuthorizedIds) . ")
")->fetchColumn();
echo " - Historical complaints assigned to unauthorized officers: {$historicalComplaintsOnUnauth} (PRESERVED 100% - NO REASSIGNMENT)\n";

// -------------------------------------------------------------
// 5. Execution (Only if --apply flag is given)
// -------------------------------------------------------------
if (!$isApply) {
    echo "\n=================================================================\n";
    echo " DRY-RUN COMPLETED! No database changes were made.\n";
    echo " To apply these changes safely, execute:\n";
    echo "   D:\\XAMPP\\php\\php.exe tools/officer_cleanup_manager.php --apply\n";
    echo "=================================================================\n";
    exit(0);
}

echo "\n=================================================================\n";
echo " APPLYING DATABASE CLEANUP...\n";
echo "=================================================================\n";

try {
    $pdo->beginTransaction();

    // Step A: Link the custom unlinked authorized officers
    echo "Step A: Linking authorized officers to their users...\n";
    $linkStmt = $pdo->prepare("UPDATE officers SET user_id = ? WHERE id = ?");
    foreach ($customLinks as $offId => $uId) {
        // First disconnect from any unverified officer if needed
        $pdo->prepare("UPDATE officers SET user_id = NULL WHERE user_id = ? AND id <> ?")->execute([$uId, $offId]);
        $linkStmt->execute([$uId, $offId]);
        echo " - Linked Officer #{$offId} to User #{$uId}\n";
    }

    // Step B: Set active status on authorized officers
    echo "Step B: Activating verified authorized officers...\n";
    $actStmt = $pdo->prepare("UPDATE officers SET is_active = 1 WHERE id IN (" . implode(',', $activeAuthorizedIds) . ")");
    $actStmt->execute();
    echo " - Activated " . count($activeAuthorizedIds) . " authorized officers.\n";

    // Step C: Deactivate duplicate / secondary authorized officers
    if ($duplicateOfficersToDeactivate) {
        $secIds = array_keys($duplicateOfficersToDeactivate);
        $pdo->prepare("UPDATE officers SET is_active = 0 WHERE id IN (" . implode(',', $secIds) . ")")->execute();
        echo " - Deactivated " . count($secIds) . " secondary/duplicate officer records.\n";
    }

    // Step D: Deactivate all unauthorized officers
    echo "Step D: Deactivating unauthorized officers...\n";
    $deactOffStmt = $pdo->prepare("
        UPDATE officers 
        SET is_active = 0 
        WHERE id NOT IN (" . implode(',', $activeAuthorizedIds) . ")
    ");
    $deactOffStmt->execute();
    $deactOffCount = $deactOffStmt->rowCount();
    echo " - Deactivated {$deactOffCount} unauthorized officer records.\n";

    // Step E: Activate authorized users + protected admin users
    echo "Step E: Activating authorized & protected users...\n";
    $actUserStmt = $pdo->prepare("
        UPDATE users 
        SET is_active = 1 
        WHERE id IN (" . implode(',', $allUsersToKeepActive) . ")
    ");
    $actUserStmt->execute();
    echo " - Ensured " . count($allUsersToKeepActive) . " authorized & protected users are Active.\n";

    // Step F: Deactivate unauthorized user logins
    echo "Step F: Disabling unauthorized user logins...\n";
    $deactUserStmt = $pdo->prepare("
        UPDATE users 
        SET is_active = 0 
        WHERE id NOT IN (" . implode(',', $allUsersToKeepActive) . ")
    ");
    $deactUserStmt->execute();
    $deactUserCount = $deactUserStmt->rowCount();
    echo " - Disabled {$deactUserCount} unauthorized user logins.\n";

    $pdo->commit();

    echo "\nSUCCESS! Transaction committed successfully.\n";

} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    echo "\nERROR during cleanup: " . $e->getMessage() . "\n";
    exit(1);
}

// -------------------------------------------------------------
// 6. Post-Cleanup Verification & Reporting
// -------------------------------------------------------------
echo "\n=================================================================\n";
echo " POST-CLEANUP VERIFICATION\n";
echo "=================================================================\n";

$newActiveOfficers = (int)$pdo->query("SELECT COUNT(*) FROM officers WHERE is_active = 1")->fetchColumn();
$newTotalOfficers = (int)$pdo->query("SELECT COUNT(*) FROM officers")->fetchColumn();
$newActiveUsers = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE is_active = 1")->fetchColumn();
$newTotalUsers = (int)$pdo->query("SELECT COUNT(*) FROM users")->fetchColumn();

$newActiveFieldOfficers = (int)$pdo->query("
    SELECT COUNT(*) FROM users WHERE is_active = 1 AND role IN ('Field Officer', 'Officer')
")->fetchColumn();
$newActiveAdmins = (int)$pdo->query("
    SELECT COUNT(*) FROM users WHERE is_active = 1 AND role IN ('Super Admin', 'Admin', 'Commissioner')
")->fetchColumn();

echo "Final State:\n";
echo " - Total Officers in DB (preserved): {$newTotalOfficers}\n";
echo " - ACTIVE Officers (Authorized roster only): {$newActiveOfficers}\n";
echo " - Total Users in DB (preserved): {$newTotalUsers}\n";
echo " - ACTIVE Users: {$newActiveUsers} (Admins: {$newActiveAdmins}, Field Officers: {$newActiveFieldOfficers})\n";
echo " - Complaints Table Integrity: " . $pdo->query("SELECT COUNT(*) FROM complaints")->fetchColumn() . " complaints intact.\n";
echo " - Escalation Table Integrity: " . $pdo->query("SELECT COUNT(*) FROM escalation_officer_levels")->fetchColumn() . " rules intact.\n";
