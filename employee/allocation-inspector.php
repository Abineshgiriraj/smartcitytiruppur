<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/escalation-quality.php';

// Read-only allocation inspector. Only admins authorized to inspect master data.
$user = require_roles(['Super Admin', 'Admin']);
require_permission('masters.view');
$pageTitle = 'Test Complaint Allocation';
require_once __DIR__ . '/../includes/pdf-escalation-policy.php';
require_once __DIR__ . '/../includes/allocation-workspace.php';

$categoryId = max(0, (int)($_GET['category_id'] ?? 0));
$wardId = max(0, (int)($_GET['ward_id'] ?? 0));
$search = trim((string)($_GET['q'] ?? ''));
$search = substr($search, 0, 100);

$pdo = db();
$totals = $pdo->query(
    "SELECT
        (SELECT COUNT(*) FROM officers WHERE is_active=1) AS officers,
        (SELECT COUNT(*) FROM officers WHERE is_active=1 AND TRIM(COALESCE(officer_name,''))='') AS unnamed_officers,
        (SELECT COUNT(*) FROM officers o JOIN users u ON u.id=o.user_id WHERE o.is_active=1 AND u.is_active=1 AND u.role IN ('Officer','Field Officer')) AS linked_officers,
        (SELECT COUNT(*) FROM officer_ward_map m JOIN officers o ON o.id=m.officer_id JOIN wards w ON w.id=m.ward_id JOIN zones z ON z.id=w.zone_id WHERE o.is_active=1 AND w.is_active=1 AND z.is_active=1) AS ward_mappings,
        (SELECT COUNT(*) FROM department_allocations WHERE is_active=1) AS allocation_rules,
        (SELECT COUNT(*) FROM escalation_officer_levels WHERE is_active=1) AS stage_rules,
        (SELECT COUNT(*) FROM escalation_officer_levels el JOIN officers o ON o.id=el.officer_id
            WHERE el.is_active=1 AND o.is_active=0) AS stage_inactive_officers"
)->fetch();

$categories = $pdo->query(
    'SELECT cc.id,cc.category_name,d.department_name
     FROM complaint_categories cc
     JOIN departments d ON d.id=cc.department_id
     WHERE cc.is_active=1 AND d.is_active=1
     ORDER BY d.department_name,cc.category_name'
)->fetchAll();
$wards = $pdo->query(
    'SELECT w.id,w.ward_no,z.zone_no FROM wards w
     JOIN zones z ON z.id=w.zone_id
     WHERE w.is_active=1 AND z.is_active=1
     ORDER BY z.zone_no,w.ward_no'
)->fetchAll();

$selectedCategory = null;
$selectedWard = null;
$stageRules = [];
$directRules = [];
$preview = null;
$previewSteps = [];
$warning = '';
if ($categoryId > 0) {
    $s = $pdo->prepare(
        'SELECT cc.id,cc.category_name,cc.department_id,d.department_name,cc.sla_days
         FROM complaint_categories cc
         JOIN departments d ON d.id=cc.department_id
         WHERE cc.id=? AND cc.is_active=1 AND d.is_active=1 LIMIT 1'
    );
    $s->execute([$categoryId]);
    $selectedCategory = $s->fetch() ?: null;
    if (!$selectedCategory) $warning = 'The requested category is missing or inactive.';

    if ($selectedCategory) {
        $s = $pdo->prepare(
            'SELECT el.id,el.level_no,el.designation AS configured_title,el.escalation_period_days,
                    o.id AS officer_id,o.officer_name,o.designation AS actual_title,
                    o.is_active AS officer_active,
                    EXISTS(SELECT 1 FROM officer_department_map m WHERE m.officer_id=o.id AND m.department_id=?) AS department_match,
                    EXISTS(SELECT 1 FROM officer_category_map m WHERE m.officer_id=o.id AND m.category_id=?) AS category_match
             FROM escalation_officer_levels el
             JOIN officers o ON o.id=el.officer_id
             WHERE el.category_id=? AND el.is_active=1
             ORDER BY el.level_no'
        );
        $s->execute([(int)$selectedCategory['department_id'],$categoryId,$categoryId]);
        $stageRules = $s->fetchAll();
    }
}
if ($wardId > 0) {
    $s = $pdo->prepare(
        'SELECT w.id,w.ward_no,w.zone_id,z.zone_no FROM wards w
         JOIN zones z ON z.id=w.zone_id
         WHERE w.id=? AND w.is_active=1 AND z.is_active=1 LIMIT 1'
    );
    $s->execute([$wardId]);
    $selectedWard = $s->fetch() ?: null;
    if (!$selectedWard) $warning = 'The requested ward is missing or inactive.';
}

if ($selectedCategory && $selectedWard) {
    $dept = (int)$selectedCategory['department_id'];
    $zone = (int)$selectedWard['zone_id'];

    $s = $pdo->prepare(
        'SELECT da.id,da.stage_no,da.officer_id,da.escalation_days,
                da.is_active,o.officer_name,o.designation,o.is_active AS officer_active,
                EXISTS(SELECT 1 FROM officer_department_map dm WHERE dm.officer_id=o.id AND dm.department_id=?) AS dept_match,
                EXISTS(SELECT 1 FROM officer_category_map cm WHERE cm.officer_id=o.id AND cm.category_id=?) AS category_match,
                EXISTS(SELECT 1 FROM officer_ward_map wm WHERE wm.officer_id=o.id AND wm.ward_id=?) AS ward_match
         FROM department_allocations da
         JOIN officers o ON o.id=da.officer_id
         WHERE da.department_id=? AND da.category_id=? AND da.zone_id=? AND da.ward_id=?
         ORDER BY da.stage_no'
    );
    $s->execute([$dept,$categoryId,$wardId,$dept,$categoryId,$zone,$wardId]);
    $directRules = $s->fetchAll();

    try { $preview=allocation_preview_initial($pdo,$dept,$categoryId,$zone,$wardId); }
    catch(Throwable $error) { log_message('Allocation preview failed: '.$error->getMessage());$warning='The current routing configuration could not be checked. No records were changed.'; }
}

$officerRows = [];
if (mb_strlen($search) >= 2 || ctype_digit($search)) {
    $like='%' . $search . '%';
    $s = $pdo->prepare(
        'SELECT o.id,o.officer_name,o.designation,o.is_active,u.full_name AS employee_account,
          (SELECT COUNT(*) FROM officer_department_map m WHERE m.officer_id=o.id) AS depts,
          (SELECT COUNT(*) FROM officer_category_map m WHERE m.officer_id=o.id) AS categories,
          (SELECT COUNT(*) FROM officer_ward_map m WHERE m.officer_id=o.id) AS wards,
          (SELECT COUNT(*) FROM escalation_officer_levels el WHERE el.officer_id=o.id AND el.is_active=1) AS stages
         FROM officers o LEFT JOIN users u ON u.id=o.user_id
         WHERE o.is_active=1 AND (o.officer_name LIKE ? OR CAST(o.id AS CHAR) = ?)
         ORDER BY o.officer_name,o.id LIMIT 60'
    );
    $s->execute([$like,$search]);
    $officerRows = $s->fetchAll();
}
include __DIR__ . '/../includes/employee-header.php';
?>
<?php allocation_workspace_nav($user,'test'); ?>
<h2 class="h5 fw-bold">Test complaint allocation</h2>
<div class="aw-help mb-3"><strong>Preview only:</strong> Choose a category and ward to check which officer a new complaint may reach. No complaint, mapping or escalation record is created. The preview uses the current routing checks; actual assignment revalidates at registration.</div>
<details class="card content-card p-3 mb-3"><summary class="fw-semibold">Technical officer and mapping statistics</summary>
<div class="row g-3 mb-4">
  <?php foreach ([
      ['Active officers','officers','bi-people'],
      ['Unnamed active officers','unnamed_officers','bi-exclamation-triangle'],
      ['Active officers with eligible login','linked_officers','bi-person-check'],
      ['Active officer ward mappings','ward_mappings','bi-geo-alt'],
      ['Active Exact Rules','allocation_rules','bi-diagram-2'],
      ['Active legacy rules with inactive officer','stage_inactive_officers','bi-person-x'],
  ] as [$title,$key,$symbol]): ?>
  <div class="col-6 col-xl-2">
    <div class="card content-card p-3 h-100">
      <div class="text-muted small mb-1"><i class="bi <?php echo e($symbol); ?> me-1"></i><?php echo e($title); ?></div>
      <h3 class="fw-bold mb-0"><?php echo number_format((int)($totals[$key] ?? 0)); ?></h3>
    </div>
  </div>
  <?php endforeach; ?>
</div>
</details>
<div class="card content-card p-4 mb-3">
  <h2 class="admin-panel-heading mb-2">Choose complaint type and location</h2>
  <p class="text-muted small">Choose a category and ward. The department and zone are derived from these authoritative master records.</p>
  <form method="get" class="row g-3 align-items-end">
    <div class="col-md-5">
      <label class="form-label">Department / Complaint Category</label>
      <select name="category_id" class="form-select" required>
        <option value="">Select Category</option>
        <?php foreach ($categories as $category): ?>
          <option value="<?php echo (int)$category['id']; ?>"<?php echo $categoryId === (int)$category['id'] ? ' selected' : ''; ?>>
            <?php echo e($category['department_name'] . ' / ' . $category['category_name']); ?>
          </option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="col-md-4">
      <label class="form-label">Zone / Ward</label>
      <select name="ward_id" class="form-select" required>
        <option value="">Select Ward</option>
        <?php foreach ($wards as $ward): ?>
          <option value="<?php echo (int)$ward['id']; ?>"<?php echo $wardId === (int)$ward['id'] ? ' selected' : ''; ?>>
            <?php echo e($ward['zone_no'] . ' / ' . $ward['ward_no']); ?>
          </option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="col-md-3 d-flex gap-2">
      <button class="btn btn-primary" type="submit">Check allocation</button>
      <a class="btn btn-outline-secondary" href="<?php echo e(url('employee/allocation-inspector.php')); ?>">Reset</a>
    </div>
  </form>
</div>
<?php if ($warning !== ''): ?>
  <div class="alert alert-warning"><?php echo e($warning); ?></div>
<?php endif; ?>
<?php if ($preview): ?>
<div class="card content-card p-4 mb-3">
  <h2 class="admin-panel-heading mb-3">Who may receive this complaint?</h2>
  <?php
    [$label,$color]=match($preview['state']){
      'specialist'=>['Eligible Level 1 specialist','success'],
      'intake'=>['Intake officer — specialist review needed','warning'],
      'review'=>['Configuration needs review','warning'],
      default=>['No confirmed assignment','danger'],
    };
  ?>
  <div class="aw-result"><span class="badge text-bg-<?=e($color)?>"><?=e($label)?></span>
  <?php if($preview['officer']): ?><h3 class="h5 mt-2 mb-1"><?=e($preview['officer']['officer_name']??'')?></h3><p class="text-muted mb-2"><?=e($preview['officer']['designation']??'')?></p><?php endif;?>
  <p class="mb-2"><?=e($preview['reason'])?></p>
  <?php if($preview['specialist_reason']):?><p class="small text-muted"><?=e($preview['specialist_reason'])?></p><?php endif;?>
  <?php if($preview['days']!==null):?><p class="mb-2"><strong>Level 1 time to act:</strong> <?=(int)$preview['days']?> days</p><?php endif;?>
  <details class="aw-technical"><summary>How was this result calculated?</summary><p class="mb-1"><?=e($preview['source'])?>. Eligible mapped candidates examined: <?=(int)$preview['candidate_count']?> (exact rules are checked separately).</p></details>
  <?php if($preview['state']!=='specialist' && role_feature_allowed($user,'mapping-readiness')): ?><a class="btn btn-outline-primary btn-sm mt-2" href="<?=e(url('employee/officer-readiness.php?cat_id='.$categoryId))?>">Review escalation and officer mapping</a><?php endif;?>
  </div>
  <h3 class="h6 fw-bold mt-4">Configured escalation levels</h3>
  <p class="small text-muted">These are policy roles and time limits, not a guarantee of future officer assignments or formal policy approval.</p>
  <?php foreach($preview['stages'] as $st): ?>
  <div class="d-flex flex-wrap align-items-center gap-3 border rounded p-2 mb-2"><span class="badge text-bg-primary">Level <?=(int)$st['stage_no']?></span><strong><?=e($st['role_label'])?></strong><span class="ms-auto text-muted"><?=(int)$st['period_days']?> day(s)</span></div>
  <?php endforeach; if(!$preview['stages']):?><p class="text-muted">No usable policy stages found.</p><?php endif;?>
  <details class="aw-technical"><summary>Existing legacy stage rules and exact mappings</summary>
  <div class="table-responsive"><table class="table table-sm"><thead><tr><th>Legacy level</th><th>Configured role</th><th>Officer</th><th>Days</th></tr></thead><tbody>
  <?php foreach($stageRules as $st):?><tr><td><?=(int)$st['level_no']?></td><td><?=e($st['configured_title'])?></td><td><?=e($st['officer_name'])?></td><td><?=(int)$st['escalation_period_days']?></td></tr><?php endforeach;?>
  </tbody></table></div>
  <div class="table-responsive"><table class="table table-sm"><thead><tr><th>Exact level</th><th>Officer</th><th>Days</th><th>Rule active</th></tr></thead><tbody>
  <?php foreach($directRules as $rule):?><tr><td><?=(int)$rule['stage_no']?></td><td><?=e($rule['officer_name'])?></td><td><?=(int)$rule['escalation_days']?></td><td><?= (int)$rule['is_active']?'Yes':'No' ?></td></tr><?php endforeach;?>
  </tbody></table></div></details>
</div>
<?php endif;?>
<details class="card content-card p-4" <?= $search!==''?'open':'' ?>><summary class="fw-bold h6">Advanced: find an officer and inspect mapping counts</summary>
  <p class="text-muted small">Search by officer name (2+ characters) or exact numeric ID to avoid loading all officers at once.</p>
  <form method="get" class="row g-2 mb-3">
    <div class="col-md-6"><input type="search" class="form-control" name="q" value="<?php echo e($search); ?>" placeholder="Officer name or ID..." maxlength="100"></div>
    <div class="col-auto"><button class="btn btn-outline-primary" type="submit">Search Officers</button></div>
  </form>
  <div class="table-responsive">
    <table class="table table-hover align-middle">
      <thead><tr><th>ID</th><th>Officer</th><th>Designation</th><th>Linked User</th><th>Departments</th><th>Categories</th><th>Wards</th><th>Stages</th><th>Active</th></tr></thead>
      <tbody>
        <?php if (!$officerRows): ?><tr><td colspan="9" class="text-muted"><?php echo $search === '' ? 'Search for an active officer to inspect their mapping counts.' : 'No matching officers found.'; ?></td></tr><?php endif; ?>
        <?php foreach ($officerRows as $officer): ?>
          <tr><td><?php echo (int)$officer['id']; ?></td><td class="fw-semibold"><?php echo e($officer['officer_name']); ?></td>
            <td><?php echo e($officer['designation'] ?: '—'); ?></td>
            <td><?php echo e($officer['employee_account'] ?: 'Not linked'); ?></td>
            <td><?php echo (int)$officer['depts']; ?></td><td><?php echo (int)$officer['categories']; ?></td>
            <td><?php echo (int)$officer['wards']; ?></td><td><?php echo (int)$officer['stages']; ?></td>
            <td><?php echo (int)$officer['is_active'] ? 'Yes' : 'No'; ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <p class="text-muted small mb-0">Showing at most 60 matching officers. This tool does not modify assignments, officer mappings or escalation levels.</p>
</details>
<?php include __DIR__ . '/../includes/employee-footer.php'; ?>
