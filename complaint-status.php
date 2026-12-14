<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/complaint-journey.php';
require_once __DIR__ . '/includes/citizen-contact-sharing.php';
header('Cache-Control: no-store, private');

$pageTitle = 'Complaint Status';
$activePage = 'complaints';
$errors = [];
$complaints = [];
$searchType = $_POST['search_type'] ?? (($_GET['search_type']??'')==='mobile'?'mobile':'reference');
$referenceNo = trim($_POST['reference_no'] ?? ($_GET['reference_no'] ?? ''));
$mobileNo = normalize_mobile($_POST['mobile_no'] ?? '');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    if (isset($_POST['reopen_complaint_id'])) {
        // Moved to complaint-view.php
    } else {
        if ($searchType === 'reference') {
            if ($referenceNo === '') {
                $errors[] = 'Enter a complaint reference number.';
            } else {
                $stmt = db()->prepare(
                    "SELECT c.*, d.department_name, cc.category_name, w.ward_no, z.zone_no,
                            o.officer_name, o.designation AS officer_designation, o.mobile_no AS officer_mobile, o.email AS officer_email, (o.is_active=1 AND EXISTS (SELECT 1 FROM officer_department_map dm JOIN departments dp ON dp.id=dm.department_id AND dp.is_active=1 WHERE dm.officer_id=o.id)) AS public_contact
                     FROM complaints c
                     JOIN departments d ON d.id = c.department_id
                     JOIN complaint_categories cc ON cc.id = c.category_id
                     JOIN wards w ON w.id = c.ward_id
                     JOIN zones z ON z.id = c.zone_id
                     LEFT JOIN officers o ON o.id = c.assigned_officer_id
                     WHERE c.reference_no = ? AND c.is_deleted = 0"
                );
                $stmt->execute([$referenceNo]);
                $row = $stmt->fetch();
                if ($row) $complaints[] = $row;
            }
        } else {
            if (!preg_match('/^[6-9]\d{9}$/', $mobileNo)) {
                $errors[] = 'Enter a valid registered mobile number.';
            } elseif (($_SESSION['otp_verified_mobile']['tracking'] ?? '') !== $mobileNo) {
                $errors[] = 'Verify the mobile number with OTP before searching.';
            } else {
                $stmt = db()->prepare(
                    "SELECT c.*, d.department_name, cc.category_name, w.ward_no, z.zone_no,
                            o.officer_name, o.designation AS officer_designation, o.mobile_no AS officer_mobile, o.email AS officer_email, (o.is_active=1 AND EXISTS (SELECT 1 FROM officer_department_map dm JOIN departments dp ON dp.id=dm.department_id AND dp.is_active=1 WHERE dm.officer_id=o.id)) AS public_contact
                     FROM complaints c
                     JOIN departments d ON d.id = c.department_id
                     JOIN complaint_categories cc ON cc.id = c.category_id
                     JOIN wards w ON w.id = c.ward_id
                     JOIN zones z ON z.id = c.zone_id
                     LEFT JOIN officers o ON o.id = c.assigned_officer_id
                     WHERE c.mobile_no = ? AND c.is_deleted = 0
                     ORDER BY c.created_at DESC"
                );
                $stmt->execute([$mobileNo]);
                $complaints = $stmt->fetchAll();
            }
        }

        if (!$errors && !$complaints) {
            $errors[] = 'No complaint records were found.';
        }
    }
}
elseif ($referenceNo !== '') {
    $stmt = db()->prepare(
        "SELECT c.*, d.department_name, cc.category_name, w.ward_no, z.zone_no,
                o.officer_name, o.designation AS officer_designation, o.mobile_no AS officer_mobile, o.email AS officer_email, (o.is_active=1 AND EXISTS (SELECT 1 FROM officer_department_map dm JOIN departments dp ON dp.id=dm.department_id AND dp.is_active=1 WHERE dm.officer_id=o.id)) AS public_contact
         FROM complaints c
         JOIN departments d ON d.id = c.department_id
         JOIN complaint_categories cc ON cc.id = c.category_id
         JOIN wards w ON w.id = c.ward_id
         JOIN zones z ON z.id = c.zone_id
         LEFT JOIN officers o ON o.id = c.assigned_officer_id
         WHERE c.reference_no = ? AND c.is_deleted = 0"
    );
    $stmt->execute([$referenceNo]);
    $row = $stmt->fetch();

    if ($row) {
        $complaints[] = $row;
    } else {
        $errors[] = 'No complaint records were found.';
    }
}

$showQuickServices = false;
include __DIR__ . '/includes/header.php';
?>
<section class="tracking-hero">
    <div class="container-xxl">
        <div class="tracking-layout">
            <div>
                <h1 class="hero-title"><?= e(t('TRACKING')) ?></h1>
                <?php if ($errors): ?><div class="alert alert-danger"><ul class="mb-0"><?php foreach ($errors as $error): ?><li><?php echo e($error); ?></li><?php endforeach; ?></ul></div><?php endif; ?>
                <form method="post">
                    <?php echo csrf_field(); ?>
                    <div class="tracking-options">
                        <div class="form-check form-check-inline"><input class="form-check-input" type="radio" name="search_type" id="type_reference" value="reference" <?php echo $searchType !== 'mobile' ? 'checked' : ''; ?>><label class="form-check-label" for="type_reference"><?= e(t('Reference Number')) ?></label></div>
                        <div class="form-check form-check-inline"><input class="form-check-input" type="radio" name="search_type" id="type_mobile" value="mobile" <?php echo $searchType === 'mobile' ? 'checked' : ''; ?>><label class="form-check-label" for="type_mobile"><?= e(t('Mobile Number')) ?></label></div>
                    </div>
                    <div class="tracking-form">
                        <div class="tracking-input"><input class="form-control" name="reference_no" value="<?php echo e($referenceNo); ?>" placeholder="<?= e(t('Complaint Reference No')) ?>"><i class="bi bi-person"></i></div>
                        <span class="tracking-or"><?= e(t('(Or)')) ?></span>
                        <div class="tracking-input"><input class="form-control" id="tracking_mobile" name="mobile_no" maxlength="10" value="<?php echo e($mobileNo); ?>" placeholder="<?= e(t('Enter Mobile No')) ?>"><i class="bi bi-shield-lock"></i></div>
                        <button class="tracking-submit" type="submit" aria-label="<?= e(t('Search')) ?>"><i class="bi bi-search"></i></button>
                    </div>
                    <div id="mobile_otp_area" class="tracking-otp <?php echo $searchType === 'mobile' ? '' : 'd-none'; ?>">
                        <div class="row g-2 align-items-center"><div class="col-md-4"><button class="btn btn-outline-info w-100" type="button" data-send-otp data-mobile-target="#tracking_mobile" data-purpose="tracking"><?= e(t('Send OTP')) ?></button></div><div class="col-md-4"><input class="form-control" id="tracking_otp" maxlength="6" placeholder="6-digit OTP"></div><div class="col-md-4"><button class="btn btn-outline-success w-100" type="button" data-verify-otp data-mobile-target="#tracking_mobile" data-otp-target="#tracking_otp" data-purpose="tracking"><?= e(t('Verify OTP')) ?></button></div><div class="col-12"><span data-otp-state class="small text-muted"><?= e(t('Mobile search requires OTP verification.')) ?></span></div></div>
                    </div>
                </form>
            </div>
            <aside class="side-service-panel" aria-label="<?= e(t('Quick Services')) ?>">
                <div class="side-service-title"><?= e(t('Quick Services')) ?></div>
                <a class="side-service-item" href="<?php echo e(url('new-complaint.php')); ?>"><i class="bi bi-pencil-square"></i><span><strong><?= e(t('New Complaint')) ?></strong><small><?= e(t('What is troubling you?')) ?></small></span></a>
                <a class="side-service-item" href="<?php echo e(url('complaint-status.php')); ?>"><i class="bi bi-search"></i><span><strong><?= e(t('Track Complaint')) ?></strong><small><?= e(t('What happened so far?')) ?></small></span></a>
                <a class="side-service-item" href="<?php echo e(url('contact.php')); ?>"><i class="bi bi-chat-dots"></i><span><strong><?= e(t('Contact Us')) ?></strong><small><?= e(t('Get in touch with us')) ?></small></span></a>
                <a class="side-service-item" href="<?php echo e(url('feedback.php')); ?>"><i class="bi bi-megaphone"></i><span><strong><?= e(t('Feedback')) ?></strong><small><?= e(t('Tell us what you think.')) ?></small></span></a>
            </aside>
        </div>
    </div>
</section>

<div class="container-xxl py-5">
<?php foreach ($complaints as $complaintIndex => $complaint): ?>
    <?php $tabId = 'complaint' . (int)$complaint['id'];
    $verified=(string)($_SESSION['otp_verified_mobile']['tracking']??'');
    $ownerVerified=citizen_contact_can_manage(db(),$complaint);
    $citizenContactPublic=citizen_contact_is_public(db(),$complaint);
    $showCitizenContact=$ownerVerified || $citizenContactPublic;
    $contacts=complaint_journey_contact(['mobile_no'=>$complaint['officer_mobile'],'email'=>$complaint['officer_email'],'public_contact'=>$complaint['public_contact']],false);
    ?>
    <article class="status-result-card mb-4">
        <header class="status-result-head d-flex flex-wrap justify-content-between align-items-start gap-3">
            <div><div class="small text-muted"><?= e(t('Complaint Reference Number')) ?></div><h2 class="h4 fw-bold mb-1"><?php echo e($complaint['reference_no']); ?></h2><div class="small text-muted"><?= e(t('Registered:')) ?> <?php echo e(date('d-m-Y h:i A', strtotime($complaint['created_at']))); ?></div></div>
            <span class="badge text-bg-<?php echo e(status_badge_class(complaint_display_status(db(),$complaint))); ?> fs-6"><?php echo e(complaint_display_status(db(),$complaint)); ?></span>
        </header>
        <ul class="nav status-tabs px-3" role="tablist">
            <li class="nav-item"><button class="nav-link active" data-bs-toggle="tab" data-bs-target="#<?php echo $tabId; ?>-status" type="button"><?= e(t('Status')) ?></button></li>
            <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#<?php echo $tabId; ?>-personal" type="button"><?= e(t('Personal Info')) ?></button></li>
            <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#<?php echo $tabId; ?>-officer" type="button"><?= e(t('Officer Info')) ?></button></li>
            <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#<?php echo $tabId; ?>-location" type="button"><?= e(t('Location Info')) ?></button></li>
        </ul>
        <div class="tab-content status-tab-body">
            <div class="tab-pane fade show active" id="<?= e($tabId) ?>-status">
                <div class="row g-4">
                    <div class="col-md-6"><dl class="detail-list">
                        <dt><?= e(t('Complaint Status')) ?></dt><dd><?= e(complaint_display_status(db(),$complaint)) ?></dd>
                        <dt><?= e(t('Department')) ?></dt><dd><?= e(t($complaint['department_name'])) ?></dd>
                        <dt><?= e(t('Category')) ?></dt><dd><?= e(t($complaint['category_name'])) ?></dd><dt><?= e(t('Submission source')) ?></dt><dd><?= e($complaint['source']??'—') ?></dd>
                    </dl></div>
                    <div class="col-md-6"><dl class="detail-list">
                        <dt><?= e(t('Assigned Officer')) ?></dt><dd><?= e($complaint['officer_name'] ?: 'Awaiting assignment') ?></dd>
                        <dt><?= e(t('Designation')) ?></dt><dd><?= e($complaint['officer_designation'] ?? '—') ?></dd>
                        <dt><?= e(t('Due Date')) ?></dt><dd><?= e($complaint['due_at'] ? date('d-m-Y',strtotime($complaint['due_at'])) : '—') ?></dd>
                    </dl></div>
                </div>
            </div>
            <div class="tab-pane fade" id="<?php echo $tabId; ?>-personal"><dl class="detail-list"><dt><?= e(t('Name')) ?></dt><dd><?php echo e($complaint['citizen_name']); ?></dd><dt><?= e(t('Mobile No')) ?></dt><dd><?php echo e(($showCitizenContact ? ($complaint['mobile_no'] ?: '-') : mask_mobile((string)($complaint['mobile_no'] ?? '')))); ?></dd><dt><?= e(t('Email Address')) ?></dt><dd><?= e(($showCitizenContact ? ($complaint['email'] ?: '-') : 'Not shared publicly')) ?></dd><dt><?= e(t('Communication Address')) ?></dt><dd><?php echo nl2br(e(($ownerVerified ? ($complaint['communication_address'] ?: '-') : 'Not shared publicly'))); ?></dd></dl></div>
            <div class="tab-pane fade" id="<?php echo $tabId; ?>-officer"><?php if ($complaint['officer_name']): ?><dl class="detail-list"><dt><?= e(t('Name')) ?></dt><dd><?php echo e($complaint['officer_name']); ?></dd><dt><?= e(t('Designation')) ?></dt><dd><?= e($complaint['officer_designation']??'—') ?></dd><dt><?= e(t('Official mobile number')) ?></dt><dd><?= e($contacts['phone']?:'Not available') ?></dd><dt><?= e(t('Official email')) ?></dt><dd><?= e($contacts['email']?:'Not available') ?></dd></dl><?php else: ?><p class="text-muted mb-0"><?= e(t('Officer assignment is pending.')) ?></p><?php endif; ?></div>
            <div class="tab-pane fade" id="<?php echo $tabId; ?>-location"><dl class="detail-list"><dt><?= e(t('Location Name')) ?></dt><dd><?php echo e($complaint['location_address']); ?></dd><dt><?= e(t('Ward No')) ?></dt><dd><?php echo e($complaint['ward_no']); ?></dd><dt><?= e(t('Zone')) ?></dt><dd><?php echo e($complaint['zone_no']); ?></dd><dt><?= e(t('Door No')) ?></dt><dd><?php echo e($complaint['door_no']); ?></dd><dt><?= e(t('Assessment No')) ?></dt><dd><?php echo e($complaint['assessment_no'] ?: '-'); ?></dd></dl></div>
        </div>
        <div class="px-3 pb-3">
            <a href="<?php echo e(url('complaint-view.php?reference_no=' . urlencode($complaint['reference_no']))); ?>" class="btn btn-info w-100 fw-bold py-2 text-white text-uppercase" style="background-color: #2ca8df; border-color: #2ca8df;"><?= e(t('VIEW COMPLAINT DETAILS')) ?></a>
        </div>
    </article>
<?php endforeach; ?>
</div>
<?php include __DIR__ . '/includes/footer.php'; ?>
