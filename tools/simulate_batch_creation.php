<?php
require_once __DIR__ . '/../includes/bootstrap.php';

$pdo = db();

echo "--- Simulating Create Next 100 Officer Logins (Dry Run) ---\n";

// 1. Get all phones with duplicates in officers table
$dupePhones = $pdo->query(
    "SELECT mobile_no, COUNT(*) as cnt 
     FROM officers 
     WHERE is_active = 1 AND mobile_no IS NOT NULL AND mobile_no <> ''
     GROUP BY mobile_no HAVING COUNT(*) > 1"
)->fetchAll(PDO::FETCH_KEY_PAIR);

// 2. Get existing mobiles in users table
$existingPhones = $pdo->query(
    "SELECT mobile_no FROM users WHERE mobile_no IS NOT NULL AND mobile_no <> ''"
)->fetchAll(PDO::FETCH_COLUMN);
$claimedPhones = array_fill_keys(array_map('normalize_mobile', $existingPhones), true);

echo "Found " . count($dupePhones) . " duplicate numbers in officers.\n";
echo "Found " . count($claimedPhones) . " already claimed numbers in users.\n";

// 3. Find unlinked active officers
$stmt = $pdo->query("
    SELECT o.id, o.officer_name, o.designation, o.mobile_no, o.email, dm.department_id
    FROM officers o
    LEFT JOIN officer_department_map dm ON dm.officer_id = o.id
    WHERE o.is_active = 1 AND o.user_id IS NULL
    ORDER BY o.id ASC
");
$officers = $stmt->fetchAll(PDO::FETCH_ASSOC);

$eligibleToCreate = [];
$alreadyRegisteredToLink = [];
$skipped = [];

foreach ($officers as $row) {
    if (count($eligibleToCreate) >= 100) {
        break;
    }

    $rawMobile = (string)$row['mobile_no'];
    $cleanMobile = normalize_mobile($rawMobile);

    // Validate 10-digit mobile
    if (!preg_match('/^[6-9][0-9]{9}$/D', $cleanMobile)) {
        $skipped[] = ['id' => $row['id'], 'name' => $row['officer_name'], 'reason' => "Invalid mobile '{$rawMobile}'"];
        continue;
    }

    // Skip duplicate phones in officers
    if (isset($dupePhones[$cleanMobile])) {
        $skipped[] = ['id' => $row['id'], 'name' => $row['officer_name'], 'reason' => "Duplicate mobile {$cleanMobile} in officers directory"];
        continue;
    }

    // Check if already claimed in users
    if (isset($claimedPhones[$cleanMobile])) {
        // If user already exists with this mobile, we can link them!
        $alreadyRegisteredToLink[] = ['id' => $row['id'], 'name' => $row['officer_name'], 'mobile' => $cleanMobile];
        continue;
    }

    $claimedPhones[$cleanMobile] = true;
    $eligibleToCreate[] = [
        'officer_id' => $row['id'],
        'name' => $row['officer_name'],
        'designation' => $row['designation'],
        'mobile' => $cleanMobile,
        'email' => filter_var((string)$row['email'], FILTER_VALIDATE_EMAIL) ? strtolower((string)$row['email']) : null,
        'dept_id' => $row['department_id'] ? (int)$row['department_id'] : null,
    ];
}

echo "Eligible officers to create in this batch: " . count($eligibleToCreate) . "\n";
echo "Officers with existing users to link: " . count($alreadyRegisteredToLink) . "\n";
echo "Skipped officers in this sample: " . count($skipped) . "\n\n";

echo "First 10 of the batch:\n";
foreach (array_slice($eligibleToCreate, 0, 10) as $e) {
    echo "  Officer #{$e['officer_id']}: {$e['name']} ({$e['designation']}) | Mobile: {$e['mobile']} | Dept ID: " . ($e['dept_id'] ?: 'None') . "\n";
}
