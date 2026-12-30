<?php
declare(strict_types=1);
require_once __DIR__.'/officer-authority.php';
require_once __DIR__.'/complaint-display-status.php';

function e(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function url(string $path = ''): string
{
    $base = rtrim(BASE_URL, '/');
    $path = ltrim($path, '/');

    return $path === '' ? ($base ?: '/') : ($base . '/' . $path);
}

function redirect(string $path): never
{
    header('Location: ' . url($path));
    exit;
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf_token'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf_token" value="' . e(csrf_token()) . '">';
}

function verify_csrf(): void
{
    $token = $_POST['csrf_token'] ?? '';

    if (!is_string($token) || !hash_equals(csrf_token(), $token)) {
        http_response_code(419);
        exit('Your session token is invalid or expired. Refresh the page and try again.');
    }
}

function flash(string $type, string $message): void
{
    $_SESSION['flash'][] = ['type' => $type, 'message' => $message];
}

function consume_flashes(): array
{
    $messages = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);

    return is_array($messages) ? $messages : [];
}

function complaint_statuses(): array
{
    return [
        'Registered',
        'Assigned',
        'Acknowledged',
        'In Progress',
        'Resolved',
        'Closed',
        'Rejected',
        'Reopened',
    ];
}

function status_badge_class(string $status): string
{
    return match (strtolower(trim($status))) {
        'resolved', 'closed' => 'success',
        'rejected' => 'danger',
        'in progress', 'acknowledged' => 'primary',
        'assigned', 'reopened', 'pending' => 'warning',
        default => 'secondary',
    };
}

function normalize_mobile(string $mobile): string
{
    return preg_replace('/\D+/', '', $mobile) ?? '';
}

function mask_mobile(string $mobile): string
{
    $mobile = normalize_mobile($mobile);

    if (strlen($mobile) < 4) {
        return $mobile;
    }

    return str_repeat('*', max(0, strlen($mobile) - 4)) . substr($mobile, -4);
}

function valid_date(string $date): bool
{
    $object = DateTime::createFromFormat('Y-m-d', $date);

    return $object && $object->format('Y-m-d') === $date;
}

require_once __DIR__ . '/complaint-reference.php';

/**
 * Determine the floor for the five-digit complaint reference counter.
 * It is the higher of the largest existing numeric reference in the database
 * and 9999, so the very first number issued is at least five digits (10000).
 */
function reference_sequence_floor(PDO $pdo): int
{
    $max = $pdo->query(
        "SELECT COALESCE(MAX(CAST(reference_no AS UNSIGNED)), 0)
         FROM complaints WHERE reference_no REGEXP '^[0-9]+$'"
    )->fetchColumn();

    return max((int) $max, 9999);
}

/**
 * Allocate the next five-digit numeric complaint reference.
 *
 * MUST be called inside an active transaction: it uses SELECT ... FOR UPDATE
 * on the single-row complaint_reference_sequence counter so that two
 * simultaneous registrations can never receive the same number.
 *
 * - Continues from the highest existing numeric reference in the database.
 * - Skips any reference that already exists in the complaints table.
 * - Refuses to exceed 99999 (throws instead of silently emitting six digits).
 * - Does NOT modify, convert or delete any existing reference number.
 */
function allocate_complaint_reference(PDO $pdo): string
{
    if (!$pdo->inTransaction()) {
        throw new RuntimeException('Complaint reference allocation requires an active transaction.');
    }

    $row = $pdo->query(
        'SELECT last_reference FROM complaint_reference_sequence WHERE id = 1 FOR UPDATE'
    )->fetchColumn();

    if ($row === false) {
        $pdo->prepare('INSERT INTO complaint_reference_sequence (id, last_reference) VALUES (1, ?)')
            ->execute([reference_sequence_floor($pdo)]);
        $row = $pdo->query(
            'SELECT last_reference FROM complaint_reference_sequence WHERE id = 1 FOR UPDATE'
        )->fetchColumn();
    }

    $candidate = (int) $row + 1;
    $exists = $pdo->prepare('SELECT 1 FROM complaints WHERE reference_no = ? LIMIT 1');

    while (true) {
        if ($candidate > 99999) {
            throw new RuntimeException(
                'Complaint reference numbers have reached the maximum of 99999. '
                . 'Contact the system administrator to extend the reference series.'
            );
        }
        $exists->execute([(string) $candidate]);
        if ($exists->fetchColumn() === false) {
            break;
        }
        $candidate++;
    }

    $pdo->prepare('UPDATE complaint_reference_sequence SET last_reference = ? WHERE id = 1')
        ->execute([$candidate]);

    return (string) $candidate;
}

/**
 * Compatibility wrapper for complaint reference generation.
 * Always allocates the next unique continuous 5-digit number.
 */
function generate_reference_number(?int $complaintId = null, ?PDO $pdo = null): string
{
    $pdo = $pdo ?? db();
    if ($pdo->inTransaction()) {
        return allocate_complaint_reference($pdo);
    }

    $pdo->beginTransaction();
    try {
        $ref = allocate_complaint_reference($pdo);
        $pdo->commit();
        return $ref;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function log_message(string $message): void
{
    $line = '[' . date('Y-m-d H:i:s') . '] ' . $message . PHP_EOL;
    @file_put_contents(__DIR__ . '/../storage/logs/app.log', $line, FILE_APPEND);
}

function audit_log(
    ?int $userId,
    string $action,
    string $entityType = '',
    ?int $entityId = null,
    array $details = []
): void {
    try {
        $stmt = db()->prepare(
            'INSERT INTO audit_logs
             (user_id, action, entity_type, entity_id, details_json, ip_address, user_agent)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $userId,
            $action,
            $entityType,
            $entityId,
            json_encode($details, JSON_UNESCAPED_UNICODE),
            $_SERVER['REMOTE_ADDR'] ?? null,
            substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 500),
        ]);
    } catch (Throwable $exception) {
        log_message('Audit log failed: ' . $exception->getMessage());
    }
}

function setting(string $key, string $default = ''): string
{
    try {
        $stmt = db()->prepare('SELECT setting_value FROM system_settings WHERE setting_key = ? LIMIT 1');
        $stmt->execute([$key]);
        $value = $stmt->fetchColumn();

        return $value !== false ? (string) $value : $default;
    } catch (Throwable) {
        return $default;
    }
}

function current_language(): string
{
    $allowed = ['en', 'ta', 'hi', 'ml'];
    $requested = $_GET['lang'] ?? null;
    if (is_string($requested) && in_array($requested, $allowed, true)) {
        $_SESSION['language'] = $requested;
    }
    $saved = $_SESSION['language'] ?? 'en';
    return is_string($saved) && in_array($saved, $allowed, true) ? $saved : 'en';
}

function public_language_catalog(): array
{
    static $catalog = null;
    if ($catalog === null) {
        $path = __DIR__ . '/../languages/public.json';
        $raw = is_readable($path) ? file_get_contents($path) : false;
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        $catalog = is_array($decoded) ? $decoded : [];
        $overlayPath = __DIR__ . '/../languages/public-ui-overlay.json';
        if (is_readable($overlayPath)) {
            $overlay = json_decode(file_get_contents($overlayPath), true);
            if (is_array($overlay)) {
                foreach (['en','ta','hi','ml'] as $code) {
                    if (isset($overlay[$code]) && is_array($overlay[$code])) {
                        $catalog[$code] = array_replace($catalog[$code] ?? [], $overlay[$code]);
                    }
                }
            }
        }
    }
    return $catalog;
}

function t(string $key): string
{
    $catalog = public_language_catalog();
    return $catalog[current_language()][$key] ?? $catalog['en'][$key] ?? $key;
}

function public_language_link(string $language): string
{
    $query = [];
    foreach ($_GET as $key => $value) {
        // Preserve navigation and search parameters, never POST bodies.
        if ($key !== 'lang' && is_string($value)) $query[$key] = $value;
    }
    $query['lang'] = $language;
    return '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
}

function resolve_zone_id_for_ward(int $wardId): ?int
{
    if ($wardId <= 0) {
        return null;
    }

    $stmt = db()->prepare('SELECT zone_id FROM wards WHERE id = ? LIMIT 1');
    $stmt->execute([$wardId]);
    $zoneId = $stmt->fetchColumn();

    return $zoneId !== false ? (int) $zoneId : null;
}

function get_assigned_officer_for_complaint(int $complaintId): ?array
{
    $stmt = db()->prepare(
        'SELECT o.id, o.officer_name, o.designation, o.mobile_no, o.email, c.due_at
         FROM complaints c
         JOIN officers o ON o.id = c.assigned_officer_id
         WHERE c.id = ? LIMIT 1'
    );
    $stmt->execute([$complaintId]);
    $row = $stmt->fetch();

    return $row ?: null;
}

/**
 * Keep a registered complaint with a real accountable assignee when the PDF
 * specialist lookup is not ready. The intake employee is NOT asserted to have
 * the PDF Stage 1 designation. A human must review and route specialist work.
 * The caller MUST own a transaction and the complaint row remains locked.
 */
function lock_active_assignment_officer(PDO $pdo,int $officerId): bool {
    if(!$pdo->inTransaction())throw new LogicException('Assignment requires a transaction.');
    $q=$pdo->prepare('SELECT is_active FROM officers WHERE id=? FOR UPDATE');
    $q->execute([$officerId]);return (int)$q->fetchColumn()===1;
}

function assign_complaint_to_intake(
    int $complaintId,int $departmentId,int $categoryId,int $wardId,?int $zoneId=null
): ?int {
    $pdo=db();
    $state=$pdo->prepare(
        'SELECT status,is_deleted,assigned_officer_id,department_id,category_id,ward_id,zone_id
         FROM complaints WHERE id=? FOR UPDATE'
    );
    $state->execute([$complaintId]);
    $c=$state->fetch(PDO::FETCH_ASSOC);
    if(!$c || $c['status']!=='Registered' || (int)$c['is_deleted']!==0
       || $c['assigned_officer_id']!==null
       || (int)$c['department_id']!==$departmentId
       || (int)$c['category_id']!==$categoryId
       || (int)$c['ward_id']!==$wardId) return null;
    $zoneId=$zoneId?:resolve_zone_id_for_ward($wardId);
    if((int)$c['zone_id']!==(int)$zoneId
       || !valid_complaint_routing_context($pdo,$departmentId,$categoryId,(int)$zoneId,$wardId))return null;
    $history=$pdo->prepare(
        'SELECT (SELECT COUNT(*) FROM complaint_assignments WHERE complaint_id=?) AS assignments,
                (SELECT COUNT(*) FROM complaint_escalations WHERE complaint_id=?) AS escalations'
    );
    $history->execute([$complaintId,$complaintId]);
    $counts=$history->fetch(PDO::FETCH_ASSOC);
    if((int)$counts['assignments']!==0 || (int)$counts['escalations']!==0)return null;

    $quarantineReason = function_exists('pdf_stage1_quarantined_reason')
        ? pdf_stage1_quarantined_reason($categoryId)
        : null;
    if ($quarantineReason !== null) {
        // Quarantined categories must NEVER bypass routing quarantine via general ward/department intake staff.
        $selected = configured_central_intake_officer($pdo);
        $route = 'Quarantined category (' . $quarantineReason . ') - manual administrative review required';
    } else {
        $candidates=department_intake_candidates($pdo,$departmentId,$categoryId,$wardId);
        $selected=pdf_pick_least_loaded_officer($pdo,$candidates);
        $route='Department intake fallback - specialist routing review required';
        if(!$selected){
            // Never invent an accountable employee or treat Officer #1 as intake.
            $selected=configured_central_intake_officer($pdo);
            $route='Central intake fallback - specialist routing review required';
        }
    }
    if(!$selected)return null;
    $officerId=(int)$selected['id'];
    if(!lock_active_assignment_officer($pdo,$officerId))return null;
    $pdo->prepare(
        'INSERT INTO complaint_assignments
         (complaint_id,officer_id,assigned_by,assigned_at,is_current)
         VALUES (?,?,NULL,NOW(),1)'
    )->execute([$complaintId,$officerId]);
    $pdo->prepare(
        "UPDATE complaints SET assigned_officer_id=?,status='Assigned',updated_at=NOW()
         WHERE id=?"
    )->execute([$officerId,$complaintId]);
    $pdo->prepare(
        'INSERT INTO complaint_status_history
         (complaint_id,old_status,new_status,remarks,changed_by)
         VALUES (?, ?, ?, ?, NULL)'
    )->execute([$complaintId,'Registered','Assigned',
        'Automatically assigned to intake Officer #'.$officerId.'; '.$route.'. Not a PDF Stage 1 specialist assignment.']);
    log_message("Complaint {$complaintId} assigned to intake Officer #{$officerId}; specialist review required");
    return $officerId;
}

function assign_officer_for_complaint(
    int $complaintId,
    int $departmentId,
    int $categoryId,
    int $wardId,
    ?int $zoneId = null
): ?int {
    $pdo = db();

    // Both public registration and retry must be idempotent. The caller's
    // transaction keeps this row locked during the subsequent writes.
    $stateStmt = $pdo->prepare(
        'SELECT status, is_deleted, assigned_officer_id
         FROM complaints WHERE id = ? FOR UPDATE'
    );
    $stateStmt->execute([$complaintId]);
    $state = $stateStmt->fetch(PDO::FETCH_ASSOC);
    if (!$state || $state['status'] !== 'Registered'
        || (int)$state['is_deleted'] !== 0 || $state['assigned_officer_id'] !== null) {
        log_message("Stage 1 allocation skipped: complaint {$complaintId} is not open and unassigned");
        return null;
    }
    $historyStmt = $pdo->prepare(
        'SELECT
          (SELECT COUNT(*) FROM complaint_assignments WHERE complaint_id=? AND is_current=1) AS current_count,
          (SELECT COUNT(*) FROM complaint_escalations WHERE complaint_id=?) AS escalation_count'
    );
    $historyStmt->execute([$complaintId, $complaintId]);
    $history = $historyStmt->fetch(PDO::FETCH_ASSOC);
    if ((int)$history['current_count'] !== 0 || (int)$history['escalation_count'] !== 0) {
        log_message("Stage 1 allocation skipped: inconsistent assignment/escalation history for complaint {$complaintId}");
        return null;
    }

    if ($zoneId === null || $zoneId <= 0) {
        $zoneId = resolve_zone_id_for_ward($wardId);
    }

    // Do not route across an invalid category/department or ward/zone pairing.
    if (!valid_complaint_routing_context($pdo,$departmentId,$categoryId,(int)$zoneId,$wardId)) {
        log_message("Initial assignment blocked: invalid routing context for complaint {$complaintId}");
        return null;
    }

    // Registration must use the PDF's FIRST STAGE period, not the total
    // category resolution period or an old seeded department default.
    $policy=pdf_policy_routing_ready($pdo,$categoryId);
    $firstStage=$policy===null?null:pdf_policy_stage($policy,1);
    if(!$firstStage || (int)$firstStage['period_days']<=0) {
        log_message("Initial allocation blocked: missing or invalid PDF Stage 1 policy for complaint {$complaintId}");
        return null;
    }

    $quarantineReason = pdf_stage1_quarantined_reason($categoryId);
    if ($quarantineReason !== null) {
        log_message("Initial allocation quarantined for complaint {$complaintId}: {$quarantineReason}");
        return null;
    }

    $officerId = null;
    $officerName = null;
    $customSlaDays = null;
    $allocationSource = 'System auto-allocation';

    // Tier 1: Exact Department Allocation rule (Department + Category + Zone + Ward + Stage 1)
    if ($zoneId !== null && $zoneId > 0) {
        try {
            $allocStmt = $pdo->prepare(
                'SELECT da.officer_id, da.escalation_days, o.officer_name
                 FROM department_allocations da
                 JOIN officers o ON o.id = da.officer_id AND o.is_active = 1
                 WHERE da.department_id = ?
                   AND da.category_id = ?
                   AND da.zone_id = ?
                   AND da.ward_id = ?
                   AND da.stage_no = 1
                   AND da.is_active = 1
                 LIMIT 1'
            );
            $allocStmt->execute([$departmentId, $categoryId, $zoneId, $wardId]);
            $allocRow = $allocStmt->fetch();
            if ($allocRow) {
                $officerId = (int) $allocRow['officer_id'];
                $officerName = (string) $allocRow['officer_name'];
                $customSlaDays = (int) $allocRow['escalation_days'];
                $allocationSource = 'Department Allocation rule (Stage 1)';
            }
        } catch (Throwable $exception) {
            log_message('department_allocations lookup skipped: ' . $exception->getMessage());
        }
    }

    // An explicit exact rule cannot be silently bypassed if it points to
    // an unapproved officer. Keep the complaint unassigned for review.
    if ($officerId !== null && !officer_stage_authorized(
        $pdo, $categoryId, 1, $officerId, $departmentId, $wardId
    )) {
        log_message("Exact Stage 1 allocation denied for complaint {$complaintId}: ineligible officer {$officerId}");
        return null;
    }

    // Use the existing active category/department/ward mappings and PDF role.
    // If several are eligible, allocate to the least-loaded officer rather than
    // leaving a valid complaint pending. Prefer exact ward coverage to citywide.
    if ($officerId === null) {
        try {
            $candidates = pdf_routing_candidates($pdo,$categoryId,1,$departmentId,$wardId);
            $selected = pdf_pick_least_loaded_officer($pdo,$candidates);
            if ($selected !== null) {
                $officerId = (int)$selected['id'];
                $officerName = (string)$selected['officer_name'];
                $allocationSource = 'Mapped PDF Stage 1 least-loaded officer (ward-first)';
            }
        } catch (Throwable $error) {
            log_message("Mapped officer selection failed for complaint {$complaintId}: ".$error->getMessage());
            return null;
        }
    }

    if ($officerId === null) {
        log_message("Initial assignment pending: no eligible mapped officer for complaint {$complaintId}");
        return null;
    }
    // Do not bypass the PDF stage role or existing scope maps.
    if (!officer_stage_authorized($pdo,$categoryId,1,$officerId,$departmentId,$wardId)) {
        log_message("Initial assignment blocked: ineligible Stage 1 officer {$officerId} for complaint {$complaintId}");
        return null;
    }

    // The officer's actual designation must satisfy the exact PDF role unless
    // explicitly authorized by a verified department_allocations rule.
    $titleLookup=$pdo->prepare('SELECT designation FROM officers WHERE id=? LIMIT 1');
    $titleLookup->execute([$officerId]);
    $designation=$titleLookup->fetchColumn();
    $hasExactRule = has_verified_exact_allocation_rule($pdo, $departmentId, $categoryId, $wardId, 1, $officerId);
    if($designation===false || (!$hasExactRule && !pdf_policy_role_matches((string)$firstStage['role_label'],(string)$designation))) {
        log_message("Initial officer role mismatch for complaint {$complaintId}; PDF requires " . $firstStage['role_label']);
        return null;
    }
    // An exact ward-rule SLA that disagrees with the reviewed PDF must be
    // explicitly reconciled; do not silently override it.
    if($customSlaDays!==null && $customSlaDays !== (int)$firstStage['period_days']) {
        log_message("Exact allocation SLA conflicts with PDF Stage 1 for complaint {$complaintId}");
        return null;
    }
    $customSlaDays=(int)$firstStage['period_days'];

    if(!lock_active_assignment_officer($pdo,(int)$officerId))return null;
    $assignedAt = date('Y-m-d H:i:s');
    // Ensure idempotent assignment row in complaint_assignments
    $pdo->prepare(
        'UPDATE complaint_assignments SET is_current = 0, unassigned_at = ?
         WHERE complaint_id = ? AND is_current = 1'
    )->execute([$assignedAt, $complaintId]);

    $pdo->prepare(
        'INSERT INTO complaint_assignments
         (complaint_id, officer_id, assigned_by, assigned_at, is_current)
         VALUES (?, ?, NULL, ?, 1)'
    )->execute([$complaintId, $officerId, $assignedAt]);

    if ($customSlaDays !== null && $customSlaDays > 0) {
        $dueDate = date('Y-m-d H:i:s', strtotime($assignedAt . ' +' . $customSlaDays . ' days'));
        $pdo->prepare(
            "UPDATE complaints SET assigned_officer_id = ?, status = 'Assigned', due_at = ? WHERE id = ?"
        )->execute([$officerId, $dueDate, $complaintId]);
    } else {
        $pdo->prepare(
            "UPDATE complaints SET assigned_officer_id = ?, status = 'Assigned' WHERE id = ?"
        )->execute([$officerId, $complaintId]);
    }

    $remarks = sprintf(
        'Automatically allocated to %s (%s).',
        $officerName ?: ('Officer #' . $officerId),
        $allocationSource
    );

    $pdo->prepare(
        'INSERT INTO complaint_status_history
         (complaint_id, old_status, new_status, remarks, changed_by)
         VALUES (?, ?, ?, ?, NULL)'
    )->execute([$complaintId, 'Registered', 'Assigned', $remarks]);

    return $officerId;
}
