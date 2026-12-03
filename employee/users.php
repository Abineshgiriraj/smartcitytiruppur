<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/officer-reconciliation.php';
require_once __DIR__ . '/../includes/officer-login-contacts.php';

$currentUser = require_roles(['Super Admin', 'Admin']);
require_permission('users.view');
$pageTitle = 'Users & Roles Management';
$errors = [];

$isSuperAdmin = ($currentUser['role'] === 'Super Admin');
$emailOptionalReady = user_email_nullable(db());

/**
 * Validate and normalize user account payload for create and edit flows.
 */
function validate_user_account_input(PDO $pdo, array $post, bool $isEdit, int $excludeUserId, bool $isSuperAdmin): array
{
    $name = trim((string)($post['full_name'] ?? ''));
    $rawEmail = strtolower(trim((string)($post['email'] ?? '')));
    $mobile = normalize_mobile((string)($post['mobile_no'] ?? ''));
    $password = (string)($post['password'] ?? '');
    $role = trim((string)($post['role'] ?? ''));
    $departmentId = (int)($post['department_id'] ?? 0);
    $zoneId = (int)($post['zone_id'] ?? 0);
    $wardId = (int)($post['ward_id'] ?? 0);
    $officerId = (int)($post['officer_id'] ?? 0);

    $roles = known_user_roles();
    $isOfficerRole = in_array($role, ['Field Officer', 'Officer'], true);

    if ($name === '') {
        throw new RuntimeException('Full Name is required.');
    }
    if (!in_array($role, $roles, true)) {
        throw new RuntimeException('Please select a valid user role.');
    }
    if ($role === 'Super Admin' && !$isSuperAdmin) {
        throw new RuntimeException('Only a Super Administrator can assign the Super Admin role.');
    }
    if (!preg_match('/^[6-9][0-9]{9}$/D', $mobile)) {
        throw new RuntimeException('A valid 10-digit mobile number starting with 6, 7, 8, or 9 is mandatory.');
    }

    $email = null;
    if ($rawEmail !== '') {
        if (!filter_var($rawEmail, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('The entered email address is invalid.');
        }
        $emailStmt = $pdo->prepare('SELECT id FROM users WHERE email = ? AND id <> ? LIMIT 1');
        $emailStmt->execute([$rawEmail, $excludeUserId]);
        if ($emailStmt->fetchColumn()) {
            throw new RuntimeException('This email address is already registered to another user account.');
        }
        $email = $rawEmail;
    }

    $phoneStmt = $pdo->prepare('SELECT id FROM users WHERE mobile_no = ? AND id <> ? LIMIT 1');
    $phoneStmt->execute([$mobile, $excludeUserId]);
    if ($phoneStmt->fetchColumn()) {
        throw new RuntimeException('This mobile number is already registered to an existing login account.');
    }

    if (!$isEdit) {
        if (!$isOfficerRole && strlen($password) < 8) {
            throw new RuntimeException('A password of at least 8 characters is required for administrative/staff accounts.');
        }
        if ($isOfficerRole && $password !== '' && strlen($password) < 8) {
            throw new RuntimeException('If supplying a password for an officer, it must contain at least 8 characters.');
        }
    } else {
        if ($password !== '' && strlen($password) < 8) {
            throw new RuntimeException('If changing the password, it must contain at least 8 characters.');
        }
    }

    if ($isOfficerRole && $officerId > 0) {
        $checkOfficer = $pdo->prepare('
            SELECT o.id, o.user_id, o.is_active, dm.department_id
            FROM officers o
            LEFT JOIN officer_department_map dm ON dm.officer_id = o.id
            WHERE o.id = ?
            LIMIT 1
        ');
        $checkOfficer->execute([$officerId]);
        $masterOfficer = $checkOfficer->fetch(PDO::FETCH_ASSOC);

        if (!$masterOfficer) {
            throw new RuntimeException('Selected officer profile could not be found.');
        }
        $linkedTo = $masterOfficer['user_id'] !== null ? (int)$masterOfficer['user_id'] : 0;
        if ($linkedTo !== 0 && $linkedTo !== $excludeUserId) {
            throw new RuntimeException('Selected officer profile is already linked to another user account.');
        }
        if ((int)$masterOfficer['is_active'] !== 1 && $linkedTo !== $excludeUserId) {
            throw new RuntimeException('Selected officer profile is inactive and cannot be newly linked.');
        }
        if (!$departmentId && $masterOfficer['department_id']) {
            $departmentId = (int)$masterOfficer['department_id'];
        }
    } elseif ($isOfficerRole && !$isEdit && $officerId <= 0) {
        throw new RuntimeException('Please select an active municipal officer profile to link to this Field Officer account.');
    }

    return [
        'full_name'     => $name,
        'email'         => $email,
        'mobile_no'     => $mobile,
        'password'      => $password,
        'role'          => $role,
        'is_officer'    => $isOfficerRole,
        'department_id' => $departmentId,
        'zone_id'       => $zoneId,
        'ward_id'       => $wardId,
        'officer_id'    => $isOfficerRole ? $officerId : 0,
    ];
}

// -------------------------------------------------------------
// Handle Single User Creation & Actions
// -------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_permission('users.manage');
    verify_csrf();
    $action = $_POST['action'] ?? '';
    $pdo = db();

    try {
        if ($action === 'create_user') {
            $data = validate_user_account_input($pdo, $_POST, false, 0, $isSuperAdmin);
            $passwordHash = password_hash($data['password'] !== '' ? $data['password'] : bin2hex(random_bytes(32)), PASSWORD_DEFAULT);

            $pdo->beginTransaction();

            $insertStmt = $pdo->prepare(
                'INSERT INTO users
                 (full_name, email, mobile_no, password_hash, role, department_id, zone_id, ward_id, is_active, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1, NOW(), NOW())'
            );
            $insertStmt->execute([
                $data['full_name'],
                $data['email'],
                $data['mobile_no'],
                $passwordHash,
                $data['role'],
                $data['department_id'] ?: null,
                $data['zone_id'] ?: null,
                $data['ward_id'] ?: null,
            ]);
            $newUserId = (int)$pdo->lastInsertId();

            if ($data['is_officer'] && $data['officer_id'] > 0) {
                $link = $pdo->prepare('UPDATE officers SET user_id = ? WHERE id = ? AND user_id IS NULL');
                $link->execute([$newUserId, $data['officer_id']]);
                if ($link->rowCount() !== 1) {
                    throw new RuntimeException('Failed to reserve officer profile link; please try again.');
                }
            }

            $pdo->commit();
            audit_log((int)$currentUser['id'], 'user_created', 'user', $newUserId, ['role' => $data['role'], 'mobile_no' => $data['mobile_no']]);
            flash('success', "Account for '{$data['full_name']}' created successfully." . ($data['officer_id'] > 0 ? " Linked to Officer #{$data['officer_id']}." : ""));
        } elseif ($action === 'edit_officer_contacts') {
            edit_officer_login_contacts($pdo, $currentUser, $_POST);
            flash('success', 'Officer login details saved. Existing officer assignments are unchanged.');
        } elseif ($action === 'edit_user') {
            if (!$isSuperAdmin) {
                throw new RuntimeException('Only a Super Administrator can edit login accounts.');
            }
            $userId = (int)($_POST['user_id'] ?? 0);
            if ($userId <= 0) {
                throw new RuntimeException('Invalid user account specified.');
            }

            $existingStmt = $pdo->prepare('SELECT * FROM users WHERE id = ? LIMIT 1');
            $existingStmt->execute([$userId]);
            $existingUser = $existingStmt->fetch(PDO::FETCH_ASSOC);
            if (!$existingUser) {
                throw new RuntimeException('User account not found.');
            }
            if ($existingUser['role'] === 'Super Admin' && !$isSuperAdmin) {
                throw new RuntimeException('Only a Super Administrator can edit a Super Admin account.');
            }

            $isSelf = ($userId === (int)$currentUser['id']);
            // Preserve self role & active status so administrator cannot lock themselves out
            $postInput = $_POST;
            if ($isSelf) {
                $postInput['role'] = $existingUser['role'];
            }
            $newActive = $isSelf ? (int)$existingUser['is_active'] : ((int)($_POST['is_active'] ?? 1) ? 1 : 0);

            if ($existingUser['role'] === 'Super Admin' && ((string)$postInput['role'] !== 'Super Admin' || $newActive === 0)) {
                $cntStmt = $pdo->prepare("SELECT COUNT(*) FROM users WHERE role = 'Super Admin' AND is_active = 1 AND id <> ?");
                $cntStmt->execute([$userId]);
                if ((int)$cntStmt->fetchColumn() === 0) {
                    throw new RuntimeException('Cannot disable or demote the last active Super Admin account.');
                }
            }

            $data = validate_user_account_input($pdo, $postInput, true, $userId, $isSuperAdmin);

            $pdo->beginTransaction();

            $params = [
                $data['full_name'],
                $data['email'],
                $data['mobile_no'],
                $data['role'],
                $data['department_id'] ?: null,
                $data['zone_id'] ?: null,
                $data['ward_id'] ?: null,
                $newActive,
            ];
            $passwordSql = '';
            if ($data['password'] !== '') {
                $passwordSql = ', password_hash = ?';
                $params[] = password_hash($data['password'], PASSWORD_DEFAULT);
            }
            $params[] = $userId;

            $pdo->prepare(
                "UPDATE users
                 SET full_name = ?, email = ?, mobile_no = ?, role = ?, department_id = ?, zone_id = ?, ward_id = ?, is_active = ?{$passwordSql}, updated_at = NOW()
                 WHERE id = ?"
            )->execute($params);

            // Reconcile officer link cleanly
            $currentLinkedStmt = $pdo->prepare('SELECT id FROM officers WHERE user_id = ?');
            $currentLinkedStmt->execute([$userId]);
            $currentlyLinkedIds = array_map('intval', $currentLinkedStmt->fetchAll(PDO::FETCH_COLUMN));

            $desiredOfficerId = $data['is_officer'] ? (int)$data['officer_id'] : 0;
            foreach ($currentlyLinkedIds as $cid) {
                if ($cid !== $desiredOfficerId) {
                    $pdo->prepare('UPDATE officers SET user_id = NULL WHERE id = ? AND user_id = ?')->execute([$cid, $userId]);
                }
            }
            if ($desiredOfficerId > 0 && !in_array($desiredOfficerId, $currentlyLinkedIds, true)) {
                $link = $pdo->prepare('UPDATE officers SET user_id = ? WHERE id = ? AND user_id IS NULL');
                $link->execute([$userId, $desiredOfficerId]);
                if ($link->rowCount() !== 1) {
                    throw new RuntimeException('Failed to update officer profile link; please try again.');
                }
            }

            $pdo->commit();
            audit_log((int)$currentUser['id'], 'user_updated', 'user', $userId, [
                'role'       => $data['role'],
                'mobile_no'  => $data['mobile_no'],
                'is_active'  => $newActive,
                'officer_id' => $desiredOfficerId,
            ]);
            flash('success', "Login account '{$data['full_name']}' (#{$userId}) updated successfully.");
        } elseif ($action === 'delete_user') {
            if (!$isSuperAdmin) {
                throw new RuntimeException('Only a Super Administrator can delete login accounts.');
            }
            $userId = (int)($_POST['user_id'] ?? 0);
            if ($userId <= 0) {
                throw new RuntimeException('Invalid user account specified.');
            }
            if ($userId === (int)$currentUser['id']) {
                throw new RuntimeException('You cannot delete the currently signed-in administrator account.');
            }

            $pdo->beginTransaction();

            $targetStmt = $pdo->prepare('SELECT id, full_name, mobile_no, email, role, is_active FROM users WHERE id = ? LIMIT 1 FOR UPDATE');
            $targetStmt->execute([$userId]);
            $targetUser = $targetStmt->fetch(PDO::FETCH_ASSOC);
            if (!$targetUser) {
                throw new RuntimeException('User account not found.');
            }
            if ($targetUser['role'] === 'Super Admin' && !$isSuperAdmin) {
                throw new RuntimeException('Only a Super Administrator can delete a Super Admin account.');
            }
            if ($targetUser['role'] === 'Super Admin' && (int)$targetUser['is_active'] === 1) {
                $superCntStmt = $pdo->prepare("SELECT COUNT(*) FROM users WHERE role = 'Super Admin' AND is_active = 1 AND id <> ?");
                $superCntStmt->execute([$userId]);
                if ((int)$superCntStmt->fetchColumn() === 0) {
                    throw new RuntimeException('Cannot delete the last active Super Admin account.');
                }
            }

            // Respect ON DELETE RESTRICT governance audit tables cleanly
            $stageApprovalsStmt = $pdo->prepare('SELECT COUNT(*) FROM officer_stage_approvals WHERE approved_by = ?');
            $stageApprovalsStmt->execute([$userId]);
            $policyApprovalsStmt = $pdo->prepare('SELECT COUNT(*) FROM pdf_escalation_policies WHERE approved_by = ?');
            $policyApprovalsStmt->execute([$userId]);
            if ((int)$stageApprovalsStmt->fetchColumn() > 0 || (int)$policyApprovalsStmt->fetchColumn() > 0) {
                throw new RuntimeException('This account is recorded as an official approver on stage approvals or escalation policies and cannot be deleted. Disable the account instead.');
            }

            // Unlink any associated officer profile before deleting login row
            $pdo->prepare('UPDATE officers SET user_id = NULL WHERE user_id = ?')->execute([$userId]);
            $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$userId]);

            $pdo->commit();
            audit_log((int)$currentUser['id'], 'user_deleted', 'user', $userId, [
                'deleted_name'   => $targetUser['full_name'],
                'deleted_mobile' => $targetUser['mobile_no'],
                'deleted_role'   => $targetUser['role'],
            ]);
            flash('success', "Login account '{$targetUser['full_name']}' (#{$userId}) deleted successfully.");
        } elseif ($action === 'toggle_user') {
            $userId = (int)($_POST['user_id'] ?? 0);

            if ($userId <= 0 || $userId === (int)$currentUser['id']) {
                throw new RuntimeException('You cannot disable the current active administrator account.');
            }

            $pdo->prepare('UPDATE users SET is_active = IF(is_active = 1, 0, 1), updated_at = NOW() WHERE id = ?')->execute([$userId]);
            flash('success', 'User account status updated.');
        } elseif ($action === 'unlink_officer') {
            $officerId = (int)($_POST['officer_id'] ?? 0);
            if ($officerId > 0) {
                $pdo->prepare('UPDATE officers SET user_id = NULL WHERE id = ?')->execute([$officerId]);
                flash('success', 'Officer profile unlinked from login account.');
            }
        } elseif ($action === 'update_officer_phone') {
            $officerId = (int)($_POST['officer_id'] ?? 0);
            $newMobile = trim((string)($_POST['new_mobile'] ?? ''));
            $res = update_officer_phone_verified($pdo, $officerId, $newMobile, (int)$currentUser['id']);
            if ($res['ok']) {
                flash('success', $res['message']);
            } else {
                flash('danger', $res['message']);
            }
        }
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        flash('danger', $exception->getMessage());
    }

    $redirectParams = [];
    $retRole = trim((string)($_POST['return_role_filter'] ?? ''));
    $retSearch = trim((string)($_POST['return_user_search'] ?? ''));
    if ($retRole !== '') {
        $redirectParams['role_filter'] = $retRole;
    }
    if ($retSearch !== '') {
        $redirectParams['user_search'] = $retSearch;
    }
    redirect('employee/users.php' . ($redirectParams ? '?' . http_build_query($redirectParams) : ''));
}

// -------------------------------------------------------------
// Load Overview Data & Options (Strictly scoped to Verified Department Contacts)
// Accurate count of unique active official officers and their unique active login accounts.
// -------------------------------------------------------------
$officerStats = db()->query("
    SELECT 
        COUNT(DISTINCT o.id) AS total_officers,
        COUNT(DISTINCT CASE WHEN o.user_id IS NOT NULL AND u.is_active = 1 THEN o.id END) AS linked_officers,
        COUNT(DISTINCT CASE WHEN o.user_id IS NULL OR u.id IS NULL OR u.is_active = 0 THEN o.id END) AS unlinked_officers
    FROM officers o 
    JOIN officer_department_map odm ON odm.officer_id = o.id
    LEFT JOIN users u ON u.id = o.user_id
    WHERE o.is_active = 1
")->fetch(PDO::FETCH_ASSOC);

require_once __DIR__ . '/../includes/HistoricalAttachmentImporter.php';
$attachmentImporter = new HistoricalAttachmentImporter(db());
$attachmentStats = $attachmentImporter->getStats();

$totalUsersCount = (int)db()->query("SELECT COUNT(*) FROM users WHERE is_active = 1")->fetchColumn();

// Phone Number Reconciliation & Audit Data
$phoneAuditData = get_officer_phone_audit_data(db());

// Scopes
$departments = db()->query('SELECT id, department_name FROM departments WHERE is_active = 1 ORDER BY department_name')->fetchAll();
$zones = db()->query('SELECT id, zone_no FROM zones WHERE is_active = 1 ORDER BY zone_no')->fetchAll();
$wards = db()->query('SELECT id, ward_no FROM wards WHERE is_active = 1 ORDER BY ward_no')->fetchAll();

// Available unlinked officers for the unified form (searchable, only verified department contacts)
$officerSearch = trim((string)($_GET['officer_q'] ?? ''));
$officerQuery = db()->prepare('
    SELECT o.id, o.officer_name, o.designation, o.mobile_no, d.department_name, dm.department_id
    FROM officers o
    JOIN officer_department_map dm ON dm.officer_id = o.id
    JOIN departments d ON d.id = dm.department_id
    WHERE o.is_active = 1 AND o.user_id IS NULL
      AND (? = "" OR o.officer_name LIKE ? OR o.mobile_no LIKE ? OR CAST(o.id AS CHAR) = ?)
    GROUP BY o.id
    ORDER BY o.id ASC
    LIMIT 300
');
$likeSearch = '%' . $officerSearch . '%';
$officerQuery->execute([$officerSearch, $likeSearch, $likeSearch, $officerSearch]);
$availableOfficers = $officerQuery->fetchAll(PDO::FETCH_ASSOC);

// Filter users list
$userFilterRole = trim((string)($_GET['role_filter'] ?? ''));
$userSearch = trim((string)($_GET['user_search'] ?? ''));

$userConditions = ['1=1'];
$userParams = [];

if ($userFilterRole === 'field_officer') {
    $userConditions[] = "u.role IN ('Field Officer', 'Officer') AND u.is_active = 1";
} elseif ($userFilterRole === 'admin') {
    $userConditions[] = "u.role IN ('Super Admin', 'Admin', 'Commissioner', 'Department Head') AND u.is_active = 1";
} elseif ($userFilterRole === 'inactive') {
    $userConditions[] = "u.is_active = 0";
} elseif ($userFilterRole === 'all') {
    // Show all including inactive
} else {
    // Default view: active accounts only
    $userConditions[] = "u.is_active = 1";
}

if ($userSearch !== '') {
    $userConditions[] = "(u.full_name LIKE ? OR u.mobile_no LIKE ? OR u.email LIKE ?)";
    $likeUser = '%' . $userSearch . '%';
    $userParams[] = $likeUser;
    $userParams[] = $likeUser;
    $userParams[] = $likeUser;
}

$userWhere = implode(' AND ', $userConditions);
$usersQuery = db()->prepare("
    SELECT u.*, d.department_name, z.zone_no, w.ward_no,
           o.id as linked_officer_id, o.officer_name as linked_officer_name, o.designation as linked_designation
    FROM users u
    LEFT JOIN departments d ON d.id = u.department_id
    LEFT JOIN zones z ON z.id = u.zone_id
    LEFT JOIN wards w ON w.id = u.ward_id
    LEFT JOIN officers o ON o.user_id = u.id
    WHERE {$userWhere}
    ORDER BY u.id DESC
    LIMIT 100
");
$usersQuery->execute($userParams);
$users = $usersQuery->fetchAll(PDO::FETCH_ASSOC);

include __DIR__ . '/../includes/employee-header.php';
?>

<div class="d-flex flex-column flex-md-row align-items-md-center justify-content-between gap-3 mb-4">
    <div>
        <h1 class="h3 fw-bold mb-1">Users &amp; Roles Management</h1>
        <p class="text-muted mb-0">Create employee logins, bulk-provision mobile access for field officers, and manage roles</p>
    </div>
</div>

<!-- 1. Top KPI Summary Cards -->
<div class="row g-3 mb-4">
    <div class="col-sm-6 col-lg-3">
        <div class="card content-card border-0 shadow-sm p-3">
            <div class="d-flex align-items-center justify-content-between mb-2">
                <span class="text-muted small fw-semibold">Active Officers</span>
                <span class="badge bg-primary-subtle text-primary p-2 rounded-circle"><i class="bi bi-person-badge fs-5"></i></span>
            </div>
            <div class="h3 fw-bold mb-0 text-dark"><?php echo number_format((int)$officerStats['total_officers']); ?></div>
            <div class="text-muted small mt-1">Officers in municipal directory</div>
        </div>
    </div>

    <div class="col-sm-6 col-lg-3">
        <div class="card content-card border-0 shadow-sm p-3 border-start border-4 border-success">
            <div class="d-flex align-items-center justify-content-between mb-2">
                <span class="text-muted small fw-semibold">Officers with Login</span>
                <span class="badge bg-success-subtle text-success p-2 rounded-circle"><i class="bi bi-shield-check fs-5"></i></span>
            </div>
            <div class="h3 fw-bold mb-0 text-success" id="kpiLinkedCount"><?php echo number_format((int)$officerStats['linked_officers']); ?></div>
            <div class="text-muted small mt-1">Accounts ready for Mobile OTP login</div>
        </div>
    </div>

    <div class="col-sm-6 col-lg-3">
        <div class="card content-card border-0 shadow-sm p-3 border-start border-4 border-warning">
            <div class="d-flex align-items-center justify-content-between mb-2">
                <span class="text-muted small fw-semibold">Awaiting Logins</span>
                <span class="badge bg-warning-subtle text-warning p-2 rounded-circle"><i class="bi bi-hourglass-split fs-5"></i></span>
            </div>
            <div class="h3 fw-bold mb-0 text-warning" id="kpiUnlinkedCount"><?php echo number_format((int)$officerStats['unlinked_officers']); ?></div>
            <div class="text-muted small mt-1">Eligible for one-click bulk provisioning</div>
        </div>
    </div>

    <div class="col-sm-6 col-lg-3">
        <div class="card content-card border-0 shadow-sm p-3">
            <div class="d-flex align-items-center justify-content-between mb-2">
                <span class="text-muted small fw-semibold">Total User Accounts</span>
                <span class="badge bg-info-subtle text-info p-2 rounded-circle"><i class="bi bi-people fs-5"></i></span>
            </div>
            <div class="h3 fw-bold mb-0 text-dark" id="kpiTotalUsersCount"><?php echo number_format($totalUsersCount); ?></div>
            <div class="text-muted small mt-1">Staff, admins &amp; field officers</div>
        </div>
    </div>
</div>

<!-- 2. Historical Attachment Import Panel (Temporary Admin-Only) -->
<div class="card content-card border-0 shadow-sm mb-4" style="background: linear-gradient(135deg, #0e2a47 0%, #17426e 100%); color: #fff;">
    <div class="card-body p-4">
        <div class="d-flex flex-column flex-lg-row align-items-lg-center justify-content-between gap-3 mb-3">
            <div>
                <div class="d-flex align-items-center gap-2 mb-2">
                    <span class="badge bg-primary-subtle text-primary border border-primary px-2 py-1"><i class="bi bi-paperclip me-1"></i>Municipal Grievance Proofs</span>
                    <span class="badge bg-warning text-dark px-2 py-1"><i class="bi bi-clock-history me-1"></i>Temporary Migration Tool</span>
                    <span class="badge bg-light text-dark px-2 py-1">Auto-scan every 60s &bull; Resumable</span>
                </div>
                <h4 class="fw-bold mb-1 text-white">Historical Attachment Import</h4>
                <p class="text-white-50 mb-0 small">
                    Scanning source directory <code><?php echo e($attachmentImporter->getSourceDir()); ?></code>. Background worker verifies file identifiers against ICTS complaint records and safely attaches proofs.
                </p>
            </div>
            <div class="d-flex flex-wrap gap-2 align-items-center justify-content-lg-end">
                <?php if ($currentUser['role'] === 'Super Admin' || $currentUser['role'] === 'Admin'): ?>
                    <button type="button" class="btn btn-success fw-bold shadow-sm" id="btnStartAttachmentImport" onclick="attachmentImportAction('start_worker')">
                        <i class="bi bi-play-fill me-1"></i> Start Automatic Import
                    </button>
                    <button type="button" class="btn btn-warning fw-bold text-dark shadow-sm" id="btnPauseAttachmentImport" onclick="attachmentImportAction('pause_worker')">
                        <i class="bi bi-pause-fill me-1"></i> Pause
                    </button>
                    <button type="button" class="btn btn-info fw-bold text-dark shadow-sm" id="btnResumeAttachmentImport" onclick="attachmentImportAction('resume_worker')">
                        <i class="bi bi-play-circle me-1"></i> Resume
                    </button>
                    <button type="button" class="btn btn-outline-light" id="btnRefreshAttachmentStatus" onclick="refreshAttachmentStats(true)">
                        <i class="bi bi-arrow-clockwise me-1"></i> Refresh Status
                    </button>
                    <a href="historical-attachment-report.php" class="btn btn-outline-light">
                        <i class="bi bi-file-earmark-text me-1"></i> View Import Report
                    </a>
                <?php endif; ?>
            </div>
        </div>

        <!-- Metric Grid -->
        <div class="row g-2 mb-3 text-dark">
            <div class="col-6 col-md-4 col-xl-2">
                <div class="p-2 rounded bg-white shadow-sm text-center">
                    <div class="text-muted small">Total Files Detected</div>
                    <div class="fs-5 fw-bold text-dark" id="statTotalDetected"><?php echo number_format((int)$attachmentStats['total_detected']); ?></div>
                </div>
            </div>
            <div class="col-6 col-md-4 col-xl-2">
                <div class="p-2 rounded bg-white shadow-sm text-center border-bottom border-3 border-success">
                    <div class="text-muted small">Successfully Attached</div>
                    <div class="fs-5 fw-bold text-success" id="statAttached"><?php echo number_format((int)$attachmentStats['successfully_attached']); ?></div>
                </div>
            </div>
            <div class="col-6 col-md-4 col-xl-2">
                <div class="p-2 rounded bg-white shadow-sm text-center border-bottom border-3 border-warning">
                    <div class="text-muted small">Pending / Incomplete</div>
                    <div class="fs-5 fw-bold text-warning" id="statPending"><?php echo number_format((int)$attachmentStats['pending_incomplete']); ?></div>
                </div>
            </div>
            <div class="col-6 col-md-4 col-xl-2">
                <div class="p-2 rounded bg-white shadow-sm text-center border-bottom border-3 border-info">
                    <div class="text-muted small">Duplicate Files</div>
                    <div class="fs-5 fw-bold text-info" id="statDuplicate"><?php echo number_format((int)$attachmentStats['duplicate_files']); ?></div>
                </div>
            </div>
            <div class="col-6 col-md-4 col-xl-2">
                <div class="p-2 rounded bg-white shadow-sm text-center border-bottom border-3 border-danger">
                    <div class="text-muted small">Unmatched / Corrupt</div>
                    <div class="fs-5 fw-bold text-danger" id="statUnmatched"><?php echo number_format((int)$attachmentStats['unmatched_files']); ?></div>
                </div>
            </div>
            <div class="col-6 col-md-4 col-xl-2">
                <div class="p-2 rounded bg-white shadow-sm text-center border-bottom border-3 border-primary">
                    <div class="text-muted small">Worker State</div>
                    <div class="fs-6 fw-bold text-primary text-uppercase" id="statWorkerState">
                        <span class="spinner-grow spinner-grow-sm text-primary me-1" id="workerSpinner" style="display: <?php echo $attachmentStats['worker_status'] === 'running' ? 'inline-block' : 'none'; ?>"></span>
                        <span id="statWorkerStateText"><?php echo e($attachmentStats['worker_status']); ?></span>
                    </div>
                </div>
            </div>
        </div>

        <!-- Live Progress Bar & Status Info -->
        <div class="d-flex align-items-center gap-3 mb-2">
            <div class="progress flex-grow-1" style="height: 12px; background: rgba(255,255,255,0.2);">
                <div class="progress-bar bg-success progress-bar-striped progress-bar-animated" id="attachmentProgressBar" role="progressbar" style="width: <?php echo $attachmentStats['percentage']; ?>%"></div>
            </div>
            <span class="small text-white fw-bold" id="attachmentProgressLabel"><?php echo $attachmentStats['percentage']; ?>% Complete</span>
        </div>

        <div class="d-flex flex-wrap justify-content-between align-items-center text-white-50 small mt-1">
            <div>
                <i class="bi bi-activity me-1"></i> <strong>Current Status:</strong> <span id="attachmentStatusDesc" class="text-white"><?php echo $attachmentStats['worker_status'] === 'running' ? 'Worker running in background, scanning and linking attachments.' : ($attachmentStats['worker_status'] === 'paused' ? 'Worker paused.' : 'Worker idle. Ready to import.'); ?></span>
            </div>
            <div>
                <i class="bi bi-clock me-1"></i> Last updated: <span id="attachmentLastUpdated" class="text-white"><?php echo $attachmentStats['updated_at'] ? date('h:i:s A, d M Y', strtotime($attachmentStats['updated_at'])) : 'Never'; ?></span>
            </div>
        </div>
    </div>
</div>

<div class="row g-4">
    <!-- 3. Left Column: Unified Single Account Creation Form -->
    <div class="col-xl-4">
        <div class="card content-card border-0 shadow-sm p-4">
            <h2 class="h5 fw-bold mb-2"><i class="bi bi-person-plus text-primary me-2"></i>Create Employee Account</h2>
            <p class="text-muted small mb-3">One unified form for both Field Officers and Administrative staff.</p>

            <form method="post" id="unifiedUserForm">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="action" value="create_user">

                <!-- 1. Role Selection -->
                <div class="mb-3">
                    <label class="form-label fw-bold required">Role</label>
                    <select class="form-select form-select-lg" name="role" id="userRoleSelect" required onchange="handleRoleChange()">
                        <option value="Field Officer" selected>Field Officer (Municipal Field Staff)</option>
                        <option value="Officer">Officer</option>
                        <option value="Super Admin">Super Admin</option>
                        <option value="Admin">Admin</option>
                        <option value="Commissioner">Commissioner</option>
                        <option value="Department Head">Department Head</option>
                        <option value="Zone Officer">Zone Officer</option>
                        <option value="Ward Officer">Ward Officer</option>
                        <option value="Call Centre">Call Centre</option>
                        <option value="Report User">Report User</option>
                    </select>
                    <div class="form-text small" id="roleHelpText">Field officers are mapped to their official profile and log in via Mobile OTP.</div>
                </div>

                <!-- 2. Officer Profile Picker (Shown when Field Officer / Officer selected) -->
                <div class="mb-3 p-3 bg-light rounded border" id="officerProfileGroup">
                    <label class="form-label fw-bold text-primary required mb-1">
                        <i class="bi bi-person-badge me-1"></i>Link Officer Profile
                    </label>
                    <div class="input-group input-group-sm mb-2">
                        <span class="input-group-text bg-white"><i class="bi bi-search"></i></span>
                        <input type="text" class="form-control" id="officerSearchFilter" placeholder="Filter dropdown by name, ID or mobile..." oninput="filterOfficerDropdown(this.value)">
                    </div>
                    <select class="form-select" name="officer_id" id="officerProfileSelect" onchange="onOfficerSelected(this)">
                        <option value="">-- Select active municipal officer --</option>
                        <?php foreach ($availableOfficers as $item): ?>
                            <option value="<?php echo (int)$item['id']; ?>"
                                    data-name="<?php echo e($item['officer_name']); ?>"
                                    data-mobile="<?php echo e($item['mobile_no']); ?>"
                                    data-dept="<?php echo (int)($item['department_id'] ?? 0); ?>">
                                #<?php echo (int)$item['id']; ?> - <?php echo e($item['officer_name']); ?> (<?php echo e($item['designation']); ?><?php echo $item['department_name'] ? ' &bull; ' . e($item['department_name']) : ''; ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <div class="form-text small text-success mt-1">
                        <i class="bi bi-magic me-1"></i>Auto-fills Name, Mobile, and Department automatically.
                    </div>
                </div>

                <!-- 3. Full Name -->
                <div class="mb-3">
                    <label class="form-label fw-bold required">Full Name</label>
                    <input class="form-control" name="full_name" id="userFullNameInput" required placeholder="e.g. Officer Name">
                </div>

                <!-- 4. Mobile Number (Mandatory) -->
                <div class="mb-3">
                    <label class="form-label fw-bold required">Mobile Number</label>
                    <div class="input-group">
                        <span class="input-group-text bg-light">+91</span>
                        <input class="form-control" type="tel" name="mobile_no" id="userMobileInput" maxlength="10" pattern="[6-9][0-9]{9}" required placeholder="10-digit mobile number">
                    </div>
                    <div class="form-text small text-success"><i class="bi bi-check-circle me-1"></i><strong>Mandatory.</strong> Used for Mobile OTP authentication.</div>
                </div>

                <!-- 5. Email (Optional) -->
                <div class="mb-3">
                    <label class="form-label fw-semibold">Email Address (Optional)</label>
                    <input class="form-control" type="email" name="email" id="userEmailInput" placeholder="official@smartcitytiruppur.gov.in">
                    <div class="form-text small">Optional. Leave blank for phone-only OTP login. No fake emails needed.</div>
                </div>

                <!-- 6. Password -->
                <div class="mb-3" id="passwordGroup">
                    <label class="form-label fw-bold" id="passwordLabel">Password</label>
                    <input class="form-control" type="password" name="password" id="userPasswordInput" minlength="8" placeholder="Leave blank for OTP-only login">
                    <div class="form-text small" id="passwordHelpText">Optional for officers &mdash; leave blank for secure Mobile OTP login.</div>
                </div>

                <!-- 7. Department Scope -->
                <div class="mb-3" id="deptScopeGroup">
                    <label class="form-label fw-semibold">Department Scope</label>
                    <select class="form-select" name="department_id" id="userDeptScopeSelect">
                        <option value="">None / Corporate Level</option>
                        <?php foreach ($departments as $dept): ?>
                            <option value="<?php echo (int)$dept['id']; ?>"><?php echo e($dept['department_name']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <!-- 8. Zone & Ward Scope (Shown for Zone/Ward/Admin roles) -->
                <div class="row g-2 mb-3" id="zoneWardScopeGroup">
                    <div class="col-6">
                        <label class="form-label small fw-semibold">Zone Scope</label>
                        <select class="form-select form-select-sm" name="zone_id">
                            <option value="">None</option>
                            <?php foreach ($zones as $zone): ?>
                                <option value="<?php echo (int)$zone['id']; ?>">Zone <?php echo e($zone['zone_no']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-6">
                        <label class="form-label small fw-semibold">Ward Scope</label>
                        <select class="form-select form-select-sm" name="ward_id">
                            <option value="">None</option>
                            <?php foreach ($wards as $ward): ?>
                                <option value="<?php echo (int)$ward['id']; ?>">Ward <?php echo e($ward['ward_no']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <button class="btn btn-primary w-100 py-2 shadow-sm fw-bold">
                    <i class="bi bi-check-circle me-1"></i> Save Account
                </button>
            </form>
        </div>
    </div>

    <!-- 4. Right Column: Users List Table -->
    <div class="col-xl-8">
        <div class="card content-card border-0 shadow-sm p-4">
            <div class="d-flex flex-column flex-md-row align-items-md-center justify-content-between gap-3 mb-3 pb-3 border-bottom">
                <div>
                    <h2 class="h5 fw-bold mb-0"><i class="bi bi-people text-primary me-2"></i>Active Login Accounts (<?php echo count($users); ?>)</h2>
                    <small class="text-muted">Showing registered employee accounts with contact and mapping details</small>
                </div>

                <!-- Search Users Form -->
                <form method="get" class="d-flex gap-2">
                    <?php if ($userFilterRole !== ''): ?>
                        <input type="hidden" name="role_filter" value="<?php echo e($userFilterRole); ?>">
                    <?php endif; ?>
                    <input type="search" name="user_search" class="form-control form-control-sm" placeholder="Search name, phone, email..." value="<?php echo e($userSearch); ?>">
                    <button class="btn btn-sm btn-outline-primary" type="submit"><i class="bi bi-search"></i></button>
                    <?php if ($userSearch !== '' || $userFilterRole !== ''): ?>
                        <a href="<?php echo e(url('employee/users.php')); ?>" class="btn btn-sm btn-outline-secondary" title="Reset"><i class="bi bi-x-lg"></i></a>
                    <?php endif; ?>
                </form>
            </div>

            <!-- Role Filter Pills -->
            <div class="d-flex flex-wrap gap-2 mb-3">
                <a href="<?php echo e(url('employee/users.php' . ($userSearch ? '?user_search=' . urlencode($userSearch) : ''))); ?>" 
                   class="btn btn-sm <?php echo $userFilterRole === '' ? 'btn-primary' : 'btn-outline-secondary'; ?>">
                    <i class="bi bi-person-check me-1"></i>Active Users (<?php echo number_format($totalUsersCount); ?>)
                </a>
                <a href="<?php echo e(url('employee/users.php?role_filter=field_officer' . ($userSearch ? '&user_search=' . urlencode($userSearch) : ''))); ?>" 
                   class="btn btn-sm <?php echo $userFilterRole === 'field_officer' ? 'btn-primary' : 'btn-outline-secondary'; ?>">
                    Field Officers
                </a>
                <a href="<?php echo e(url('employee/users.php?role_filter=admin' . ($userSearch ? '&user_search=' . urlencode($userSearch) : ''))); ?>" 
                   class="btn btn-sm <?php echo $userFilterRole === 'admin' ? 'btn-primary' : 'btn-outline-secondary'; ?>">
                    Administrators
                </a>
                <a href="<?php echo e(url('employee/users.php?role_filter=inactive' . ($userSearch ? '&user_search=' . urlencode($userSearch) : ''))); ?>" 
                   class="btn btn-sm <?php echo $userFilterRole === 'inactive' ? 'btn-danger' : 'btn-outline-secondary'; ?>">
                    <i class="bi bi-slash-circle me-1"></i>Inactive Accounts
                </a>
                <a href="<?php echo e(url('employee/users.php?role_filter=all' . ($userSearch ? '&user_search=' . urlencode($userSearch) : ''))); ?>" 
                   class="btn btn-sm <?php echo $userFilterRole === 'all' ? 'btn-dark' : 'btn-outline-secondary'; ?>">
                    All Accounts
                </a>
            </div>

            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th>User Name</th>
                            <th>Mobile &amp; Email</th>
                            <th>Role &amp; Officer Link</th>
                            <th>Scope</th>
                            <th>Status</th>
                            <th class="text-end">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($users)): ?>
                            <tr>
                                <td colspan="6" class="text-center py-4 text-muted">
                                    <i class="bi bi-inbox fs-2 d-block mb-1"></i> No matching users found.
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($users as $row): ?>
                                <tr>
                                    <td>
                                        <div class="fw-bold"><?php echo e($row['full_name']); ?></div>
                                        <small class="text-muted">User ID: #<?php echo (int)$row['id']; ?></small>
                                    </td>
                                    <td>
                                        <div><i class="bi bi-telephone text-primary me-1"></i><strong><?php echo e($row['mobile_no'] ?: '-'); ?></strong></div>
                                        <?php if ($row['email']): ?>
                                            <small class="text-muted"><i class="bi bi-envelope me-1"></i><?php echo e($row['email']); ?></small>
                                        <?php else: ?>
                                            <span class="badge bg-light text-secondary border small">Mobile OTP Login</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <span class="badge <?php echo in_array($row['role'], ['Field Officer', 'Officer'], true) ? 'bg-primary' : 'bg-dark'; ?> px-2 py-1">
                                            <?php echo e($row['role']); ?>
                                        </span>
                                        <?php if ($row['linked_officer_id']): ?>
                                            <div class="mt-1 small text-success fw-semibold">
                                                <i class="bi bi-link-45deg"></i> Officer #<?php echo (int)$row['linked_officer_id']; ?>: <?php echo e($row['linked_officer_name']); ?> 
                                                <span class="text-muted">(<?php echo e($row['linked_designation']); ?>)</span>
                                            </div>
                                        <?php elseif (in_array($row['role'], ['Field Officer', 'Officer'], true)): ?>
                                            <div class="mt-1 small text-danger fw-semibold">
                                                <i class="bi bi-exclamation-circle me-1"></i> Unlinked Officer Profile
                                            </div>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ($row['department_name']): ?>
                                            <div><?php echo e($row['department_name']); ?></div>
                                        <?php endif; ?>
                                        <?php if ($row['zone_no'] || $row['ward_no']): ?>
                                            <small class="text-muted">
                                                <?php echo $row['zone_no'] ? 'Zone ' . e($row['zone_no']) : ''; ?> 
                                                <?php echo $row['ward_no'] ? 'Ward ' . e($row['ward_no']) : ''; ?>
                                            </small>
                                        <?php elseif (!$row['department_name']): ?>
                                            <span class="text-muted small">Global Scope</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <span class="badge <?php echo (int)$row['is_active'] ? 'bg-success' : 'bg-secondary'; ?>">
                                            <?php echo (int)$row['is_active'] ? 'Active' : 'Inactive'; ?>
                                        </span>
                                    </td>
                                    <td class="text-end text-nowrap">
                                        <?php
                                            $isSelfRow = ((int)$row['id'] === (int)$currentUser['id']);
                                            $canContactEdit = in_array($row['role'], ['Field Officer', 'Officer'], true) && can_access_permission($currentUser, 'users.manage');
                                            $canEditRow = $isSuperAdmin;
                                            $canDeleteRow = $isSuperAdmin && !$isSelfRow;
                                            $linkedOfficerLabel = $row['linked_officer_id']
                                                ? ('#' . (int)$row['linked_officer_id'] . ' - ' . $row['linked_officer_name'] . ($row['linked_designation'] ? ' (' . $row['linked_designation'] . ')' : ''))
                                                : '';
                                        ?>
                                        <div class="d-inline-flex gap-1 justify-content-end align-items-center">
                                            <?php if ($canContactEdit): ?>
                                                <button type="button" class="btn btn-sm btn-outline-primary"
                                                        data-user-id="<?php echo (int)$row['id']; ?>"
                                                        data-full-name="<?php echo e($row['full_name']); ?>"
                                                        data-mobile="<?php echo e($row['mobile_no'] ?? ''); ?>"
                                                        data-email="<?php echo e($row['email'] ?? ''); ?>"
                                                        onclick="openOfficerContactModal(this)">
                                                    <i class="bi bi-pencil-square me-1"></i>Edit
                                                </button>
                                            <?php endif; ?>
                                            <?php if ($canEditRow): ?>
                                                <button type="button"
                                                        class="btn btn-sm btn-outline-primary"
                                                        title="Edit account details"
                                                        data-user-id="<?php echo (int)$row['id']; ?>"
                                                        data-full-name="<?php echo e($row['full_name']); ?>"
                                                        data-mobile="<?php echo e($row['mobile_no'] ?? ''); ?>"
                                                        data-email="<?php echo e($row['email'] ?? ''); ?>"
                                                        data-role="<?php echo e($row['role']); ?>"
                                                        data-department-id="<?php echo (int)($row['department_id'] ?? 0); ?>"
                                                        data-zone-id="<?php echo (int)($row['zone_id'] ?? 0); ?>"
                                                        data-ward-id="<?php echo (int)($row['ward_id'] ?? 0); ?>"
                                                        data-is-active="<?php echo (int)$row['is_active']; ?>"
                                                        data-officer-id="<?php echo (int)($row['linked_officer_id'] ?? 0); ?>"
                                                        data-officer-label="<?php echo e($linkedOfficerLabel); ?>"
                                                        data-is-self="<?php echo $isSelfRow ? '1' : '0'; ?>"
                                                        onclick="openEditUserModal(this)">
                                                    <i class="bi bi-gear me-1"></i><?php echo $canContactEdit ? 'Manage' : 'Edit'; ?>
                                                </button>
                                            <?php endif; ?>
                                            <?php if (!$isSelfRow): ?>
                                                <form method="post" class="d-inline">
                                                    <?php echo csrf_field(); ?>
                                                    <input type="hidden" name="action" value="toggle_user">
                                                    <input type="hidden" name="user_id" value="<?php echo (int)$row['id']; ?>">
                                                    <input type="hidden" name="return_role_filter" value="<?php echo e($userFilterRole); ?>">
                                                    <input type="hidden" name="return_user_search" value="<?php echo e($userSearch); ?>">
                                                    <button class="btn btn-sm <?php echo (int)$row['is_active'] ? 'btn-outline-secondary' : 'btn-outline-success'; ?>" title="Toggle status">
                                                        <?php echo (int)$row['is_active'] ? 'Disable' : 'Enable'; ?>
                                                    </button>
                                                </form>
                                            <?php endif; ?>
                                            <?php if ($canDeleteRow): ?>
                                                <button type="button"
                                                        class="btn btn-sm btn-outline-danger"
                                                        title="Delete login account"
                                                        data-user-id="<?php echo (int)$row['id']; ?>"
                                                        data-full-name="<?php echo e($row['full_name']); ?>"
                                                        data-mobile="<?php echo e($row['mobile_no'] ?? ''); ?>"
                                                        data-role="<?php echo e($row['role']); ?>"
                                                        data-officer-label="<?php echo e($linkedOfficerLabel); ?>"
                                                        onclick="openDeleteUserModal(this)">
                                                    <i class="bi bi-trash"></i> Delete
                                                </button>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<?php if (can_access_permission($currentUser, 'users.manage')): ?>
<div class="modal fade" id="officerContactModal" tabindex="-1" aria-labelledby="officerContactTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow">
            <form method="post" autocomplete="off">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="action" value="edit_officer_contacts">
                <input type="hidden" name="user_id" id="contactUserId">
                <input type="hidden" name="return_role_filter" value="<?php echo e($userFilterRole); ?>">
                <input type="hidden" name="return_user_search" value="<?php echo e($userSearch); ?>">
                <div class="modal-header bg-primary text-white">
                    <h5 class="modal-title fw-bold" id="officerContactTitle">Edit Officer Login Account</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label" for="contactFullName">Officer name</label>
                        <input class="form-control" name="full_name" id="contactFullName" maxlength="150" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="contactMobile">Mobile number</label>
                        <input type="tel" class="form-control" name="mobile_no" id="contactMobile" inputmode="numeric" maxlength="10" pattern="[6-9][0-9]{9}" required>
                        <div class="form-text">Changing this number changes the officer's login number.</div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="contactEmail">Email (optional)</label>
                        <input type="email" class="form-control" name="email" id="contactEmail" maxlength="250">
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="contactAdminPassword">Your administrator password</label>
                        <input type="password" class="form-control" name="admin_password" id="contactAdminPassword" autocomplete="current-password" required>
                    </div>
                    <div class="form-check mb-3">
                        <input class="form-check-input" type="checkbox" name="verified_contact" value="1" id="contactVerified">
                        <label class="form-check-label" for="contactVerified">I have independently verified any changed login contact with the officer.</label>
                    </div>
                    <div class="alert alert-light border small mb-0">Officer ID, role, scope, assignments and complaint history are unchanged. Changing login contact ends existing sessions and expires pending login OTPs. No verification SMS is sent by this form.</div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary"><i class="bi bi-check2-circle me-1"></i>Save Changes</button>
                </div>
            </form>
        </div>
    </div>
</div>
<?php endif; ?>

<?php if ($isSuperAdmin): ?>
<!-- ============================================================= -->
<!-- Edit Login Account Modal (Super Admin Only)                   -->
<!-- ============================================================= -->
<div class="modal fade" id="editUserModal" tabindex="-1" aria-labelledby="editUserModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content border-0 shadow">
            <form method="post" id="editUserForm">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="action" value="edit_user">
                <input type="hidden" name="user_id" id="editUserId">
                <input type="hidden" name="return_role_filter" value="<?php echo e($userFilterRole); ?>">
                <input type="hidden" name="return_user_search" value="<?php echo e($userSearch); ?>">
                <div class="modal-header bg-primary text-white">
                    <h5 class="modal-title fw-bold" id="editUserModalLabel">
                        <i class="bi bi-pencil-square me-2"></i>Edit Login Account Details
                    </h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body p-4">
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label fw-bold required">Full Name</label>
                            <input type="text" class="form-control" name="full_name" id="editFullName" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-bold required">Mobile Number</label>
                            <div class="input-group">
                                <span class="input-group-text bg-light">+91</span>
                                <input type="tel" class="form-control" name="mobile_no" id="editMobileNo" maxlength="10" pattern="[6-9][0-9]{9}" required>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-semibold">Email Address (Optional)</label>
                            <input type="email" class="form-control" name="email" id="editEmail" placeholder="Leave blank for phone-only OTP">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-bold required">Role</label>
                            <select class="form-select" name="role" id="editRole" required onchange="handleEditRoleChange()">
                                <?php foreach (known_user_roles() as $rOpt): ?>
                                    <?php if ($rOpt === 'Super Admin' && !$isSuperAdmin) continue; ?>
                                    <option value="<?php echo e($rOpt); ?>"><?php echo e($rOpt); ?></option>
                                <?php endforeach; ?>
                            </select>
                            <div class="form-text small" id="editSelfRoleNote" style="display:none;">Current session role cannot be changed here.</div>
                        </div>
                        <div class="col-12" id="editOfficerGroup">
                            <label class="form-label fw-semibold text-primary">Linked Officer Profile</label>
                            <select class="form-select" name="officer_id" id="editOfficerId">
                                <option value="">-- Unlinked / None --</option>
                                <?php foreach ($availableOfficers as $item): ?>
                                    <option value="<?php echo (int)$item['id']; ?>">
                                        #<?php echo (int)$item['id']; ?> - <?php echo e($item['officer_name']); ?> (<?php echo e($item['designation']); ?><?php echo $item['department_name'] ? ' • ' . e($item['department_name']) : ''; ?>)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <div class="form-text small">Keep current officer, switch to an unlinked active officer, or select Unlinked.</div>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fw-semibold">Department Scope</label>
                            <select class="form-select" name="department_id" id="editDepartmentId">
                                <option value="">None / Corporate Level</option>
                                <?php foreach ($departments as $dept): ?>
                                    <option value="<?php echo (int)$dept['id']; ?>"><?php echo e($dept['department_name']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fw-semibold">Zone Scope</label>
                            <select class="form-select" name="zone_id" id="editZoneId">
                                <option value="">None</option>
                                <?php foreach ($zones as $zone): ?>
                                    <option value="<?php echo (int)$zone['id']; ?>">Zone <?php echo e($zone['zone_no']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fw-semibold">Ward Scope</label>
                            <select class="form-select" name="ward_id" id="editWardId">
                                <option value="">None</option>
                                <?php foreach ($wards as $ward): ?>
                                    <option value="<?php echo (int)$ward['id']; ?>">Ward <?php echo e($ward['ward_no']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-semibold">Account Status</label>
                            <select class="form-select" name="is_active" id="editIsActive">
                                <option value="1">Active</option>
                                <option value="0">Inactive</option>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-semibold">New Password (Optional)</label>
                            <input type="password" class="form-control" name="password" id="editPassword" minlength="8" placeholder="Leave blank to keep existing password">
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary fw-bold">
                        <i class="bi bi-check2-circle me-1"></i>Save Changes
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- ============================================================= -->
<!-- Delete Login Account Confirmation Modal                       -->
<!-- ============================================================= -->
<div class="modal fade" id="deleteUserModal" tabindex="-1" aria-labelledby="deleteUserModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow">
            <form method="post">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="action" value="delete_user">
                <input type="hidden" name="user_id" id="deleteUserId">
                <input type="hidden" name="return_role_filter" value="<?php echo e($userFilterRole); ?>">
                <input type="hidden" name="return_user_search" value="<?php echo e($userSearch); ?>">
                <div class="modal-header bg-danger text-white">
                    <h5 class="modal-title fw-bold" id="deleteUserModalLabel">
                        <i class="bi bi-exclamation-triangle-fill me-2"></i>Delete Login Account
                    </h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body p-4">
                    <p class="mb-2">Are you sure you want to permanently delete the login account for <strong id="deleteUserName"></strong> (<span class="font-monospace" id="deleteUserMeta"></span>)?</p>
                    <div class="alert alert-warning small py-2 mb-0" id="deleteOfficerNotice" style="display:none;"></div>
                    <p class="text-muted small mt-2 mb-0">Existing municipal complaints, officer master records, and historical activity logs will be preserved.</p>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-danger fw-bold">
                        <i class="bi bi-trash me-1"></i>Delete Account
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- ============================================================= -->
<!-- Bulk Provision Modal with Live Progress & Batch Runner        -->
<!-- ============================================================= -->
<div class="modal fade" id="bulkProvisionModal" tabindex="-1" data-bs-backdrop="static" data-bs-keyboard="false" aria-labelledby="bulkProvisionModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content border-0 shadow">
            <div class="modal-header bg-primary text-white">
                <h5 class="modal-title fw-bold" id="bulkProvisionModalLabel">
                    <i class="bi bi-lightning-charge-fill me-2"></i>One-Click Bulk Officer Provisioning
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" id="bulkModalCloseBtn" aria-label="Close"></button>
            </div>
            <div class="modal-body p-4">
                <!-- Phase 1: Preflight Preview -->
                <div id="bulkPreflightSection">
                    <h5 class="fw-bold mb-2">Preflight Provisioning Analysis</h5>
                    <p class="text-muted small mb-3">The system will process every eligible active municipal officer into secure, OTP-ready accounts in safe 150-record batches.</p>

                    <div class="row g-3 mb-4">
                        <div class="col-sm-4">
                            <div class="p-3 bg-light rounded text-center border">
                                <div class="text-muted small fw-semibold">Total Active Officers</div>
                                <div class="h4 fw-bold text-dark mb-0" id="prevTotalActive">-</div>
                            </div>
                        </div>
                        <div class="col-sm-4">
                            <div class="p-3 bg-light rounded text-center border border-success">
                                <div class="text-success small fw-semibold">Eligible to Create</div>
                                <div class="h4 fw-bold text-success mb-0" id="prevEligible">-</div>
                            </div>
                        </div>
                        <div class="col-sm-4">
                            <div class="p-3 bg-light rounded text-center border border-warning">
                                <div class="text-warning small fw-semibold">Skipped (Invalid/Dupe)</div>
                                <div class="h4 fw-bold text-warning mb-0" id="prevSkipped">-</div>
                            </div>
                        </div>
                    </div>

                    <div class="alert alert-info py-2 px-3 small">
                        <i class="bi bi-shield-check me-1"></i><strong>Safety Guarantees:</strong>
                        <ul class="mb-0 ps-3 mt-1">
                            <li>Officers will authenticate via their registered 10-digit mobile number + OTP.</li>
                            <li>No fake email addresses or shared passwords will ever be generated.</li>
                            <li>Existing user accounts and officer mappings remain untouched.</li>
                            <li>You can pause or resume anytime.</li>
                        </ul>
                    </div>

                    <div class="d-flex justify-content-end gap-2 mt-4">
                        <button type="button" class="btn btn-secondary px-4" data-bs-dismiss="modal">Cancel</button>
                        <button type="button" class="btn btn-success px-4 fw-bold" id="btnConfirmStartBulk" onclick="startBulkProcessing()">
                            <i class="bi bi-play-fill me-1"></i> Start Provisioning
                        </button>
                    </div>
                </div>

                <!-- Phase 2: Live Progress Execution -->
                <div id="bulkProgressSection" style="display: none;">
                    <div class="text-center mb-4">
                        <div class="spinner-border text-primary mb-2" id="bulkSpinner" role="status" style="width: 3rem; height: 3rem;"></div>
                        <h5 class="fw-bold mb-1" id="bulkStatusHeading">Provisioning Officer Accounts...</h5>
                        <p class="text-muted small" id="bulkStatusSub">Executing safe batch transactions</p>
                    </div>

                    <!-- Progress Bar -->
                    <div class="progress mb-2" style="height: 20px;">
                        <div class="progress-bar progress-bar-striped progress-bar-animated bg-success" id="liveModalProgressBar" role="progressbar" style="width: 0%">0%</div>
                    </div>
                    <div class="d-flex justify-content-between small text-muted mb-4">
                        <span>Created: <strong class="text-success" id="liveCreatedCount">0</strong></span>
                        <span>Skipped: <strong class="text-warning" id="liveSkippedCount">0</strong></span>
                        <span>Remaining: <strong class="text-primary" id="liveRemainingCount">0</strong></span>
                    </div>

                    <!-- Live Log Box -->
                    <div class="p-3 bg-dark text-light rounded font-monospace small mb-3" style="max-height: 180px; overflow-y: auto;" id="liveLogConsole">
                        <div>[Init] Connecting to municipal directory...</div>
                    </div>

                    <div class="d-flex justify-content-end gap-2">
                        <button type="button" class="btn btn-danger" id="btnPauseBulk" onclick="pauseBulkProcessing()">
                            <i class="bi bi-pause-fill me-1"></i> Pause
                        </button>
                        <button type="button" class="btn btn-success" id="btnDoneBulk" style="display: none;" onclick="window.location.reload()">
                            <i class="bi bi-check2-circle me-1"></i> Done &amp; Refresh Page
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- ============================================================= -->
<!-- Phone Number Audit & Reconciliation Modal                     -->
<!-- ============================================================= -->
<div class="modal fade" id="phoneAuditModal" tabindex="-1" aria-labelledby="phoneAuditModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-xl">
        <div class="modal-content border-0 shadow">
            <div class="modal-header bg-primary text-white">
                <h5 class="modal-title fw-bold" id="phoneAuditModalLabel">
                    <i class="bi bi-shield-check me-2"></i>Officer Identity &amp; Phone Number Audit
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-4">
                <!-- Summary KPI Row -->
                <div class="row g-3 mb-4">
                    <div class="col-md-3">
                        <div class="p-3 bg-light rounded text-center border">
                            <span class="text-muted small d-block">Verified Officers</span>
                            <span class="fs-4 fw-bold text-primary"><?php echo $phoneAuditData['total_active_officers']; ?></span>
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="p-3 bg-light rounded text-center border">
                            <span class="text-muted small d-block">Phone Synchronized</span>
                            <span class="fs-4 fw-bold text-success"><?php echo $phoneAuditData['matched_count']; ?></span>
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="p-3 bg-light rounded text-center border">
                            <span class="text-muted small d-block">Phone Mismatches</span>
                            <span class="fs-4 fw-bold <?php echo $phoneAuditData['phone_mismatches_count'] > 0 ? 'text-danger' : 'text-muted'; ?>">
                                <?php echo $phoneAuditData['phone_mismatches_count']; ?>
                            </span>
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="p-3 bg-light rounded text-center border">
                            <span class="text-muted small d-block">Duplicate Phones</span>
                            <span class="fs-4 fw-bold <?php echo $phoneAuditData['duplicate_phones_count'] > 0 ? 'text-warning' : 'text-muted'; ?>">
                                <?php echo $phoneAuditData['duplicate_phones_count']; ?>
                            </span>
                        </div>
                    </div>
                </div>

                <div class="alert alert-info py-2 px-3 small mb-3">
                    <i class="bi bi-info-circle me-1"></i>
                    <strong>Reconciliation Rule:</strong> When updating an officer's phone number, the system updates both <code>officers.mobile_no</code> and <code>users.mobile_no</code> in an atomic transaction, validates that the number is not already assigned to another officer or login, and preserves all complaint assignments.
                </div>

                <div class="table-responsive" style="max-height: 480px; overflow-y: auto;">
                    <table class="table table-sm table-hover align-middle mb-0">
                        <thead class="table-light sticky-top">
                            <tr>
                                <th>Officer ID &amp; Name</th>
                                <th>Department &amp; Designation</th>
                                <th>Officer Phone</th>
                                <th>Login Account Phone</th>
                                <th>Status</th>
                                <th class="text-end">Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($phoneAuditData['active_officers'] as $ao): ?>
                                <?php
                                    $isMatch = ($ao['officer_phone'] === $ao['user_phone']) && !empty($ao['matched_user_id']) && (int)$ao['user_active'] === 1;
                                    $hasMismatch = !empty($ao['matched_user_id']) && ($ao['officer_phone'] !== $ao['user_phone']);
                                ?>
                                <tr>
                                    <td>
                                        <div class="fw-bold">Officer #<?php echo (int)$ao['officer_id']; ?>: <?php echo e($ao['officer_name']); ?></div>
                                        <?php if ($ao['matched_user_id']): ?>
                                            <small class="text-muted">Linked to User #<?php echo (int)$ao['matched_user_id']; ?> (<?php echo e($ao['user_name']); ?>)</small>
                                        <?php else: ?>
                                            <small class="text-danger">No Login Account</small>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <div><?php echo e($ao['departments'] ?: 'Unassigned'); ?></div>
                                        <small class="text-muted"><?php echo e($ao['designation'] ?: 'Corporation Officer'); ?></small>
                                    </td>
                                    <td>
                                        <span class="font-monospace fw-bold"><?php echo e($ao['officer_phone']); ?></span>
                                    </td>
                                    <td>
                                        <?php if ($ao['user_phone']): ?>
                                            <span class="font-monospace fw-bold"><?php echo e($ao['user_phone']); ?></span>
                                        <?php else: ?>
                                            <span class="text-muted">&mdash;</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ($isMatch): ?>
                                            <span class="badge bg-success"><i class="bi bi-check-circle me-1"></i>Synchronized</span>
                                        <?php elseif ($hasMismatch): ?>
                                            <span class="badge bg-danger"><i class="bi bi-exclamation-triangle me-1"></i>Mismatch</span>
                                        <?php else: ?>
                                            <span class="badge bg-warning text-dark"><i class="bi bi-clock me-1"></i>Review</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-end">
                                        <button class="btn btn-xs btn-outline-primary" onclick="openPhoneCorrectionModal(<?php echo (int)$ao['officer_id']; ?>, '<?php echo e(addslashes($ao['officer_name'])); ?>', '<?php echo e($ao['officer_phone']); ?>')">
                                            <i class="bi bi-pencil me-1"></i>Edit Phone
                                        </button>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<!-- Phone Correction Submodal -->
<div class="modal fade" id="phoneCorrectionModal" tabindex="-1" aria-labelledby="phoneCorrectionModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow">
            <form method="post">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="action" value="update_officer_phone">
                <input type="hidden" name="officer_id" id="correctOfficerId">
                <div class="modal-header bg-dark text-white">
                    <h5 class="modal-title fw-bold" id="phoneCorrectionModalLabel">Update Officer Official Phone</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body p-4">
                    <p class="small text-muted mb-3" id="correctOfficerHelpText">Correcting phone number for officer.</p>
                    <div class="mb-3">
                        <label class="form-label fw-bold">New Verified 10-Digit Mobile Number</label>
                        <div class="input-group">
                            <span class="input-group-text bg-light">+91</span>
                            <input class="form-control" type="tel" name="new_mobile" id="correctMobileInput" maxlength="10" pattern="[6-9][0-9]{9}" required>
                        </div>
                        <div class="form-text small">Both officer profile and OTP login will be safely updated in one transaction.</div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary fw-bold">Apply Correction</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- ============================================================= -->
<!-- Unprovisioned / Skipped Officers Report Modal                 -->
<!-- ============================================================= -->
<div class="modal fade" id="skippedReportModal" tabindex="-1" aria-labelledby="skippedReportModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-xl">
        <div class="modal-content border-0 shadow">
            <div class="modal-header bg-warning text-dark">
                <h5 class="modal-title fw-bold" id="skippedReportModalLabel">
                    <i class="bi bi-exclamation-triangle-fill me-2"></i>Unprovisioned Officers Audit Report
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-4">
                <p class="text-muted small mb-3">
                    The following active officers could not be provisioned automatically because their contact records in the municipal directory contain missing, invalid, or duplicate phone numbers. Update their official contact in the directory to enable their logins.
                </p>
                <div class="table-responsive" style="max-height: 450px; overflow-y: auto;">
                    <table class="table table-sm table-bordered table-hover align-middle mb-0">
                        <thead class="table-light sticky-top">
                            <tr>
                                <th>Officer ID</th>
                                <th>Officer Name</th>
                                <th>Designation</th>
                                <th>Department</th>
                                <th>Recorded Mobile</th>
                                <th>Reason Skipped</th>
                            </tr>
                        </thead>
                        <tbody id="skippedReportTableBody">
                            <tr><td colspan="6" class="text-center py-3">Loading report...</td></tr>
                        </tbody>
                    </table>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<script>
// -------------------------------------------------------------
// Unified Form Dynamic Role Behavior
// -------------------------------------------------------------
function handleRoleChange() {
    const roleSelect = document.getElementById('userRoleSelect');
    const officerGroup = document.getElementById('officerProfileGroup');
    const officerSelect = document.getElementById('officerProfileSelect');
    const passwordInput = document.getElementById('userPasswordInput');
    const passwordLabel = document.getElementById('passwordLabel');
    const passwordHelp = document.getElementById('passwordHelpText');
    const zoneWardGroup = document.getElementById('zoneWardScopeGroup');
    const roleHelp = document.getElementById('roleHelpText');

    if (!roleSelect) return;
    const role = roleSelect.value;
    const isOfficer = (role === 'Field Officer' || role === 'Officer');

    if (isOfficer) {
        if (officerGroup) officerGroup.style.display = 'block';
        if (officerSelect) officerSelect.required = true;
        if (passwordInput) {
            passwordInput.required = false;
            passwordInput.placeholder = 'Leave blank for OTP-only login';
        }
        if (passwordLabel) passwordLabel.className = 'form-label fw-semibold';
        if (passwordHelp) passwordHelp.textContent = 'Optional for officers — leave blank for secure Mobile OTP login.';
        if (zoneWardGroup) zoneWardGroup.style.display = 'none';
        if (roleHelp) roleHelp.textContent = 'Field officers are mapped to their official profile and log in via Mobile OTP.';
    } else {
        if (officerGroup) officerGroup.style.display = 'none';
        if (officerSelect) {
            officerSelect.required = false;
            officerSelect.value = '';
        }
        if (passwordInput) {
            passwordInput.required = true;
            passwordInput.placeholder = 'Required (Minimum 8 characters)';
        }
        if (passwordLabel) passwordLabel.className = 'form-label fw-bold required';
        if (passwordHelp) passwordHelp.textContent = 'Mandatory for administrative access — minimum 8 characters.';
        if (zoneWardGroup) zoneWardGroup.style.display = 'flex';
        if (roleHelp) roleHelp.textContent = 'Administrative staff account with custom departmental or zonal scopes.';
    }
}

function onOfficerSelected(select) {
    const selectedOption = select.options[select.selectedIndex];
    if (!selectedOption || !selectedOption.value) return;

    const name = selectedOption.getAttribute('data-name') || '';
    const mobile = selectedOption.getAttribute('data-mobile') || '';
    const deptId = selectedOption.getAttribute('data-dept') || '';

    const nameInput = document.getElementById('userFullNameInput');
    const mobileInput = document.getElementById('userMobileInput');
    const deptSelect = document.getElementById('userDeptScopeSelect');

    if (nameInput) nameInput.value = name;
    if (mobileInput) {
        const clean = mobile.replace(/[^0-9]/g, '').slice(-10);
        mobileInput.value = clean;
    }
    if (deptSelect && deptId) {
        deptSelect.value = deptId;
    }
}

function filterOfficerDropdown(query) {
    const q = query.toLowerCase().trim();
    const select = document.getElementById('officerProfileSelect');
    if (!select) return;

    for (let i = 0; i < select.options.length; i++) {
        const opt = select.options[i];
        if (!opt.value) continue;
        const text = opt.textContent.toLowerCase();
        opt.hidden = (q !== '' && !text.includes(q));
    }
}

// Initial trigger
document.addEventListener('DOMContentLoaded', handleRoleChange);

// -------------------------------------------------------------
// One-Click Bulk Provisioning AJAX Runner
// -------------------------------------------------------------
let bulkState = {
    running: false,
    paused: false,
    totalEligible: 0,
    totalCreated: 0,
    totalSkipped: 0,
    batchSize: 150
};

function logMsg(msg) {
    const consoleBox = document.getElementById('liveLogConsole');
    if (!consoleBox) return;
    const d = new Date().toLocaleTimeString();
    const line = document.createElement('div');
    line.textContent = `[${d}] ${msg}`;
    consoleBox.appendChild(line);
    consoleBox.scrollTop = consoleBox.scrollHeight;
}

async function openBulkProvisionModal() {
    const modalEl = document.getElementById('bulkProvisionModal');
    const modal = new bootstrap.Modal(modalEl);
    modal.show();

    document.getElementById('bulkPreflightSection').style.display = 'block';
    document.getElementById('bulkProgressSection').style.display = 'none';
    document.getElementById('btnConfirmStartBulk').disabled = true;

    try {
        const resp = await fetch('<?php echo e(url("ajax/bulk-provision-officers.php")); ?>?action=preview');
        const data = await resp.json();

        if (data.ok) {
            document.getElementById('prevTotalActive').textContent = Number(data.total_active).toLocaleString();
            document.getElementById('prevEligible').textContent = Number(data.eligible_count).toLocaleString();
            document.getElementById('prevSkipped').textContent = Number(data.skipped_count).toLocaleString();

            bulkState.totalEligible = data.eligible_count;
            bulkState.totalCreated = 0;
            bulkState.totalSkipped = 0;

            document.getElementById('btnConfirmStartBulk').disabled = (data.eligible_count <= 0);
            if (data.eligible_count <= 0) {
                document.getElementById('btnConfirmStartBulk').textContent = 'All Officers Already Provisioned';
            } else {
                document.getElementById('btnConfirmStartBulk').textContent = `Start Provisioning (${Number(data.eligible_count).toLocaleString()} Officers)`;
            }
        }
    } catch (e) {
        alert('Unable to load provisioning preview: ' + e.message);
    }
}

async function startBulkProcessing() {
    bulkState.running = true;
    bulkState.paused = false;

    document.getElementById('bulkPreflightSection').style.display = 'none';
    document.getElementById('bulkProgressSection').style.display = 'block';
    document.getElementById('bulkModalCloseBtn').style.display = 'none';

    logMsg(`Starting bulk provisioning for ${bulkState.totalEligible} eligible officers...`);

    const csrfToken = document.querySelector('meta[name="csrf-token"]')?.content
        || document.querySelector('input[name="csrf_token"]')?.value || '';

    let iteration = 1;

    while (bulkState.running && !bulkState.paused) {
        logMsg(`Processing batch #${iteration} (up to ${bulkState.batchSize} officers)...`);

        try {
            const formData = new FormData();
            formData.append('action', 'process_batch');
            formData.append('batch_size', bulkState.batchSize);
            formData.append('csrf_token', csrfToken);

            const resp = await fetch('<?php echo e(url("ajax/bulk-provision-officers.php")); ?>', {
                method: 'POST',
                body: formData
            });
            const res = await resp.json();

            if (!res.ok) {
                logMsg(`[Error] Batch #${iteration} failed: ` + (res.message || 'Unknown error'));
                break;
            }

            bulkState.totalCreated += res.created;
            bulkState.totalSkipped += res.skipped;

            document.getElementById('liveCreatedCount').textContent = bulkState.totalCreated.toLocaleString();
            document.getElementById('liveSkippedCount').textContent = bulkState.totalSkipped.toLocaleString();
            document.getElementById('liveRemainingCount').textContent = res.remaining_eligible.toLocaleString();

            // Progress bar
            const totalToProcess = bulkState.totalEligible > 0 ? bulkState.totalEligible : 1;
            const pct = Math.min(100, Math.round((bulkState.totalCreated / totalToProcess) * 100));
            const pBar = document.getElementById('liveModalProgressBar');
            pBar.style.width = pct + '%';
            pBar.textContent = pct + '%';

            logMsg(`Batch #${iteration} done: created ${res.created}, skipped ${res.skipped}. Remaining: ${res.remaining_eligible}.`);

            if (res.is_finished || res.created === 0) {
                logMsg('[Success] All eligible officers have been provisioned successfully!');
                finishBulkProcessing();
                break;
            }

            iteration++;
            // Brief 150ms throttle to yield UI thread
            await new Promise(r => setTimeout(r, 150));
        } catch (err) {
            logMsg(`[Network Error] ` + err.message);
            break;
        }
    }
}

function pauseBulkProcessing() {
    bulkState.paused = true;
    bulkState.running = false;
    logMsg('[Paused] Provisioning paused by user. Progress is preserved. Click to resume.');
    document.getElementById('btnPauseBulk').innerHTML = '<i class="bi bi-play-fill me-1"></i> Resume';
    document.getElementById('btnPauseBulk').onclick = resumeBulkProcessing;
    document.getElementById('bulkModalCloseBtn').style.display = 'inline-block';
}

function resumeBulkProcessing() {
    bulkState.paused = false;
    bulkState.running = true;
    document.getElementById('btnPauseBulk').innerHTML = '<i class="bi bi-pause-fill me-1"></i> Pause';
    document.getElementById('btnPauseBulk').onclick = pauseBulkProcessing;
    document.getElementById('bulkModalCloseBtn').style.display = 'none';
    startBulkProcessing();
}

function finishBulkProcessing() {
    bulkState.running = false;
    document.getElementById('bulkSpinner').style.display = 'none';
    document.getElementById('bulkStatusHeading').textContent = 'Bulk Provisioning Completed!';
    document.getElementById('bulkStatusHeading').className = 'fw-bold mb-1 text-success';
    document.getElementById('bulkStatusSub').textContent = `Successfully created ${bulkState.totalCreated} officer accounts.`;

    document.getElementById('btnPauseBulk').style.display = 'none';
    document.getElementById('btnDoneBulk').style.display = 'inline-block';
    document.getElementById('bulkModalCloseBtn').style.display = 'inline-block';
}

function openPhoneAuditModal() {
    const modalEl = document.getElementById('phoneAuditModal');
    if (modalEl) {
        const modal = new bootstrap.Modal(modalEl);
        modal.show();
    }
}

function openPhoneCorrectionModal(officerId, officerName, currentPhone) {
    document.getElementById('correctOfficerId').value = officerId;
    document.getElementById('correctMobileInput').value = currentPhone || '';
    document.getElementById('correctOfficerHelpText').textContent = `Correcting official mobile number for Officer #${officerId}: ${officerName}`;
    const modalEl = document.getElementById('phoneCorrectionModal');
    if (modalEl) {
        const modal = new bootstrap.Modal(modalEl);
        modal.show();
    }
}

async function openSkippedReportModal() {
    const modalEl = document.getElementById('skippedReportModal');
    const modal = new bootstrap.Modal(modalEl);
    modal.show();

    const tbody = document.getElementById('skippedReportTableBody');
    tbody.innerHTML = '<tr><td colspan="6" class="text-center py-3"><span class="spinner-border spinner-border-sm me-2"></span>Loading audit report...</td></tr>';

    try {
        const resp = await fetch('<?php echo e(url("ajax/bulk-provision-officers.php")); ?>?action=skipped_report');
        const data = await resp.json();

        if (data.ok && data.report) {
            if (data.report.length === 0) {
                tbody.innerHTML = '<tr><td colspan="6" class="text-center py-4 text-success"><i class="bi bi-check-circle fs-3 d-block mb-1"></i>All active officers have valid mobile numbers and are provisioned!</td></tr>';
            } else {
                tbody.innerHTML = data.report.map(r => `
                    <tr>
                        <td class="fw-bold">#${r.id}</td>
                        <td>${escapeHtml(r.name)}</td>
                        <td><span class="badge bg-light text-dark border">${escapeHtml(r.designation)}</span></td>
                        <td>${escapeHtml(r.department)}</td>
                        <td class="font-monospace">${escapeHtml(r.mobile)}</td>
                        <td><span class="badge bg-warning text-dark">${escapeHtml(r.reason)}</span></td>
                    </tr>
                `).join('');
            }
        }
    } catch (e) {
        tbody.innerHTML = `<tr><td colspan="6" class="text-center py-3 text-danger">Error loading report: ${e.message}</td></tr>`;
    }
}

function escapeHtml(str) {
    if (!str) return '-';
    return String(str)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');
}

function handleEditRoleChange() {
    const roleEl = document.getElementById('editRole');
    const officerGroup = document.getElementById('editOfficerGroup');
    if (!roleEl || !officerGroup) return;
    const isOfficer = (roleEl.value === 'Field Officer' || roleEl.value === 'Officer');
    officerGroup.style.display = isOfficer ? 'block' : 'none';
}

function openOfficerContactModal(btn) {
    const d = btn.dataset;
    document.getElementById('contactUserId').value = d.userId || '';
    document.getElementById('contactFullName').value = d.fullName || '';
    document.getElementById('contactMobile').value = (d.mobile || '').replace(/[^0-9]/g, '').slice(-10);
    document.getElementById('contactEmail').value = d.email || '';
    document.getElementById('contactAdminPassword').value = '';
    document.getElementById('contactVerified').checked = false;
    bootstrap.Modal.getOrCreateInstance(document.getElementById('officerContactModal')).show();
}

function openEditUserModal(btn) {
    const d = btn.dataset;
    document.getElementById('editUserId').value = d.userId || '';
    document.getElementById('editFullName').value = d.fullName || '';
    document.getElementById('editMobileNo').value = (d.mobile || '').replace(/[^0-9]/g, '').slice(-10);
    document.getElementById('editEmail').value = d.email || '';
    document.getElementById('editPassword').value = '';
    document.getElementById('editDepartmentId').value = (d.departmentId && d.departmentId !== '0') ? d.departmentId : '';
    document.getElementById('editZoneId').value = (d.zoneId && d.zoneId !== '0') ? d.zoneId : '';
    document.getElementById('editWardId').value = (d.wardId && d.wardId !== '0') ? d.wardId : '';

    const roleSelect = document.getElementById('editRole');
    const statusSelect = document.getElementById('editIsActive');
    const selfNote = document.getElementById('editSelfRoleNote');
    const isSelf = (d.isSelf === '1');

    if (roleSelect) {
        roleSelect.value = d.role || 'Field Officer';
        roleSelect.disabled = isSelf;
    }
    if (statusSelect) {
        statusSelect.value = d.isActive === '0' ? '0' : '1';
        statusSelect.disabled = isSelf;
    }
    if (selfNote) {
        selfNote.style.display = isSelf ? 'block' : 'none';
    }

    const officerSelect = document.getElementById('editOfficerId');
    if (officerSelect) {
        // Remove any previously injected row-specific dynamic option
        officerSelect.querySelectorAll('option[data-dynamic-current="1"]').forEach(opt => opt.remove());
        const officerId = d.officerId || '0';
        if (officerId && officerId !== '0') {
            let existingOpt = officerSelect.querySelector(`option[value="${officerId}"]`);
            if (!existingOpt) {
                existingOpt = document.createElement('option');
                existingOpt.value = officerId;
                existingOpt.setAttribute('data-dynamic-current', '1');
                existingOpt.textContent = (d.officerLabel || ('Officer #' + officerId)) + ' [Current]';
                officerSelect.insertBefore(existingOpt, officerSelect.options[1] || null);
            }
            officerSelect.value = officerId;
        } else {
            officerSelect.value = '';
        }
    }

    handleEditRoleChange();
    const modalEl = document.getElementById('editUserModal');
    if (modalEl) {
        new bootstrap.Modal(modalEl).show();
    }
}

function openDeleteUserModal(btn) {
    const d = btn.dataset;
    document.getElementById('deleteUserId').value = d.userId || '';
    document.getElementById('deleteUserName').textContent = d.fullName || 'User';
    document.getElementById('deleteUserMeta').textContent = `ID #${d.userId} · ${d.mobile || '-'} · ${d.role || ''}`;
    const notice = document.getElementById('deleteOfficerNotice');
    if (notice) {
        if (d.officerLabel) {
            notice.textContent = `Linked profile (${d.officerLabel}) will be unlinked automatically.`;
            notice.style.display = 'block';
        } else {
            notice.style.display = 'none';
        }
    }
    const modalEl = document.getElementById('deleteUserModal');
    if (modalEl) {
        new bootstrap.Modal(modalEl).show();
    }
}

// -------------------------------------------------------------
// Historical Attachment Importer Client-Side Logic
// -------------------------------------------------------------
let attachmentPollTimer = null;

async function attachmentImportAction(action) {
    const csrfToken = '<?php echo csrf_token(); ?>';
    const formData = new FormData();
    formData.append('action', action);
    formData.append('csrf_token', csrfToken);

    try {
        const resp = await fetch('ajax/attachment-import-actions.php', {
            method: 'POST',
            body: formData
        });
        const res = await resp.json();
        if (res.ok) {
            updateAttachmentUI(res.data);
            if (action === 'start_worker' || action === 'resume_worker') {
                startAttachmentPolling();
            }
        } else {
            alert(res.message || 'Operation failed');
        }
    } catch (e) {
        console.error('Error invoking attachment action:', e);
    }
}

async function refreshAttachmentStats(showIndicator = false) {
    try {
        const resp = await fetch('ajax/attachment-import-actions.php?action=get_stats');
        const res = await resp.json();
        if (res.ok && res.data) {
            updateAttachmentUI(res.data);
        }
    } catch (e) {
        console.error('Error fetching attachment stats:', e);
    }
}

function updateAttachmentUI(data) {
    if (!data) return;
    document.getElementById('statTotalDetected').textContent = Number(data.total_detected || 0).toLocaleString();
    document.getElementById('statAttached').textContent = Number(data.successfully_attached || 0).toLocaleString();
    document.getElementById('statPending').textContent = Number(data.pending_incomplete || 0).toLocaleString();
    document.getElementById('statDuplicate').textContent = Number(data.duplicate_files || 0).toLocaleString();
    document.getElementById('statUnmatched').textContent = Number(data.unmatched_files || 0).toLocaleString();
    
    const workerText = document.getElementById('statWorkerStateText');
    const workerSpinner = document.getElementById('workerSpinner');
    const statusDesc = document.getElementById('attachmentStatusDesc');
    const progressBar = document.getElementById('attachmentProgressBar');
    const progressLabel = document.getElementById('attachmentProgressLabel');

    if (workerText) workerText.textContent = data.worker_status || 'idle';
    if (workerSpinner) workerSpinner.style.display = (data.worker_status === 'running') ? 'inline-block' : 'none';

    if (progressBar && progressLabel) {
        const pct = data.percentage || 0;
        progressBar.style.width = pct + '%';
        progressLabel.textContent = pct + '% Complete';
    }

    if (statusDesc) {
        if (data.worker_status === 'running') {
            statusDesc.textContent = 'Worker running in background, scanning and linking attachments.';
        } else if (data.worker_status === 'paused') {
            statusDesc.textContent = 'Worker paused. Pending files preserved.';
        } else {
            statusDesc.textContent = 'Worker idle. Ready to import.';
        }
    }

    const lastUp = document.getElementById('attachmentLastUpdated');
    if (lastUp && data.updated_at) {
        lastUp.textContent = new Date(data.updated_at).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', second: '2-digit' });
    }
}

function startAttachmentPolling() {
    if (attachmentPollTimer) clearInterval(attachmentPollTimer);
    attachmentPollTimer = setInterval(() => {
        refreshAttachmentStats();
    }, 5000); // Poll every 5s while active
}

// Auto-start polling if worker is already running
document.addEventListener('DOMContentLoaded', () => {
    const currentState = '<?php echo $attachmentStats['worker_status']; ?>';
    if (currentState === 'running') {
        startAttachmentPolling();
    }
});
</script>

<?php include __DIR__ . '/../includes/employee-footer.php'; ?>
