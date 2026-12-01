<?php
require_once __DIR__ . '/../includes/bootstrap.php';

$pdo = db();

echo "--- Officers Overview ---\n";
$totalOfficers = (int)$pdo->query("SELECT COUNT(*) FROM officers")->fetchColumn();
$activeOfficers = (int)$pdo->query("SELECT COUNT(*) FROM officers WHERE is_active=1")->fetchColumn();
$linkedOfficers = (int)$pdo->query("SELECT COUNT(*) FROM officers WHERE is_active=1 AND user_id IS NOT NULL")->fetchColumn();
$unlinkedOfficers = (int)$pdo->query("SELECT COUNT(*) FROM officers WHERE is_active=1 AND user_id IS NULL")->fetchColumn();

echo "Total officers: {$totalOfficers}\n";
echo "Active officers: {$activeOfficers}\n";
echo "Linked active officers: {$linkedOfficers}\n";
echo "Unlinked active officers: {$unlinkedOfficers}\n\n";

// Check valid mobiles
$validMobileSql = "SELECT COUNT(*) FROM officers WHERE is_active=1 AND user_id IS NULL AND mobile_no REGEXP '^[6-9][0-9]{9}$'";
$validMobileCount = (int)$pdo->query($validMobileSql)->fetchColumn();
echo "Unlinked active officers with valid 10-digit Indian mobile: {$validMobileCount}\n";

// Check duplicates in officers mobile
$dupeSql = "
    SELECT mobile_no, COUNT(*) as cnt, GROUP_CONCAT(id) as ids, GROUP_CONCAT(officer_name) as names
    FROM officers
    WHERE is_active=1 AND mobile_no IS NOT NULL AND mobile_no <> ''
    GROUP BY mobile_no HAVING COUNT(*) > 1
";
$dupes = $pdo->query($dupeSql)->fetchAll(PDO::FETCH_ASSOC);
echo "Duplicate active mobile numbers in officers: " . count($dupes) . "\n";
foreach (array_slice($dupes, 0, 10) as $d) {
    echo "  Mobile: {$d['mobile_no']} (Count: {$d['cnt']}) - IDs: {$d['ids']} - Names: {$d['names']}\n";
}

// Check existing user mobiles
$userPhones = $pdo->query("SELECT mobile_no FROM users WHERE mobile_no IS NOT NULL AND mobile_no <> ''")->fetchAll(PDO::FETCH_COLUMN);
echo "\nMobiles already registered in users table: " . count($userPhones) . " (" . implode(', ', $userPhones) . ")\n";

// First 10 eligible officers for batch creation
$eligibleStmt = $pdo->query("
    SELECT o.id, o.officer_name, o.designation, o.mobile_no, dm.department_id, d.department_name
    FROM officers o
    LEFT JOIN officer_department_map dm ON dm.officer_id = o.id
    LEFT JOIN departments d ON d.id = dm.department_id
    WHERE o.is_active=1 AND o.user_id IS NULL
      AND o.mobile_no REGEXP '^[6-9][0-9]{9}$'
      AND o.mobile_no NOT IN (
          SELECT mobile_no FROM officers WHERE is_active=1 GROUP BY mobile_no HAVING COUNT(*) > 1
      )
      AND o.mobile_no NOT IN (
          SELECT mobile_no FROM users WHERE mobile_no IS NOT NULL AND mobile_no <> ''
      )
    ORDER BY o.id
    LIMIT 10
");
echo "\nFirst 10 eligible officers for next batch:\n";
foreach ($eligibleStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
    echo "ID: #{$row['id']} | {$row['officer_name']} ({$row['designation']}) | Mobile: {$row['mobile_no']} | Dept: {$row['department_name']} (ID: {$row['department_id']})\n";
}
