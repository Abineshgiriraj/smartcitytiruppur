<?php
$pdo = new PDO('mysql:host=localhost;dbname=smartcitytiruppur;charset=utf8mb4', 'root', '');

echo "====================================================\n";
echo "1. COMPLAINTS TOTAL AND BREAKDOWN BY STATUS\n";
echo "====================================================\n";
$totalComplaints = $pdo->query("SELECT COUNT(*) FROM complaints WHERE is_deleted = 0")->fetchColumn();
echo "Total complaints (is_deleted = 0): $totalComplaints\n\n";

$byStatus = $pdo->query("SELECT status, COUNT(*) as cnt FROM complaints WHERE is_deleted = 0 GROUP BY status")->fetchAll(PDO::FETCH_ASSOC);
foreach ($byStatus as $s) {
    echo "Status: {$s['status']} -> {$s['cnt']}\n";
}

echo "\n====================================================\n";
echo "2. ASSIGNED VS UNASSIGNED COMPLAINTS\n";
echo "====================================================\n";
$assignedCount = $pdo->query("SELECT COUNT(*) FROM complaints WHERE is_deleted = 0 AND assigned_officer_id IS NOT NULL")->fetchColumn();
$unassignedCount = $pdo->query("SELECT COUNT(*) FROM complaints WHERE is_deleted = 0 AND assigned_officer_id IS NULL")->fetchColumn();
echo "Assigned (assigned_officer_id IS NOT NULL): $assignedCount\n";
echo "Unassigned (assigned_officer_id IS NULL): $unassignedCount\n";

echo "\n====================================================\n";
echo "3. ASSIGNED OFFICER ID BREAKDOWN (ACTIVE / INACTIVE / MISSING)\n";
echo "====================================================\n";
$officerStatus = $pdo->query("
    SELECT 
        CASE 
            WHEN c.assigned_officer_id IS NULL THEN 'Unassigned'
            WHEN o.id IS NULL THEN 'Missing Officer Record'
            WHEN o.is_active = 1 THEN 'Active Officer'
            ELSE 'Inactive Officer'
        END as officer_state,
        COUNT(*) as cnt
    FROM complaints c
    LEFT JOIN officers o ON o.id = c.assigned_officer_id
    WHERE c.is_deleted = 0
    GROUP BY officer_state
")->fetchAll(PDO::FETCH_ASSOC);

foreach ($officerStatus as $os) {
    echo "{$os['officer_state']}: {$os['cnt']}\n";
}

echo "\n====================================================\n";
echo "4. ACTIVE OFFICERS WITH COMPLAINTS\n";
echo "====================================================\n";
$activeOfficersWithComplaints = $pdo->query("
    SELECT o.id, o.officer_name, o.designation, o.is_active, COUNT(c.id) as complaint_count
    FROM officers o
    JOIN complaints c ON c.assigned_officer_id = o.id AND c.is_deleted = 0
    WHERE o.is_active = 1
    GROUP BY o.id, o.officer_name, o.designation, o.is_active
    ORDER BY complaint_count DESC
    LIMIT 20
")->fetchAll(PDO::FETCH_ASSOC);

foreach ($activeOfficersWithComplaints as $aoc) {
    echo "Officer #{$aoc['id']} ({$aoc['officer_name']} - {$aoc['designation']}): {$aoc['complaint_count']} complaints\n";
}

echo "\n====================================================\n";
echo "5. INACTIVE OFFICERS WITH COMPLAINTS (TOP 10)\n";
echo "====================================================\n";
$inactiveOfficersWithComplaints = $pdo->query("
    SELECT o.id, o.officer_name, o.designation, o.is_active, COUNT(c.id) as complaint_count
    FROM officers o
    JOIN complaints c ON c.assigned_officer_id = o.id AND c.is_deleted = 0
    WHERE o.is_active = 0
    GROUP BY o.id, o.officer_name, o.designation, o.is_active
    ORDER BY complaint_count DESC
    LIMIT 10
")->fetchAll(PDO::FETCH_ASSOC);

foreach ($inactiveOfficersWithComplaints as $ioc) {
    echo "Officer #{$ioc['id']} ({$ioc['officer_name']} - {$ioc['designation']}): {$ioc['complaint_count']} complaints\n";
}

echo "\n====================================================\n";
echo "6. OFFICERS TABLE SUMMARY\n";
echo "====================================================\n";
$totalOfficers = $pdo->query("SELECT COUNT(*) FROM officers")->fetchColumn();
$activeOfficers = $pdo->query("SELECT COUNT(*) FROM officers WHERE is_active = 1")->fetchColumn();
$inactiveOfficers = $pdo->query("SELECT COUNT(*) FROM officers WHERE is_active = 0")->fetchColumn();
$officersWithUser = $pdo->query("SELECT COUNT(*) FROM officers WHERE user_id IS NOT NULL")->fetchColumn();
$activeOfficersWithUser = $pdo->query("SELECT COUNT(*) FROM officers WHERE is_active = 1 AND user_id IS NOT NULL")->fetchColumn();
echo "Total Officers: $totalOfficers\n";
echo "Active Officers: $activeOfficers\n";
echo "Inactive Officers: $inactiveOfficers\n";
echo "Officers with user_id: $officersWithUser\n";
echo "Active Officers with user_id: $activeOfficersWithUser\n";

echo "\n====================================================\n";
echo "7. COMPLAINT_ASSIGNMENTS TABLE SUMMARY\n";
echo "====================================================\n";
$totalAssignments = $pdo->query("SELECT COUNT(*) FROM complaint_assignments")->fetchColumn();
$currentAssignments = $pdo->query("SELECT COUNT(*) FROM complaint_assignments WHERE is_current = 1")->fetchColumn();
$uniqueComplaintsAssigned = $pdo->query("SELECT COUNT(DISTINCT complaint_id) FROM complaint_assignments")->fetchColumn();
echo "Total rows in complaint_assignments: $totalAssignments\n";
echo "Rows with is_current = 1: $currentAssignments\n";
echo "Unique complaints in complaint_assignments: $uniqueComplaintsAssigned\n";

echo "\n====================================================\n";
echo "8. COMPLAINT_ESCALATIONS TABLE SUMMARY\n";
echo "====================================================\n";
$totalEscalations = $pdo->query("SELECT COUNT(*) FROM complaint_escalations")->fetchColumn();
$uniqueComplaintsEscalated = $pdo->query("SELECT COUNT(DISTINCT complaint_id) FROM complaint_escalations")->fetchColumn();
echo "Total rows in complaint_escalations: $totalEscalations\n";
echo "Unique complaints in complaint_escalations: $uniqueComplaintsEscalated\n";
