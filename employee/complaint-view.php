<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/complaint-journey.php';
require_once __DIR__ . '/../includes/citizen-remarks.php';
require_once __DIR__ . '/../includes/officer-authority.php';
require_once __DIR__ . '/../includes/complaint-officer-access.php';
require_once __DIR__ . '/../includes/complaint-evidence.php';
require_once __DIR__ . '/../includes/escalation-report-checks.php';

$user = require_login();
$isOfficerPortal = in_array($user['role'], ['Field Officer','Officer'], true);
$officerPortalId = 0;
$previousOfficerAccess = false;
if ($isOfficerPortal) {
    $auth = require_officer();
    $officerPortalId = (int)$auth['officer']['id'];
} else {
    $user = require_permission('complaints.view');
}
$pageTitle = 'Complaint Details';
$complaintId = (int)($_GET['id'] ?? $_POST['id'] ?? 0);

$stmt = db()->prepare(
    "SELECT c.*, d.department_name, cc.category_name, cc.sla_days,
            z.zone_no, w.ward_no, COALESCE(s.street_name, c.landmark, c.location_address, 'Not Specified') AS street_name,
            o.officer_name, o.designation AS officer_designation,
            o.mobile_no AS officer_mobile, o.email AS officer_email
     FROM complaints c
     JOIN departments d ON d.id = c.department_id
     JOIN complaint_categories cc ON cc.id = c.category_id
     JOIN zones z ON z.id = c.zone_id
     JOIN wards w ON w.id = c.ward_id
     LEFT JOIN streets s ON s.id = c.street_id
     LEFT JOIN officers o ON o.id = c.assigned_officer_id
     WHERE c.id = ? AND c.is_deleted = 0 LIMIT 1"
);
$stmt->execute([$complaintId]);
$complaint = $stmt->fetch();

if (!$complaint) {
    http_response_code(404);
    exit('Complaint not found.');
}

if (!can_manage_all_complaints($user)) {
    $allowed = true;

    if ($user['role'] === 'Department Head' && (int)$user['department_id'] !== (int)$complaint['department_id']) $allowed = false;
    if ($user['role'] === 'Zone Officer' && (int)$user['zone_id'] !== (int)$complaint['zone_id']) $allowed = false;
    if ($user['role'] === 'Ward Officer' && (int)$user['ward_id'] !== (int)$complaint['ward_id']) $allowed = false;

    if ($isOfficerPortal) {
        $allowed = $officerPortalId > 0 && $officerPortalId === (int)$complaint['assigned_officer_id'];

        if (!$allowed && $officerPortalId > 0) {
            $previousOfficerAccess = complaint_officer_was_assigned(
                db(),
                $complaintId,
                $officerPortalId,
                (int)($complaint['assigned_officer_id'] ?? 0),
                (string)$complaint['reference_no']
            );
            $allowed = $previousOfficerAccess;
        }
    }

    if (!$allowed) {
        http_response_code(403);
        exit('You do not have access to this complaint.');
    }
}

// A visible staff detail view sends a CSRF-protected acknowledgement.
// This is a read receipt, not permission to update the underlying complaint.
if ($_SERVER['REQUEST_METHOD']==='POST' && ($_POST['action']??'')==='record_first_view') {
    verify_csrf();
    if (!complaint_view_rollout(db())) { http_response_code(409); exit; }
    complaint_record_first_view(db(),$complaint,(int)$user['id']);
    http_response_code(complaint_display_status(db(),$complaint)==='Registered'?409:204);
    exit;
}
$viewDisplayStatus=complaint_display_status(db(),$complaint);
$canUpdate = ($isOfficerPortal && !$previousOfficerAccess
    && $officerPortalId > 0 && $officerPortalId === (int)$complaint['assigned_officer_id'])
    || (!$isOfficerPortal && can_access_permission($user, 'complaints.update'));

$canReviewRemarks = !$isOfficerPortal && $canUpdate && in_array($user['role'], ['Super Admin','Admin'], true);

// Field officers may only update pending work or close their currently assigned case.
// Rejection and staff-initiated reopening are restricted to authorized intake/admin roles.
$officerStatuses = ['Pending', 'Closed'];
$canRejectOrReopen = !$isOfficerPortal && $canUpdate
    && in_array($user['role'], ['Call Centre', 'Admin', 'Super Admin'], true);
$staffStatuses = $canRejectOrReopen ? complaint_update_status_options() : $officerStatuses;
$officerStatusTransitions = [
    'Registered' => ['Registered', 'Closed'],
    'Assigned' => ['Assigned', 'Closed'],
    'Acknowledged' => ['Acknowledged', 'Closed'],
    'In Progress' => ['In Progress', 'Closed'],
    'Reopened' => ['In Progress', 'Closed'],
    'Resolved' => ['Closed'],
    'Closed' => [],
    'Rejected' => [],
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$isOfficerPortal) require_permission('complaints.update');
    if (!$canUpdate) {
        http_response_code(403);
        exit('This account has read-only access.');
    }

    verify_csrf();
    $evidenceWritten=[];
    $evidenceCommitted=false;
    if (($_POST['action'] ?? '') === 'review_remark_visibility') {
        if (!$canReviewRemarks) { http_response_code(403); exit('Remark review requires administrator access.'); }
        $pdo = db();
        try {
            $decision = $_POST['remark_visibility'] ?? '';
            if (!in_array($decision,['publish','private'],true)) throw new RuntimeException('Invalid visibility.');
            $historyId = (int)($_POST['history_id'] ?? 0);
            $pdo->beginTransaction();
            $check = $pdo->prepare("SELECT h.id FROM complaint_status_history h JOIN complaints c ON c.id=h.complaint_id
                WHERE h.id=? AND h.complaint_id=? AND c.is_deleted=0 AND h.changed_by IS NOT NULL
                  AND h.remarks IS NOT NULL AND TRIM(h.remarks)<>'' FOR UPDATE");
            $check->execute([$historyId,$complaintId]);
            if (!$check->fetchColumn()) throw new RuntimeException('Remark unavailable.');
            citizen_remark_record_visibility($pdo,$historyId,(int)$user['id'],$decision==='publish');
            $pdo->commit();
            flash('success','Remark visibility updated.');
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            flash('danger','Unable to update remark visibility.');
        }
        redirect('employee/complaint-view.php?id='.$complaintId.'#scd-timeline-title');
    }

    if ($isOfficerPortal) {
        $newStatus=trim((string)($_POST['status']??''));
        $remarks=trim((string)($_POST['remarks']??''));
        $pdo=db();
        try {
            if(($_POST['action']??'')!=='officer_status_update') {
                throw new RuntimeException('Only status updates are available to field officers.');
            }
            if (!in_array($newStatus, $officerStatuses, true)) {
                throw new RuntimeException('Officers may only select Pending or Closed.');
            }
            if(mb_strlen($remarks)<5) {
                throw new RuntimeException('Please enter at least five characters explaining the action taken.');
            }
            $evidence=complaint_evidence_validate($_FILES['supporting_evidence']??null);
            $pdo->beginTransaction();
            $lock=$pdo->prepare(
                'SELECT assigned_officer_id,status,is_deleted,resolved_at,closed_at FROM complaints
                 WHERE id=? FOR UPDATE'
            );
            $lock->execute([$complaintId]);
            $fresh=$lock->fetch(PDO::FETCH_ASSOC);
            if(!$fresh || (int)$fresh['is_deleted']!==0 ||
               (int)$fresh['assigned_officer_id']!==$officerPortalId) {
                throw new RuntimeException('This complaint is no longer assigned to your account.');
            }
            $old=(string)$fresh['status'];
            $newStatus=complaint_status_from_choice($newStatus,$old);
            if(!in_array($newStatus,$officerStatusTransitions[$old]??[],true)) {
                throw new RuntimeException('This status transition is not allowed for your complaint.');
            }
            $resolvedAt=$fresh['resolved_at'];
            $closedAt=$fresh['closed_at'];
            if ($newStatus === 'Resolved') {
                if ($old !== 'Resolved' || !$resolvedAt) $resolvedAt=date('Y-m-d H:i:s');
                $closedAt=null;
            } elseif ($newStatus === 'Closed') {
                if (!$resolvedAt) $resolvedAt=date('Y-m-d H:i:s');
                if ($old !== 'Closed' || !$closedAt) $closedAt=date('Y-m-d H:i:s');
            } else {
                $resolvedAt=null;
                $closedAt=null;
            }
            // Keep citizen reopen_count unchanged. It limits citizen, not staff, requests.
            // Keep due_at unchanged so PDF escalation audit dates remain consistent.
            $update=$pdo->prepare(
                'UPDATE complaints SET status=?,resolved_at=?,closed_at=?,updated_at=NOW()
                 WHERE id=? AND assigned_officer_id=? AND status=? AND is_deleted=0'
            );
            $update->execute([$newStatus,$resolvedAt,$closedAt,$complaintId,$officerPortalId,$old]);
            $pdo->prepare(
                'INSERT INTO complaint_status_history
                 (complaint_id,old_status,new_status,remarks,changed_by)
                 VALUES (?,?,?,?,?)'
            )->execute([$complaintId,$old,$newStatus,$remarks,(int)$user['id']]);
            $historyId=(int)$pdo->lastInsertId();
            citizen_record_responsibility($pdo,$historyId,(int)$user['id'],$officerPortalId);
            citizen_remark_record_visibility($pdo,$historyId,(int)$user['id'],true);
            complaint_evidence_save($pdo,$evidence,$complaintId,$historyId,(int)$user['id'],$officerPortalId,true,$evidenceWritten);
            $pdo->commit();
            $evidenceCommitted=true;
            audit_log((int)$user['id'],'officer_update_complaint','complaint',$complaintId,
                ['old_status'=>$old,'new_status'=>$newStatus]);
            flash('success','Complaint status updated to '.$newStatus.'.');
        } catch(Throwable $exception) {
            if($pdo->inTransaction())$pdo->rollBack();
            if (!$evidenceCommitted) complaint_evidence_cleanup($evidenceWritten);
            flash('danger',APP_ENV==='local'?$exception->getMessage():'Unable to update complaint.');
        }
        redirect('employee/complaint-view.php?id='.$complaintId);
    }

    // Reapply the verified initial allocation service to an existing
    // Registered/unassigned complaint. Only authorized complaint admins can
    // execute this, and it never creates/guesses officer approvals.
    if (($_POST['action'] ?? '') === 'retry_initial_allocation') {
        if (!can_manage_all_complaints($user)) {
            http_response_code(403);
            exit('Only authorized complaint administrators can retry allocation.');
        }
        $pdo = db();
        try {
            $pdo->beginTransaction();
            $lock = $pdo->prepare(
                'SELECT id,department_id,category_id,ward_id,zone_id,status,assigned_officer_id
                 FROM complaints WHERE id=? AND is_deleted=0 FOR UPDATE'
            );
            $lock->execute([$complaintId]);
            $fresh = $lock->fetch(PDO::FETCH_ASSOC);
            if (!$fresh) throw new RuntimeException('Complaint was not found.');
            if ($fresh['status'] !== 'Registered' || $fresh['assigned_officer_id'] !== null) {
                throw new RuntimeException('Only registered, unassigned complaints can be retried.');
            }
            $active = $pdo->prepare(
                'SELECT id FROM complaint_assignments
                 WHERE complaint_id=? AND is_current=1 LIMIT 1 FOR UPDATE'
            );
            $active->execute([$complaintId]);
            if ($active->fetchColumn() !== false) {
                throw new RuntimeException('Active assignment exists; review history before retrying.');
            }
            if (function_exists('pdf_stage1_quarantined_reason')
                && ($qReason = pdf_stage1_quarantined_reason((int)$fresh['category_id'])) !== null) {
                throw new RuntimeException('Category routing is quarantined for manual review: ' . $qReason);
            }
            $officerId = assign_officer_for_complaint(
                $complaintId,
                (int)$fresh['department_id'],
                (int)$fresh['category_id'],
                (int)$fresh['ward_id'],
                (int)$fresh['zone_id']
            );
            if ($officerId === null) {
                $officerId=assign_complaint_to_intake(
                    $complaintId,(int)$fresh['department_id'],(int)$fresh['category_id'],
                    (int)$fresh['ward_id'],(int)$fresh['zone_id']
                );
            }
            if ($officerId === null) {
                throw new RuntimeException(
                    'No eligible department intake officer or configured central intake officer is available.'
                );
            }
            $pdo->commit();
            audit_log(
                (int)$user['id'], 'verified_initial_allocation_retried',
                'complaint', $complaintId, ['officer_id'=>$officerId]
            );
            flash('success', 'Complaint assigned to an accountable officer (specialist or intake); check routing history.');
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            flash(
                'warning',
                APP_ENV === 'local' ? $exception->getMessage()
                    : 'Allocation was not completed. Verify the category, department, ward and officer designation mappings.'
            );
        }
        redirect('employee/complaint-view.php?id='.$complaintId);
    }

    $newStatus = trim($_POST['status'] ?? '');
    $remarks = trim($_POST['remarks'] ?? '');
    $officerId = (int)($_POST['assigned_officer_id'] ?? 0);
    $pdo = db();

    try {
        $evidence=complaint_evidence_validate($_FILES['supporting_evidence']??null);
        if ($evidence && trim($remarks)==='') throw new RuntimeException('Enter remarks explaining the supporting evidence.');
        $pdo->beginTransaction();
        // Lock the current record, not stale values from the earlier page load.
        $lock=$pdo->prepare('SELECT * FROM complaints WHERE id=? AND is_deleted=0 FOR UPDATE');
        $lock->execute([$complaintId]);
        $fresh=$lock->fetch(PDO::FETCH_ASSOC);
        if (!$fresh) throw new RuntimeException('Complaint is no longer available.');
        $oldStatus=$fresh['status'];
        $currentOfficer=(int)($fresh['assigned_officer_id'] ?? 0);

        if (!in_array($newStatus, $staffStatuses, true)) {
            throw new RuntimeException('Only authorized Call Centre and Admin accounts may reject or reopen complaints.');
        }
        $newStatus=complaint_status_from_choice($newStatus,(string)$oldStatus);
        if ($newStatus===null || !in_array($newStatus, complaint_statuses(), true)) {
            throw new RuntimeException('Invalid complaint status.');
        }

        if ($officerId !== $currentOfficer) {
            if ($officerId > 0) {
                $stage=complaint_last_stage($pdo,$complaintId);
                $titleLookup = $pdo->prepare('SELECT designation FROM officers WHERE id=? AND is_active=1 LIMIT 1 FOR UPDATE');
                $titleLookup->execute([$officerId]);
                $desig = $titleLookup->fetchColumn();
                if ($desig === false || officer_stage_forbidden_title((string)$desig, $stage, $officerId)) {
                    throw new RuntimeException('Selected officer has an unauthorized or forbidden designation for this complaint.');
                }
            }
            $pdo->prepare(
                'UPDATE complaint_assignments SET is_current=0,unassigned_at=NOW()
                 WHERE complaint_id=? AND is_current=1'
            )->execute([$complaintId]);
            if ($officerId > 0) {
                $pdo->prepare(
                    'INSERT INTO complaint_assignments
                     (complaint_id,officer_id,assigned_by,assigned_at,is_current)
                     VALUES (?,?,?,NOW(),1)'
                )->execute([$complaintId,$officerId,(int)$user['id']]);
            }
        }

        $resolvedAt = in_array($newStatus, ['Resolved','Closed'], true) ? ($fresh['resolved_at'] ?: date('Y-m-d H:i:s')) : null;
        $closedAt = $newStatus === 'Closed' ? ($fresh['closed_at'] ?: date('Y-m-d H:i:s')) : null;

        $pdo->prepare(
            'UPDATE complaints
             SET status = ?, assigned_officer_id = NULLIF(?, 0), resolved_at = ?, closed_at = ?, updated_at = NOW()
             WHERE id = ?'
        )->execute([$newStatus, $officerId, $resolvedAt, $closedAt, $complaintId]);

        $pdo->prepare(
            'INSERT INTO complaint_status_history
             (complaint_id, old_status, new_status, remarks, changed_by)
             VALUES (?, ?, ?, ?, ?)'
        )->execute([$complaintId, $oldStatus, $newStatus, $remarks !== '' ? $remarks : null, (int)$user['id']]);

        $historyId=(int)$pdo->lastInsertId();
        citizen_record_responsibility($pdo,$historyId,(int)$user['id'],$officerId);
        if ($remarks !== '') {
            citizen_remark_record_visibility($pdo,$historyId,(int)$user['id'],true);
        }
        complaint_evidence_save($pdo,$evidence,$complaintId,$historyId,(int)$user['id'],$officerId,true,$evidenceWritten);
        $pdo->commit();
        $evidenceCommitted=true;
        audit_log((int)$user['id'], 'complaint_updated', 'complaint', $complaintId, ['old_status' => $oldStatus, 'new_status' => $newStatus]);
        flash('success', 'Complaint updated successfully.');
        redirect('employee/complaint-view.php?id=' . $complaintId);
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if (!$evidenceCommitted) complaint_evidence_cleanup($evidenceWritten);
        flash('danger', APP_ENV === 'local' ? $exception->getMessage() : 'Unable to update complaint.');
        redirect('employee/complaint-view.php?id=' . $complaintId);
    }
}

if (!$isOfficerPortal) {
// Show eligible recipients. Keep the current officer as a separate
// option so a status-only edit does not accidentally unassign the complaint.
$officers=[];
try {
    $stage=complaint_last_stage(db(),$complaintId);
    foreach(pdf_routing_candidates(db(),(int)$complaint['category_id'],$stage,
        (int)$complaint['department_id'],(int)$complaint['ward_id']) as $candidate) {
        $officers[]=['id'=>$candidate['id'],'officer_name'=>$candidate['officer_name'].' ('.$candidate['designation'].')'];
    }
    if (empty($officers)) {
        $pol = pdf_policy_routing_ready(db(), (int)$complaint['category_id']);
        $step = $pol ? pdf_policy_stage($pol, $stage) : null;
        if ($step && !empty($step['role_label'])) {
            foreach (pdf_department_role_candidates(db(), (int)$complaint['department_id'], (string)$step['role_label'], (int)$complaint['ward_id']) as $cand) {
                $officers[] = ['id' => $cand['id'], 'officer_name' => $cand['officer_name'] . ' (' . $cand['designation'] . ')'];
            }
        }
        if (empty($officers)) {
            foreach (pdf_department_ward_fallback_candidates(db(), (int)$complaint['department_id'], (int)$complaint['ward_id']) as $cand) {
                $officers[] = ['id' => $cand['id'], 'officer_name' => $cand['officer_name'] . ' (' . $cand['designation'] . ')'];
            }
        }
    }
} catch(Throwable $error) { log_message('Mapped recipient list unavailable: '.$error->getMessage()); }
$currentId=(int)($complaint['assigned_officer_id'] ?? 0);
if($currentId>0 && !in_array($currentId,array_map(static fn($o)=>(int)$o['id'],$officers),true)) {
    $officers[]=['id'=>$currentId,'officer_name'=>
        (string)($complaint['officer_name'] ?: 'Current officer').' (current)'];
}

// Intake assignments must be visible to complaint administrators.
$intakeCheck=db()->prepare(
    "SELECT COUNT(*) FROM complaint_status_history
     WHERE complaint_id=? AND remarks LIKE '%specialist routing review required%'
       AND new_status='Assigned'"
);
$intakeCheck->execute([$complaintId]);
$needsRoutingReview=(int)$intakeCheck->fetchColumn()>0
    && !officer_stage_authorized(
        db(),(int)$complaint['category_id'],complaint_last_stage(db(),$complaintId),
        (int)($complaint['assigned_officer_id']??0),(int)$complaint['department_id'],
        (int)$complaint['ward_id']
    );

} else {
    $officers=[];
    $needsRoutingReview=false;
}

$historyStmt = db()->prepare(
    'SELECT h.*, u.full_name, '.citizen_remark_visibility_sql().' AS remark_visibility
     FROM complaint_status_history h
     LEFT JOIN users u ON u.id = h.changed_by
     WHERE h.complaint_id = ?
     ORDER BY h.changed_at ASC, h.id ASC'
);
$historyStmt->execute([$complaintId]);
$history = $historyStmt->fetchAll();

$attachmentStmt = db()->prepare('SELECT id, complaint_id, file_path, original_name, mime_type, file_size FROM complaint_attachments WHERE complaint_id = ? ORDER BY id');
$attachmentStmt->execute([$complaintId]);
$rawLocalAttachments = $attachmentStmt->fetchAll();
[$attachments,$detailEvidenceByHistory] = complaint_evidence_split(db(),$rawLocalAttachments,true);
require_once __DIR__ . '/../includes/remote-attachments.php';
$remoteAttachmentService = new RemoteAttachmentService(db());
$remoteAttachments = $remoteAttachmentService->getAttachmentsForComplaint($complaint, $rawLocalAttachments);
if ($remoteAttachments) {
    $attachments = array_merge($attachments, $remoteAttachments);
}
$closureAttachments = $remoteAttachmentService->getClosureAttachmentsForComplaint($complaint, $rawLocalAttachments, true);

$escalationReadinessBanner = null;
if (!in_array((string)$complaint['status'], ['Resolved','Closed','Rejected'], true)) {
    $qReasonBanner = function_exists('pdf_stage1_quarantined_reason')
        ? pdf_stage1_quarantined_reason((int)$complaint['category_id'])
        : null;
    if ($qReasonBanner !== null) {
        $escalationReadinessBanner = [
            'title' => 'Manual Review Required — Quarantined Category',
            'detail' => $qReasonBanner . ' Automatic routing and escalation remain paused pending official responsibility confirmation.',
        ];
    } else {
        $evBannerStmt = db()->prepare(
            'SELECT level_no, officer_id, escalated_at FROM complaint_escalations WHERE complaint_id = ? ORDER BY escalated_at ASC, id ASC'
        );
        $evBannerStmt->execute([$complaintId]);
        $evBannerRows = $evBannerStmt->fetchAll(PDO::FETCH_ASSOC);
        $asBannerStmt = db()->prepare(
            'SELECT id, officer_id, assigned_at, is_current FROM complaint_assignments WHERE complaint_id = ? ORDER BY assigned_at ASC, id ASC'
        );
        $asBannerStmt->execute([$complaintId]);
        $asBannerRows = $asBannerStmt->fetchAll(PDO::FETCH_ASSOC);
        $polBanner = pdf_policy_routing_ready(db(), (int)$complaint['category_id']);
        $lvlBanner = $evBannerRows ? (int)end($evBannerRows)['level_no'] : 1;
        $nextBanner = $polBanner
            ? er_stage_officer_preview(db(), $complaint, $polBanner, $lvlBanner + 1, (int)($complaint['assigned_officer_id'] ?? 0))
            : ['candidate' => null, 'label' => 'PDF policy unavailable', 'issue' => true];
        $rdBanner = er_escalation_readiness(db(), $complaint, $polBanner, $lvlBanner, $evBannerRows, $asBannerRows, $nextBanner);
        if (($rdBanner['state'] ?? '') === 'blocked') {
            $escalationReadinessBanner = $rdBanner;
        }
    }
}

include __DIR__ . '/../includes/employee-header.php';
?>
<?php
if (!empty($needsRoutingReview)) {
    echo '<div class="alert alert-warning mb-3" role="status"><strong>Intake / Specialist Routing Review Required.</strong> This complaint was held on an intake fallback and requires manual officer confirmation.</div>';
}
if ($escalationReadinessBanner !== null) {
    echo '<div class="alert alert-warning mb-3" role="status"><strong>' . e($escalationReadinessBanner['title']) . ':</strong> ' . e($escalationReadinessBanner['detail']) . '</div>';
}
if ($previousOfficerAccess) {
    echo '<div class="alert alert-info mb-3" role="status"><strong>Previously assigned complaint - read-only.</strong> You may review details, attachments and activity history. Only the currently assigned officer can update this complaint.</div>';
}
$detailAudience='staff';
$detailFirstViewNeeded=$viewDisplayStatus==='Registered' && complaint_view_rollout(db())!==null;
$detailJourney=complaint_journey(db(),$complaint,true);
$detailPublicHistory=get_complaint_public_timeline(db(),(int)$complaint['id']);
// Compute the first-view flag above using the unmodified public status.
if ($isOfficerPortal) {
    $viewDisplayStatus=complaint_officer_display_status(db(),$complaint);
    $complaint['display_status']=$viewDisplayStatus;
}
include __DIR__ . '/../includes/complaint-detail-layout.php';
?>
<?php if ($detailFirstViewNeeded): ?>
<form id="scd-first-view" method="post" hidden>
  <?= csrf_field() ?>
  <input type="hidden" name="id" value="<?= (int)$complaintId ?>">
  <input type="hidden" name="action" value="record_first_view">
</form>
<script>
(function(){
  var form=document.getElementById('scd-first-view'),sent=false;
  function acknowledge(){
    if(sent || document.visibilityState!=='visible')return;
    sent=true;
    fetch(window.location.href,{method:'POST',body:new FormData(form),credentials:'same-origin',cache:'no-store'})
      .then(function(response){if(response.status===204)window.location.reload();})
      .catch(function(){sent=false;});
  }
  if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',acknowledge,{once:true});
  else acknowledge();
  document.addEventListener('visibilitychange',acknowledge);
})();
</script>
<?php endif; ?>

<section class="card content-card mt-4" id="complaint-update-panel" aria-label="Complaint management">
    <div class="card-body p-4">
        <?php if ($isOfficerPortal && $canUpdate): ?>
          <h2><i class="bi bi-check2-square me-2"></i>Update My Complaint</h2>
          <?php if (empty($officerStatusTransitions[$complaint['status']])): ?>
            <div class="alert alert-info small">This complaint is read-only for officers. Contact the Call Centre or Admin if it needs to be reopened.</div>
          <?php else: ?>
            <form method="post" enctype="multipart/form-data" class="row g-3">
              <?php echo csrf_field(); ?>
              <input type="hidden" name="id" value="<?php echo $complaintId; ?>">
              <input type="hidden" name="action" value="officer_status_update">
              <div class="col-md-4">
                <label class="form-label fw-bold" for="officer-status">Status</label>
                <select class="form-select" name="status" id="officer-status" required>
                  <?php foreach ($officerStatuses as $status): ?>
                    <option value="<?php echo e($status); ?>"
                      <?php echo ($viewDisplayStatus === $status || ($viewDisplayStatus==='Registered' && $status==='Pending')) ? 'selected' : ''; ?>
                      <?php echo in_array(complaint_status_from_choice($status,(string)$complaint['status']), $officerStatusTransitions[$complaint['status']] ?? [], true) ? '' : 'disabled'; ?>
                    ><?php echo e($status); ?></option>
                  <?php endforeach; ?>
                </select>
                <div class="form-text">Assigned complaints appear as Pending. You can update or close your assigned complaints.</div>
              </div>
              <div class="col-md-6">
                <label class="form-label fw-bold" for="officer-remarks">Remarks</label>
                <textarea class="form-control" id="officer-remarks" name="remarks" rows="3" minlength="5"
                  placeholder="Explain the work performed (at least 5 characters)" required></textarea>
                 
              </div>
              <?php include __DIR__ . '/../includes/complaint-evidence-form.php'; ?>
              <div class="col-12 d-flex justify-content-end">
                <button type="submit" class="btn btn-primary w-100">Save Update</button>
              </div>
            </form>
          <?php endif; ?>
        <?php elseif ($canUpdate): ?>
            <h2>Update Complaint</h2>
            <div class="alert alert-warning small">New officer assignments require valid department/category/ward maps and the exact PDF stage role.
              Existing assignments may remain unchanged for status-only updates. No approval is generated automatically.</div>
            <form method="post" enctype="multipart/form-data" class="row g-3">
                <?php echo csrf_field(); ?><input type="hidden" name="id" value="<?php echo $complaintId; ?>">
                <div class="col-md-4"><label class="form-label">Assigned Officer</label><select class="form-select" name="assigned_officer_id"><option value="">Unassigned</option><?php foreach ($officers as $officer): ?><option value="<?php echo (int)$officer['id']; ?>" <?php echo (int)$complaint['assigned_officer_id'] === (int)$officer['id'] ? 'selected' : ''; ?>><?php echo e($officer['officer_name']); ?></option><?php endforeach; ?></select></div>
                <div class="col-md-3"><label class="form-label">Status</label><select class="form-select" name="status" required><?php if (!in_array($viewDisplayStatus,$staffStatuses,true) && $viewDisplayStatus !== 'Registered'): ?><option value="" selected disabled><?= e($viewDisplayStatus) ?> (current)</option><?php endif; ?><?php foreach ($staffStatuses as $statusItem): ?><option value="<?= e($statusItem) ?>" <?= ($viewDisplayStatus===$statusItem || ($viewDisplayStatus==='Registered' && $statusItem==='Pending'))?'selected':'' ?> <?= complaint_status_from_choice($statusItem,(string)$complaint['status'])===null?'disabled':'' ?>><?php echo e($statusItem); ?></option><?php endforeach; ?></select></div>
                <div class="col-md-3"><label class="form-label">Remarks</label><input class="form-control" name="remarks"></div>
                <?php include __DIR__ . '/../includes/complaint-evidence-form.php'; ?>
                <div class="col-12 d-flex justify-content-end"><button class="btn btn-primary w-100" type="submit">Save Update</button></div>
            </form>
        <?php else: ?><div class="alert alert-info mb-0">This account has read-only access.</div><?php endif; ?>
    </div>
</section>
<?php if(($user['role']??'')==='Super Admin'): require_once __DIR__.'/../includes/complaint-sms.php'; $smsRows=scsms_logs(db(),$complaintId); if($smsRows!==null): ?>
<section class="card content-card mt-3"><div class="card-body"><details><summary class="fw-bold">SMS Log (<?=count($smsRows)?>)</summary>
<p class="small text-muted mt-2">Test notifications only. Accepted means provider accepted the request, not confirmed handset delivery.</p>
<?php foreach($smsRows as $sms):?><div class="border rounded p-3 my-2"><strong><?=e($sms['recipient_type'])?> · <?=e($sms['event_type'])?> · <?=e($sms['status'])?></strong><div class="small text-muted">Level <?=(int)$sms['stage_no']?> · Test destination <?=e($sms['destination'])?> · <?=e($sms['created_at'])?></div><div class="mt-2"><?=e($sms['message'])?></div><?php if($sms['result_code']):?><div class="small"><?=e($sms['result_code'])?></div><?php endif;?></div><?php endforeach;?>
<?php if(!$smsRows):?><p class="text-muted">No test SMS recorded.</p><?php endif;?></details></div></section>
<?php endif; endif; ?>
<?php include __DIR__ . '/../includes/employee-footer.php'; ?>
