<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/officer-authority.php';
require_once __DIR__ . '/../includes/functions.php';

$pdo = db();
$stmt = $pdo->query("SELECT id, reference_no, department_id, category_id, ward_id, zone_id, status, assigned_officer_id FROM complaints WHERE reference_no LIKE 'TCMC-2026-%' ORDER BY id ASC");
$rows = $stmt->fetchAll();

echo "Processing TCMC-2026 complaints:\n";
foreach ($rows as $r) {
    if (empty($r['assigned_officer_id']) || $r['status'] === 'Registered') {
        $assigned = assign_officer_for_complaint(
            (int)$r['id'],
            (int)$r['department_id'],
            (int)$r['category_id'],
            !empty($r['ward_id']) ? (int)$r['ward_id'] : null,
            !empty($r['zone_id']) ? (int)$r['zone_id'] : null
        );
        echo "Complaint {$r['reference_no']} (ID {$r['id']}): Allocated to Officer #{$assigned}\n";
    } else {
        echo "Complaint {$r['reference_no']} (ID {$r['id']}): Already assigned to Officer #{$r['assigned_officer_id']}\n";
    }
}
