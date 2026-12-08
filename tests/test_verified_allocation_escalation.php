<?php
declare(strict_types=1);

/**
 * Isolated Automated Test Suite for Verified Allocation & 1-6 Level PDF Escalation (Phase 1 + Phase 2)
 *
 * All database tests run inside rolled-back transactions OR strictly isolated
 * synthetic TEST-* fixtures cleaned up in finally blocks, leaving existing real
 * complaints, closed records, and historical assignments 100% untouched.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/pdf-escalation-policy.php';
require_once __DIR__ . '/../includes/officer-authority.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../pdf-escalate-complaints.php';
require_once __DIR__ . '/../reconcile-misallocated-complaints.php';
require_once __DIR__ . '/../reconcile-offzone-escalations.php';

$pdo = db();
if (DB_NAME !== 'smartcitytiruppur') {
    fwrite(STDERR, "Refusing test run on unexpected DB: " . DB_NAME . "\n");
    exit(2);
}
$pdo->exec("SET SESSION time_zone = '+05:30'");

$passed = 0;
$failed = 0;

$assert = static function (bool $cond, string $label) use (&$passed, &$failed): void {
    if ($cond) {
        $passed++;
    } else {
        $failed++;
        echo "[FAIL] $label\n";
    }
};

$baselineCounts = [
    'complaints'  => (int)$pdo->query("SELECT COUNT(*) FROM complaints")->fetchColumn(),
    'assignments' => (int)$pdo->query("SELECT COUNT(*) FROM complaint_assignments")->fetchColumn(),
    'escalations' => (int)$pdo->query("SELECT COUNT(*) FROM complaint_escalations")->fetchColumn(),
];

echo "=== 1. STRICT ROLE MATCHING UNIT TESTS ===\n";
$assert(pdf_policy_role_matches('AE(ELECTRICAL)', 'AE(ELECTRICAL)'), 'AE(ELECTRICAL) matches AE(ELECTRICAL)');
$assert(!pdf_policy_role_matches('AE(ELECTRICAL)', 'AE/JE'), 'AE(ELECTRICAL) rejects AE/JE');
$assert(!pdf_policy_role_matches('AE(ELECTRICAL)', 'AE(UGD)'), 'AE(ELECTRICAL) rejects AE(UGD)');
$assert(!pdf_policy_role_matches('AE(UGD)', 'AE/JE'), 'AE(UGD) rejects AE/JE');
$assert(!pdf_policy_role_matches('AE/JE', 'AE(ELECTRICAL)'), 'AE/JE rejects AE(ELECTRICAL)');
$assert(!pdf_policy_role_matches('AE/JE', 'AE(UGD)'), 'AE/JE rejects AE(UGD)');
$assert(!pdf_policy_role_matches('AE/JE', 'AE(TP)'), 'AE/JE rejects AE(TP)');
$assert(!pdf_policy_role_matches('AE/JE', 'AEE'), 'AE/JE rejects AEE');
$assert(pdf_policy_role_matches('AE/JE', 'AE/JE'), 'AE/JE matches AE/JE');
$assert(pdf_policy_role_matches('EE(PLAN)', 'EE(PLAN)'), 'EE(PLAN) matches EE(PLAN)');
$assert(!pdf_policy_role_matches('EE(PLAN)', 'EE'), 'EE(PLAN) rejects generic EE');
$assert(!pdf_policy_role_matches('EE', 'EE(PLAN)'), 'EE rejects EE(PLAN)');
$assert(!pdf_policy_role_matches('EE', 'AEE'), 'EE rejects AEE');
$assert(!pdf_policy_role_matches('AC', 'AC ACCOUNTS'), 'AC rejects AC ACCOUNTS');
$assert(!pdf_policy_role_matches('AC', 'ACR'), 'AC rejects ACR');
$assert(pdf_policy_role_matches('AC ACCOUNTS', 'AC ACCOUNTS'), 'AC ACCOUNTS matches AC ACCOUNTS');
$assert(pdf_policy_role_matches('DEPUTY COMMR', 'DEPUTY COMMR'), 'DEPUTY COMMR matches DEPUTY COMMR');
$assert(!pdf_policy_role_matches('COMMR', 'DEPUTY COMMR'), 'COMMR rejects DEPUTY COMMR');

echo "=== 2. VAPT / TEST / NON-OFFICER & EMPTY-WARD QUARANTINE TESTS ===\n";
foreach ([1, 46843, 67778, 88882, 109335, 109360, 109361, 192886] as $vId) {
    $o = $pdo->query("SELECT officer_name, designation FROM officers WHERE id=$vId")->fetch(PDO::FETCH_ASSOC);
    $assert(
        officer_stage_forbidden_title($o['designation'] ?? '', 1, $vId, $o['officer_name'] ?? null),
        "Forbidden stage 1 for VAPT/test #$vId"
    );
    $assert(!officer_stage_authorized($pdo, 1, 1, $vId, 1, 1), "Denied Dept 1 for VAPT/test #$vId");
    $assert(!officer_stage_authorized($pdo, 294, 4, $vId, 9, 1), "Denied Dept 9 for VAPT/test #$vId");
}
// Unwarded retained legacy field officers must NOT route into Stage 1 or Stage 2 even with home officer_department_map
foreach ([18 => 5, 22 => 5, 109892 => 5, 109894 => 5, 32 => 6, 35 => 7, 109777 => 7, 48 => 8] as $legacyId => $did) {
    $cat = (int)$pdo->query("SELECT id FROM complaint_categories WHERE department_id=$did AND category_name <> '-' AND id NOT IN (57,206,321) LIMIT 1")->fetchColumn();
    $assert(!officer_stage_authorized($pdo, $cat, 1, $legacyId, $did, 1), "Empty-ward legacy officer #$legacyId denied Stage 1 routing");
}

$wardNoToRow = [];
foreach ($pdo->query("SELECT id, zone_id, ward_no FROM wards") as $w) {
    $num = (int)preg_replace('/\D+/', '', $w['ward_no']);
    $wardNoToRow[$num] = ['id' => (int)$w['id'], 'zone_id' => (int)$w['zone_id']];
}

$sampleCats = [
    1           => (int)$pdo->query("SELECT id FROM complaint_categories WHERE department_id=1 LIMIT 1")->fetchColumn(),
    2           => (int)$pdo->query("SELECT id FROM complaint_categories WHERE department_id=2 LIMIT 1")->fetchColumn(),
    3           => (int)$pdo->query("SELECT id FROM complaint_categories WHERE department_id=3 LIMIT 1")->fetchColumn(),
    4           => (int)$pdo->query("SELECT id FROM complaint_categories WHERE department_id=4 LIMIT 1")->fetchColumn(),
    5           => (int)$pdo->query("SELECT id FROM complaint_categories WHERE department_id=5 AND category_name='Maintenance/Repairs Of Roads' LIMIT 1")->fetchColumn(),
    '5_etender' => 57,
    6           => (int)$pdo->query("SELECT id FROM complaint_categories WHERE department_id=6 LIMIT 1")->fetchColumn(),
    7           => (int)$pdo->query("SELECT id FROM complaint_categories WHERE department_id=7 AND id NOT IN (175,206,230,319,329) LIMIT 1")->fetchColumn(),
    '7_msa'     => 206,
    8           => 264,
    '8_ac'      => (int)$pdo->query("SELECT id FROM complaint_categories WHERE department_id=8 AND id<>264 LIMIT 1")->fetchColumn(),
    9           => (int)$pdo->query("SELECT id FROM complaint_categories WHERE department_id=9 LIMIT 1")->fetchColumn(),
    10          => (int)$pdo->query("SELECT id FROM complaint_categories WHERE department_id=10 LIMIT 1")->fetchColumn(),
    11          => (int)$pdo->query("SELECT id FROM complaint_categories WHERE department_id=11 LIMIT 1")->fetchColumn(),
    '12_road'   => (int)$pdo->query("SELECT id FROM complaint_categories WHERE department_id=12 AND id NOT IN (39,321,325,326) LIMIT 1")->fetchColumn(),
    '12_ugd'    => 321,
    13          => 322,
    14          => (int)$pdo->query("SELECT id FROM complaint_categories WHERE department_id=14 LIMIT 1")->fetchColumn(),
];

echo "=== 3. ALL 60 WARDS & ALL 14 DEPARTMENTS ALLOCATION TESTS (ROLLED-BACK TXN) ===\n";
$expectedWorks = [
    1=>29, 9=>29, 10=>89009, 11=>109883, 12=>141081, 13=>109883, 14=>27, 15=>27,
    21=>89031, 22=>141082, 23=>141082, 24=>30, 25=>109882, 26=>109882, 27=>30,
    2=>109941, 3=>26, 4=>141084, 5=>21, 6=>21, 7=>26, 8=>109881, 16=>17,
    17=>26, 18=>46877, 19=>46877, 20=>17, 30=>17, 31=>12479, 32=>12479,
    33=>67561, 34=>67561, 35=>109890, 44=>109917, 45=>109890, 46=>141450,
    47=>141059, 48=>141059, 49=>109891, 50=>109891, 51=>109917, 56=>109891,
    58=>109889, 59=>89030, 60=>109889,
    28=>42, 29=>42, 36=>141235, 37=>141064, 38=>15, 39=>15, 40=>12480, 41=>12480,
    42=>141063, 43=>141063, 52=>141063, 53=>109885, 54=>109942, 55=>141063, 57=>109942,
];

$col = $pdo->query("SHOW COLUMNS FROM complaint_escalations LIKE 'escalation_level_id'")->fetch(PDO::FETCH_ASSOC);
$nullableFk = strtoupper((string)$col['Null']) === 'YES';

$pdo->beginTransaction();
try {
    $insertTest = $pdo->prepare(
        "INSERT INTO complaints (reference_no, citizen_name, mobile_no, ward_id, zone_id, department_id, category_id, description_english, status, source)
         VALUES (?, 'Test Citizen', '9000000000', ?, ?, ?, ?, 'Isolated automated test', 'Registered', 'citizen_portal')"
    );

    $allocateAndCheck = static function (string $tag, int $dept, int $cat, int $wno, int $expectedOfficerId) use ($pdo, $wardNoToRow, $insertTest, $assert): int {
        $w = $wardNoToRow[$wno];
        $ref = 'TEST-' . strtoupper(substr(md5($tag . microtime(true)), 0, 12));
        $insertTest->execute([$ref, $w['id'], $w['zone_id'], $dept, $cat]);
        $cid = (int)$pdo->lastInsertId();
        $got = assign_officer_for_complaint($cid, $dept, $cat, $w['id'], $w['zone_id']);
        $assert($got === $expectedOfficerId, "$tag (D=$dept C=$cat W=$wno): expected #$expectedOfficerId got " . var_export($got, true));
        return $cid;
    };

    for ($w = 1; $w <= 60; $w++) {
        $allocateAndCheck("Works-W$w", 5, $sampleCats[5], $w, $expectedWorks[$w]);
    }
    foreach ([1=>89009, 16=>89063, 33=>89030, 28=>141235] as $w => $oid) {
        $allocateAndCheck("Water-W$w", 4, $sampleCats[4], $w, $oid);
    }
    foreach ([1=>109881, 20=>109881, 44=>109885, 55=>109885] as $w => $oid) {
        $allocateAndCheck("Sewage-W$w", 2, $sampleCats[2], $w, $oid);
        $allocateAndCheck("NewInfraUGD-W$w", 12, $sampleCats['12_ugd'], $w, $oid);
    }
    $allocateAndCheck("NewInfraRoad-W52", 12, $sampleCats['12_road'], 52, 141063);
    $allocateAndCheck("NewInfraRoad-W46", 12, $sampleCats['12_road'], 46, 141450);

    $allocateAndCheck("TP-W02-Sivaganesh", 6, $sampleCats[6], 2, 109888);
    $allocateAndCheck("TP-W16-Sivaganesh", 6, $sampleCats[6], 16, 109888);
    $allocateAndCheck("TP-W18-Preethi", 6, $sampleCats[6], 18, 141085);
    $allocateAndCheck("TP-W28-Sowmiya", 6, $sampleCats[6], 28, 109897);

    $allocateAndCheck("Health-W22-Janakiraman", 7, $sampleCats[7], 22, 109764);
    $allocateAndCheck("Health-W07-Gokulanathan", 7, $sampleCats[7], 7, 38);
    $allocateAndCheck("Health-W42-Arunkumar", 7, $sampleCats[7], 42, 109774);
    $allocateAndCheck("Health-MSA-Sasikala", 7, $sampleCats['7_msa'], 1, 11796);

    // Revenue #264 is quarantined Stage-1 ("-"), while Stage-2 policy role ACR cleanly resolves #6 GANESH KUMAR (ACR)
    $revS2Acr = array_map(fn($r) => (int)$r['id'], pdf_routing_candidates($pdo, 264, 2, 8, $wardNoToRow[44]['id']));
    $assert($revS2Acr === [6], "Revenue Stage 2 ACR policy role resolves to #6 ACR (not AC or #5)");
    $allocateAndCheck("Rev-W44-Parameswaran", 8, $sampleCats['8_ac'], 44, 50);
    $allocateAndCheck("Rev-W28-Marimuthu", 8, $sampleCats['8_ac'], 28, 47);
    $allocateAndCheck("Streetlight-D3-W10", 3, $sampleCats[3], 10, 16);
    $allocateAndCheck("NewStreetlight-D13-W44", 13, $sampleCats[13], 44, 16);
    $allocateAndCheck("Accounts-W01", 1, $sampleCats[1], 1, 4);
    $allocateAndCheck("eGov-W01", 9, $sampleCats[9], 1, 7);
    $allocateAndCheck("PDS-W01", 10, $sampleCats[10], 1, 10060);
    $allocateAndCheck("Transport-W01", 11, $sampleCats[11], 1, 10604);
    $allocateAndCheck("Election-W01", 14, $sampleCats[14], 1, 35964);
    $allocateAndCheck("Works-eTender-Z1", 5, $sampleCats['5_etender'], 1, 8);
    $allocateAndCheck("Works-eTender-Z2", 5, $sampleCats['5_etender'], 2, 192887);
    $allocateAndCheck("Works-eTender-Z3", 5, $sampleCats['5_etender'], 44, 13);
    $allocateAndCheck("Works-eTender-Z4", 5, $sampleCats['5_etender'], 28, 9);

    // Phase 2 & 3: All 9 quarantined categories have 0 active rules AND refuse Tier-2 fallback allocation
    $ruleQuar = (int)$pdo->query("SELECT COUNT(*) FROM department_allocations WHERE category_id IN (39,76,175,230,264,319,325,326,329) AND is_active=1")->fetchColumn();
    $assert($ruleQuar === 0, "Zero active department_allocations for all 9 quarantined categories");
    foreach ([39 => 12, 230 => 7, 325 => 12, 326 => 12] as $qCat => $qDept) {
        $qRef = 'TEST-QUAR-' . $qCat;
        $w12 = $wardNoToRow[12];
        $insertTest->execute([$qRef, $w12['id'], $w12['zone_id'], $qDept, $qCat]);
        $qCid = (int)$pdo->lastInsertId();
        $qGot = assign_officer_for_complaint($qCid, $qDept, $qCat, $w12['id'], $w12['zone_id']);
        $assert($qGot === null, "Quarantined category #$qCat blocks unsafe Tier-2 fallback and remains unassigned");
    }

    // Zone 2/4 AEE boundaries check
    $z2S2 = array_map(fn($r) => (int)$r['id'], pdf_routing_candidates($pdo, $sampleCats[5], 2, 5, $wardNoToRow[2]['id']));
    sort($z2S2);
    $assert($z2S2 === [12, 31], "Zone 2 Works Stage 2 AEE strictly [12, 31]");
    $z4S2 = array_map(fn($r) => (int)$r['id'], pdf_routing_candidates($pdo, $sampleCats[5], 2, 5, $wardNoToRow[28]['id']));
    sort($z4S2);
    $assert($z4S2 === [12, 31], "Zone 4 Works Stage 2 AEE strictly [12, 31]");

    echo "=== 4. ZONE-ISOLATED STAGE 2-6 ROUTING & BOUNDARY TESTS (ROLLED-BACK TXN) ===\n";
    // Verify Stage 2 AEE & Stage 3 EE strict zone boundaries (no cross-zone pollution!)
    $z1S2 = array_map(fn($r) => (int)$r['id'], pdf_routing_candidates($pdo, $sampleCats[5], 2, 5, $wardNoToRow[12]['id']));
    sort($z1S2);
    $assert($z1S2 === [11, 20], "Zone 1 Works Stage 2 AEE strictly [11, 20], never #12/#31/#19");
    $z3S2 = array_map(fn($r) => (int)$r['id'], pdf_routing_candidates($pdo, $sampleCats[5], 2, 5, $wardNoToRow[44]['id']));
    $assert($z3S2 === [19], "Zone 3 Works Stage 2 AEE strictly [#19 Muniyandi], never #20/#12/#31");

    $z1S3 = array_map(fn($r) => (int)$r['id'], pdf_routing_candidates($pdo, $sampleCats[5], 3, 5, $wardNoToRow[12]['id']));
    sort($z1S3);
    $assert($z1S3 === [8, 192880], "Zone 1 Works Stage 3 EE strictly [8, 192880], never #9 Alaudin");
    $z3S3 = array_map(fn($r) => (int)$r['id'], pdf_routing_candidates($pdo, $sampleCats[5], 3, 5, $wardNoToRow[44]['id']));
    $assert($z3S3 === [13], "Zone 3 Works Stage 3 EE strictly [#13 Lakshmanan], never #9 Alaudin");
    $z4S3 = array_map(fn($r) => (int)$r['id'], pdf_routing_candidates($pdo, $sampleCats[5], 3, 5, $wardNoToRow[28]['id']));
    $assert($z4S3 === [9], "Zone 4 Works Stage 3 EE strictly [#9 Alaudin]");

    // Town Plan Stage 2 (#36368 Subbuthai) & Stage 3 (#36369 Elangovan)
    $tpS2 = array_map(fn($r) => (int)$r['id'], pdf_routing_candidates($pdo, $sampleCats[6], 2, 6, $wardNoToRow[2]['id']));
    $tpS3 = array_map(fn($r) => (int)$r['id'], pdf_routing_candidates($pdo, $sampleCats[6], 3, 6, $wardNoToRow[2]['id']));
    $assert($tpS2 === [36368] && $tpS3 === [36369], "Town Plan Stage 2=#36368, Stage 3=#36369 (no VAPT #109360)");

    // Grandfathered Level-2 unlock check (#12 holding historical Z3 Works Stage 2 advances to #13 Z3 EE!)
    $gfCid = $allocateAndCheck("Grandfathered-L2-Z3", 5, $sampleCats[5], 44, 109917);
    $s2Days = (int)$pdo->query("SELECT period_days FROM pdf_escalation_policy_stages WHERE category_id={$sampleCats[5]} AND stage_no=2")->fetchColumn();
    $pastAt = (new DateTimeImmutable('now'))->modify("-{$s2Days} days -1 hour")->format('Y-m-d H:i:s');
    $pastDue = (new DateTimeImmutable($pastAt))->modify("+{$s2Days} days")->format('Y-m-d H:i:s');
    $pdo->exec("UPDATE complaints SET assigned_officer_id=12, due_at='$pastDue' WHERE id=$gfCid");
    $pdo->exec("UPDATE complaint_assignments SET is_current=0, unassigned_at='$pastAt' WHERE complaint_id=$gfCid");
    $pdo->exec("INSERT INTO complaint_assignments (complaint_id,officer_id,assigned_by,assigned_at,is_current) VALUES($gfCid,12,NULL,'$pastAt',1)");
    $pdo->exec("INSERT INTO complaint_escalations (complaint_id,escalation_level_id,level_no,officer_id,escalated_at) VALUES($gfCid,NULL,2,12,'$pastAt')");
    $gfRow = $pdo->query("SELECT id,reference_no,status,is_deleted,assigned_officer_id,department_id,category_id,zone_id,ward_id,created_at,due_at FROM complaints WHERE id=$gfCid")->fetch(PDO::FETCH_ASSOC);
    $gfDec = pdfEscalationDecision($pdo, $gfRow, new DateTimeImmutable('now'), $nullableFk);
    $assert($gfDec['ready'] === true && (int)$gfDec['next_level'] === 3 && (int)$gfDec['next_officer_id'] === 13, "Grandfathered Z3 #12 Level 2 unblocks cleanly to #13 Z3 EE ({$gfDec['reason']})");

    // 1-stage terminal, 3-stage, 5-stage, Closed stop, Revenue AC missing block
    $pdsCid = $allocateAndCheck("PDS-Terminal", 10, $sampleCats[10], 1, 10060);
    $pdsRow = $pdo->query("SELECT id,reference_no,status,is_deleted,assigned_officer_id,department_id,category_id,zone_id,ward_id,created_at,due_at FROM complaints WHERE id=$pdsCid")->fetch(PDO::FETCH_ASSOC);
    $decPds = pdfEscalationDecision($pdo, $pdsRow, (new DateTimeImmutable((string)$pdsRow['due_at']))->modify('+1 hour'), $nullableFk);
    $assert(!$decPds['ready'] && str_starts_with($decPds['reason'], 'TERMINAL_STAGE'), "PDS 1-stage stops cleanly");

    $closedCid = $allocateAndCheck("Works-ClosedStop", 5, $sampleCats[5], 12, 141081);
    $pdo->exec("UPDATE complaints SET status='Closed', closed_at=NOW(), due_at='2020-01-01 00:00:00' WHERE id=$closedCid");
    $cRow = $pdo->query("SELECT id,reference_no,status,is_deleted,assigned_officer_id,department_id,category_id,zone_id,ward_id,created_at,due_at FROM complaints WHERE id=$closedCid")->fetch(PDO::FETCH_ASSOC);
    $decClosed = pdfEscalationDecision($pdo, $cRow, new DateTimeImmutable('now'), $nullableFk);
    $assert(!$decClosed['ready'] && $decClosed['reason'] === 'NOT_OPEN', "Closed complaint blocked from escalation");

    // Quarantined placeholder Revenue #264 must fail closed even if pre-assigned at Stage 1
    $w44 = $wardNoToRow[44];
    $insertTest->execute(['TEST-REV264', $w44['id'], $w44['zone_id'], 8, 264]);
    $revCid = (int)$pdo->lastInsertId();
    $r1Days = (int)$pdo->query("SELECT period_days FROM pdf_escalation_policy_stages WHERE category_id=264 AND stage_no=1")->fetchColumn();
    $r1Start = (new DateTimeImmutable('now'))->modify("-{$r1Days} days -1 hour")->format('Y-m-d H:i:s');
    $r1Due = (new DateTimeImmutable($r1Start))->modify("+{$r1Days} days")->format('Y-m-d H:i:s');
    $pdo->exec("UPDATE complaints SET assigned_officer_id=50, status='Assigned', due_at='$r1Due' WHERE id=$revCid");
    $pdo->exec("INSERT INTO complaint_assignments (complaint_id, officer_id, assigned_by, assigned_at, is_current) VALUES ($revCid, 50, NULL, '$r1Start', 1)");
    $revRow = $pdo->query("SELECT id,reference_no,status,is_deleted,assigned_officer_id,department_id,category_id,zone_id,ward_id,created_at,due_at FROM complaints WHERE id=$revCid")->fetch(PDO::FETCH_ASSOC);
    $decRev = pdfEscalationDecision($pdo, $revRow, new DateTimeImmutable('now'), $nullableFk);
    $assert($decRev['ready'] === false && $decRev['reason'] === 'QUARANTINED_CATEGORY_MANUAL_REVIEW', "Quarantined Revenue #264 blocked from escalation ({$decRev['reason']})");

    $revAcCid = $allocateAndCheck("Revenue-MissingAC", 8, $sampleCats['8_ac'], 44, 50);
    $revAcRow = $pdo->query("SELECT id,reference_no,status,is_deleted,assigned_officer_id,department_id,category_id,zone_id,ward_id,created_at,due_at FROM complaints WHERE id=$revAcCid")->fetch(PDO::FETCH_ASSOC);
    $decRevAc = pdfEscalationDecision($pdo, $revAcRow, (new DateTimeImmutable((string)$revAcRow['due_at']))->modify('+1 hour'), $nullableFk);
    $assert(!$decRevAc['ready'] && $decRevAc['reason'] === 'NO_ELIGIBLE_PDF_NEXT_STAGE_OFFICER', "Revenue Stage 2 (AC) retains safety block");

    // 4G. Starvation SQL regression check
    $pdo->exec("UPDATE complaints SET due_at = '2020-01-01 00:00:00' WHERE id IN ($gfCid, $pdsCid)");
    $eligibleSql = "SELECT c.id FROM complaints c JOIN pdf_escalation_policies p ON p.category_id=c.category_id
                    WHERE c.is_deleted=0 AND c.status NOT IN ('Resolved','Closed','Rejected')
                      AND c.assigned_officer_id IS NOT NULL AND c.due_at IS NOT NULL AND c.due_at <= NOW()
                      AND COALESCE((SELECT MAX(ce.level_no) FROM complaint_escalations ce WHERE ce.complaint_id=c.id),1) < p.stage_count";
    $foundIds = array_map('intval', $pdo->query($eligibleSql)->fetchAll(PDO::FETCH_COLUMN));
    $assert(in_array($gfCid, $foundIds, true) && !in_array($pdsCid, $foundIds, true), "Non-starving SQL picks eligible overdue and ignores terminal backlog");

    $pdo->rollBack();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    $failed++;
    echo "[ERROR] Exception in Section 3/4 transaction: " . $e->getMessage() . "\n";
}

echo "=== 5. REAL CLI WORKER EXECUTION (STAGE 1 -> 6) & RECONCILIATION TOOL TEST (ISOLATED FIXTURES) ===\n";
$syntheticIds = [];
try {
    // 5A. Real CLI subprocess execution of pdf-escalate-complaints.php --execute --complaint-id=<id> across Stages 1->6
    $w12 = $wardNoToRow[12];
    $refExec = 'TEST-EXEC-' . strtoupper(substr(md5((string)microtime(true)), 0, 10));
    $ins = $pdo->prepare(
        "INSERT INTO complaints (reference_no, citizen_name, mobile_no, ward_id, zone_id, department_id, category_id, description_english, status, source)
         VALUES (?, 'Exec Fixture', '9000000001', ?, ?, 5, ?, 'Isolated CLI execute test', 'Registered', 'citizen_portal')"
    );
    $ins->execute([$refExec, $w12['id'], $w12['zone_id'], $sampleCats[5]]);
    $execId = (int)$pdo->lastInsertId();
    $syntheticIds[] = $execId;

    $initOff = assign_officer_for_complaint($execId, 5, $sampleCats[5], $w12['id'], $w12['zone_id']);
    $assert($initOff === 141081, "CLI Exec fixture allocated Stage 1 to #141081");

    $phpExe = 'D:\\XAMPP\\php\\php.exe';
    $workerScript = realpath(__DIR__ . '/../pdf-escalate-complaints.php');
    $expectedRoles = [2 => 'AEE', 3 => 'EE', 4 => 'CE', 5 => 'DEPUTY COMMR', 6 => 'COMMR'];
    $prevAssignee = 141081;

    for ($lvl = 2; $lvl <= 6; $lvl++) {
        // Rewind timestamp on synthetic fixture ONLY so current stage deadline is overdue by 10m
        $curStage = $lvl - 1;
        $days = (int)$pdo->query("SELECT period_days FROM pdf_escalation_policy_stages WHERE category_id={$sampleCats[5]} AND stage_no=$curStage")->fetchColumn();
        $pastStart = (new DateTimeImmutable('now'))->modify("-{$days} days -10 minutes")->format('Y-m-d H:i:s');
        $pastDue   = (new DateTimeImmutable('now'))->modify('-10 minutes')->format('Y-m-d H:i:s');
        $pdo->exec("UPDATE complaint_assignments SET assigned_at='$pastStart' WHERE complaint_id=$execId AND is_current=1");
        if ($curStage >= 2) {
            $pdo->exec("UPDATE complaint_escalations SET escalated_at='$pastStart' WHERE complaint_id=$execId AND level_no=$curStage");
        }
        $pdo->exec("UPDATE complaints SET due_at='$pastDue' WHERE id=$execId");

        // Run REAL subprocess CLI worker!
        $cmd = "\"$phpExe\" \"$workerScript\" --execute --expect-db=smartcitytiruppur --complaint-id=$execId 2>&1";
        $cmdOut = shell_exec($cmd);
        $assert(str_contains((string)$cmdOut, "Completed: 1 local transitions"), "CLI Worker executed L$curStage -> L$lvl transition cleanly");

        // Verify DB tables updated correctly & officer dashboard visibility
        $rowNow = $pdo->query("SELECT assigned_officer_id, due_at, status FROM complaints WHERE id=$execId")->fetch();
        $newOff = (int)$rowNow['assigned_officer_id'];
        $newDesig = (string)$pdo->query("SELECT designation FROM officers WHERE id=$newOff")->fetchColumn();
        $assert($newOff !== $prevAssignee && pdf_policy_role_matches($expectedRoles[$lvl], $newDesig), "CLI Worker assigned L$lvl officer #$newOff ($newDesig)");
        $escRow = $pdo->query("SELECT level_no, officer_id FROM complaint_escalations WHERE complaint_id=$execId ORDER BY id DESC LIMIT 1")->fetch();
        $assert((int)$escRow['level_no'] === $lvl && (int)$escRow['officer_id'] === $newOff, "complaint_escalations L$lvl recorded accurately");
        $caRows = $pdo->query("SELECT COUNT(*) FROM complaint_assignments WHERE complaint_id=$execId AND is_current=1 AND officer_id=$newOff")->fetchColumn();
        $assert((int)$caRows === 1, "complaint_assignments current holder switched strictly to #$newOff");

        // Simulate officer dashboard query for transferred complaint
        $dashVis = (int)$pdo->query("SELECT COUNT(*) FROM complaints WHERE id=$execId AND assigned_officer_id=$newOff AND is_deleted=0")->fetchColumn();
        $oldDash = (int)$pdo->query("SELECT COUNT(*) FROM complaints WHERE id=$execId AND assigned_officer_id=$prevAssignee AND is_deleted=0")->fetchColumn();
        $assert($dashVis === 1 && $oldDash === 0, "Transferred complaint visible on new officer #$newOff dashboard and removed from #$prevAssignee");

        // Verify idempotency: running CLI worker again immediately performs 0 transitions
        $cmdOut2 = shell_exec($cmd);
        $assert(str_contains((string)$cmdOut2, "Completed: 0 local transitions"), "CLI Worker idempotent after L$lvl (0 double transitions)");
        $prevAssignee = $newOff;
    }

    // At Level 6 past-due -> CLI Worker stops cleanly at TERMINAL_STAGE (0 transitions)
    $days6 = (int)$pdo->query("SELECT period_days FROM pdf_escalation_policy_stages WHERE category_id={$sampleCats[5]} AND stage_no=6")->fetchColumn();
    $p6Start = (new DateTimeImmutable('now'))->modify("-{$days6} days -10 minutes")->format('Y-m-d H:i:s');
    $p6Due   = (new DateTimeImmutable('now'))->modify('-10 minutes')->format('Y-m-d H:i:s');
    $pdo->exec("UPDATE complaint_assignments SET assigned_at='$p6Start' WHERE complaint_id=$execId AND is_current=1");
    $pdo->exec("UPDATE complaint_escalations SET escalated_at='$p6Start' WHERE complaint_id=$execId AND level_no=6");
    $pdo->exec("UPDATE complaints SET due_at='$p6Due' WHERE id=$execId");
    $cmdEnd = shell_exec("\"$phpExe\" \"$workerScript\" --execute --expect-db=smartcitytiruppur --complaint-id=$execId 2>&1");
    $assert(str_contains((string)$cmdEnd, "Completed: 0 local transitions") && str_contains((string)$cmdEnd, "TERMINAL_STAGE"), "CLI Worker stops cleanly at Level 6 TERMINAL_STAGE");

    // 5B. Real CLI execution of reconcile-misallocated-complaints.php on isolated wrong-officer fixture
    $refRec = 'TEST-RECON-' . strtoupper(substr(md5((string)microtime(true)), 0, 10));
    $origCreated = '2026-12-06 10:00:00';
    $origDue = (new DateTimeImmutable($origCreated))->modify('+' . $pdo->query("SELECT period_days FROM pdf_escalation_policy_stages WHERE category_id={$sampleCats[5]} AND stage_no=1")->fetchColumn() . ' days')->format('Y-m-d H:i:s');
    $insRec = $pdo->prepare(
        "INSERT INTO complaints (reference_no, citizen_name, mobile_no, ward_id, zone_id, department_id, category_id, assigned_officer_id, description_english, status, source, due_at, created_at)
         VALUES (?, 'Reconcile Fixture', '9000000002', ?, ?, 5, ?, 109881, 'Isolated Stage-1 reconcile test', 'Assigned', 'citizen_portal', ?, ?)"
    );
    $insRec->execute([$refRec, $w12['id'], $w12['zone_id'], $sampleCats[5], $origDue, $origCreated]);
    $recId = (int)$pdo->lastInsertId();
    $syntheticIds[] = $recId;
    $pdo->exec("INSERT INTO complaint_assignments (complaint_id, officer_id, assigned_by, assigned_at, is_current) VALUES ($recId, 109881, NULL, '$origCreated', 1)");

    $reconScript = realpath(__DIR__ . '/../reconcile-misallocated-complaints.php');
    $rDry = shell_exec("\"$phpExe\" \"$reconScript\" --expect-db=smartcitytiruppur --complaint-id=$recId 2>&1");
    $assert(str_contains((string)$rDry, "[CONFIRMED_INCORRECT_ALLOCATION]") && str_contains((string)$rDry, "target=141081"), "Reconcile tool dry-run flags #109881 -> #141081");

    // Verify --execute blocked without --approval-ref
    $rNoRef = shell_exec("\"$phpExe\" \"$reconScript\" --execute --expect-db=smartcitytiruppur --complaint-id=$recId 2>&1");
    $assert(str_contains((string)$rNoRef, "--approval-ref"), "Reconcile tool refuses execution without --approval-ref");

    // Verify bulk --execute blocked without --approved-manifest or --complaint-id
    $rNoMan = shell_exec("\"$phpExe\" \"$reconScript\" --execute --expect-db=smartcitytiruppur --approval-ref=AUDIT-TEST-01 2>&1");
    $assert(str_contains((string)$rNoMan, "--approved-manifest"), "Reconcile tool refuses bulk execution without --approved-manifest");

    // Verify --execute via --approved-manifest succeeds and preserves original created_at, stage-entry assigned_at, & due_at
    $manFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'phase4_test_manifest_' . uniqid() . '.csv';
    file_put_contents($manFile, "complaint_id,current_officer_id,target_officer_id,due_at\n{$recId},109881,141081,{$origDue}\n");
    $rExec = shell_exec("\"$phpExe\" \"$reconScript\" --execute --expect-db=smartcitytiruppur --approval-ref=AUDIT-TEST-01 --approved-manifest=\"$manFile\" 2>&1");
    @unlink($manFile);
    $assert(str_contains((string)$rExec, "applied=1"), "Reconcile tool executed verified Stage-1 correction via manifest");
    $afterRec = $pdo->query("SELECT assigned_officer_id, created_at, due_at, status FROM complaints WHERE id=$recId")->fetch();
    $curAssignAt = (string)$pdo->query("SELECT assigned_at FROM complaint_assignments WHERE complaint_id=$recId AND is_current=1 LIMIT 1")->fetchColumn();
    $recEscCnt = (int)$pdo->query("SELECT COUNT(*) FROM complaint_escalations WHERE complaint_id=$recId")->fetchColumn();
    $assert((int)$afterRec['assigned_officer_id'] === 141081 && $afterRec['created_at'] === $origCreated && $afterRec['due_at'] === $origDue && $curAssignAt === $origCreated && $recEscCnt === 0 && $afterRec['status'] === 'Assigned',
        "Reconcile preserved created_at, Stage-1 entry assigned_at, SLA due_at, Status, and created 0 false escalations");
    // Future-SLA corrected complaint must NOT prematurely escalate
    $noPrem = shell_exec("\"$phpExe\" \"$workerScript\" --execute --expect-db=smartcitytiruppur --complaint-id=$recId 2>&1");
    $assert(str_contains((string)$noPrem, "Completed: 0 local transitions") && str_contains((string)$noPrem, "WITHIN_SLA"), "Future-SLA corrected Stage-1 complaint does not prematurely escalate");
    $oldHist = (int)$pdo->query("SELECT COUNT(*) FROM complaint_assignments WHERE complaint_id=$recId AND officer_id=109881 AND is_current=0")->fetchColumn();
    $auditRemark = (int)$pdo->query("SELECT COUNT(*) FROM complaint_status_history WHERE complaint_id=$recId AND remarks LIKE '%AUDIT-TEST-01%'")->fetchColumn();
    $assert($oldHist === 1 && $auditRemark === 1, "Reconcile preserved old assignment and appended audit history");

    // Idempotent 2nd run
    $rExec2 = shell_exec("\"$phpExe\" \"$reconScript\" --execute --expect-db=smartcitytiruppur --approval-ref=AUDIT-TEST-01 --complaint-id=$recId 2>&1");
    $assert(str_contains((string)$rExec2, "applied=0"), "Reconcile tool idempotent on 2nd run");

    // 5C. Real CLI test for Off-Zone Escalation Correction Tool (Zone 3 Works mistakenly on #9 ALAUDIN at Level 3)
    $refOz = 'TEST-OZ-' . strtoupper(substr(md5((string)microtime(true)), 0, 8));
    $w44 = $wardNoToRow[44];
    $ozCreated = '2026-12-01 09:00:00';
    $ozDue = '2026-12-10 09:00:00';
    $insOz = $pdo->prepare(
        "INSERT INTO complaints (reference_no, citizen_name, mobile_no, ward_id, zone_id, department_id, category_id, assigned_officer_id, description_english, status, source, due_at, created_at)
         VALUES (?, 'Offzone Fixture', '9000000003', ?, ?, 5, ?, 9, 'Isolated offzone escalation test', 'Assigned', 'citizen_portal', ?, ?)"
    );
    $insOz->execute([$refOz, $w44['id'], $w44['zone_id'], $sampleCats[5], $ozDue, $ozCreated]);
    $ozId = (int)$pdo->lastInsertId();
    $syntheticIds[] = $ozId;
    $pdo->exec("INSERT INTO complaint_assignments (complaint_id, officer_id, assigned_by, assigned_at, is_current) VALUES ($ozId, 9, NULL, '2026-12-07 10:00:00', 1)");
    $pdo->exec("INSERT INTO complaint_escalations (complaint_id, escalation_level_id, level_no, officer_id, escalated_at) VALUES ($ozId, NULL, 3, 9, '2026-12-07 10:00:00')");

    $ozScript = realpath(__DIR__ . '/../reconcile-offzone-escalations.php');
    $ozDry = shell_exec("\"$phpExe\" \"$ozScript\" --expect-db=smartcitytiruppur --complaint-id=$ozId 2>&1");
    $assert(str_contains((string)$ozDry, "[CORRECTION_READY]") && str_contains((string)$ozDry, "target=13"), "Offzone tool detects Z3 #9 -> #13");
    $ozNoRef = shell_exec("\"$phpExe\" \"$ozScript\" --execute --expect-db=smartcitytiruppur --complaint-id=$ozId 2>&1");
    $assert(str_contains((string)$ozNoRef, "--approval-ref"), "Offzone tool refuses execute without --approval-ref");
    $ozExec = shell_exec("\"$phpExe\" \"$ozScript\" --execute --expect-db=smartcitytiruppur --approval-ref=OZ-TEST-01 --complaint-id=$ozId 2>&1");
    $assert(str_contains((string)$ozExec, "applied=1"), "Offzone tool executed Z3 #9 -> #13 correction");
    $ozAfter = $pdo->query("SELECT assigned_officer_id, due_at, status FROM complaints WHERE id=$ozId")->fetch();
    $ozEscCount = (int)$pdo->query("SELECT COUNT(*) FROM complaint_escalations WHERE complaint_id=$ozId AND level_no=3 AND officer_id=9")->fetchColumn();
    $ozHist = (int)$pdo->query("SELECT COUNT(*) FROM complaint_status_history WHERE complaint_id=$ozId AND remarks LIKE '%OZ-TEST-01%'")->fetchColumn();
    $assert((int)$ozAfter['assigned_officer_id'] === 13 && $ozAfter['due_at'] === $ozDue && $ozEscCount === 1 && $ozHist === 1,
        "Offzone correction preserved original escalation row, Level 3, and due_at while updating holder to #13");
    $ozExec2 = shell_exec("\"$phpExe\" \"$ozScript\" --execute --expect-db=smartcitytiruppur --approval-ref=OZ-TEST-01 --complaint-id=$ozId 2>&1");
    $assert(str_contains((string)$ozExec2, "applied=0"), "Offzone correction idempotent on 2nd run");

    // 5D. Phase 3 Stage-1 Reconcile Classifier Guard Tests (Manual transfer protected, Batch 1126 confirmed incorrect, Legacy transfer flag)
    $refMan = 'TEST-MAN-' . strtoupper(substr(md5((string)microtime(true)), 0, 8));
    $insRec->execute([$refMan, $w12['id'], $w12['zone_id'], $sampleCats[5], $origDue, $origCreated]);
    $manId = (int)$pdo->lastInsertId();
    $syntheticIds[] = $manId;
    $pdo->exec("INSERT INTO complaint_assignments (complaint_id, officer_id, assigned_by, assigned_at, is_current) VALUES ($manId, 109881, 1, '$origCreated', 1)");
    $pdo->exec("INSERT INTO complaint_status_history (complaint_id, old_status, new_status, remarks, changed_by) VALUES ($manId, 'Registered', 'Assigned', 'Reassigned to Mr. Sudharsan A.c', 1)");
    $manDry = shell_exec("\"$phpExe\" \"$reconScript\" --expect-db=smartcitytiruppur --complaint-id=$manId 2>&1");
    $assert(str_contains((string)$manDry, "[LEGITIMATE_AUTHORIZED_MANUAL_ALLOCATION]"), "Explicit manual staff reassignment protected from blind overwrite");

    // Officer department visibility check for all 117 active officers
    $deptOfficers = (int)$pdo->query("SELECT COUNT(DISTINCT o.id) FROM officers o JOIN officer_department_map odm ON odm.officer_id=o.id WHERE o.is_active=1")->fetchColumn();
    $assert($deptOfficers === 117, "All 117 active officers retain department map visibility in users.php ($deptOfficers)");

    // 5E. Phase 4 Pathway, SLA Repair, Stale Manifest, & UI Manual Review Tests
    require_once __DIR__ . '/../includes/escalation-report-checks.php';

    // Quarantine intake + retry + escalation bypass protection
    $refQInt = 'TEST-QINT-' . strtoupper(substr(md5((string)microtime(true)), 0, 8));
    $insQInt = $pdo->prepare(
        "INSERT INTO complaints (reference_no, citizen_name, mobile_no, ward_id, zone_id, department_id, category_id, description_english, status, source)
         VALUES (?, 'Quarantine Intake', '9000000004', ?, ?, 12, 325, 'Quarantine intake bypass guard', 'Registered', 'citizen_portal')"
    );
    $insQInt->execute([$refQInt, $w12['id'], $w12['zone_id']]);
    $qIntId = (int)$pdo->lastInsertId();
    $syntheticIds[] = $qIntId;

    $retryScript = realpath(__DIR__ . '/../retry-pending-allocations.php');
    $retryOut = shell_exec("\"$phpExe\" \"$retryScript\" --execute --expect-db=smartcitytiruppur --complaint-id=$qIntId 2>&1");
    $qAfterRetry = $pdo->query("SELECT assigned_officer_id, status FROM complaints WHERE id=$qIntId")->fetch();
    $assert(str_contains((string)$retryOut, 'QUARANTINED_MANUAL_REVIEW_REQUIRED') && $qAfterRetry['assigned_officer_id'] === null && $qAfterRetry['status'] === 'Registered',
        "Retry worker refuses bypassing quarantine via department intake candidates");

    // Assign directly inside txn rollback test to confirm assign_complaint_to_intake() fails closed on quarantined Cat 325
    $pdo->beginTransaction();
    $intakeRes = assign_complaint_to_intake($qIntId, 12, 325, $w12['id'], $w12['zone_id']);
    $pdo->rollBack();
    $assert($intakeRes === null, "assign_complaint_to_intake() blocks Cat 325 bypass when no central intake is configured");

    // Escalation Readiness & Worker block on Cat 325 overdue complaint
    $pdo->exec("UPDATE complaints SET assigned_officer_id=141081, status='Assigned', due_at='2020-01-01 00:00:00' WHERE id=$qIntId");
    $pdo->exec("INSERT INTO complaint_assignments (complaint_id, officer_id, assigned_by, assigned_at, is_current) VALUES ($qIntId, 141081, NULL, '2019-12-01 00:00:00', 1)");
    $qEscOut = shell_exec("\"$phpExe\" \"$workerScript\" --execute --expect-db=smartcitytiruppur --complaint-id=$qIntId 2>&1");
    $qCompRow = $pdo->query("SELECT * FROM complaints WHERE id=$qIntId")->fetch(PDO::FETCH_ASSOC);
    $qReadiness = er_escalation_readiness($pdo, $qCompRow, pdf_policy_routing_ready($pdo, 325), 1, [], [], ['candidate' => null, 'label' => 'Quarantined']);
    $assert(str_contains((string)$qEscOut, 'QUARANTINED_CATEGORY_MANUAL_REVIEW') && ($qReadiness['state'] ?? '') === 'blocked',
        "Escalation worker and UI readiness banner both block quarantined category cleanly");

    // Independent SLA + Stage-1 correction + stale manifest rejection
    $l1Days = (int)$pdo->query("SELECT period_days FROM pdf_escalation_policy_stages WHERE category_id={$sampleCats[5]} AND stage_no=1")->fetchColumn();
    $refSla = 'TEST-SLA-' . strtoupper(substr(md5((string)microtime(true)), 0, 8));
    $slaCreated = '2026-06-30 11:01:00';
    $slaBadDue = '2026-07-01 11:01:00';
    $insRec->execute([$refSla, $w12['id'], $w12['zone_id'], $sampleCats[5], $slaBadDue, $slaCreated]);
    $slaId = (int)$pdo->lastInsertId();
    $syntheticIds[] = $slaId;
    $slaManFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'phase4_sla_manifest_' . uniqid() . '.csv';
    // Negative stale manifest check: claims current officer is 99999 while live is 109881 -> rejected without mutation
    file_put_contents($slaManFile, "complaint_id,expected_current_officer_id,target_officer_id,expected_due_at,classification\n{$slaId},99999,141081,{$slaBadDue},INCORRECT_SLA_DEADLINE\n");
    $staleOut = shell_exec("\"$phpExe\" \"$reconScript\" --execute --expect-db=smartcitytiruppur --approval-ref=SLA-TEST-01 --include-sla-fixes --approved-manifest=\"$slaManFile\" 2>&1");
    $staleOfficerNow = (int)$pdo->query("SELECT assigned_officer_id FROM complaints WHERE id=$slaId")->fetchColumn();
    $assert(str_contains((string)$staleOut, 'MANIFEST_STALE_OFFICER') && str_contains((string)$staleOut, 'applied=0') && $staleOfficerNow === 109881,
        "Stale manifest entry rejected without mutating live complaint");

    file_put_contents($slaManFile, "complaint_id,expected_current_officer_id,target_officer_id,expected_due_at,classification\n{$slaId},109881,141081,{$slaBadDue},INCORRECT_SLA_DEADLINE\n");
    $slaExec = shell_exec("\"$phpExe\" \"$reconScript\" --execute --expect-db=smartcitytiruppur --approval-ref=SLA-TEST-01 --include-sla-fixes --approved-manifest=\"$slaManFile\" 2>&1");
    $slaAfter = $pdo->query("SELECT assigned_officer_id, due_at, created_at FROM complaints WHERE id=$slaId")->fetch();
    $expSlaDue = (new DateTimeImmutable($slaCreated))->modify('+' . $l1Days . ' days')->format('Y-m-d H:i:s');
    $slaAssignAt = (string)$pdo->query("SELECT assigned_at FROM complaint_assignments WHERE complaint_id=$slaId AND is_current=1 LIMIT 1")->fetchColumn();
    $assert(str_contains((string)$slaExec, 'applied=1') && (int)$slaAfter['assigned_officer_id'] === 141081 && $slaAfter['due_at'] === $expSlaDue && $slaAfter['created_at'] === $slaCreated && $slaAssignAt === $slaCreated,
        "Independent SLA+Stage1 fix sets due_at={$expSlaDue} and preserves created_at");

    // Idempotent 2nd run on same manifest
    $idempExec = shell_exec("\"$phpExe\" \"$reconScript\" --execute --expect-db=smartcitytiruppur --approval-ref=SLA-TEST-01 --include-sla-fixes --approved-manifest=\"$slaManFile\" 2>&1");
    @unlink($slaManFile);
    $assert(str_contains((string)$idempExec, 'applied=0'), "SLA manifest execution idempotent on 2nd run");

    // Full Registration -> Stage 1 -> Stage 2 -> Close -> Closed Escalation Block lifecycle check
    $refLife = 'TEST-LIFE-' . strtoupper(substr(md5((string)microtime(true)), 0, 8));
    $ins->execute([$refLife, $w12['id'], $w12['zone_id'], $sampleCats[5]]);
    $lifeId = (int)$pdo->lastInsertId();
    $syntheticIds[] = $lifeId;
    assign_officer_for_complaint($lifeId, 5, $sampleCats[5], $w12['id'], $w12['zone_id']);
    $l1Days = (int)$pdo->query("SELECT period_days FROM pdf_escalation_policy_stages WHERE category_id={$sampleCats[5]} AND stage_no=1")->fetchColumn();
    $l1Start = (new DateTimeImmutable('now'))->modify("-{$l1Days} days -10 minutes")->format('Y-m-d H:i:s');
    $l1Due   = (new DateTimeImmutable('now'))->modify('-10 minutes')->format('Y-m-d H:i:s');
    $pdo->exec("UPDATE complaint_assignments SET assigned_at='$l1Start' WHERE complaint_id=$lifeId AND is_current=1");
    $pdo->exec("UPDATE complaints SET due_at='$l1Due' WHERE id=$lifeId");
    shell_exec("\"$phpExe\" \"$workerScript\" --execute --expect-db=smartcitytiruppur --complaint-id=$lifeId 2>&1");
    $pdo->exec("UPDATE complaints SET status='Closed', closed_at=NOW(), due_at='2020-01-01 00:00:00' WHERE id=$lifeId");
    $afterCloseOut = shell_exec("\"$phpExe\" \"$workerScript\" --execute --expect-db=smartcitytiruppur --complaint-id=$lifeId 2>&1");
    $lifeEscs = (int)$pdo->query("SELECT COUNT(*) FROM complaint_escalations WHERE complaint_id=$lifeId")->fetchColumn();
    $assert(str_contains((string)$afterCloseOut, "Completed: 0 local transitions") && $lifeEscs === 1, "Full Register->L2->Closed lifecycle blocks any escalation after closure");
} finally {
    foreach ($syntheticIds as $sid) {
        $pdo->exec("DELETE FROM complaint_status_history WHERE complaint_id=$sid");
        $pdo->exec("DELETE FROM complaint_escalations WHERE complaint_id=$sid");
        $pdo->exec("DELETE FROM complaint_assignments WHERE complaint_id=$sid");
        $pdo->exec("DELETE FROM complaints WHERE id=$sid AND reference_no LIKE 'TEST-%'");
    }
}

echo "=== 6. WINDOWS TASK SCHEDULER, WORKER CONFIG, DB PREFLIGHT & CONCURRENCY LOCK ===\n";
$schedOut = (string)shell_exec('schtasks /query /tn "SmartCity_PDF_Escalation" /fo LIST 2>&1');
$assert(str_contains($schedOut, 'Disabled'), "Windows Task Scheduler SmartCity_PDF_Escalation is Disabled during local testing");

$batContent = (string)file_get_contents(__DIR__ . '/../run_escalation_worker.bat');
$assert(str_contains($batContent, 'D:\\XAMPP\\htdocs\\test\\smartcitytiruppur') && str_contains($batContent, '--expect-db=smartcitytiruppur'),
    "run_escalation_worker.bat points to verified working directory and --expect-db=smartcitytiruppur");

$preflightScript = realpath(__DIR__ . '/../../smartcitytiruppur/database/migrations/verify_target_db_for_migration.php');
$preflightOut = (string)shell_exec("\"$phpExe\" \"$preflightScript\" --expect-db=smartcitytiruppur 2>&1");
$assert(str_contains($preflightOut, '[PREFLIGHT] PASSED') && str_contains($preflightOut, 'officers=117'),
    "Target DB migration identity pre-flight validator passes all 117 officers cleanly");

$afterCounts = [
    'complaints'  => (int)$pdo->query("SELECT COUNT(*) FROM complaints")->fetchColumn(),
    'assignments' => (int)$pdo->query("SELECT COUNT(*) FROM complaint_assignments")->fetchColumn(),
    'escalations' => (int)$pdo->query("SELECT COUNT(*) FROM complaint_escalations")->fetchColumn(),
];
$assert($afterCounts === $baselineCounts, "Zero net changes to real complaints/assignments/escalations after test suite cleanup");

$dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', DB_HOST, DB_PORT, DB_NAME);
$pdo2 = new PDO($dsn, DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$l1 = (int)$pdo->query("SELECT GET_LOCK('smartcity_pdf_escalation', 0)")->fetchColumn();
$l2 = (int)$pdo2->query("SELECT GET_LOCK('smartcity_pdf_escalation', 0)")->fetchColumn();
$assert($l1 === 1 && $l2 === 0, "Advisory lock prevents duplicate concurrent escalation worker");
$pdo->query("SELECT RELEASE_LOCK('smartcity_pdf_escalation')");

echo "\nTEST SUMMARY: PASSED={$passed}, FAILED={$failed}\n";
exit($failed > 0 ? 1 : 0);
