<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/bootstrap.php';

$pdo = db();

// Target officers to link
$targetOfficers = [
    [
        'id' => 38,
        'name' => 'Mr. GOKULANATHAN G',
        'email' => 'gokulanathan@smartcitytiruppur.gov.in',
        'mobile' => '6385086294',
        'dept_id' => 7, // Public Health
    ],
    [
        'id' => 35,
        'name' => 'Mr. ARAVIND V',
        'email' => 'aravind@smartcitytiruppur.gov.in',
        'mobile' => '9944948838',
        'dept_id' => 7, // Public Health
    ],
    [
        'id' => 16,
        'name' => 'Mr. ARUMUGAM K',
        'email' => 'arumugam@smartcitytiruppur.gov.in',
        'mobile' => '9092244644',
        'dept_id' => 3, // Engineering - Street Light
    ],
    [
        'id' => 37,
        'name' => 'Mr. RADHAKRISHNAN',
        'email' => 'radhakrishnan@smartcitytiruppur.gov.in',
        'mobile' => '9047786388',
        'dept_id' => 7, // Public Health
    ],
];

$defaultPassword = password_hash('Officer@123', PASSWORD_DEFAULT);

echo "Starting officer user seeding & linking...\n";

foreach ($targetOfficers as $to) {
    // Check if officer exists
    $officerStmt = $pdo->prepare('SELECT id, officer_name, mobile_no, email, user_id FROM officers WHERE id = ?');
    $officerStmt->execute([$to['id']]);
    $officer = $officerStmt->fetch();

    if (!$officer) {
        echo "Officer ID {$to['id']} not found.\n";
        continue;
    }

    // Check if user already exists with this email or mobile
    $userStmt = $pdo->prepare('SELECT id, email, mobile_no, role FROM users WHERE email = ? OR mobile_no = ? LIMIT 1');
    $userStmt->execute([$to['email'], $to['mobile']]);
    $user = $userStmt->fetch();

    $userId = 0;
    if ($user) {
        $userId = (int)$user['id'];
        echo "User already exists for {$to['name']} (User ID {$userId}). Updating role and password...\n";
        $pdo->prepare('UPDATE users SET role = "Field Officer", is_active = 1, department_id = ?, password_hash = ? WHERE id = ?')
            ->execute([$to['dept_id'], $defaultPassword, $userId]);
    } else {
        echo "Creating new user for {$to['name']} ({$to['email']})...\n";
        $insertStmt = $pdo->prepare('
            INSERT INTO users (full_name, email, mobile_no, password_hash, role, department_id, is_active, created_at, updated_at)
            VALUES (?, ?, ?, ?, "Field Officer", ?, 1, NOW(), NOW())
        ');
        $insertStmt->execute([
            $to['name'],
            $to['email'],
            $to['mobile'],
            $defaultPassword,
            $to['dept_id']
        ]);
        $userId = (int)$pdo->lastInsertId();
        echo "Created User ID {$userId}.\n";
    }

    // Link officer.user_id = users.id and sync email/mobile
    $updateOfficer = $pdo->prepare('UPDATE officers SET user_id = ?, email = ?, mobile_no = ? WHERE id = ?');
    $updateOfficer->execute([$userId, $to['email'], $to['mobile'], $to['id']]);
    echo "Linked Officer #{$to['id']} ({$to['name']}) -> User #{$userId}.\n";
}

echo "Done seeding officer users.\n";
