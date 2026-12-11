<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/bootstrap.php';
$user = require_permission('officers.view');
$pageTitle = 'Officer Directory';
$search = trim((string)($_GET['q'] ?? ''));
$search = mb_substr($search, 0, 100);
$params = [];
$where = ['1=1'];
$profileId=max(0,(int)($_GET['profile']??0));
$status=(string)($_GET['status']??($profileId?'all':'active'));
if(!in_array($status,['active','inactive','pending_inactive','all'],true))$status='active';
// A direct profile link may still resolve historical records within the original role scope.
if($status==='all' && !$profileId)$status='active';
$historyCondition="(EXISTS(SELECT 1 FROM complaints hc WHERE hc.assigned_officer_id=o.id)
 OR EXISTS(SELECT 1 FROM complaint_assignments ha WHERE ha.officer_id=o.id)
 OR EXISTS(SELECT 1 FROM complaint_escalations he WHERE he.officer_id=o.id))";
$pendingCondition="EXISTS(SELECT 1 FROM complaints pc WHERE pc.assigned_officer_id=o.id AND pc.is_deleted=0 AND pc.status NOT IN ('Closed','Resolved','Rejected'))";
if($status==='active')$where[]='o.is_active=1';
elseif($status==='inactive'){$where[]='o.is_active=0';$where[]=$historyCondition;}
elseif($status==='pending_inactive'){$where[]='o.is_active=0';$where[]=$pendingCondition;}
$page=max(1,(int)($_GET['page']??1));$perPage=50;
if($profileId){$where[]='o.id=?';$params[]=$profileId;}
if ($search !== '') {
    $where[] = '(o.officer_name LIKE ? OR o.designation LIKE ? OR CAST(o.id AS CHAR) = ?)';
    $params = array_merge($params,['%' . $search . '%', '%' . $search . '%',$search]);
}
if ($user['role'] === 'Department Head') {
    $where[] = 'EXISTS (SELECT 1 FROM officer_department_map m WHERE m.officer_id=o.id AND m.department_id=?)';
    $params[] = (int)($user['department_id'] ?? 0);
} elseif ($user['role'] === 'Zone Officer') {
    $where[] = 'EXISTS (SELECT 1 FROM officer_ward_map m JOIN wards w ON w.id=m.ward_id AND w.is_active=1 WHERE m.officer_id=o.id AND w.zone_id=?)';
    $params[] = (int)($user['zone_id'] ?? 0);
} elseif ($user['role'] === 'Ward Officer') {
    $where[] = 'EXISTS (SELECT 1 FROM officer_ward_map m JOIN wards w ON w.id=m.ward_id AND w.is_active=1 WHERE m.officer_id=o.id AND w.id=?)';
    $params[] = (int)($user['ward_id'] ?? 0);
}
$count=db()->prepare('SELECT COUNT(*) FROM officers o WHERE '.implode(' AND ',$where));$count->execute($params);$total=(int)$count->fetchColumn();$pages=max(1,(int)ceil($total/$perPage));$page=min($page,$pages);$offset=($page-1)*$perPage;
$global=in_array($user['role'],['Super Admin','Admin','Commissioner'],true);
$statement = db()->prepare(
    'SELECT o.id,o.officer_name,o.designation,o.is_active,
      (SELECT COUNT(*) FROM officer_department_map m WHERE m.officer_id=o.id) AS departments,
      (SELECT COUNT(*) FROM officer_category_map m WHERE m.officer_id=o.id) AS categories,
      (SELECT COUNT(*) FROM officer_ward_map m WHERE m.officer_id=o.id) AS wards,
      EXISTS(SELECT 1 FROM users u WHERE u.id=o.user_id AND u.is_active=1 AND u.role IN (\'Officer\',\'Field Officer\')) AS login_ready,
      (SELECT COUNT(*) FROM complaints c WHERE c.assigned_officer_id=o.id AND c.is_deleted=0 AND c.status NOT IN (\'Closed\',\'Resolved\',\'Rejected\')) AS pending
     FROM officers o WHERE ' . implode(' AND ', $where) . ' ORDER BY o.officer_name,o.id LIMIT '.$perPage.' OFFSET '.$offset
);
$statement->execute($params);
$officers = $statement->fetchAll();
$profile=$profileId?($officers[0]??null):null;
$profileMaps=[];
if($profile && $global){
    foreach([
      'Departments'=>'SELECT d.department_name label,d.is_active FROM officer_department_map m JOIN departments d ON d.id=m.department_id WHERE m.officer_id=? ORDER BY d.department_name',
      'Complaint categories'=>'SELECT CONCAT(d.department_name," / ",c.category_name) label,c.is_active FROM officer_category_map m JOIN complaint_categories c ON c.id=m.category_id JOIN departments d ON d.id=c.department_id WHERE m.officer_id=? ORDER BY d.department_name,c.category_name',
      'Service areas'=>'SELECT CONCAT(z.zone_no," / ",w.ward_no) label,(w.is_active AND z.is_active) is_active FROM officer_ward_map m JOIN wards w ON w.id=m.ward_id JOIN zones z ON z.id=w.zone_id WHERE m.officer_id=? ORDER BY z.zone_no,w.ward_no',
    ] as $name=>$sql){$p=db()->prepare($sql);$p->execute([$profileId]);$profileMaps[$name]=$p->fetchAll(PDO::FETCH_ASSOC);}
}
$summary=null;
if($global){$summary=db()->query("SELECT COUNT(*) total,SUM(is_active=1) active,SUM(is_active=0) inactive,
    SUM(is_active=0 AND {$historyCondition}) historical_with_complaints,
    SUM(is_active=0 AND {$pendingCondition}) inactive_pending,
    SUM(is_active=1 AND NOT EXISTS(SELECT 1 FROM users u WHERE u.id=o.user_id AND u.is_active=1 AND u.role IN ('Officer','Field Officer'))) login_issues,
    SUM(is_active=1 AND (TRIM(COALESCE(o.designation,''))='' OR NOT EXISTS(SELECT 1 FROM officer_department_map m WHERE m.officer_id=o.id))) setup_issues
    FROM officers o")->fetch(PDO::FETCH_ASSOC);}
include __DIR__ . '/../includes/employee-header.php';
?>
<?php require_once __DIR__.'/../includes/administration-workspace.php'; administration_workspace($user,'officers',$status==='inactive'?'officers.php?status=inactive':($status==='pending_inactive'?'officers.php?status=pending_inactive':'officers.php'),'Find and manage officers','Search active employees first. Open a profile to see actual responsibilities, complaint workload and login status.'); ?>

<?php if($summary):?>
<div class="row g-2 mb-3">
<?php foreach([['Active officers','active'],['Inactive with complaint history','historical_with_complaints'],['Active without eligible login','login_issues'],['Active missing title or department','setup_issues']] as [$label,$key]):?>
<div class="col-6 col-xl-3"><div class="adw-kpi"><span class="small"><?=e($label)?></span><strong><?=number_format((int)$summary[$key])?></strong></div></div>
<?php endforeach;?>
</div><p class="small text-muted">Inactive officers with current pending work: <a href="<?=e(url('employee/officers.php?status=pending_inactive'))?>"><?=number_format((int)$summary['inactive_pending'])?></a>. Other inactive profiles are retained in the database but excluded from this working directory.</p><?php endif;?>
<?php if($profileId):?>
<div class="card content-card p-3 mb-3 adw-profile">
<a href="<?=e(url('employee/officers.php'))?>" class="small mb-2">← Back to directory</a>
<?php if(!$profile):?><p class="mb-0">Officer not found within your permitted scope.</p>
<?php else:?><h2 class="h5 fw-bold"><?=e($profile['officer_name']?:'Name not recorded')?> <small class="text-muted">#<?=$profileId?></small></h2>
<p class="text-muted"><?=e($profile['designation']?:'Designation not recorded')?> · <?=$profile['is_active']?'Active':'Historical / inactive'?></p>
<?php if($global):?>
<div class="row g-2 mb-3"><div class="col-md-6"><div class="adw-kpi">Pending complaints<strong><?=number_format((int)$profile['pending'])?></strong></div></div><div class="col-md-6"><div class="adw-kpi">Linked login<strong class="fs-5"><?=$profile['login_ready']?'Active officer account':'Needs login review'?></strong></div></div></div>
<?php foreach($profileMaps as $name=>$rows):?><details class="border rounded p-2 mb-2" open><summary class="fw-semibold"><?=e($name)?> (<?=count($rows)?>)</summary>
<?php if(!$rows):?><p class="small text-muted mb-0">No responsibility recorded.</p><?php else:?><ul class="small mt-2"><?php foreach($rows as $row):?><li><?=e($row['label'])?><?= $row['is_active']?'':' — inactive master record' ?></li><?php endforeach;?></ul><?php endif;?></details><?php endforeach;?>
<div class="d-flex gap-2 flex-wrap mt-3"><?php
if((int)$profile['is_active']===1) administration_task_link($user,'masters.php?section=mappings&officer_id='.$profileId,'officer-mapping','Manage responsibilities');
if((int)$profile['is_active']===1 || (int)$profile['pending']>0) administration_task_link($user,'officer-transfer.php?source='.$profileId,'officer-transfer','Review handover');
administration_task_link($user,'users.php?user_search='.rawurlencode((string)$profile['officer_name']),'users','Find login account');
if((int)$profile['is_active']===1) administration_task_link($user,'master-control.php?tab=designations&q='.$profileId,'advanced-masters','Review designation');
?></div>
<p class="small text-muted mt-2 mb-0">Recorded responsibilities and login status do not establish official escalation authorization. Use Allocation & Review to test specific routing.</p>
<?php endif;endif;?>
</div>
<?php endif;?>
<div class="card content-card p-4">
  <form method="get" class="row g-2 mb-4">
    <div class="col-lg-6"><label for="officerSearch" class="form-label">Find officer</label><input class="form-control" id="officerSearch" name="q" value="<?php echo e($search); ?>" placeholder="Search by name, designation or ID"></div>
    <div class="col-md-3"><label for="status" class="form-label">Officer status</label><select name="status" id="status" class="form-select"><?php foreach(['active'=>'Active officers','inactive'=>'Inactive with complaint history','pending_inactive'=>'Inactive with pending complaints'] as $k=>$label):?><option value="<?=$k?>" <?=($status===$k?'selected':'' )?>><?=e($label)?></option><?php endforeach;?></select></div>
    <div class="col-auto align-self-end"><button class="btn btn-primary" type="submit"><i class="bi bi-search me-1"></i> Search</button></div>
    <div class="col-auto align-self-end"><a class="btn btn-outline-secondary" href="<?php echo e(url('employee/officers.php')); ?>">Clear</a></div>
  </form>
  <div class="table-responsive">
  <table class="table table-hover align-middle mb-0"><thead><tr><th>ID</th><th>Officer</th><th>Designation</th><th>Departments</th><th>Categories</th><th>Wards</th><?php if($global):?><th>Pending</th><th>Officer login</th><?php endif;?><th>Status</th><?php if(in_array($user['role'],['Super Admin','Admin'],true)&&role_feature_allowed($user,'officer-transfer')&&can_access_permission($user,'masters.manage')&&can_access_permission($user,'complaints.update')):?><th>Action</th><?php endif;?></tr></thead><tbody>
  <?php if (!$officers): ?><tr><td colspan="10" class="admin-empty">No matching officers.</td></tr><?php endif; ?>
  <?php foreach ($officers as $row): ?><tr>
    <td><?php echo (int)$row['id']; ?></td><td class="fw-semibold"><a href="<?=e(url('employee/officers.php?profile='.(int)$row['id']))?>"><?php echo e(trim((string)$row['officer_name'])?:('Name not recorded (#'.$row['id'].')')); ?></a></td>
    <td><?php echo $row['designation'] ? e($row['designation']) : '<span class="text-warning">Not recorded</span>'; ?></td>
    <td><?php echo (int)$row['departments']; ?></td><td><?php echo (int)$row['categories']; ?></td><td><?php echo (int)$row['wards']; ?></td>
    <?php if($global):?><td><?=(int)$row['pending']?></td><td><?=($row['login_ready']?'Active':'Check login')?></td><?php endif;?>
    <td><span class="badge <?php echo (int)$row['is_active'] === 1 ? 'text-bg-success' : 'text-bg-secondary'; ?>"><?php echo (int)$row['is_active'] === 1 ? 'Active' : 'Inactive'; ?></span><?php if($global && !(int)$row['is_active'] && (int)$row['pending']>0):?><div class="small text-danger">Pending work — review transfer</div><?php endif;?></td>
    <?php if(in_array($user['role'],['Super Admin','Admin'],true)&&role_feature_allowed($user,'officer-transfer')&&can_access_permission($user,'masters.manage')&&can_access_permission($user,'complaints.update')):?><td><?php if((int)$row['is_active']===1 || (int)$row['pending']>0):?><a class="btn btn-sm btn-outline-primary" href="<?=e(url('employee/officer-transfer.php?source='.(int)$row['id']))?>">Transfer</a><?php else: ?><span class="text-muted small">Historical only</span><?php endif;?></td><?php endif;?>
  </tr><?php endforeach; ?>
  </tbody></table>
  </div><p class="text-muted small mb-0 mt-3">Showing <?=($total?$offset+1:0)?>–<?=min($offset+$perPage,$total)?> of <?=$total?> records. Historical records are retained.</p>
  <div class="d-flex gap-2 align-items-center mt-3"><?php if($page>1):?><a class="btn btn-sm btn-outline-primary" href="?<?=e(http_build_query(['q'=>$search,'status'=>$status,'page'=>$page-1]))?>">Previous</a><?php endif;?><span>Page <?=$page?> of <?=$pages?></span><?php if($page<$pages):?><a class="btn btn-sm btn-outline-primary" href="?<?=e(http_build_query(['q'=>$search,'status'=>$status,'page'=>$page+1]))?>">Next</a><?php endif;?></div>
</div>
<?php include __DIR__ . '/../includes/employee-footer.php'; ?>
