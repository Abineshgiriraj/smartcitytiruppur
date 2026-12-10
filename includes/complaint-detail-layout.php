<?php
declare(strict_types=1);
/**
 * Shared, strictly read-only complaint details layout.
 * $detailAudience: 'public' or 'staff'. Controllers own authorization and writes.
 * Public controllers supply only citizen-visible remarks.
 */
$detailAudience = $detailAudience ?? 'public';
$detailIsStaff = $detailAudience === 'staff';
require_once __DIR__.'/complaint-submission-source.php';
$detailStatus = complaint_display_status(db(),$complaint);
$detailStatusClass = match ($detailStatus) {
    'Resolved','Closed' => 'scd-status-success',
    'Rejected' => 'scd-status-danger',
    'Assigned','Acknowledged','In Progress','Pending' => 'scd-status-progress',
    'Reopened' => 'scd-status-warning',
    default => 'scd-status-neutral',
};
$detailDate = static function ($value, string $format='d M Y, h:i A'): string {
    if (!$value) return '—';
    $time = strtotime((string)$value);
    return $time === false ? '—' : date($format, $time);
};
$detailDash = static function ($value): string {
    return $value === null || trim((string)$value) === '' ? '—' : (string)$value;
};
$detailOwnerVerified = $detailIsStaff
    || ((string)($_SESSION['otp_verified_mobile']['tracking'] ?? '') !== ''
        && hash_equals((string)($complaint['mobile_no'] ?? ''),(string)$_SESSION['otp_verified_mobile']['tracking']));
$detailNativeReviews = [];
$detailLegacyReviews = [];
$detailNativeFeedbackError = false;
$detailLegacyFeedbackError = false;
if ($detailOwnerVerified) {
    try {
        $nativeReviewQuery = db()->prepare(
            'SELECT id, rating, feedback_text, created_at FROM feedback WHERE complaint_id=? ORDER BY created_at DESC,id DESC'
        );
        $nativeReviewQuery->execute([(int)$complaint['id']]);
        $detailNativeReviews = $nativeReviewQuery->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $error) {
        $detailNativeFeedbackError = true;
        log_message('Complaint feedback lookup failed: '.$error->getMessage());
    }
    try {
        // Both the original complaint ID and reference must be verified.
        // EXISTS prevents duplicated reviews if the raw complaint snapshot has duplicate rows.
        $legacyReviewQuery = db()->prepare(
            "SELECT r.ReviewandRatingID AS id,
                    CASE WHEN TRIM(r.Rating) IN ('1','2','3','4','5')
                         THEN CAST(TRIM(r.Rating) AS UNSIGNED) ELSE NULL END AS rating,
                    r.Remarks AS feedback_text,
                    CASE WHEN r.EntryDate IS NULL OR r.EntryDate < '2000-01-01'
                         THEN NULL ELSE r.EntryDate END AS created_at
             FROM raw_reviewandrating r
             JOIN complaints c ON c.id=r.ComplaintID AND c.is_deleted=0
             WHERE c.id=? AND c.reference_no=?
               AND EXISTS (SELECT 1 FROM raw_complaints rc
                           WHERE rc.ComplaintID=c.id AND rc.ComplaintReferenceNo=c.reference_no)
             ORDER BY created_at DESC,r.ReviewandRatingID DESC"
        );
        $legacyReviewQuery->execute([(int)$complaint['id'],(string)$complaint['reference_no']]);
        $detailLegacyReviews = $legacyReviewQuery->fetchAll(PDO::FETCH_ASSOC);
        require_once __DIR__ . '/feedback-analysis.php';
        $excludedLegacyMap = feedback_excluded_legacy_ids(db())['raw_reviewandrating'] ?? [];
        if ($excludedLegacyMap) {
            $detailLegacyReviews = array_values(array_filter(
                $detailLegacyReviews,
                static fn(array $rev): bool => !isset($excludedLegacyMap[(int)($rev['id'] ?? 0)])
            ));
        }
    } catch (Throwable $error) {
        $detailLegacyFeedbackError = true;
        log_message('Historical complaint feedback lookup failed: '.$error->getMessage());
    }
}
$detailArea = $detailDash($complaint['zone_no']??null).' · '.$detailDash($complaint['ward_no']??null);
$detailCitizenContactPublic = (bool)($detailCitizenContactPublic??false);
$detailPhone = $detailDash($complaint['mobile_no']??null);
$detailEmail = $detailDash($complaint['email']??null);
$detailAddress = $detailDash($complaint['communication_address']??null);
$detailCanSeePrivateContact = $detailIsStaff || !empty($detailCanManageContact);
if (!$detailCanSeePrivateContact && !$detailCitizenContactPublic) {
    $scdLocalProject = strtolower(str_replace('\\', '/', (string)realpath(dirname(__DIR__))));
    if ($scdLocalProject !== 'd:/xampp/htdocs/test/smartcitytiruppur' && empty($detailOwnerVerified)) {
        $detailPhone = $detailPhone==='—'?'—':mask_mobile($detailPhone);
    }
    $detailEmail = $detailEmail==='—'?'—':'Not shared publicly';
}
if (!$detailCanSeePrivateContact) $detailAddress=$detailAddress==='—'?'—':'Not shared publicly';
$detailJourney = $detailJourney ?? complaint_journey(db(),$complaint,$detailIsStaff);
$detailPublicHistory = $detailPublicHistory ?? [];
$detailLatest = $detailPublicHistory ? end($detailPublicHistory) : null;
$detailLatestRemark = citizen_latest_remark($detailPublicHistory);
require_once __DIR__.'/complaint-detail-milestones.php';
$rollout=complaint_view_rollout(db());
$detailTracked=$rollout!==null && (int)$complaint['id']>(int)$rollout['baseline_complaint_id']
    && (string)($complaint['created_at']??'')>=(string)$rollout['enabled_at'];
$detailFirstViewedAt=null;
if ($detailTracked) {
    $viewQuery=db()->prepare('SELECT first_viewed_at FROM complaint_first_views WHERE complaint_id=?');
    $viewQuery->execute([(int)$complaint['id']]);
    $detailFirstViewedAt=$viewQuery->fetchColumn()?:null;
}
$detailMilestones=complaint_detail_milestones(
    $detailPublicHistory,$detailStatus,$complaint['created_at']??null,$detailTracked,
    $detailFirstViewedAt,$complaint['closed_at']??$complaint['resolved_at']??null
);
$detailMilestoneMessages=[
    'Registered'=>'Complaint received.',
    'Pending'=>'Complaint awaiting completion.',
    'Closed'=>'Complaint completed.',
    'Rejected'=>'Complaint rejected.',
    'Reopened'=>'Complaint reopened for further action.',
];
// Move audience-authorized officer photographs into the shared attachment gallery.
$closureAttachments = $closureAttachments ?? [];
$detailEvidenceByHistory = $detailEvidenceByHistory ?? [];
$gallerySeen = [];
foreach ($closureAttachments as $file) {
    if (empty($file['is_remote']) && !empty($file['id'])) $gallerySeen[(int)$file['id']] = true;
}
$galleryStatuses = [];
foreach ($detailPublicHistory as $event) {
    $galleryStatuses[(int)($event['id']??0)] = (string)($event['new_status']??'');
}
foreach ($detailEvidenceByHistory as $historyId=>$files) {
    $remaining = [];
    $status = $galleryStatuses[(int)$historyId]??'';
    foreach ($files as $file) {
        $id = (int)($file['id']??0);
        if (!$detailIsStaff && empty($file['public'])) continue;
        if ((int)($file['complaint_id']??0)!==(int)$complaint['id']) continue;
        $photo = in_array(strtolower((string)($file['mime_type']??'')), ['image/jpeg','image/png','image/gif','image/webp'], true);
        if (!$photo || $id<=0) { $remaining[]=$file; continue; }
        if (!isset($gallerySeen[$id])) {
            $file['gallery_label'] = in_array(strtolower($status), ['closed','resolved'], true)
                ? 'Closure evidence' : 'Officer evidence'.($status!==''?' ┬╖ '.$status:'');
            $closureAttachments[]=$file;
            $gallerySeen[$id]=true;
        }
    }
    if ($remaining) $detailEvidenceByHistory[$historyId]=$remaining;
    else unset($detailEvidenceByHistory[$historyId]);
}
$detailRemarkEntries=[];
foreach (array_reverse($detailPublicHistory) as $event) {
    $hasRemark=!empty($event['is_actual_remark']) && trim((string)($event['remarks']??''))!==''
        && ($detailIsStaff || ($detailLatestRemark && (int)$event['id']===(int)$detailLatestRemark['id']));
    $hasEvidence=!empty($detailEvidenceByHistory[(int)($event['id']??0)]);
    if ($hasRemark || $hasEvidence) $detailRemarkEntries[]=['event'=>$event,'show_remark'=>$hasRemark];
}
$detailLocation = complaint_journey_location($complaint);
$detailOfficerPhone = $detailJourney['contacts']['phone'];
$detailOfficerEmail = $detailJourney['contacts']['email'];
$detailStage = $detailJourney['stage'];
$detailContactPhone = static fn($phone)=>preg_replace('/[^+0-9]/','',(string)$phone);
$detailTerminal = in_array($detailStatus,['Resolved','Closed','Rejected'],true);
$detailAttachmentUrl = $detailIsStaff?'employee/download-attachment.php':'download-attachment.php';
$detailBackUrl = $detailIsStaff
    ? url($isOfficerPortal ? 'employee/my-complaints.php':'employee/complaints.php')
    : url('complaint-status.php');
$detailFileSize = static function ($bytes): string {
    $num=max(0,(float)$bytes);
    if ($num>=1048576) return number_format($num/1048576,1).' MB';
    return number_format($num/1024,1).' KB';
};
?>
<style id="smartcity-complaint-view-readability-20261208">
.scd.scd {font-size:17px;line-height:1.6}
.scd.scd .scd-section-title h2 {font-size:22px;line-height:1.35;overflow-wrap:anywhere}
.scd.scd .scd-section-title small,.scd.scd .scd-overline {font-size:13px}
.scd.scd .scd-details dt {font-size:15px;line-height:1.45}
.scd.scd .scd-details dd {font-size:16px;line-height:1.5;overflow-wrap:anywhere}
.scd.scd .scd-officer-profile strong,.scd.scd .scd-remark-officer {font-size:21px;font-weight:750;line-height:1.4;overflow-wrap:anywhere}
.scd.scd .scd-officer-profile span:not(.scd-officer-avatar) {font-size:15px}
.scd.scd .scd-event-top strong {font-size:18px;line-height:1.4}
.scd.scd .scd-description,.scd.scd .scd-event-remarks,.scd.scd .scd-compact-empty,.scd.scd .scd-feedback-existing p {font-size:17px;line-height:1.65;overflow-wrap:anywhere}
.scd.scd .scd-event-top time,.scd.scd .scd-remark-meta,.scd.scd .scd-file-text small,.scd.scd .scd-count {font-size:14px;line-height:1.5}
.scd.scd .scd-summary strong,.scd.scd .scd-hero-meta strong,.scd.scd .scd-file-text strong {font-size:16px;line-height:1.45;overflow-wrap:anywhere}
.scd.scd .scd-summary small,.scd.scd .scd-hero-meta small {font-size:14px}
.scd.scd .scd-status {font-size:16px}
.scd.scd .scd-closure-gallery .scd-user-gallery {display:grid;grid-template-columns:minmax(0,1fr);gap:16px}
.scd.scd .scd-closure-gallery .scd-user-photo {width:100%;max-width:none;min-width:0}
.scd.scd .scd-closure-gallery .scd-user-photo-link {display:block;width:100%;padding:5px;cursor:zoom-in}
.scd.scd .scd-closure-gallery .scd-user-photo-link img {display:block;width:100%;height:auto;max-height:380px;object-fit:contain}
.scd.scd .scd-event-top {flex-wrap:wrap;gap:4px 12px}
.scd.scd .scd-details>div {min-width:0}
@media(max-width:575px){.scd.scd .scd-section-title h2{font-size:20px}.scd.scd .scd-officer-profile strong,.scd.scd .scd-remark-officer{font-size:19px}}
@media print{.scd.scd .scd-closure-gallery .scd-user-photo{break-inside:avoid}}
</style>
<article class="scd scd-<?php echo $detailIsStaff?'staff':'public'; ?>" aria-labelledby="scd-title">
  <div class="scd-toolbar no-print">
    <a class="scd-back" href="<?php echo e($detailBackUrl); ?>"><i class="bi bi-arrow-left" aria-hidden="true"></i><span><?php echo $detailIsStaff?'Back to complaints':'Back to tracking'; ?></span></a>
    <div class="scd-toolbar-buttons">
      <span class="scd-view-label"><i class="bi bi-shield-check" aria-hidden="true"></i><?php echo $detailIsStaff?'Authorized staff view':'Public complaint view'; ?></span>
      <button type="button" class="scd-print" onclick="window.print()"><i class="bi bi-printer" aria-hidden="true"></i> Print / Save PDF</button>
    </div>
  </div>

  <header class="scd-hero">
    <div class="scd-hero-watermark" aria-hidden="true"><i class="bi bi-buildings"></i></div>
    <div class="scd-hero-inner">
      <div class="scd-brand">
        <img src="<?php echo e(url('assets/images/trippurlogo.png')); ?>" alt="Tiruppur City Municipal Corporation">
        <span><b>TIRUPPUR CITY</b><small>MUNICIPAL CORPORATION</small></span>
        <img src="<?php echo e(url('assets/images/tamilnadulogo.png')); ?>" alt="Government of Tamil Nadu">
      </div>
      <div class="scd-hero-body">
        <div class="scd-hero-heading">
          <div>
            <div class="scd-overline"><span class="scd-pulse-dot" aria-hidden="true"></span> OFFICIAL GRIEVANCE RECORD</div>
            <h1 id="scd-title"><?php echo e($detailDash($complaint['reference_no']??null)); ?></h1>
            <p><?php echo e($detailDash($complaint['department_name']??null)); ?> <span aria-hidden="true">·</span> <?php echo e($detailDash($complaint['category_name']??null)); ?></p>
          </div>
          <span class="scd-status <?php echo $detailStatusClass; ?>"><span aria-hidden="true" class="scd-status-dot"></span><?php echo e($detailStatus); ?></span>
        </div>
        <div class="scd-hero-meta">
          <span><i class="bi bi-calendar3" aria-hidden="true"></i><div><small>Registered date</small><strong><?= e($detailDate($complaint['created_at']??null,'d M Y')) ?></strong></div></span>
          <span><i class="bi bi-clock" aria-hidden="true"></i><div><small>Registered time</small><strong><?= e($detailDate($complaint['created_at']??null,'h:i A')) ?></strong></div></span>
          <?php if ($detailIsStaff): ?><span><i class="bi bi-globe2" aria-hidden="true"></i><div><small>Submission source</small><strong><?= e($detailDash($complaint['source']??null)) ?></strong></div></span><?php endif; ?>
          <span><i class="bi bi-geo-alt" aria-hidden="true"></i><div><small>Service area</small><strong><?= e($detailArea) ?></strong></div></span>
        </div>
      </div>
    </div>
  </header>

  <div class="scd-overview scd-simple-overview">
    <div class="scd-summary"><span class="scd-summary-icon"><i class="bi bi-clipboard-check"></i></span><div><small>Complaint status</small><strong><?= e($detailStatus) ?></strong></div></div>
    <div class="scd-summary"><span class="scd-summary-icon"><i class="bi bi-person-check"></i></span><div><small>Assigned officer</small><strong><?= e($complaint['officer_name']?:'Awaiting assignment') ?></strong><small><?= e($complaint['officer_designation']??'') ?></small></div></div>
    <div class="scd-summary"><span class="scd-summary-icon"><i class="bi bi-calendar-event"></i></span><div><small>Due date</small><strong><?= e($detailDate($complaint['due_at']??null)) ?></strong></div></div>
    <div class="scd-summary"><span class="scd-summary-icon"><i class="bi bi-clock-history"></i></span><div><small>Last updated</small><strong><?= e($detailDate($detailLatest['changed_at']??null)) ?></strong></div></div>
    <?php if (!empty($complaint['closed_at'])): ?><div class="scd-summary"><span class="scd-summary-icon"><i class="bi bi-check-circle"></i></span><div><small>Closed on</small><strong><?= e($detailDate($complaint['closed_at'])) ?></strong></div></div><?php endif; ?>
  </div>

  <div class="scd-grid scd-restored-grid">
    <div class="scd-primary">
      <section class="scd-panel" aria-labelledby="scd-description-title">
        <div class="scd-section-title"><span class="scd-section-icon"><i class="bi bi-chat-square-text"></i></span><div><small>COMPLAINT OVERVIEW</small><h2 id="scd-description-title">Complaint Description</h2></div></div>
        <div class="scd-description"><?= nl2br(e($detailDash($complaint['description_english']??null))) ?></div>
        <?php if (trim((string)($complaint['description_tamil']??''))!=='' && trim((string)$complaint['description_tamil'])!==trim((string)($complaint['description_english']??''))): ?>
          <div class="scd-subsection"><h3>தமிழ் விளக்கம் · Description in Tamil</h3><div class="scd-description"><?= nl2br(e($complaint['description_tamil'])) ?></div></div>
        <?php endif; ?>
      </section>

      <section class="scd-panel" aria-labelledby="scd-citizen-title">
        <div class="scd-section-title"><span class="scd-section-icon"><i class="bi bi-person-vcard"></i></span><div><small>CITIZEN DETAILS</small><h2 id="scd-citizen-title">Citizen Information</h2></div></div>
        <dl class="scd-details">
          <div><dt>Full name</dt><dd><?php echo e($detailDash($complaint['citizen_name']??null)); ?></dd></div>
          <div><dt>Mobile number</dt><dd><?php echo e($detailPhone); ?></dd></div>
          <div><dt>Email address</dt><dd><?php echo e($detailEmail); ?></dd></div>
          <?php if ($detailIsStaff): ?>
          <div><dt>Submission source</dt><dd><?=e($detailDash($complaint['source']??null))?></dd></div>
          <?php if (trim((string)($complaint['submission_source_detail']??''))!==''): ?>
          <div class="scd-detail-wide"><dt><?=e(complaint_submission_detail_label((string)($complaint['source']??'')))?></dt><dd translate="no" data-no-translate><?=e($complaint['submission_source_detail'])?></dd></div>
          <?php endif; endif; ?>
          <div class="scd-detail-wide"><dt>Communication address</dt><dd><?php echo nl2br(e($detailAddress)); ?></dd></div>
        </dl>
        <!-- citizen-contact-controls:start -->
        <?php if (!$detailIsStaff && APP_ENV !== 'local'): ?>
          <div class="small mt-3 border-top pt-3">
            <?php if (!empty($detailCanManageContact)): ?>
              <form method="post" action="<?= e(url('complaint-view.php?reference_no='.urlencode((string)$complaint['reference_no']))) ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="reference_no" value="<?= e($complaint['reference_no']) ?>">
                <?php if ($detailCitizenContactPublic): ?>
                  <p class="mb-2 text-muted">Your phone number and email are currently shared publicly.</p>
                  <button type="submit" name="citizen_contact_sharing" value="disable" class="btn btn-sm btn-outline-secondary">Stop public contact sharing</button>
                <?php else: ?>
                  <p class="mb-2 text-muted">Your contact details are visible to you after verification. Public sharing is optional.</p>
                  <label class="d-block mb-2"><input type="checkbox" name="contact_consent" value="1" required> I agree to display my phone number and email (if provided) to anyone viewing this complaint.</label>
                  <button type="submit" name="citizen_contact_sharing" value="enable" class="btn btn-sm btn-outline-primary">Share my contact details publicly</button>
                <?php endif; ?>
              </form>
            <?php else: ?>
              <p class="mb-1 text-muted"><?= $detailCitizenContactPublic ? 'The citizen has chosen to share these contact details.' : 'Citizen contact details are protected.' ?></p>
              <a class="fw-semibold" href="<?= e(url('complaint-status.php?search_type=mobile')) ?>">Verify your mobile number to view or manage your contact details</a>
            <?php endif; ?>
          </div>
        <?php endif; ?>
        <!-- citizen-contact-controls:end -->
      </section>

      <style>
        .scd .scd-remark-officer{font-size:1.12rem;font-weight:750;line-height:1.35;color:#153a58;display:block;overflow-wrap:anywhere}
        .scd .scd-remark-meta{font-size:.82rem;color:#60788d;display:flex;flex-wrap:wrap;gap:6px 12px;margin-top:4px}
        .scd .scd-remark-entry+.scd-remark-entry{border-top:1px solid #e2ebf2;padding-top:16px;margin-top:16px}
        .scd .scd-remark-entry .scd-event-remarks{margin:10px 0 0;overflow-wrap:anywhere}
        .scd .scd-status-milestone .scd-event-top strong{font-size:1rem}
        .scd .scd-status-milestone .scd-event-remarks{margin-top:7px}
      </style>
      <?php
      $closureAttachments = $closureAttachments ?? [];
      $renderAttachmentCards = static function (array $items, bool $gallery = false) use ($detailAttachmentUrl, $detailDash, $detailFileSize, $detailIsStaff, $complaint): void {
        ?>
        <div class="scd-files<?php echo $gallery ? ' scd-user-gallery' : ''; ?>">
          <?php foreach ($items as $attachment):
            $isImage=str_starts_with((string)($attachment['mime_type']??''),'image/');
            $isPdf=(string)($attachment['mime_type']??'')==='application/pdf';
            $fileIcon=$isImage?'bi-file-earmark-image':($isPdf?'bi-file-earmark-pdf':'bi-file-earmark-text');
            if (!empty($attachment['is_remote'])) {
              $remoteQuery = 'remote=1&complaint_id='.(int)($attachment['complaint_id'] ?? $complaint['id'] ?? 0).'&file='.rawurlencode((string)($attachment['original_name'] ?? ''));
              $downloadUrl = url($detailAttachmentUrl.'?'.$remoteQuery);
              $inlineUrl = url($detailAttachmentUrl.'?'.$remoteQuery.'&view=inline');
            } else {
              $downloadUrl=url($detailAttachmentUrl.'?id='.(int)$attachment['id']);
              $inlineUrl=url($detailAttachmentUrl.'?id='.(int)$attachment['id'].'&view=inline');
            }
            $fileName=$detailDash($attachment['original_name']??null);
            $isStaffOnlyDoc = $detailIsStaff && array_key_exists('public', $attachment) && empty($attachment['public']);
          ?>
            <?php if ($gallery && $isImage): ?>
              <figure class="scd-user-photo">
                <a class="scd-user-photo-link" href="<?php echo e($inlineUrl); ?>" target="_blank" rel="noopener"
                   data-title="<?php echo e($fileName); ?>" data-download="<?php echo e($downloadUrl); ?>"
                   onclick="if (typeof openComplaintImageModal === 'function') { openComplaintImageModal(this.href, this.dataset.title, this.dataset.download); return false; }"
                   aria-label="View attachment <?php echo e($fileName); ?>">
                  <img src="<?php echo e($inlineUrl); ?>" alt="<?php echo e($fileName); ?>" loading="lazy">
                </a>
                <figcaption class="scd-user-photo-caption">
                  <?php if ($isStaffOnlyDoc): ?><small>Staff only</small><?php endif; ?>
                  <a href="<?php echo e($downloadUrl); ?>" class="scd-file-download" title="Download attachment" aria-label="Download <?php echo e($fileName); ?>" download>
                    <i class="bi bi-download" aria-hidden="true"></i>
                  </a>
                </figcaption>
              </figure>
              <?php continue; ?>
            <?php endif; ?>
            <div class="scd-file <?php echo $isImage ? 'scd-file-with-image' : ''; ?>">
              <?php if ($isImage): ?>
                <div class="scd-file-preview-wrap">
                  <img src="<?php echo e($inlineUrl); ?>" alt="<?php echo e($fileName); ?>" class="scd-file-thumb" loading="lazy" onclick="openComplaintImageModal('<?php echo e($inlineUrl); ?>', '<?php echo e(addslashes($fileName)); ?>', '<?php echo e($downloadUrl); ?>')">
                  <button type="button" class="scd-file-zoom-btn" title="View large size" onclick="openComplaintImageModal('<?php echo e($inlineUrl); ?>', '<?php echo e(addslashes($fileName)); ?>', '<?php echo e($downloadUrl); ?>')">
                    <i class="bi bi-arrows-fullscreen"></i>
                  </button>
                </div>
              <?php else: ?>
                <span class="scd-file-icon"><i class="bi <?php echo $fileIcon; ?>" aria-hidden="true"></i></span>
              <?php endif; ?>
              <div class="scd-file-text">
                <?php if ($isImage): ?>
                  <strong class="scd-file-clickable" onclick="openComplaintImageModal('<?php echo e($inlineUrl); ?>', '<?php echo e(addslashes($fileName)); ?>', '<?php echo e($downloadUrl); ?>')"><?php echo e($fileName); ?></strong>
                <?php else: ?>
                  <a href="<?php echo e($downloadUrl); ?>" class="text-decoration-none text-dark"><strong><?php echo e($fileName); ?></strong></a>
                <?php endif; ?>
                <small><?php echo e(strtoupper((string)($attachment['mime_type']??'File'))); ?> · <?php echo e($detailFileSize($attachment['file_size']??0)); ?><?php echo $isStaffOnlyDoc ? ' · Staff only' : ''; ?></small>
              </div>
              <a href="<?php echo e($downloadUrl); ?>" class="scd-file-download" title="Download attachment" download>
                <i class="bi bi-download" aria-hidden="true"></i>
              </a>
            </div>
          <?php endforeach; ?>
        </div>
        <?php
      };
      ?>

      <style>
        .scd .scd-user-gallery{grid-template-columns:repeat(auto-fill,minmax(min(100%,210px),1fr));gap:16px;align-items:start}
        .scd .scd-user-photo{margin:0;min-width:0;max-width:220px}
        .scd .scd-user-photo-link{display:block;width:100%;border:1px solid #d4e2eb;padding:3px;border-radius:5px;background:#fff;cursor:zoom-in}
        .scd .scd-user-photo-link img{display:block;width:100%;height:auto;max-height:270px;object-fit:contain}
        .scd .scd-user-photo-link:focus-visible{outline:2px solid #2381ac;outline-offset:3px}
        .scd .scd-user-photo-caption{display:flex;align-items:center;justify-content:flex-end;gap:8px}
        .scd .scd-user-photo-caption small{margin-right:auto;color:#52677a}
        .scd .scd-user-gallery>.scd-file{grid-column:1/-1}
        .scd .scd-closure-gallery .scd-user-gallery{grid-template-columns:minmax(0,1fr);gap:14px}
        .scd .scd-closure-gallery .scd-user-photo{max-width:none;width:100%}
        .scd .scd-closure-gallery .scd-user-photo-link img{max-height:380px;object-fit:contain}
        .scd .scd-closure-gallery .scd-user-photo-link{padding:5px}
        @media print{.scd .scd-closure-gallery .scd-user-photo{break-inside:avoid}}
      </style>
      <section class="scd-panel" aria-labelledby="scd-attachments-title">
        <div class="scd-section-title"><span class="scd-section-icon"><i class="bi bi-paperclip"></i></span><div><h2 id="scd-attachments-title">User Attachments</h2></div>
          <span class="scd-count"><?php echo count($attachments); ?> file<?php echo count($attachments)===1?'':'s'; ?></span>
        </div>
        <?php if (!$attachments): ?>
          <div class="scd-compact-empty"><i class="bi bi-paperclip"></i> No attachments uploaded</div>
        <?php else: ?>
          <?php $renderAttachmentCards($attachments, true); ?>
        <?php endif; ?>
      </section>

      <section class="scd-panel scd-timeline-panel" aria-labelledby="scd-timeline-title">
        <div class="scd-section-title"><span class="scd-section-icon"><i class="bi bi-clock-history"></i></span><div><h2 id="scd-timeline-title">Complaint Status</h2></div></div>
        <ol class="scd-timeline">
          <?php foreach ($detailMilestones as $milestone): ?>
            <li class="scd-event scd-status-milestone">
              <span class="scd-event-dot" aria-hidden="true"></span>
              <div class="scd-event-top"><strong><?= e($milestone['status']) ?></strong>
                <?php if ($milestone['at']): ?><time datetime="<?= e($milestone['at']) ?>"><?= e($detailDate($milestone['at'])) ?></time><?php endif; ?>
              </div>
              <p class="scd-event-remarks"><?= e($detailMilestoneMessages[$milestone['status']]??'Complaint status updated.') ?></p>
            </li>
          <?php endforeach; ?>
        </ol>
      </section>

      <!-- Lightbox / Modal for Large Image View -->
      <div id="complaintImageModal" class="scd-image-modal" style="display:none;" onclick="closeComplaintImageModal(event)">
        <div class="scd-image-modal-content">
          <div class="scd-image-modal-header">
            <span id="complaintImageModalTitle" class="scd-image-modal-title"></span>
            <div class="scd-image-modal-actions">
              <a id="complaintImageModalDownload" href="#" class="btn btn-sm btn-outline-light me-2" download>
                <i class="bi bi-download me-1"></i> Download
              </a>
              <button type="button" class="btn btn-sm btn-light" onclick="closeComplaintImageModalDirect()">
                <i class="bi bi-x-lg"></i>
              </button>
            </div>
          </div>
          <div class="scd-image-modal-body">
            <img id="complaintImageModalImg" src="" alt="" style="display:none;">
          </div>
        </div>
      </div>

      <script>
      function openComplaintImageModal(url, title, downloadUrl) {
        var modal = document.getElementById('complaintImageModal');
        var img = document.getElementById('complaintImageModalImg');
        img.src = url;
        img.style.display = 'block';
        document.getElementById('complaintImageModalTitle').textContent = title;
        document.getElementById('complaintImageModalDownload').href = downloadUrl;
        modal.style.display = 'flex';
        modal.classList.add('active');
        document.body.style.overflow = 'hidden';
      }
      function closeComplaintImageModal(e) {
        if (e.target.id === 'complaintImageModal' || e.target.closest('.btn-light')) {
          closeComplaintImageModalDirect();
        }
      }
      function closeComplaintImageModalDirect() {
        var modal = document.getElementById('complaintImageModal');
        var img = document.getElementById('complaintImageModalImg');
        if (modal) {
          modal.classList.remove('active');
          modal.style.display = 'none';
          if (img) {
            img.src = '';
            img.style.display = 'none';
          }
          document.body.style.overflow = '';
        }
      }
      document.addEventListener('keydown', function(e) {
        if (e.key === 'Escape') closeComplaintImageModalDirect();
      });
      </script>

      <?php if ($detailIsStaff || $detailNativeReviews || $detailLegacyReviews ||
          $detailNativeFeedbackError || $detailLegacyFeedbackError ||
          (!$detailIsStaff && (!empty($canReopen) || in_array($detailStatus,['Resolved','Closed'],true)))): ?>
      <section class="scd-panel" aria-labelledby="scd-feedback-title">
        <div class="scd-section-title"><span class="scd-section-icon"><i class="bi bi-star"></i></span><div><small>YOUR EXPERIENCE</small><h2 id="scd-feedback-title">Citizen Feedback</h2></div></div>
        <?php if ($detailNativeFeedbackError || $detailLegacyFeedbackError): ?>
          <div class="scd-compact-empty">Some feedback is temporarily unavailable.</div>
        <?php endif; ?>
        <?php foreach (['New Portal'=>$detailNativeReviews,'Old Portal'=>$detailLegacyReviews] as $reviewSource=>$reviewRows): ?>
          <?php foreach ($reviewRows as $review): ?>
            <div class="scd-feedback-existing scd-remark-entry">
              <div class="scd-remark-meta"><strong><?= e($reviewSource) ?></strong>
                <span><?= e($review['created_at'] ? $detailDate($review['created_at']) : 'Original date unavailable') ?></span>
              </div>
              <?php $reviewRating=(int)($review['rating']??0); ?>
              <?php if ($reviewRating>=1 && $reviewRating<=5): ?>
                <div class="scd-stars" aria-label="<?= $reviewRating ?> out of 5 stars">
                  <?php for($i=1;$i<=5;$i++): ?><i aria-hidden="true" class="bi bi-star<?= $i<=$reviewRating?'-fill':'' ?>"></i><?php endfor; ?>
                  <span><?= $reviewRating ?>/5</span>
                </div>
              <?php else: ?><div class="small text-muted">No rating provided</div><?php endif; ?>
              <?php if ($detailIsStaff || $reviewSource==='New Portal'): ?>
                <?php if (trim((string)($review['feedback_text']??''))!==''): ?><p><?= nl2br(e($review['feedback_text'])) ?></p><?php endif; ?>
              <?php else: ?><p class="small text-muted">Historical remarks are available to authorized municipal staff.</p><?php endif; ?>
            </div>
          <?php endforeach; ?>
        <?php endforeach; ?>
        <?php if (!$detailOwnerVerified && !empty($complaintFeedback)): ?>
          <div class="scd-compact-empty">Feedback has been submitted. Verify your mobile number to view your feedback.</div>
        <?php elseif (!$detailIsStaff && !$detailOwnerVerified && empty($complaintFeedback) && in_array($detailStatus,['Resolved','Closed'],true)): ?>
          <div class="scd-compact-empty">
            Verify your registered mobile number via OTP to submit feedback for this complaint.
            <a class="ms-1 fw-semibold" href="<?php echo e(url('complaint-status.php?search_type=mobile')); ?>">Verify mobile number</a>
          </div>
        <?php elseif (!$detailIsStaff && $detailOwnerVerified && empty($complaintFeedback) && !$detailNativeFeedbackError && in_array($detailStatus,['Resolved','Closed'],true)): ?>
          <?php require_once __DIR__ . '/feedback-validation.php'; ?>
          <form method="post" class="scd-form" style="position:relative;">
            <?php echo csrf_field(); ?>
            <?php echo feedback_form_guard_fields('complaint_feedback_' . (int)$complaint['id']); ?>
            <input type="hidden" name="reference_no" value="<?php echo e($complaint['reference_no']); ?>">
            <input type="hidden" name="feedback_complaint_id" value="<?php echo (int)$complaint['id']; ?>">
            <fieldset class="scd-rating"><legend>How satisfied are you?</legend>
              <?php for($rating=1;$rating<=5;$rating++): ?><label><input type="radio" name="citizen_rating" value="<?php echo $rating; ?>" required><span><?php echo $rating; ?> <i class="bi bi-star-fill" aria-hidden="true"></i></span></label><?php endfor; ?>
            </fieldset>
            <label class="form-label fw-semibold" for="scd-feedback">Your feedback</label>
            <textarea class="form-control" id="scd-feedback" name="citizen_feedback" rows="3" maxlength="2000" placeholder="Tell us about your experience" required></textarea>
            <button class="btn btn-primary mt-3" type="submit"><i class="bi bi-send me-1"></i>Submit feedback</button>
          </form>
        <?php endif; ?>
        <?php if ($detailIsStaff && !$detailNativeReviews && !$detailLegacyReviews && !$detailNativeFeedbackError && !$detailLegacyFeedbackError): ?>
          <div class="scd-compact-empty">No feedback submitted yet.</div>
        <?php endif; ?>
        <?php if(!$detailIsStaff && !empty($canReopen)): ?>
          <div class="scd-subsection scd-reopen">
            <h3>Need to reopen this complaint?</h3>
            <p>Not satisfied with the resolution? You can request a reopening within the permitted time.</p>
            <form method="post" class="scd-form">
              <?php echo csrf_field(); ?>
              <input type="hidden" name="reference_no" value="<?php echo e($complaint['reference_no']); ?>">
              <input type="hidden" name="reopen_complaint_id" value="<?php echo (int)$complaint['id']; ?>">
              <label for="scd-reopen-reason" class="form-label fw-semibold">Reason for reopening</label>
              <textarea name="reopen_reason" id="scd-reopen-reason" class="form-control" rows="2" maxlength="1000" required></textarea>
              <button type="submit" class="btn btn-outline-primary mt-3"><i class="bi bi-arrow-counterclockwise me-1"></i>Reopen complaint</button>
            </form>
          </div>
        <?php endif; ?>
      </section>
      <?php endif; ?>
    </div>
    <aside class="scd-aside" aria-label="Officer and complaint information">
    <section class="scd-panel scd-officer-card" aria-labelledby="scd-officer-title">
      <div class="scd-section-title"><span class="scd-section-icon"><i class="bi bi-person-check"></i></span><div><h2 id="scd-officer-title">Assigned Officer</h2></div></div>
      <div class="scd-officer-profile"><span class="scd-officer-avatar"><i class="bi bi-person"></i></span><div><strong><?= e($complaint['officer_name']?:'Awaiting assignment') ?></strong><span><?= e($detailDash($complaint['officer_designation']??null)) ?></span></div></div>
      <dl class="scd-details">
        <div><dt>Department</dt><dd><?= e($detailDash($complaint['department_name']??null)) ?></dd></div>
        <div><dt>Service area</dt><dd><?= e($detailArea) ?></dd></div>
        <div><dt><?= $detailIsStaff?'Phone number':'Official phone number' ?></dt><dd><?php if ($detailOfficerPhone!==''): ?><a href="tel:<?= e($detailContactPhone($detailOfficerPhone)) ?>"><?= e($detailOfficerPhone) ?></a><?php else: ?>Not available<?php endif; ?></dd></div>
        <div><dt><?= $detailIsStaff?'Email':'Official email' ?></dt><dd><?php if ($detailOfficerEmail!==''): ?><a href="mailto:<?= e($detailOfficerEmail) ?>"><?= e($detailOfficerEmail) ?></a><?php else: ?>Not available<?php endif; ?></dd></div>
        <?php foreach (array_reverse($detailJourney['assignments']) as $currentAssignment): if ((int)$currentAssignment['is_current']===1 && (int)$currentAssignment['officer_id']===(int)($complaint['assigned_officer_id']??0)): ?>
        <div><dt>Assigned on</dt><dd><?= e($detailDate($currentAssignment['assigned_at'])) ?></dd></div>
        <?php break; endif; endforeach; ?>
      </dl>
      <?php if (!$detailIsStaff && $detailOfficerPhone===''): ?><p class="small text-muted mt-3 mb-0"><a href="<?= e(url('department-contacts.php')) ?>">Municipal department contacts</a></p><?php endif; ?>
    </section>

      <?php if ($detailIsStaff) include __DIR__.'/complaint-journey-layout.php'; ?>
      <section class="scd-panel" aria-labelledby="scd-info-title">
        <div class="scd-section-title"><span class="scd-section-icon"><i class="bi bi-clipboard"></i></span><div><h2 id="scd-info-title">Complaint Information</h2></div></div>
        <dl class="scd-details">
          <div><dt>Reference ID</dt><dd><?= e($complaint['reference_no']) ?></dd></div>
          <div><dt>Registered on</dt><dd><?= e($detailDate($complaint['created_at']??null)) ?></dd></div>
          <div><dt>Category</dt><dd><?= e($detailDash($complaint['category_name']??null)) ?></dd></div>
          <div><dt>Zone / Ward</dt><dd><?= e($detailArea) ?></dd></div>
          <?php if ($detailLocation['street']!==''): ?><div><dt>Street / locality</dt><dd><?= e($detailLocation['street']) ?></dd></div><?php endif; ?>
          <div><dt>Location</dt><dd><?= e($detailDash($detailLocation['location'])) ?></dd></div>
          <?php if (!empty($complaint['closed_at'])): ?><div><dt>Closed on</dt><dd><?= e($detailDate($complaint['closed_at'])) ?></dd></div><?php endif; ?>
        </dl>
      </section>
      <section class="scd-panel scd-closure-gallery" aria-labelledby="scd-closure-evidence-title">
        <div class="scd-section-title"><span class="scd-section-icon"><i class="bi bi-check2-circle"></i></span><div><h2 id="scd-closure-evidence-title">Closed Attachments</h2></div>
          <span class="scd-count"><?php echo count($closureAttachments); ?> file<?php echo count($closureAttachments)===1?'':'s'; ?></span>
        </div>
        <?php if (!$closureAttachments): ?>
          <div class="scd-compact-empty"><i class="bi bi-paperclip"></i> No attachments uploaded</div>
        <?php else: ?>
          <?php $renderAttachmentCards($closureAttachments, true); ?>
        <?php endif; ?>
      </section>

      <section class="scd-panel" aria-labelledby="scd-officer-remarks-title">
        <div class="scd-section-title"><span class="scd-section-icon"><i class="bi bi-chat-left-text"></i></span><div><h2 id="scd-officer-remarks-title"><?= $detailIsStaff?'Officer Remarks':'Latest Update' ?></h2></div></div>
        <?php if (!$detailRemarkEntries): ?>
          <div class="scd-compact-empty">No officer update yet.</div>
        <?php else: ?>
          <?php foreach ($detailRemarkEntries as $entry): $item=$entry['event']; ?>
            <div class="scd-remark-entry">
              <?php if ($entry['show_remark']): ?>
                <strong class="scd-remark-officer"><?= e(trim((string)($item['officer_name']??''))!==''?$item['officer_name']:'Municipal staff update') ?></strong>
                <div class="scd-remark-meta">
                  <?php if (!empty($item['designation'])): ?><span><?= e($item['designation']) ?></span><?php endif; ?>
                  <?php if (!empty($item['changed_at'])): ?><time><?= e($detailDate($item['changed_at'])) ?></time><?php endif; ?>
                </div>
                <p class="scd-event-remarks"><?= nl2br(e($item['remarks'])) ?></p>
              <?php elseif (!empty($item['changed_at'])): ?>
                <div class="scd-remark-meta"><time><?= e($detailDate($item['changed_at'])) ?></time></div>
              <?php endif; ?>
              <?php include __DIR__.'/complaint-evidence-display.php'; ?>
            </div>
          <?php endforeach; ?>
        <?php endif; ?>
      </section>

    </aside>
  </div>
  <p class="small text-center no-print">Need help? <a href="<?= e(url('contact.php')) ?>">Contact municipal support</a></p>
  <p class="scd-footer-note"><i class="bi bi-shield-lock" aria-hidden="true"></i> Tiruppur City Municipal Corporation · Official grievance information</p>
</article>
