<?php
declare(strict_types=1);

require_once __DIR__ . '/complaint-creation.php';
require_once __DIR__ . '/complaint-evidence.php';
require_once __DIR__ . '/gps-location.php';
require_once __DIR__ . '/complaint-categories.php';

/**
 * Resolve environment-isolated Commissioner bridge configuration outside webroot.
 * Never loads local.json on LIVE or live.json on LOCAL.
 */
function scbridge_config(): array
{
    $root = strtolower(str_replace('\\', '/', (string) realpath(__DIR__ . '/..')));
    $host = strtoupper((string) gethostname());
    $isLocal = $root === 'd:/xampp/htdocs/test/smartcitytiruppur'
        && $host !== 'ICCCSERVER1'
        && defined('APP_ENV') && APP_ENV === 'local'
        && defined('DB_HOST') && in_array(DB_HOST, ['127.0.0.1', 'localhost'], true)
        && defined('DB_NAME') && DB_NAME === 'smartcitytiruppur';

    $isLive = $root === 'd:/xampp/htdocs/smartcitytiruppur'
        && $host === 'ICCCSERVER1'
        && defined('DB_HOST') && in_array(DB_HOST, ['127.0.0.1', 'localhost'], true)
        && defined('DB_NAME') && DB_NAME === 'smartcitytiruppur';

    if (!$isLocal && !$isLive) {
        return ['enabled' => false];
    }

    $file = $isLive ? 'D:/SmartCity_Bridge/live.json' : 'D:/SmartCity_Bridge/local.json';
    if (!is_file($file) || !is_readable($file) || filesize($file) > 16384) {
        return ['enabled' => false];
    }

    $cfg = json_decode((string) file_get_contents($file), true);
    if (!is_array($cfg) || ($cfg['enabled'] ?? false) !== true) {
        return ['enabled' => false];
    }

    return $cfg;
}

/**
 * Verify X-Bridge-Token in constant time without disclosing expected secret material.
 */
function scbridge_verify_token(array $cfg, ?string $provided): bool
{
    $expected = $cfg['token'] ?? null;
    if (($cfg['enabled'] ?? false) !== true || !is_string($expected) || strlen($expected) < 32) {
        return false;
    }
    if (!is_string($provided) || $provided === '') {
        return false;
    }

    return hash_equals($expected, trim($provided));
}

/**
 * Return active SmartCity zones, wards (with real zone_no & ward_no labels),
 * departments, and active complaint categories.
 */
function scbridge_fetch_options(PDO $pdo): array
{
    $zones = $pdo->query(
        'SELECT id, zone_no, zone_name FROM zones WHERE is_active = 1 ORDER BY id ASC'
    )->fetchAll(PDO::FETCH_ASSOC);

    $wardsRaw = $pdo->query(
        'SELECT w.id, w.zone_id, w.ward_no, w.ward_name, z.zone_no, z.zone_name
         FROM wards w
         JOIN zones z ON z.id = w.zone_id AND z.is_active = 1
         WHERE w.is_active = 1
         ORDER BY z.id ASC, CAST(REGEXP_REPLACE(w.ward_no, "[^0-9]", "") AS UNSIGNED) ASC, w.id ASC'
    )->fetchAll(PDO::FETCH_ASSOC);

    $wards = [];
    foreach ($wardsRaw as $w) {
        $zoneLabel = trim((string) $w['zone_no']);
        $wardLabel = trim((string) $w['ward_no']);
        $w['id'] = (int) $w['id'];
        $w['zone_id'] = (int) $w['zone_id'];
        $w['zone_number'] = parse_zone_or_ward_number($zoneLabel, 'zone');
        $w['ward_number'] = parse_zone_or_ward_number($wardLabel, 'ward');
        $w['display_label'] = $zoneLabel . ' / ' . $wardLabel;
        $wards[] = $w;
    }

    $departments = $pdo->query(
        'SELECT id, department_name FROM departments WHERE is_active = 1 ORDER BY department_name ASC, id ASC'
    )->fetchAll(PDO::FETCH_ASSOC);
    foreach ($departments as &$d) {
        $d['id'] = (int) $d['id'];
    }
    unset($d);

    $categoriesRaw = $pdo->query(
        'SELECT cc.id, cc.department_id, d.department_name, cc.category_name, cc.sla_days
         FROM complaint_categories cc
         JOIN departments d ON d.id = cc.department_id AND d.is_active = 1
         WHERE cc.is_active = 1
         ORDER BY d.department_name ASC, cc.category_name ASC, cc.id ASC'
    )->fetchAll(PDO::FETCH_ASSOC);

    $categories = [];
    foreach ($categoriesRaw as $c) {
        $catName = trim((string) ($c['category_name'] ?? ''));
        if ($catName === '' || !complaint_category_is_meaningful($catName)) {
            continue;
        }
        $categories[] = [
            'id' => (int) $c['id'],
            'department_id' => (int) $c['department_id'],
            'department_name' => (string) $c['department_name'],
            'category_name' => $catName,
            'sla_days' => (int) $c['sla_days'],
        ];
    }

    $splitCategories = complaint_category_split($categories);
    $mainIds = $splitCategories['main_ids'];
    $nameCounts = $splitCategories['name_counts'];

    $annotateCategory = static function (array $item) use ($mainIds, $nameCounts): array {
        $id = (int) ($item['id'] ?? 0);
        $name = (string) ($item['category_name'] ?? '');
        $item['is_common'] = isset($mainIds[$id]);
        $item['has_duplicate_name'] = (($nameCounts[complaint_category_normalize($name)] ?? 0) > 1);
        return $item;
    };

    $categories = array_map($annotateCategory, $categories);
    $commonCategories = array_map($annotateCategory, $splitCategories['common']);
    $otherCategories = array_map($annotateCategory, $splitCategories['other']);

    return [
        'zones' => $zones,
        'wards' => $wards,
        'departments' => $departments,
        'categories' => $categories,
        'common_categories' => $commonCategories,
        'other_categories' => $otherCategories,
    ];
}

/**
 * Resolve finite GPS coordinates to active SmartCity Zone and Ward via official GIS boundaries.
 */
function scbridge_resolve_location(PDO $pdo, mixed $latInput, mixed $lngInput): array
{
    $lat = filter_var($latInput, FILTER_VALIDATE_FLOAT);
    $lng = filter_var($lngInput, FILTER_VALIDATE_FLOAT);
    if (!is_float($lat) || !is_float($lng)
        || !is_finite($lat) || !is_finite($lng)
        || $lat < -90 || $lat > 90 || $lng < -180 || $lng > 180) {
        throw new InvalidArgumentException('Invalid latitude or longitude coordinates.');
    }

    $matched = scgps_resolve_active_ward($pdo, $lat, $lng);
    if ($matched === null) {
        return [
            'ok' => true,
            'matched' => false,
            'zone_id' => null,
            'zone_no' => null,
            'ward_id' => null,
            'ward_no' => null,
            'ward_name' => null,
            'message' => 'GPS coordinates are outside Tiruppur ward boundaries. Please select Zone and Ward manually.',
        ];
    }

    return [
        'ok' => true,
        'matched' => true,
        'zone_id' => (int) $matched['zone_id'],
        'zone_no' => (string) $matched['zone_no'],
        'ward_id' => (int) $matched['ward_id'],
        'ward_no' => (string) $matched['ward_no'],
        'ward_name' => (string) ($matched['ward_name'] ?? ''),
        'message' => 'Auto-filled from GPS: ' . $matched['zone_no'] . ' / ' . $matched['ward_no'] . ' (editable)',
    ];
}

/**
 * Strictly validate an uploaded JPG, JPEG, PNG, or WEBP inspection image.
 *
 * @return array<int, array<string, mixed>>
 */
function scbridge_validate_photo(?array $file): array
{
    if ($file === null || !isset($file['error']) || (int) $file['error'] === UPLOAD_ERR_NO_FILE) {
        return [];
    }

    if ((int) $file['error'] !== UPLOAD_ERR_OK) {
        throw new InvalidArgumentException('Inspection photo upload failed (error code ' . (int) $file['error'] . ').');
    }

    $tmp = $file['tmp_name'] ?? null;
    $rawName = $file['name'] ?? null;
    if (!is_string($tmp) || !is_string($rawName) || !is_file($tmp)) {
        throw new InvalidArgumentException('Invalid inspection photo upload.');
    }
    if (PHP_SAPI !== 'cli' && !is_uploaded_file($tmp)) {
        throw new InvalidArgumentException('Invalid HTTP uploaded inspection photo.');
    }

    $size = filesize($tmp);
    $maxBytes = defined('MAX_UPLOAD_BYTES') ? (int) MAX_UPLOAD_BYTES : 5 * 1024 * 1024;
    if (!$size || $size > $maxBytes) {
        throw new InvalidArgumentException('Inspection photo exceeds allowed upload size.');
    }

    $cleanName = preg_replace('/[\x00-\x1f\x7f]/u', '', basename(str_replace('\\', '/', $rawName)));
    if (!$cleanName || mb_strlen($cleanName, 'UTF-8') > 255) {
        throw new InvalidArgumentException('Invalid inspection photo filename.');
    }

    $allowedMimeToExt = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];
    $ext = strtolower(pathinfo($cleanName, PATHINFO_EXTENSION));
    if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true)) {
        throw new InvalidArgumentException('Only JPG, JPEG, PNG, and WEBP inspection photos are allowed.');
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = (string) ($finfo->file($tmp) ?: '');
    if (!isset($allowedMimeToExt[$mime])) {
        throw new InvalidArgumentException('Unsupported inspection photo MIME type.');
    }

    $imgInfo = @getimagesize($tmp);
    if (!$imgInfo || ($imgInfo['mime'] ?? '') !== $mime) {
        throw new InvalidArgumentException('Uploaded inspection photo is corrupted or invalid.');
    }

    return [[
        'tmp_name' => $tmp,
        'original_name' => $cleanName,
        'mime_type' => $mime,
        'extension' => $allowedMimeToExt[$mime],
        'size' => (int) $size,
        'copy' => PHP_SAPI === 'cli',
    ]];
}

/**
 * Normalize an inspector name for case-insensitive, whitespace-insensitive matching.
 */
function scbridge_normalize_inspector_key(string $name): string
{
    $collapsed = preg_replace('/\s+/u', ' ', trim($name));
    return mb_strtolower((string) ($collapsed ?? ''), 'UTF-8');
}

/**
 * Resolve the submitting inspector's mobile number from bridge config,
 * falling back to default_mobile if no inspector_mobiles entry matches.
 */
function scbridge_resolve_inspector_mobile(array $cfg, string $inspectorName): string
{
    $targetKey = scbridge_normalize_inspector_key($inspectorName);
    $map = $cfg['inspector_mobiles'] ?? null;

    if ($targetKey !== '' && is_array($map)) {
        foreach ($map as $rawKey => $rawMobile) {
            if (!is_string($rawKey) || (!is_string($rawMobile) && !is_int($rawMobile))) {
                continue;
            }
            if (scbridge_normalize_inspector_key($rawKey) === $targetKey) {
                $candidate = normalize_mobile((string) $rawMobile);
                if (!preg_match('/^[6-9][0-9]{9}$/D', $candidate)) {
                    throw new RuntimeException('Bridge inspector_mobiles configuration for "' . $rawKey . '" is invalid.');
                }
                return $candidate;
            }
        }
    }

    $fallback = normalize_mobile((string) ($cfg['default_mobile'] ?? ''));
    if (!preg_match('/^[6-9][0-9]{9}$/D', $fallback)) {
        throw new RuntimeException('Bridge default_mobile configuration is invalid.');
    }

    return $fallback;
}

/**
 * Book a new SmartCity complaint for a Commissioner inspection idempotently.
 */
function scbridge_book_inspection(PDO $pdo, array $cfg, array $input, ?array $photoFile = null): array
{
    $inspectionId = trim((string) ($input['inspection_id'] ?? ''));
    if ($inspectionId === '' || strlen($inspectionId) > 64 || !preg_match('/^[A-Za-z0-9\/_-]{3,64}$/D', $inspectionId)) {
        throw new InvalidArgumentException('Invalid or missing inspection_id.');
    }

    $inspectorName = trim((string) ($input['inspector_name'] ?? ''));
    if ($inspectorName === '' || mb_strlen($inspectorName, 'UTF-8') > 250) {
        throw new InvalidArgumentException('Invalid or missing inspector_name.');
    }

    $inspectionDate = trim((string) ($input['inspection_date'] ?? ''));
    if ($inspectionDate !== '' && !valid_date($inspectionDate)) {
        throw new InvalidArgumentException('Invalid inspection_date.');
    }

    $wardId = (int) ($input['ward_id'] ?? 0);
    $requestedDeptId = isset($input['department_id']) ? (int) $input['department_id'] : 0;
    $categoryId = (int) ($input['category_id'] ?? 0);
    $description = trim((string) ($input['description'] ?? ''));
    if ($wardId <= 0 || $categoryId <= 0 || $description === '') {
        throw new InvalidArgumentException('ward_id, category_id, and description are required.');
    }
    if (!mb_check_encoding($description, 'UTF-8') || mb_strlen($description, 'UTF-8') > 10000) {
        throw new InvalidArgumentException('Description must be valid UTF-8 text within 10,000 characters.');
    }

    $catStmt = $pdo->prepare(
        'SELECT cc.id, cc.department_id, cc.category_name, d.department_name
         FROM complaint_categories cc
         JOIN departments d ON d.id = cc.department_id AND d.is_active = 1
         WHERE cc.id = ? AND cc.is_active = 1 LIMIT 1'
    );
    $catStmt->execute([$categoryId]);
    $catRow = $catStmt->fetch(PDO::FETCH_ASSOC);
    if (!$catRow || preg_match('/[^\s\p{Z}\p{Pd}\x{2212}]/u', (string) $catRow['category_name']) !== 1) {
        throw new InvalidArgumentException('Selected complaint category is invalid or inactive.');
    }
    $departmentId = (int) $catRow['department_id'];
    $departmentName = (string) $catRow['department_name'];
    $categoryName = (string) $catRow['category_name'];
    if ($requestedDeptId > 0 && $requestedDeptId !== $departmentId) {
        throw new InvalidArgumentException('Provided department_id does not match the selected category.');
    }

    $mobile = scbridge_resolve_inspector_mobile($cfg, $inspectorName);

    $wardStmt = $pdo->prepare(
        'SELECT w.id, w.zone_id, w.ward_no, z.zone_no
         FROM wards w
         JOIN zones z ON z.id = w.zone_id AND z.is_active = 1
         WHERE w.id = ? AND w.is_active = 1 LIMIT 1'
    );
    $wardStmt->execute([$wardId]);
    $ward = $wardStmt->fetch(PDO::FETCH_ASSOC);
    if (!$ward) {
        throw new InvalidArgumentException('Selected ward is invalid or inactive.');
    }
    $zoneId = (int) $ward['zone_id'];
    if (isset($input['zone_id']) && (int) $input['zone_id'] > 0 && (int) $input['zone_id'] !== $zoneId) {
        throw new InvalidArgumentException('zone_id does not match the selected ward.');
    }

    $latRaw = trim((string) ($input['latitude'] ?? ''));
    $lonRaw = trim((string) ($input['longitude'] ?? ''));
    $latitude = ($latRaw !== '' && is_numeric($latRaw)) ? substr($latRaw, 0, 100) : '';
    $longitude = ($lonRaw !== '' && is_numeric($lonRaw)) ? substr($lonRaw, 0, 100) : '';

    $locationText = trim((string) ($input['location_text'] ?? ''));
    $areaSummary = trim((string) $ward['zone_no']) . ' / ' . trim((string) $ward['ward_no']);
    $address = $locationText !== '' ? mb_substr($locationText, 0, 1000, 'UTF-8') : $areaSummary;
    $landmark = $locationText !== '' ? mb_substr($locationText, 0, 500, 'UTF-8') : $areaSummary;

    $validFiles = scbridge_validate_photo($photoFile);

    $lockName = 'scbridge_' . hash('sha256', $inspectionId);
    if ((int) $pdo->query("SELECT GET_LOCK(" . $pdo->quote($lockName) . ", 5)")->fetchColumn() !== 1) {
        throw new RuntimeException('Unable to lock inspection booking. Please retry.');
    }

    $writtenFiles = [];
    try {
        $existingStmt = $pdo->prepare(
            'SELECT l.complaint_id, l.reference_no, o.officer_name,
                    c.department_id, d.department_name, c.category_id, cc.category_name,
                    c.zone_id, z.zone_no, c.ward_id, w.ward_no
             FROM commissioner_inspection_links l
             JOIN complaints c ON c.id = l.complaint_id AND c.is_deleted = 0
             JOIN departments d ON d.id = c.department_id
             JOIN complaint_categories cc ON cc.id = c.category_id
             JOIN zones z ON z.id = c.zone_id
             JOIN wards w ON w.id = c.ward_id
             LEFT JOIN officers o ON o.id = c.assigned_officer_id
             WHERE l.inspection_id = ? LIMIT 1'
        );
        $existingStmt->execute([$inspectionId]);
        $existing = $existingStmt->fetch(PDO::FETCH_ASSOC);
        if ($existing) {
            return [
                'ok' => true,
                'complaint_id' => (int) $existing['complaint_id'],
                'reference_no' => (string) $existing['reference_no'],
                'assigned_officer_name' => (string) ($existing['officer_name'] ?? ''),
                'department_id' => (int) $existing['department_id'],
                'department_name' => (string) $existing['department_name'],
                'category_id' => (int) $existing['category_id'],
                'category_name' => (string) $existing['category_name'],
                'zone_id' => (int) $existing['zone_id'],
                'zone_no' => (string) $existing['zone_no'],
                'ward_id' => (int) $existing['ward_id'],
                'ward_no' => (string) $existing['ward_no'],
                'already_booked' => true,
            ];
        }

        $pdo->beginTransaction();

        $detail = mb_substr(
            'Inspection ' . $inspectionId . ' | ' . $inspectorName . ($inspectionDate !== '' ? ' (' . $inspectionDate . ')' : ''),
            0,
            255,
            'UTF-8'
        );

        $created = create_smartcity_complaint($pdo, [
            'citizen_name' => $inspectorName,
            'mobile_no' => $mobile,
            'email' => null,
            'communication_address' => $address,
            'location_address' => $address,
            'landmark' => $landmark,
            'door_no' => 'Field Inspection',
            'assessment_no' => null,
            'latitude' => $latitude,
            'longitude' => $longitude,
            'ward_id' => $wardId,
            'zone_id' => $zoneId,
            'department_id' => $departmentId,
            'category_id' => $categoryId,
            'description' => $description,
            'source' => 'By Commissioner',
            'submission_source_detail' => $detail,
            'actor' => null,
            'registration_channel' => 'Commissioner Bridge',
            'history_remarks' => 'Complaint registered via Commissioner Inspection Portal (' . $inspectionId . ').',
        ], $validFiles, $writtenFiles);

        $pdo->prepare(
            'INSERT INTO commissioner_inspection_links (inspection_id, complaint_id, reference_no)
             VALUES (?, ?, ?)'
        )->execute([$inspectionId, $created['complaint_id'], $created['reference_no']]);

        $pdo->commit();

        audit_log(null, 'commissioner_bridge_booked', 'complaint', $created['complaint_id'], [
            'inspection_id' => $inspectionId,
            'reference_no' => $created['reference_no'],
        ]);

        return [
            'ok' => true,
            'complaint_id' => $created['complaint_id'],
            'reference_no' => $created['reference_no'],
            'assigned_officer_name' => (string) ($created['assigned_officer']['officer_name'] ?? ''),
            'department_id' => $departmentId,
            'department_name' => $departmentName,
            'category_id' => $categoryId,
            'category_name' => $categoryName,
            'zone_id' => $zoneId,
            'zone_no' => (string) $ward['zone_no'],
            'ward_id' => $wardId,
            'ward_no' => (string) $ward['ward_no'],
            'already_booked' => false,
        ];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        foreach ($writtenFiles as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }
        throw $e;
    } finally {
        $pdo->query('SELECT RELEASE_LOCK(' . $pdo->quote($lockName) . ')');
    }
}
