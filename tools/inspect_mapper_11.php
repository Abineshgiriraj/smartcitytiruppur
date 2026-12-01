<?php
require __DIR__ . '/../includes/bootstrap.php';
$pdo = db();

echo "=== USER DESIGNATION MAPPER 11 ===\n";
$m11 = $pdo->query("SELECT * FROM raw_userdesignationmapper WHERE UserDesignationMapperID = 11")->fetch(PDO::FETCH_ASSOC);
print_r($m11);

if ($m11) {
    $uId = $m11['UserMasterID'];
    $dId = $m11['DesignationMasterID'];
    $user = $pdo->query("SELECT * FROM raw_usermaster WHERE UserMasterID = $uId")->fetch(PDO::FETCH_ASSOC);
    $desig = $pdo->query("SELECT * FROM raw_designationmaster WHERE DesignationMasterID = $dId")->fetch(PDO::FETCH_ASSOC);
    echo "User:\n"; print_r($user);
    echo "Designation:\n"; print_r($desig);

    // Check if this matches any officer in officers table
    $officerMatch = $pdo->query("SELECT * FROM officers WHERE officer_name LIKE '%" . addslashes($user['UserName']) . "%' OR mobile_no LIKE '%" . addslashes($user['MobileNo'] ?? '') . "%'")->fetchAll(PDO::FETCH_ASSOC);
    echo "Matching officer in officers table:\n"; print_r($officerMatch);
}
