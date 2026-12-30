<?php
declare(strict_types=1);

/**
 * Ray-casting Point-in-Polygon check using [lng, lat] ring coordinates.
 */
function scgps_point_in_polygon(array $point, array $ring): bool
{
    $x = (float) $point[0];
    $y = (float) $point[1];
    $inside = false;
    $count = count($ring);

    for ($i = 0, $j = $count - 1; $i < $count; $j = $i++) {
        $xi = (float) $ring[$i][0];
        $yi = (float) $ring[$i][1];
        $xj = (float) $ring[$j][0];
        $yj = (float) $ring[$j][1];

        $intersect = (($yi > $y) !== ($yj > $y))
            && ($x < ($xj - $xi) * ($y - $yi) / ($yj - $yi) + $xi);
        if ($intersect) {
            $inside = !$inside;
        }
    }

    return $inside;
}

/**
 * Check whether [lng, lat] lies inside a polygon ring array (outer ring minus optional holes).
 */
function scgps_point_in_polygon_rings(array $point, array $rings): bool
{
    if (empty($rings[0]) || !scgps_point_in_polygon($point, $rings[0])) {
        return false;
    }

    $ringCount = count($rings);
    for ($r = 1; $r < $ringCount; $r++) {
        if (!empty($rings[$r]) && scgps_point_in_polygon($point, $rings[$r])) {
            return false;
        }
    }

    return true;
}

/**
 * Validate whether GPS coordinates fall within Tiruppur Municipal Corporation bounds.
 */
function scgps_in_tiruppur_bounds(float $lat, float $lng): bool
{
    return is_finite($lat) && is_finite($lng)
        && $lat >= 10.90 && $lat <= 11.30
        && $lng >= 77.10 && $lng <= 77.65;
}

/**
 * Match latitude/longitude against official Tiruppur Corporation GIS ward boundaries.
 *
 * @return array{ward_num: int, zone_num: int}|null
 */
function scgps_match_gis_ward(float $lat, float $lng): ?array
{
    if (!scgps_in_tiruppur_bounds($lat, $lng)) {
        return null;
    }

    $geoPath = __DIR__ . '/../assets/data/ward_boundaries.json';
    if (!is_file($geoPath)) {
        return null;
    }

    static $geoData = null;
    if ($geoData === null) {
        $raw = file_get_contents($geoPath);
        $geoData = is_string($raw) ? json_decode($raw, true) : null;
    }
    if (!isset($geoData['features']) || !is_array($geoData['features'])) {
        return null;
    }

    $point = [$lng, $lat];
    foreach ($geoData['features'] as $f) {
        if (isset($f['bbox']) && count($f['bbox']) === 4) {
            if ($lng < $f['bbox'][0] || $lng > $f['bbox'][2] || $lat < $f['bbox'][1] || $lat > $f['bbox'][3]) {
                continue;
            }
        }
        $geom = $f['geometry'] ?? [];
        $type = $geom['type'] ?? '';
        $coords = $geom['coordinates'] ?? [];
        $props = $f['properties'] ?? [];
        $wardNum = (int) ($props['Ward_Numbe'] ?? ($props['Name'] ?? 0));
        $zoneNum = (int) ($props['Zone'] ?? 0);

        if ($type === 'Polygon' && scgps_point_in_polygon_rings($point, $coords)) {
            return ['ward_num' => $wardNum, 'zone_num' => $zoneNum];
        }
        if ($type === 'MultiPolygon') {
            foreach ($coords as $poly) {
                if (is_array($poly) && scgps_point_in_polygon_rings($point, $poly)) {
                    return ['ward_num' => $wardNum, 'zone_num' => $zoneNum];
                }
            }
        }
    }

    return null;
}

/**
 * Resolve latitude/longitude against active SmartCity zones and wards using official GIS polygons.
 * Returns null when coordinates are outside Tiruppur ward boundaries.
 */
function scgps_resolve_active_ward(PDO $pdo, float $lat, float $lng): ?array
{
    $gisMatch = scgps_match_gis_ward($lat, $lng);
    if ($gisMatch === null || $gisMatch['ward_num'] <= 0) {
        return null;
    }

    $targetNum = $gisMatch['ward_num'];
    $wardPadded = sprintf('WARD-(%02d)', $targetNum);
    $wardUnpadded = sprintf('WARD-(%d)', $targetNum);
    $wardPlain = sprintf('WARD-%02d', $targetNum);

    $stmt = $pdo->prepare(
        'SELECT w.id AS ward_id, w.ward_no, w.ward_name, z.id AS zone_id, z.zone_no, z.zone_name
         FROM wards w
         JOIN zones z ON z.id = w.zone_id AND z.is_active = 1
         WHERE w.ward_no IN (?, ?, ?) AND w.is_active = 1
         LIMIT 1'
    );
    $stmt->execute([$wardPadded, $wardUnpadded, $wardPlain]);
    $matched = $stmt->fetch(PDO::FETCH_ASSOC);

    return $matched ?: null;
}
