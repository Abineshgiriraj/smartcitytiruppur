<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/complaint-routing-engine.php';

$user = require_roles(['Super Admin', 'Admin']);
require_permission('masters.view');
require_permission('complaints.view');
$canManageRouting = can_access_permission($user, 'masters.manage') && can_access_permission($user, 'complaints.update');

$pageTitle = 'Allocation & Review';
require_once __DIR__ . '/../includes/allocation-workspace.php';
$isHistory = ($_GET['view'] ?? '') === 'history';
$activePage = 'routing-analysis';

$pdo = db();
$engine = new ComplaintRoutingEngine($pdo);
$schemaCheck = $pdo->query("SELECT COUNT(*) FROM information_schema.TABLES
    WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('complaint_reassignment_plans','complaint_calculated_routing')");
if ((int)$schemaCheck->fetchColumn() !== 2) {
    include __DIR__ . '/../includes/employee-header.php';
    echo '<div class="alert alert-warning">Routing tables are not installed. Ask an administrator to review and run the additive routing migration before using this module.</div>';
    include __DIR__ . '/../includes/employee-footer.php';
    exit;
}

// Filters
$departmentId = (int)($_GET['department_id'] ?? 0);
$categoryId = (int)($_GET['category_id'] ?? 0);
$wardId = (int)($_GET['ward_id'] ?? 0);
$zoneId = max(0,(int)($_GET['zone_id']??0));
$stageFilter = max(0,min(6,(int)($_GET['stage']??0)));
$statusFilter = trim($_GET['status'] ?? '');
$typeFilter = trim($_GET['type'] ?? 'all'); // 'all', 'unassigned', 'inactive_officer', 'active_assigned'
$evidenceFilter = trim($_GET['evidence'] ?? '');
$search = trim($_GET['q'] ?? '');
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 25;
$offset = ($page - 1) * $perPage;

// Action handling: Dry Run / Generate Plans / Batch Apply (Safe Transactional Execution)
$flashMessage = null;
$flashType = 'success';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_permission('masters.manage');
    require_permission('complaints.update');
    verify_csrf();
    $action = $_POST['action'] ?? '';

    try {
        if ($action === 'generate_proposals') {
            $after=max(0,(int)($_POST['proposal_after']??0));
            $q=$pdo->prepare("SELECT c.*,o.is_active AS current_officer_active FROM complaints c
                LEFT JOIN officers o ON o.id=c.assigned_officer_id
                WHERE c.is_deleted=0 AND c.status NOT IN ('Closed','Resolved','Rejected')
                AND c.id>? ORDER BY c.id LIMIT 100");
            $q->execute([$after]); $targets=$q->fetchAll(PDO::FETCH_ASSOC);
            $generated=0; $last=$after;
            foreach ($targets as $c) {
                $plan=$engine->proposeReassignmentForOpenComplaint($c);
                if ($plan && $engine->saveProposal($plan)) $generated++;
                $last=(int)$c['id'];
            }
            $_SESSION['routing_proposal_after']=count($targets)<100?0:$last;
            $flashMessage="Reviewed ".count($targets)." open complaints; $generated proposal records inserted or updated. No complaint assignments changed.";
        } elseif ($action === 'reconstruct_history_batch') {
            $batch=$engine->reconstructAfter(max(0,(int)($_POST['reconstruct_after']??0)),100);
            $_SESSION['routing_reconstruct_after']=$batch['scanned']<100?0:$batch['last_id'];
            $flashMessage="Scanned {$batch['scanned']} complaints; inserted {$batch['inserted']} theoretical stage rows; {$batch['skipped']} lacked usable policy/date. Existing history preserved.";
        } else {
            $flashType='warning'; $flashMessage='Unknown routing action.';
        }
    } catch (Throwable $error) {
        log_message('Routing review failed: '.$error->getMessage());
        $flashType='danger'; $flashMessage='Batch interrupted. Earlier completed records may be saved; no actual assignments changed. Review logs before retrying.';
    }
}

// Global Counts
$totalComplaints = (int)$pdo->query("SELECT COUNT(*) FROM complaints WHERE is_deleted = 0")->fetchColumn();
$closedComplaints = (int)$pdo->query("SELECT COUNT(*) FROM complaints WHERE is_deleted = 0 AND status IN ('Closed', 'Resolved')")->fetchColumn();
$openComplaints = (int)$pdo->query("SELECT COUNT(*) FROM complaints WHERE is_deleted = 0 AND status NOT IN ('Closed', 'Resolved', 'Rejected')")->fetchColumn();
$unassignedOpen = (int)$pdo->query("SELECT COUNT(*) FROM complaints WHERE is_deleted = 0 AND status NOT IN ('Closed', 'Resolved', 'Rejected') AND (assigned_officer_id IS NULL OR assigned_officer_id = 0)")->fetchColumn();
$inactiveAssignedOpen = (int)$pdo->query("SELECT COUNT(*) FROM complaints c JOIN officers o ON o.id = c.assigned_officer_id WHERE c.is_deleted = 0 AND c.status NOT IN ('Closed', 'Resolved', 'Rejected') AND o.is_active = 0")->fetchColumn();
$activeAssignedOpen = (int)$pdo->query("SELECT COUNT(*) FROM complaints c JOIN officers o ON o.id = c.assigned_officer_id WHERE c.is_deleted = 0 AND c.status NOT IN ('Closed', 'Resolved', 'Rejected') AND o.is_active = 1")->fetchColumn();

$missingAssignedOpen=(int)$pdo->query("SELECT COUNT(*) FROM complaints c LEFT JOIN officers o ON o.id=c.assigned_officer_id WHERE c.is_deleted=0 AND c.status NOT IN ('Closed','Resolved','Rejected') AND c.assigned_officer_id>0 AND o.id IS NULL")->fetchColumn();
$rejectedComplaints=(int)$pdo->query("SELECT COUNT(*) FROM complaints WHERE is_deleted=0 AND status='Rejected'")->fetchColumn();
$plansProposedCount = (int)$pdo->query("SELECT COUNT(*) FROM complaint_reassignment_plans p JOIN complaints c ON c.id=p.complaint_id WHERE p.plan_status='proposed' AND c.is_deleted=0 AND c.status NOT IN ('Closed','Resolved','Rejected')")->fetchColumn();
$approvedCount=(int)$pdo->query("SELECT COUNT(*) FROM complaint_reassignment_plans WHERE plan_status='approved'")->fetchColumn();
$appliedWithEvidence=$isHistory?(int)$pdo->query("SELECT COUNT(*) FROM complaint_reassignment_plans p WHERE p.plan_status='applied' AND p.applied_at IS NOT NULL AND p.applied_by IS NOT NULL AND EXISTS (SELECT 1 FROM complaint_assignments a WHERE a.complaint_id=p.complaint_id AND a.officer_id=p.proposed_officer_id AND a.assigned_by=p.applied_by AND a.assigned_at=p.applied_at)")->fetchColumn():0;
$plansAppliedCount = (int)$pdo->query("SELECT COUNT(*) FROM complaint_reassignment_plans WHERE plan_status = 'applied'")->fetchColumn();
$calculatedRoutesCount = (int)$pdo->query("SELECT COUNT(*) FROM complaint_calculated_routing")->fetchColumn();

// Fetch filter options
$departments = $pdo->query("SELECT id, department_name FROM departments WHERE is_active = 1 ORDER BY department_name")->fetchAll(PDO::FETCH_ASSOC);
$wards = $pdo->query("SELECT id, ward_no FROM wards WHERE is_active = 1 ORDER BY ward_no ASC")->fetchAll(PDO::FETCH_ASSOC);

$zones = $pdo->query('SELECT id,zone_no FROM zones WHERE is_active=1 ORDER BY zone_no')->fetchAll(PDO::FETCH_ASSOC);
$categories = $pdo->query('SELECT id,category_name,department_id FROM complaint_categories WHERE is_active=1 ORDER BY category_name,id')->fetchAll(PDO::FETCH_ASSOC);
// Build search query for complaint plans / open complaints
$where = ["c.is_deleted = 0"];
$params = [];

if ($statusFilter !== '') {
    $where[] = "c.status = ?";
    $params[] = $statusFilter;
} else {
    // Default show open complaints
    $where[] = "c.status NOT IN ('Closed', 'Resolved', 'Rejected')";
}

if ($departmentId > 0) {
    $where[] = "c.department_id = ?";
    $params[] = $departmentId;
}
if ($categoryId > 0) { $where[]="c.category_id = ?"; $params[]=$categoryId; }
if ($evidenceFilter !== '') {
    $where[]="EXISTS (SELECT 1 FROM complaint_reassignment_plans ep WHERE ep.complaint_id=c.id AND ep.evidence_source=?)";
    $params[]=$evidenceFilter;
}
if ($wardId > 0) {
    $where[] = "c.ward_id = ?";
    $params[] = $wardId;
}
if ($zoneId>0) { $where[]='c.zone_id=?';$params[]=$zoneId; }
if ($stageFilter>0) {
    $where[]='COALESCE((SELECT ce.level_no FROM complaint_escalations ce WHERE ce.complaint_id=c.id ORDER BY ce.escalated_at DESC,ce.id DESC LIMIT 1),1)=?';
    $params[]=$stageFilter;
}
if ($search !== '') {
    $where[] = "(c.reference_no LIKE ? OR c.citizen_name LIKE ? OR c.location_address LIKE ? OR EXISTS(SELECT 1 FROM officers so WHERE so.id=c.assigned_officer_id AND so.officer_name LIKE ?))";
    $like = "%$search%";
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
}

if ($typeFilter === 'unassigned') {
    $where[] = "(c.assigned_officer_id IS NULL OR c.assigned_officer_id = 0)";
} elseif ($typeFilter === 'inactive_officer') {
    $where[] = "EXISTS (SELECT 1 FROM officers o WHERE o.id = c.assigned_officer_id AND o.is_active = 0)";
} elseif ($typeFilter === 'missing_officer') {
    $where[]="c.assigned_officer_id>0 AND NOT EXISTS (SELECT 1 FROM officers mo WHERE mo.id=c.assigned_officer_id)";
} elseif ($typeFilter === 'overdue') {
    $where[]="c.status NOT IN ('Closed','Resolved','Rejected') AND c.due_at<NOW()";
} elseif ($typeFilter === 'assignment_problem') {
    $where[]="(c.assigned_officer_id IS NULL OR c.assigned_officer_id=0 OR NOT EXISTS(SELECT 1 FROM officers ao WHERE ao.id=c.assigned_officer_id AND ao.is_active=1))";
} elseif ($typeFilter === 'active_assigned') {
    $where[] = "EXISTS (SELECT 1 FROM officers o WHERE o.id = c.assigned_officer_id AND o.is_active = 1)";
}

$whereSql = implode(' AND ', $where);

// Total matching
$countStmt = $pdo->prepare("SELECT COUNT(*) FROM complaints c WHERE $whereSql");
$countStmt->execute($params);
$totalMatching = (int)$countStmt->fetchColumn();
$totalPages = max(1, (int)ceil($totalMatching / $perPage));
$page=min($page,$totalPages); $offset=($page-1)*$perPage;

// Main listing query
$listSql = "
    SELECT c.id, c.is_deleted, c.reference_no, c.citizen_name, c.mobile_no, c.created_at, c.status, c.due_at,
           c.department_id, d.department_name,
           c.category_id, cc.category_name,
           c.ward_id, w.ward_no, c.zone_id, z.zone_no,
           c.assigned_officer_id,
           curr_o.officer_name AS current_officer_name,
           curr_o.designation AS current_officer_designation,
           curr_o.is_active AS current_officer_active,
           crp.proposed_officer_id,
           prop_o.officer_name AS proposed_officer_name,
           prop_o.designation AS proposed_officer_designation,
           crp.reassignment_reason,
           crp.evidence_source,
           crp.plan_status
    FROM complaints c
    LEFT JOIN departments d ON d.id = c.department_id
    LEFT JOIN complaint_categories cc ON cc.id = c.category_id
    LEFT JOIN wards w ON w.id = c.ward_id
    LEFT JOIN zones z ON z.id = c.zone_id
    LEFT JOIN officers curr_o ON curr_o.id = c.assigned_officer_id
    LEFT JOIN complaint_reassignment_plans crp ON crp.complaint_id = c.id
    LEFT JOIN officers prop_o ON prop_o.id = crp.proposed_officer_id
    WHERE $whereSql
    ORDER BY CASE WHEN curr_o.id IS NULL OR curr_o.is_active=0 THEN 0 WHEN c.due_at<NOW() THEN 1 ELSE 2 END,c.created_at ASC,c.id ASC
    LIMIT $perPage OFFSET $offset
";
$listStmt = $pdo->prepare($listSql);
$listStmt->execute($params);
$complaintsList = $isHistory?[]:$listStmt->fetchAll(PDO::FETCH_ASSOC);
$pageAssessments=[];$pageCounts=['retain'=>0,'candidate'=>0,'review'=>0,'no_candidate'=>0,'terminal'=>0];
if (!$isHistory) foreach($complaintsList as $row) {
    $a=$engine->assessComplaint($row);$pageAssessments[(int)$row['id']]=$a;
    $pageCounts[$a['state']]=($pageCounts[$a['state']]??0)+1;
}
$overdueOpen=(int)$pdo->query("SELECT COUNT(*) FROM complaints WHERE is_deleted=0 AND status NOT IN ('Closed','Resolved','Rejected') AND due_at<NOW()")->fetchColumn();

include __DIR__ . '/../includes/employee-header.php';
?>

<div class="container-fluid px-2 px-lg-3 py-3">
    <?php allocation_workspace_nav($user,$isHistory?'history':'review'); ?>
    <?php if ($flashMessage): ?><div class="alert alert-<?= e($flashType) ?>" role="status"><?= e($flashMessage) ?></div><?php endif; ?>
    <?php if ($isHistory): ?>
      <h2 class="h5 fw-bold">Assignment history &amp; audit</h2>
      <p class="text-muted">Historical records are separate from current recommendations. These counts do not measure routing accuracy.</p>
      <div class="row g-3 mb-3">
        <?php foreach ([
          ['Plans marked applied',$plansAppliedCount,'Stored historical status'],
          ['Matching assignment evidence',$appliedWithEvidence,'Officer, actor and timestamp match'],
          ['Records needing evidence review',$plansAppliedCount-$appliedWithEvidence,'Not proof of an incorrect assignment'],
          ['Calculated stage records',$calculatedRoutesCount,'Theoretical deadlines, including legacy data'],
          ['Stored approved plans',$approvedCount,'Not authorization to run a legacy bulk update'],
          ['Open stored proposals',$plansProposedCount,'May be outdated; recheck current eligibility'],
        ] as [$label,$value,$note]): ?>
        <div class="col-6 col-xl-4"><div class="aw-kpi"><span><?=e($label)?></span><strong><?=number_format($value)?></strong><small class="text-muted"><?=e($note)?></small></div></div>
        <?php endforeach; ?>
      </div>
      <div class="card p-3 mb-3"><h3 class="h6 fw-bold">History tools</h3>
      <p class="small text-muted">These tools save theoretical stage rows or proposal snapshots only. They never update actual complaint assignments. Existing history is preserved.</p>
      <?php if ($canManageRouting): ?>
      <div class="d-flex flex-wrap gap-2">
        <form method="post"><?=csrf_field()?><input type="hidden" name="action" value="generate_proposals"><input type="hidden" name="proposal_after" value="<?=(int)($_SESSION['routing_proposal_after']??0)?>"><button class="btn btn-outline-primary" onclick="return confirm('Review the next 100 open complaints and save proposal snapshots only?');">Review next 100 open complaints</button></form>
        <form method="post"><?=csrf_field()?><input type="hidden" name="action" value="reconstruct_history_batch"><input type="hidden" name="reconstruct_after" value="<?=(int)($_SESSION['routing_reconstruct_after']??0)?>"><button class="btn btn-outline-primary" onclick="return confirm('Calculate theoretical deadlines for the next 100 records?');">Calculate next 100 historical records</button></form>
      </div>
      <p class="small text-muted mt-2 mb-0">Batch progress: open review after ID <?=(int)($_SESSION['routing_proposal_after']??0)?>; historical calculation after ID <?=(int)($_SESSION['routing_reconstruct_after']??0)?>.</p>
      <?php endif; ?>
      </div>
      <div class="aw-help">To review actual assignments, open a complaint from Review complaints. Use the authorized Officer Transfer workflow to change an existing assignment. Legacy bulk execution remains disabled.</div>
    <?php else: ?>
    <h2 class="h5 fw-bold">Complaint assignment review</h2>
    <p class="text-muted">Start with complaints that have missing or inactive officers, or are overdue. An active officer is not automatically a suitable officer.</p>
    <div class="row g-3 mb-3">
      <?php foreach ([
        ['Open complaints',$openComplaints,'all','All unresolved complaints'],
        ['Assigned to active officers',$activeAssignedOpen,'active_assigned','Eligibility checked per complaint'],
        ['Assignment missing or inactive',$unassignedOpen+$inactiveAssignedOpen+$missingAssignedOpen,'assignment_problem','Check these assignments first'],
        ['SLA overdue',$overdueOpen,'overdue','Resolution past the due date'],
      ] as [$label,$value,$scope,$note]): ?>
      <div class="col-6 col-xl-3"><a class="aw-kpi" aria-current="<?= $typeFilter===$scope?'true':'false' ?>" href="?<?=e(http_build_query(['type'=>$scope]))?>"><span><?=e($label)?></span><strong><?=number_format($value)?></strong><small class="text-muted"><?=e($note)?></small></a></div>
      <?php endforeach; ?>
    </div>
    <div class="aw-help mb-3"><strong>How to use:</strong> Filter complaints, read the assignment review and open a complaint for details. If an assignment needs changing, use the authorized transfer or allocation workflow. No complaint is changed by this page's review.</div>
    <div class="small text-muted mb-3">Global totals: <?=number_format($totalComplaints)?> complaints · <?=number_format($closedComplaints)?> closed/resolved · <?=number_format($rejectedComplaints)?> rejected. Assignment problems: <?=number_format($unassignedOpen)?> unassigned, <?=number_format($inactiveAssignedOpen)?> inactive, <?=number_format($missingAssignedOpen)?> missing officer records.</div>
    <!-- Filters -->
    <div class="card border-0 shadow-sm mb-4">
        <div class="card-body p-3">
            <form method="get" class="row g-2 align-items-end">
                <div class="col-md-2">
                    <label class="form-label small fw-semibold">View Scope</label>
                    <select name="type" class="form-select form-select-sm">
                        <option value="assignment_problem" <?= $typeFilter==='assignment_problem'?'selected':'' ?>>Missing or inactive assignment</option>
                        <option value="overdue" <?= $typeFilter==='overdue'?'selected':'' ?>>SLA overdue</option>
                        <option value="all" <?php echo $typeFilter === 'all' ? 'selected' : ''; ?>>All Open Complaints</option>
                        <option value="unassigned" <?php echo $typeFilter === 'unassigned' ? 'selected' : ''; ?>>Unassigned Only</option>
                        <option value="inactive_officer" <?php echo $typeFilter === 'inactive_officer' ? 'selected' : ''; ?>>Inactive Officers Only</option>
                        <option value="missing_officer" <?= $typeFilter==='missing_officer'?'selected':'' ?>>Missing Officer Record</option>
                        <option value="active_assigned" <?php echo $typeFilter === 'active_assigned' ? 'selected' : ''; ?>>Active Officers Only</option>
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label small fw-semibold">Department</label>
                    <select name="department_id" class="form-select form-select-sm">
                        <option value="0">All Departments</option>
                        <?php foreach ($departments as $d): ?>
                            <option value="<?php echo $d['id']; ?>" <?php echo $departmentId === (int)$d['id'] ? 'selected' : ''; ?>><?php echo e($d['department_name']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label small fw-semibold">Ward</label>
                    <select name="ward_id" class="form-select form-select-sm">
                        <option value="0">All Wards</option>
                        <?php foreach ($wards as $w): ?>
                            <option value="<?php echo $w['id']; ?>" <?php echo $wardId === (int)$w['id'] ? 'selected' : ''; ?>><?php echo e($w['ward_no']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2"><label class="form-label small fw-semibold">Zone</label><select class="form-select form-select-sm" name="zone_id"><option value="0">All zones</option><?php foreach($zones as $z): ?><option value="<?=(int)$z['id']?>" <?=$zoneId===(int)$z['id']?'selected':''?>><?=e($z['zone_no'])?></option><?php endforeach;?></select></div>
                <div class="col-md-3"><label class="form-label small fw-semibold">Category</label><select class="form-select form-select-sm" name="category_id"><option value="0">All categories</option><?php foreach($categories as $cat): if($departmentId && (int)$cat['department_id']!==$departmentId && (int)$cat['id']!==$categoryId)continue; ?><option value="<?=(int)$cat['id']?>" <?=$categoryId===(int)$cat['id']?'selected':''?>><?=e($cat['category_name'])?></option><?php endforeach;?></select></div>
                <div class="col-md-2"><label class="form-label small fw-semibold">Last recorded level</label><select class="form-select form-select-sm" name="stage"><option value="0">All levels</option><?php for($level=1;$level<=6;$level++):?><option value="<?=$level?>" <?=$stageFilter===$level?'selected':''?>>Level <?=$level?></option><?php endfor;?></select></div>
                <div class="col-md-3">
                    <label class="form-label small fw-semibold">Search complaint / citizen / officer</label>
                    <input type="text" name="q" class="form-control form-control-sm" placeholder="e.g. 46685 or Citizen Name" value="<?php echo e($search); ?>">
                </div>
                <div class="col-md-3 d-flex gap-2">
                    <button type="submit" class="btn btn-primary btn-sm px-3"><i class="bi bi-filter me-1"></i> Filter</button>
                    <a href="routing-analysis.php" class="btn btn-outline-secondary btn-sm"><i class="bi bi-arrow-counterclockwise"></i> Reset</a>
                </div>
            </form>
        </div>
    </div>

    <!-- Complaints Analysis Table -->
    <div class="card border-0 shadow-sm">
        <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
            <h5 class="card-title fw-bold mb-0 text-dark">
                Complaint assignments 
                <span class="badge bg-secondary ms-2"><?php echo number_format($totalMatching); ?> matching</span>
            </h5>
            <div class="small text-muted">Showing page <?php echo $page; ?> of <?php echo $totalPages; ?></div>
        </div>
        <div class="px-3 py-2 bg-light small"><strong>On this page:</strong> <?=number_format($pageCounts['retain'])?> correctly assigned · <?=number_format($pageCounts['candidate']+$pageCounts['review']+$pageCounts['no_candidate'])?> need attention · <?=number_format($pageCounts['terminal'])?> no reassignment needed. These are page counts, not a full-database eligibility audit.</div>
        <div class="table-responsive">
            <table class="table table-hover aw-table mb-0">
                <thead class="table-light">
                    <tr>
                        <th>Reference</th>
                        <th>Reg Date</th>
                        <th>Department & Category</th>
                        <th>Ward / Zone</th>
                        <th>Current Officer</th>
                        <th>Assignment review &amp; next step</th>
                        <th>Status</th>
                        <th>Action</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($complaintsList)): ?>
                        <tr>
                            <td colspan="8" class="text-center py-4 text-muted">No complaints match the selected filter.</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($complaintsList as $row):  $assessment=$pageAssessments[(int)$row['id']]; [$reviewLabel,$reviewColor,$nextStep]=allocation_review_presentation($assessment['state']); ?>
                            <tr>
                                <td>
                                    <span class="fw-bold text-primary"><?php echo e($row['reference_no']); ?></span>
                                    <div class="small text-muted">ID: #<?php echo $row['id']; ?></div>
                                </td>
                                <td>
                                    <div class="small text-dark"><?php echo date('d-m-Y', strtotime($row['created_at'])); ?></div>
                                    <div class="small text-muted"><?php echo date('H:i', strtotime($row['created_at'])); ?></div>
                                    <div class="small text-muted"><?= max(0,(int)floor((time()-strtotime($row['created_at']))/86400)) ?> days since registration</div>
                                    <?php if (!empty($row['due_at']) && strtotime($row['due_at'])<time() && !in_array($row['status'],['Closed','Resolved','Rejected'],true)): ?><div class="small text-danger"><?= (int)floor((time()-strtotime($row['due_at']))/86400) ?> days overdue</div><?php endif; ?>
                                </td>
                                <td>
                                    <div class="fw-semibold text-dark"><?php echo e($row['department_name'] ?? 'N/A'); ?></div>
                                    <div class="small text-muted"><?php echo e($row['category_name'] ?? 'N/A'); ?></div>
                                </td>
                                <td>
                                    <span class="badge bg-light text-dark border"><?php echo e($row['ward_no'] ?? 'N/A'); ?></span>
                                    <?php if ($row['zone_id']): ?>
                                        <span class="badge bg-light text-dark border"><?php echo e($row['zone_no'] ?? 'N/A'); ?></span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($row['assigned_officer_id']): ?>
                                        <div class="fw-semibold text-dark">
                                            <?php echo e($row['current_officer_name'] ?: 'Officer #' . $row['assigned_officer_id']); ?>
                                        </div>
                                        <div class="small">
                                            <?php if ($row['current_officer_active']): ?>
                                                <span class="badge bg-success-subtle text-success">Active Officer</span>
                                            <?php else: ?>
                                                <span class="badge bg-danger-subtle text-danger"><?= $row['current_officer_active']===null?'Missing officer record':'Inactive profile' ?></span>
                                            <?php endif; ?>
                                            <span class="text-muted ms-1"><?php echo e($row['current_officer_designation'] ?? ''); ?></span>
                                        </div>
                                    <?php else: ?>
                                        <span class="badge bg-warning-subtle text-warning"><i class="bi bi-exclamation-triangle me-1"></i>Unassigned</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <span class="badge text-bg-<?=e($reviewColor)?>"><?=e($reviewLabel)?></span>
                                    <div class="small fw-semibold mt-1">Level <?= (int)$assessment['stage'] ?: 'not verified' ?></div>
                                    <div class="small"><?=e($nextStep)?></div>
                                    <?php if($assessment['plan']): $oq=$pdo->prepare('SELECT officer_name FROM officers WHERE id=?');$oq->execute([(int)$assessment['plan']['proposed_officer_id']]); ?>
                                      <div class="small fw-semibold mt-1">Suggested: <?=e($oq->fetchColumn()?:'Officer #'.$assessment['plan']['proposed_officer_id'])?></div>
                                    <?php endif; ?>
                                    <details class="aw-technical"><summary>Why? / Technical details</summary>
                                      <div><?=e($assessment['reason'])?></div>
                                      <?php if ($row['proposed_officer_id']): ?><div>Stored plan: <?=e($row['proposed_officer_name']?:'Officer #'.$row['proposed_officer_id'])?> (<?=e($row['plan_status'])?>). Historical record, not a current recommendation.</div><?php endif; ?>
                                      <?php if ($row['evidence_source']): ?><div><?=e($row['evidence_source'])?>: <?=e($row['reassignment_reason'])?></div><?php endif; ?>
                                    </details>
                                </td>
                                <td>
                                    <span class="badge bg-<?php echo status_badge_class($row['status']); ?>"><?php echo e(complaint_display_status($pdo,$row)); ?></span>
                                </td>
                                <td>
                                    <a href="complaint-view.php?id=<?php echo $row['id']; ?>" class="btn btn-outline-primary btn-sm" target="_blank">
                                        <i class="bi bi-eye"></i> Open complaint
                                    </a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <!-- Pagination -->
        <?php if ($totalPages > 1): ?>
            <div class="card-footer bg-white py-3">
                <nav aria-label="Page navigation">
                    <ul class="pagination pagination-sm justify-content-center mb-0">
                        <li class="page-item <?php echo $page <= 1 ? 'disabled' : ''; ?>">
                            <a class="page-link" href="?<?php echo e(http_build_query(array_merge($_GET, ['page' => max(1, $page - 1)]))); ?>">Previous</a>
                        </li>
                        <li class="page-item active"><span class="page-link"><?php echo $page; ?></span></li>
                        <li class="page-item <?php echo $page >= $totalPages ? 'disabled' : ''; ?>">
                            <a class="page-link" href="?<?php echo e(http_build_query(array_merge($_GET, ['page' => min($totalPages, $page + 1)]))); ?>">Next</a>
                        </li>
                    </ul>
                </nav>
            </div>
        <?php endif; ?>
    </div>
    <?php endif; ?>
</div>

<?php include __DIR__ . '/../includes/employee-footer.php'; ?>
