<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/officer-authority.php';
require_once __DIR__ . '/../includes/pdf-escalation-policy.php';

$pdo = db();

$invalidIds = [88882, 46843, 67778, 109335];
$inClause = implode(',', $invalidIds);

$sql = "SELECT c.*, d.department_name, cc.category_name, z.zone_no, w.ward_no, 
               o.officer_name as prev_officer_name, o.designation as prev_designation 
FROM complaints c 
JOIN departments d ON d.id = c.department_id 
JOIN complaint_categories cc ON cc.id = c.category_id 
JOIN zones z ON z.id = c.zone_id 
JOIN wards w ON w.id = c.ward_id 
LEFT JOIN officers o ON o.id = c.assigned_officer_id 
WHERE c.assigned_officer_id IN ($inClause) 
  AND c.status NOT IN ('Resolved','Closed','Rejected') 
  AND c.is_deleted = 0 
ORDER BY c.id ASC";

$complaints = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);

// Load current open workload of all active officers
$simulatedRunningLoad = $pdo->query("SELECT assigned_officer_id, COUNT(*) as cnt FROM complaints WHERE status NOT IN ('Resolved','Closed','Rejected') AND is_deleted=0 GROUP BY assigned_officer_id")->fetchAll(PDO::FETCH_KEY_PAIR);

$reassignments = [];
$unresolved = [];

foreach ($complaints as $c) {
    $cid = (int)$c['id'];
    $ref = $c['reference_no'];
    $deptId = (int)$c['department_id'];
    $catId = (int)$c['category_id'];
    $wardId = (int)$c['ward_id'];
    $zoneId = (int)$c['zone_id'];
    
    // Check raw lifecycle for a verified active municipal officer
    $lc = $pdo->query("SELECT udm.UserMasterID as id, o.officer_name, o.designation, o.is_active 
        FROM raw_complaintlifecycle rcl 
        JOIN raw_userdesignationmapper udm ON udm.UserDesignationMapperID = rcl.UserDesignationMapperID 
        LEFT JOIN officers o ON o.id = udm.UserMasterID 
        WHERE rcl.ComplaintID = $cid AND o.is_active=1 AND udm.UserMasterID NOT IN ($inClause) 
        ORDER BY rcl.StatusDate DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    
    $proposed = null;
    $source = '';
    
    if ($lc && !empty($lc['id']) && officer_stage_authorized($pdo, $catId, 1, (int)$lc['id'], $deptId, $wardId)) {
        $proposed = $lc;
        $source = 'raw_lifecycle';
    } else {
        $candidates = pdf_routing_candidates($pdo, $catId, 1, $deptId, $wardId);
        // Exclude invalid non-officer accounts
        $candidates = array_values(array_filter($candidates, fn($p) => !in_array((int)$p['id'], $invalidIds, true)));
        
        if ($candidates) {
            $rank = min(array_map(fn($cand) => (int)$cand['ward_rank'], $candidates));
            $bestCand = null;
            $minLoad = PHP_INT_MAX;
            foreach ($candidates as $cand) {
                if ((int)$cand['ward_rank'] !== $rank) continue;
                $oid = (int)$cand['id'];
                $currLoad = $simulatedRunningLoad[$oid] ?? 0;
                if ($bestCand === null || $currLoad < $minLoad || ($currLoad === $minLoad && $oid < (int)$bestCand['id'])) {
                    $bestCand = $cand;
                    $minLoad = $currLoad;
                }
            }
            $proposed = $bestCand;
            $source = 'pdf_policy_ward';
        }
    }
    
    if ($proposed) {
        $propId = (int)$proposed['id'];
        $simulatedRunningLoad[$propId] = ($simulatedRunningLoad[$propId] ?? 0) + 1;
        $reassignments[] = [
            'id' => $cid,
            'ref' => $ref,
            'dept' => $c['department_name'],
            'cat' => $c['category_name'],
            'zone_no' => $c['zone_no'],
            'ward_no' => $c['ward_no'],
            'ward_id' => $wardId,
            'prev_officer' => "{$c['prev_officer_name']} (#{$c['assigned_officer_id']})",
            'prop_officer_id' => $propId,
            'prop_officer_name' => $proposed['officer_name'],
            'prop_designation' => $proposed['designation'],
            'source' => $source
        ];
    } else {
        $unresolved[] = $c;
    }
}

echo "Total Complaints Processed: " . count($complaints) . "\n";
echo "Allocated: " . count($reassignments) . "\n";
echo "Unresolved: " . count($unresolved) . "\n";

$distribution = [];
foreach ($reassignments as $r) {
    $key = "{$r['prop_officer_name']} ({$r['prop_designation']}, #{$r['prop_officer_id']})";
    $distribution[$key] = ($distribution[$key] ?? 0) + 1;
}
arsort($distribution);
echo "\n=== Workload Distribution with Dynamic Reassignment Balancing (Top 15) ===\n";
$top15 = array_slice($distribution, 0, 15, true);
foreach ($top15 as $k => $cnt) {
    echo "  $k: $cnt complaints\n";
}

echo "\n=== Verification of the 9 specific user-reported complaints ===\n";
$sampleRefs = ['46630', '46629', '46628', '46627', '46626', '46625', '46624', '46623', '46622'];
foreach ($reassignments as $r) {
    if (in_array($r['ref'], $sampleRefs, true)) {
        echo "Ref: {$r['ref']} | Dept: {$r['dept']} | Cat: {$r['cat']} | Zone {$r['zone_no']} · Ward {$r['ward_no']} | Proposed: {$r['prop_officer_name']} ({$r['prop_designation']}, #{$r['prop_officer_id']}) | Source: {$r['source']}\n";
    }
}
