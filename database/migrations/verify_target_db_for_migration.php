<?php
declare(strict_types=1);

/**
 * Read-only target-database pre-flight validator for 2026_12_verified_allocation_and_officers.sql.
 * Ensures target DB officer IDs, names, designations, active flags, wards, departments, and categories
 * match the verified migration manifest BEFORE modifying any mapping tables (never assumes local == LIVE).
 *
 * Usage:
 *   php database/migrations/verify_target_db_for_migration.php --expect-db=smartcitytiruppur
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

require_once __DIR__ . '/../../includes/bootstrap.php';

$expectDb = null;
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--expect-db=([A-Za-z0-9_]+)$/D', $arg, $m)) {
        $expectDb = $m[1];
        continue;
    }
    fwrite(STDERR, "Unknown argument: {$arg}\n");
    exit(2);
}

$pdo = db();
$actualDb = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
if ($expectDb !== null && strcasecmp($actualDb, $expectDb) !== 0) {
    fwrite(STDERR, "ABORTED: Connected to '{$actualDb}', expected '{$expectDb}'.\n");
    exit(2);
}

$migPath = __DIR__ . '/2026_12_verified_allocation_and_officers.sql';
$sql = @file_get_contents($migPath);
if ($sql === false) {
    fwrite(STDERR, "Unable to read migration SQL: {$migPath}\n");
    exit(2);
}

$extractTuples = static function (string $tableName) use ($sql): array {
    $marker = "INSERT INTO `{$tableName}`";
    $pos = strpos($sql, $marker);
    if ($pos === false) {
        return [];
    }
    $end = strpos($sql, ";\n", $pos);
    $chunk = substr($sql, $pos, $end !== false ? ($end - $pos) : null);
    $lines = preg_split('/\R/', $chunk) ?: [];
    $tuples = [];
    foreach ($lines as $line) {
        $line = trim($line);
        if (preg_match('/^\((.+)\)[,;]?$/', $line, $m)) {
            $tuples[] = $m[1];
        }
    }
    return $tuples;
};

$errors = [];

// 1. Validate all officers referenced in _preflight_expected_officers
$offTuples = $extractTuples('_preflight_expected_officers');
$offChecked = 0;
$offStmt = $pdo->prepare('SELECT id, officer_name, designation, is_active FROM officers WHERE id = ? LIMIT 1');
foreach ($offTuples as $tuple) {
    if (!preg_match("/^(\d+),\s*'((?:[^'\\\\]|\\\\.)*)',\s*'((?:[^'\\\\]|\\\\.)*)'$/", trim($tuple), $m)) {
        continue;
    }
    $id = (int)$m[1];
    $expName = str_replace(["\\'", "\\\\"], ["'", "\\"], $m[2]);
    $expDesig = str_replace(["\\'", "\\\\"], ["'", "\\"], $m[3]);
    $offChecked++;
    $offStmt->execute([$id]);
    $row = $offStmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        $errors[] = "Officer #{$id} missing on target DB (expected '{$expName}' / '{$expDesig}')";
    } elseif ((int)$row['is_active'] !== 1
        || strtoupper(trim((string)$row['officer_name'])) !== strtoupper(trim($expName))
        || strtoupper(trim((string)$row['designation'])) !== strtoupper(trim($expDesig))) {
        $errors[] = sprintf(
            "Officer #%d mismatch: expected [%s | %s | active=1], got [%s | %s | active=%d]",
            $id, $expName, $expDesig, $row['officer_name'], $row['designation'], (int)$row['is_active']
        );
    }
}

// 2. Validate wards
$wardTuples = $extractTuples('_preflight_expected_wards');
$wardChecked = 0;
$wardStmt = $pdo->prepare('SELECT id, zone_id, is_active FROM wards WHERE id = ? LIMIT 1');
foreach ($wardTuples as $tuple) {
    if (!preg_match('/^(\d+),\s*(\d+)$/', trim($tuple), $m)) continue;
    $wid = (int)$m[1];
    $expZid = (int)$m[2];
    $wardChecked++;
    $wardStmt->execute([$wid]);
    $row = $wardStmt->fetch(PDO::FETCH_ASSOC);
    if (!$row || (int)$row['is_active'] !== 1 || (int)$row['zone_id'] !== $expZid) {
        $errors[] = "Ward #{$wid} zone/active mismatch (expected zone {$expZid})";
    }
}

// 3. Validate departments
$deptTuples = $extractTuples('_preflight_expected_depts');
$deptChecked = 0;
$deptStmt = $pdo->prepare('SELECT id, department_name, is_active FROM departments WHERE id = ? LIMIT 1');
foreach ($deptTuples as $tuple) {
    if (!preg_match("/^(\d+),\s*'((?:[^'\\\\]|\\\\.)*)'$/", trim($tuple), $m)) continue;
    $did = (int)$m[1];
    $expD = str_replace(["\\'", "\\\\"], ["'", "\\"], $m[2]);
    $deptChecked++;
    $deptStmt->execute([$did]);
    $row = $deptStmt->fetch(PDO::FETCH_ASSOC);
    if (!$row || (int)$row['is_active'] !== 1 || strtoupper(trim((string)$row['department_name'])) !== strtoupper(trim($expD))) {
        $errors[] = "Department #{$did} name/active mismatch (expected '{$expD}')";
    }
}

// 4. Validate categories
$catTuples = $extractTuples('_preflight_expected_cats');
$catChecked = 0;
$catStmt = $pdo->prepare('SELECT id, department_id, is_active FROM complaint_categories WHERE id = ? LIMIT 1');
foreach ($catTuples as $tuple) {
    if (!preg_match("/^(\d+),\s*(\d+),\s*'/", trim($tuple), $m)) continue;
    $cid = (int)$m[1];
    $expDid = (int)$m[2];
    $catChecked++;
    $catStmt->execute([$cid]);
    $row = $catStmt->fetch(PDO::FETCH_ASSOC);
    if (!$row || (int)$row['is_active'] !== 1 || (int)$row['department_id'] !== $expDid) {
        $errors[] = "Category #{$cid} department/active mismatch (expected dept {$expDid})";
    }
}

echo sprintf(
    "[PREFLIGHT] DB=%s | verified officers=%d wards=%d depts=%d cats=%d | mismatches=%d\n",
    $actualDb, $offChecked, $wardChecked, $deptChecked, $catChecked, count($errors)
);
if ($errors) {
    foreach (array_slice($errors, 0, 20) as $err) {
        echo "  [ERROR] {$err}\n";
    }
    exit(1);
}
echo "[PREFLIGHT] PASSED: Target DB identities match migration manifest.\n";
exit(0);
