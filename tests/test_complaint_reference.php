<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/complaint-reference.php';
require_once __DIR__ . '/../includes/tracking-otp.php';
require_once __DIR__ . '/../includes/complaint-sms.php';

$passed = 0;
$failed = 0;
function ref_check(bool $ok, string $label): void
{
    global $passed, $failed;
    if ($ok) {
        $passed++;
    } else {
        $failed++;
        fwrite(STDERR, "[FAIL] {$label}\n");
    }
}

$pdo = db();
if ((string) $pdo->query('SELECT DATABASE()')->fetchColumn() !== 'smartcitytiruppur'
    || strtoupper((string) $pdo->query('SELECT @@hostname')->fetchColumn()) === 'ICCCSERVER1') {
    fwrite(STDERR, "Must run on local smartcitytiruppur only.\n");
    exit(2);
}

// 1. Area lookup & strict label parsing
$area = resolve_complaint_area_numbers($pdo, 1, 13);
ref_check($area['zone_no'] === 1 && $area['ward_no'] === 25, 'Real zone/ward parsed for zone_id=1, ward_id=13 -> zone 1, ward 25');

$mismatchThrew = false;
try {
    resolve_complaint_area_numbers($pdo, 2, 13);
} catch (RuntimeException) {
    $mismatchThrew = true;
}
ref_check($mismatchThrew, 'Mismatched zone/ward rejects instead of falling back');

$badLabelThrew = false;
try {
    parse_zone_or_ward_number('ZONE-INVALID', 'zone');
} catch (RuntimeException) {
    $badLabelThrew = true;
}
ref_check($badLabelThrew, 'Missing zone/ward number throws exception');

// 2. Formatting & overflow safety
ref_check(format_tcgrp_reference(1, 25, 2026, 1) === 'TCGRP0125202600001', 'Exact TCGRP0125202600001 formatting');
ref_check(format_tcgrp_reference(2, 4, 2027, 1) === 'TCGRP0204202700001', 'Exact TCGRP0204202700001 formatting');
ref_check(format_tcgrp_reference(102, 105, 2026, 123456) === 'TCGRP1021052026123456', 'Multi-digit zone/ward and >99999 sequence preserved without truncation');

// 3. Asia/Kolkata IST rollover check
$beforeMidnightIst = new DateTimeImmutable('2026-12-31 18:29:59', new DateTimeZone('UTC'));
$atMidnightIst = new DateTimeImmutable('2026-12-31 18:30:00', new DateTimeZone('UTC'));
ref_check(complaint_reference_year_ist(null, $beforeMidnightIst) === 2026, '23:59:59 IST Dec 31 remains 2026');
ref_check(complaint_reference_year_ist(null, $atMidnightIst) === 2027, '00:00:00 IST Jan 1 rolls over to 2027');

// 4. Normalization helper
ref_check(normalize_complaint_reference_input('  tcgrp0125202600001  ') === 'TCGRP0125202600001', 'Normalizes lowercase tcgrp reference');
ref_check(normalize_complaint_reference_input(' 47484 ') === '47484', 'Preserves legacy numeric reference unchanged');

// 5. Transaction requirement
$noTxnThrew = false;
try {
    allocate_tcgrp_reference($pdo, 1, 13, 2098);
} catch (RuntimeException) {
    $noTxnThrew = true;
}
ref_check($noTxnThrew, 'Allocation outside active transaction throws RuntimeException');

// 6. Sequential multi-ward increment, year rollover, collision guard & rollback safety
$wardZone2 = $pdo->query('SELECT id, zone_id, ward_no FROM wards WHERE zone_id = 2 ORDER BY id LIMIT 1')->fetch(PDO::FETCH_ASSOC);
$catRow = $pdo->query('SELECT id, department_id FROM complaint_categories WHERE is_active = 1 ORDER BY id LIMIT 1')->fetch(PDO::FETCH_ASSOC);
ref_check((bool) $wardZone2 && (bool) $catRow, 'Local test metadata present');

$z2WardNo = parse_zone_or_ward_number((string) $wardZone2['ward_no'], 'ward');
$expectedZ2Prefix = sprintf('TCGRP02%02d209800003', $z2WardNo);

$pdo->exec('DELETE FROM complaint_reference_sequences WHERE year_key IN (2098, 2099)');
$pdo->exec("DELETE FROM complaints WHERE reference_no LIKE 'TCGRP%2098%' OR reference_no LIKE 'TCGRP%2099%' OR reference_no = '47484'");

try {
    // 6a. Rollback does not consume sequence
    $pdo->beginTransaction();
    $rRollback = allocate_tcgrp_reference($pdo, 1, 13, 2098);
    ref_check($rRollback === 'TCGRP0125209800001', 'Pre-rollback sequence starts at 00001');
    $pdo->rollBack();

    $seqAfterRollback = $pdo->prepare('SELECT last_seq FROM complaint_reference_sequences WHERE year_key = 2098');
    $seqAfterRollback->execute();
    ref_check($seqAfterRollback->fetchColumn() === false, 'Rolled-back transaction leaves year counter unconsumed');

    // 6b. Multi-ward sequential city-wide increments in year 2098 + rollover to 2099
    $pdo->beginTransaction();
    $a1 = allocate_tcgrp_reference($pdo, 1, 13, 2098); // Zone 1, Ward 25 -> 00001
    $a2 = allocate_tcgrp_reference($pdo, 1, 5, 2098);  // Zone 1, Ward 12 -> 00002
    $a3 = allocate_tcgrp_reference($pdo, (int) $wardZone2['zone_id'], (int) $wardZone2['id'], 2098); // Zone 2 -> 00003
    $b1 = allocate_tcgrp_reference($pdo, 1, 13, 2099); // Rollover year 2099 -> 00001
    $pdo->commit();

    ref_check($a1 === 'TCGRP0125209800001', 'Seq 1 in zone 1 ward 25');
    ref_check($a2 === 'TCGRP0112209800002', 'Seq 2 city-wide in zone 1 ward 12');
    ref_check($a3 === $expectedZ2Prefix, 'Seq 3 city-wide in zone 2');
    ref_check($b1 === 'TCGRP0125209900001', 'Year 2099 rollover resets counter to 00001');

    // 6c. Collision skip guard (insert TCGRP0125209800004 manually, next alloc skips to 00005)
    $pdo->prepare(
        "INSERT INTO complaints (reference_no, citizen_name, mobile_no, ward_id, zone_id, department_id, category_id, description_english, status, source)
         VALUES ('TCGRP0125209800004', 'Collision Test', '7094569940', 13, 1, ?, ?, 'Collision guard test', 'Registered', 'Website')"
    )->execute([(int) $catRow['department_id'], (int) $catRow['id']]);

    $pdo->beginTransaction();
    $a5 = allocate_tcgrp_reference($pdo, 1, 13, 2098);
    $pdo->commit();
    ref_check($a5 === 'TCGRP0125209800005', 'Collision guard skips pre-existing TCGRP0125209800004 -> 00005');

    // 7. Backward compatibility for numeric 46712 + synthetic 47484 + lowercase tcgrp tracking lookup
    $t46712 = sctrack_target($pdo, 'reference', '46712');
    ref_check($t46712 !== null && $t46712['complaint_id'] === 971454 && $t46712['reference'] === '46712', 'Existing complaint 46712 tracking lookup works');

    $pdo->beginTransaction();
    $pdo->prepare(
        "INSERT INTO complaints (reference_no, citizen_name, mobile_no, ward_id, zone_id, department_id, category_id, description_english, status, source)
         VALUES ('47484', 'Legacy Compat Test', '7094569940', 13, 1, ?, ?, 'Legacy ref test', 'Registered', 'Website')"
    )->execute([(int) $catRow['department_id'], (int) $catRow['id']]);
    $t47484 = sctrack_target($pdo, 'reference', '47484');
    ref_check($t47484 !== null && $t47484['reference'] === '47484', 'Numeric reference 47484 tracking lookup works');
    $pdo->rollBack();

    $tLower = sctrack_target($pdo, 'reference', 'tcgrp0125209800004');
    ref_check($tLower !== null && $tLower['reference'] === 'TCGRP0125209800004', 'Lowercase tcgrp... input resolves to canonical uppercase record');

    // 8. SMS helper compatibility with 18-char TCGRP reference
    $pubSms = scsms_message('public', 'TCGRP0125202600001', null);
    $allocSms = scsms_message('allocation', 'TCGRP0125202600001', 'New Road');
    ref_check($pubSms !== null && str_contains($pubSms, 'TCGRP0125202600001'), 'scsms_message(public) accepts 18-char TCGRP reference');
    ref_check($allocSms !== null && str_contains($allocSms, 'TCGRP0125202600001'), 'scsms_message(allocation) accepts 18-char TCGRP reference');
} finally {
    $pdo->exec('DELETE FROM complaint_reference_sequences WHERE year_key IN (2098, 2099)');
    $pdo->exec("DELETE FROM complaints WHERE reference_no LIKE 'TCGRP%2098%' OR reference_no LIKE 'TCGRP%2099%' OR reference_no = '47484'");
}

echo "PASS={$passed}, FAIL={$failed}\n";
exit($failed > 0 ? 1 : 0);
