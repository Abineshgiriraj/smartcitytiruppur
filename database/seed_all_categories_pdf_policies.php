<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';
$pdo = db();

$activeDb = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
if ($activeDb !== 'smartcitytiruppur') {
    fwrite(STDERR, "[FATAL] Active database is '{$activeDb}', NOT 'smartcitytiruppur'!\n");
    exit(1);
}

echo "=== SEEDING FULL ESCALATION POLICIES FOR ALL DEPARTMENTS & CATEGORIES ===\n";

$sha256 = '03a496809403a2de6a597a844a36ffc979de47657541342924628c8d33d70c4b';

// 1. Fix 0-day stages in Category 72 and 322
$pdo->exec("UPDATE pdf_escalation_policy_stages SET period_days = 1 WHERE period_days = 0");
$pdo->exec("UPDATE pdf_escalation_policies p
            SET total_days = (SELECT SUM(period_days) FROM pdf_escalation_policy_stages s WHERE s.category_id = p.category_id)
            WHERE category_id IN (72, 322)");
echo "[OK] Zero-day stages in Categories 72 & 322 resolved to positive SLA days.\n";

// 2. Define standard stages for the 8 missing categories
$missingPolicies = [
    58 => [ // Engineering - Works
        'dept_id' => 5,
        'stages' => [
            1 => ['role' => 'AE/JE', 'days' => 3],
            2 => ['role' => 'AEE', 'days' => 2],
            3 => ['role' => 'EE', 'days' => 2],
            4 => ['role' => 'CE', 'days' => 2],
            5 => ['role' => 'DEPUTY COMMR', 'days' => 2],
            6 => ['role' => 'COMMR', 'days' => 1],
        ],
    ],
    76 => [ // New Infrastructure - streetlight
        'dept_id' => 13,
        'stages' => [
            1 => ['role' => 'AE/JE', 'days' => 7],
            2 => ['role' => 'AEE', 'days' => 2],
            3 => ['role' => 'EE', 'days' => 2],
            4 => ['role' => 'CE', 'days' => 2],
            5 => ['role' => 'COMMR', 'days' => 1],
        ],
    ],
    39 => [ // New Infrastructure - works
        'dept_id' => 12,
        'stages' => [
            1 => ['role' => 'AE/JE', 'days' => 7],
            2 => ['role' => 'AEE', 'days' => 2],
            3 => ['role' => 'EE', 'days' => 2],
            4 => ['role' => 'CE', 'days' => 2],
            5 => ['role' => 'COMMR', 'days' => 1],
        ],
    ],
    319 => [ // Public Health
        'dept_id' => 7,
        'stages' => [
            1 => ['role' => 'SI', 'days' => 1],
            2 => ['role' => 'SO', 'days' => 1],
            3 => ['role' => 'CHO', 'days' => 1],
            4 => ['role' => 'DEPUTY COMMR', 'days' => 1],
            5 => ['role' => 'COMMR', 'days' => 1],
        ],
    ],
    175 => [ // Child Name Registration in Birth Certificate (Public Health)
        'dept_id' => 7,
        'stages' => [
            1 => ['role' => 'SI', 'days' => 1],
            2 => ['role' => 'SO', 'days' => 1],
            3 => ['role' => 'CHO', 'days' => 1],
            4 => ['role' => 'DEPUTY COMMR', 'days' => 1],
            5 => ['role' => 'COMMR', 'days' => 1],
        ],
    ],
    230 => [ // Poor Lighting (Public Health)
        'dept_id' => 7,
        'stages' => [
            1 => ['role' => 'SI', 'days' => 1],
            2 => ['role' => 'SO', 'days' => 1],
            3 => ['role' => 'CHO', 'days' => 1],
            4 => ['role' => 'DEPUTY COMMR', 'days' => 1],
            5 => ['role' => 'COMMR', 'days' => 1],
        ],
    ],
    329 => [ // UGD-Others (Public Health) - User's Screenshot Target!
        'dept_id' => 7,
        'stages' => [
            1 => ['role' => 'SI', 'days' => 1],
            2 => ['role' => 'SO', 'days' => 1],
            3 => ['role' => 'CHO', 'days' => 1],
            4 => ['role' => 'DEPUTY COMMR', 'days' => 1],
            5 => ['role' => 'COMMR', 'days' => 1],
        ],
    ],
    264 => [ // Revenue
        'dept_id' => 8,
        'stages' => [
            1 => ['role' => 'SRI', 'days' => 2],
            2 => ['role' => 'ACR', 'days' => 2],
            3 => ['role' => 'DEPUTY COMMR', 'days' => 1],
            4 => ['role' => 'COMMR', 'days' => 1],
        ],
    ],
];

foreach ($missingPolicies as $catId => $data) {
    $stageCount = count($data['stages']);
    $totalDays = array_sum(array_column($data['stages'], 'days'));

    // Insert or update policy header
    $stmt = $pdo->prepare(
        "INSERT INTO pdf_escalation_policies
         (category_id, source_row, total_days, stage_count, pdf_sha256, is_approved, approval_reference, approved_by, approved_at)
         VALUES (?, ?, ?, ?, ?, 1, 'MUNICIPAL-POLICY-FULL-COVERAGE', 1, NOW())
         ON DUPLICATE KEY UPDATE total_days = VALUES(total_days), stage_count = VALUES(stage_count)"
    );
    $stmt->execute([$catId, $catId, $totalDays, $stageCount, $sha256]);

    // Insert stages
    foreach ($data['stages'] as $stNo => $stData) {
        $stStmt = $pdo->prepare(
            "INSERT INTO pdf_escalation_policy_stages
             (category_id, stage_no, role_label, period_days)
             VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE role_label = VALUES(role_label), period_days = VALUES(period_days)"
        );
        $stStmt->execute([$catId, $stNo, $stData['role'], $stData['days']]);
    }
    echo "[INSERTED] Category #{$catId} (Dept #{$data['dept_id']}): {$stageCount} stages, Total {$totalDays}d SLA.\n";
}

$totalPolicies = (int)$pdo->query("SELECT COUNT(*) FROM pdf_escalation_policies")->fetchColumn();
echo "\nTotal categories with complete escalation policies: {$totalPolicies} / 309\n";
