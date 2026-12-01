<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/complaint-routing-engine.php';

$pdo = db();
$engine = new ComplaintRoutingEngine($pdo);

// Find all open complaints assigned to confirmed non-officers (88882 Srinidhi, 46843 Iccc Iccc, 67778 Ragav, 109335 Vapt Tester)
$invalidIds = [88882, 46843, 67778, 109335];
$inClause = implode(',', $invalidIds);

$sql = "SELECT c.*, d.department_name, cc.category_name, o.officer_name as prev_officer_name, o.designation as prev_designation 
FROM complaints c 
JOIN departments d ON d.id = c.department_id 
JOIN complaint_categories cc ON cc.id = c.category_id 
LEFT JOIN officers o ON o.id = c.assigned_officer_id 
WHERE c.assigned_officer_id IN ($inClause) 
  AND c.status NOT IN ('Resolved','Closed','Rejected') 
  AND c.is_deleted = 0 
ORDER BY c.id ASC";

$complaints = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
echo "Total open complaints assigned to invalid profiles: " . count($complaints) . "\n";

$plan = [];
$deptBreakdown = [];
$unresolved = [];

foreach ($complaints as $c) {
    $p = $engine->proposeReassignmentForOpenComplaint($c);
    $prevOfficer = "{$c['prev_officer_name']} (#{$c['assigned_officer_id']})";
    $dept = $c['department_name'];
    $deptBreakdown[$dept] = ($deptBreakdown[$dept] ?? 0) + 1;
    
    if ($p) {
        // Fetch proposed officer details
        $propO = $pdo->query("SELECT officer_name, designation FROM officers WHERE id = " . (int)$p['proposed_officer_id'])->fetch(PDO::FETCH_ASSOC);
        $plan[] = [
            'complaint_id' => $c['id'],
            'reference_no' => $c['reference_no'],
            'department' => $c['department_name'],
            'category' => $c['category_name'],
            'zone' => $c['zone_id'],
            'ward' => $c['ward_id'],
            'status' => $c['status'],
            'previous_officer' => $prevOfficer,
            'proposed_officer_id' => $p['proposed_officer_id'],
            'proposed_officer_name' => $propO['officer_name'] ?? 'Unknown',
            'proposed_designation' => $propO['designation'] ?? 'Unknown',
            'proposed_stage' => 1,
            'reason' => $p['reassignment_reason'],
            'source' => $p['evidence_source'],
        ];
    } else {
        $unresolved[] = [
            'reference_no' => $c['reference_no'],
            'dept' => $c['department_name'],
            'cat' => $c['category_name'],
            'ward' => $c['ward_id']
        ];
    }
}

echo "Successfully generated proposed reassignments: " . count($plan) . "\n";
echo "Unresolved (requiring admin manual allocation): " . count($unresolved) . "\n";
echo "\nDepartment breakdown:\n";
print_r($deptBreakdown);

// Print summary by proposed officer
$officerWorkload = [];
foreach ($plan as $item) {
    $key = "{$item['proposed_officer_name']} ({$item['proposed_designation']})";
    $officerWorkload[$key] = ($officerWorkload[$key] ?? 0) + 1;
}
arsort($officerWorkload);
echo "\nProposed Officer Workload Distribution (Top 15):\n";
print_r(array_slice($officerWorkload, 0, 15, true));

echo "\nSample dry-run records (first 10):\n";
print_r(array_slice($plan, 0, 10));
