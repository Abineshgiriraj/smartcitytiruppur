<?php
declare(strict_types=1);

/**
 * Normalize citizen/staff reference_no search inputs without altering legacy numeric IDs.
 */
function normalize_complaint_reference_input(string $raw): string
{
    $trimmed = trim($raw);
    if ($trimmed === '') {
        return '';
    }

    if (preg_match('/^[A-Za-z][A-Za-z0-9_-]*$/D', $trimmed)) {
        return strtoupper($trimmed);
    }

    return $trimmed;
}

/**
 * Resolve the 4-digit calendar year in Asia/Kolkata (IST) timezone.
 *
 * Accepts optional year/timestamp overrides strictly for automated tests.
 */
function complaint_reference_year_ist(?int $yearOverride = null, ?DateTimeInterface $now = null): int
{
    if ($yearOverride !== null) {
        if ($yearOverride < 2000 || $yearOverride > 9999) {
            throw new InvalidArgumentException("Invalid year override for complaint reference: {$yearOverride}.");
        }
        return $yearOverride;
    }

    $ist = new DateTimeZone('Asia/Kolkata');
    $dt = $now !== null
        ? DateTimeImmutable::createFromInterface($now)->setTimezone($ist)
        : new DateTimeImmutable('now', $ist);

    return (int) $dt->format('Y');
}

/**
 * Parse a single positive integer zone or ward number from labels such as
 * "ZONE - 01" or "WARD-(25)". Fails loudly if missing or ambiguous.
 */
function parse_zone_or_ward_number(string $rawLabel, string $kind): int
{
    $label = trim($rawLabel);
    if ($label === '' || !preg_match_all('/\d+/', $label, $matches) || count($matches[0]) !== 1) {
        throw new RuntimeException("Unable to extract unique {$kind} number from '{$rawLabel}'.");
    }

    $number = (int) $matches[0][0];
    if ($number <= 0) {
        throw new RuntimeException("Extracted {$kind} number must be positive from '{$rawLabel}'.");
    }

    return $number;
}

/**
 * Load authoritative real zone and ward numbers for the given zone_id and ward_id.
 * Never falls back to internal primary-key IDs.
 *
 * @return array{zone_no: int, ward_no: int}
 */
function resolve_complaint_area_numbers(PDO $pdo, int $zoneId, int $wardId): array
{
    if ($zoneId <= 0 || $wardId <= 0) {
        throw new RuntimeException("Valid zone_id and ward_id are required (got zone_id={$zoneId}, ward_id={$wardId}).");
    }

    $zStmt = $pdo->prepare('SELECT id, zone_no FROM zones WHERE id = ? LIMIT 1');
    $zStmt->execute([$zoneId]);
    $zone = $zStmt->fetch(PDO::FETCH_ASSOC);
    if (!$zone) {
        throw new RuntimeException("Zone record not found for zone_id={$zoneId}.");
    }

    $wStmt = $pdo->prepare('SELECT id, zone_id, ward_no FROM wards WHERE id = ? LIMIT 1');
    $wStmt->execute([$wardId]);
    $ward = $wStmt->fetch(PDO::FETCH_ASSOC);
    if (!$ward) {
        throw new RuntimeException("Ward record not found for ward_id={$wardId}.");
    }

    if (array_key_exists('zone_id', $ward) && $ward['zone_id'] !== null && (int) $ward['zone_id'] !== (int) $zone['id']) {
        throw new RuntimeException(
            "Ward #{$wardId} belongs to zone #{$ward['zone_id']}, which does not match selected zone #{$zoneId}."
        );
    }

    return [
        'zone_no' => parse_zone_or_ward_number((string) ($zone['zone_no'] ?? ''), 'zone'),
        'ward_no' => parse_zone_or_ward_number((string) ($ward['ward_no'] ?? ''), 'ward'),
    ];
}

/**
 * Format TCGRP{ZZ}{WW}{YYYY}{NNNNN} without truncating multi-digit overflow values.
 */
function format_tcgrp_reference(int $zoneNo, int $wardNo, int $year, int $seq): string
{
    if ($zoneNo <= 0 || $wardNo <= 0 || $year < 2000 || $year > 9999 || $seq <= 0) {
        throw new InvalidArgumentException('Invalid components for TCGRP complaint reference formatting.');
    }

    return sprintf('TCGRP%02d%02d%04d%05d', $zoneNo, $wardNo, $year, $seq);
}

/**
 * Concurrency-safe sequential reference allocation inside an active DB transaction.
 *
 * Uses InnoDB row locking on complaint_reference_sequences(year_key) so counters
 * roll over automatically per calendar year in IST and roll back cleanly on failure.
 */
function allocate_tcgrp_reference(
    PDO $pdo,
    int $zoneId,
    int $wardId,
    ?int $yearOverride = null,
    ?DateTimeInterface $now = null
): string {
    if (!$pdo->inTransaction()) {
        throw new RuntimeException('TCGRP complaint reference allocation requires an active transaction.');
    }

    $area = resolve_complaint_area_numbers($pdo, $zoneId, $wardId);
    $year = complaint_reference_year_ist($yearOverride, $now);

    $pdo->prepare('INSERT IGNORE INTO complaint_reference_sequences (year_key, last_seq) VALUES (?, 0)')
        ->execute([$year]);

    $lockStmt = $pdo->prepare('SELECT last_seq FROM complaint_reference_sequences WHERE year_key = ? FOR UPDATE');
    $lockStmt->execute([$year]);
    $lastSeq = $lockStmt->fetchColumn();
    if ($lastSeq === false) {
        throw new RuntimeException("Unable to lock complaint reference sequence for year {$year}.");
    }

    $candidateSeq = (int) $lastSeq + 1;
    $existsStmt = $pdo->prepare('SELECT 1 FROM complaints WHERE reference_no = ? LIMIT 1');

    while (true) {
        $reference = format_tcgrp_reference($area['zone_no'], $area['ward_no'], $year, $candidateSeq);
        $existsStmt->execute([$reference]);
        if ($existsStmt->fetchColumn() === false) {
            break;
        }
        $candidateSeq++;
    }

    $pdo->prepare('UPDATE complaint_reference_sequences SET last_seq = ? WHERE year_key = ?')
        ->execute([$candidateSeq, $year]);

    return $reference;
}
