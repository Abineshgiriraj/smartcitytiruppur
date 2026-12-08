<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/bootstrap.php';
$user = require_permission('officers.view');
$pageTitle = 'Officer Directory';
$search = trim((string)($_GET['q'] ?? ''));
$search = mb_substr($search, 0, 100);
$params = [];
$where = ['1=1'];
$status=(string)($_GET['status']??'active');
if(!in_array($status,['active','inactive','all'],true))$status='active';
if($status!=='all')$where[]='o.is_active='.($status==='active'?'1':'0');
$page=max(1,(int)($_GET['page']??1));$perPage=50;
if ($search !== '') {
    $where[] = '(o.officer_name LIKE ? OR o.designation LIKE ? OR CAST(o.id AS CHAR) = ?)';
    $params = ['%' . $search . '%', '%' . $search . '%',$search];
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
include __DIR__ . '/../includes/employee-header.php';
?>
<div class="admin-heading">
 <div><span class="admin-eyebrow">Organization</span><h1 class="fw-bold mb-1">Officer Directory</h1><p>Current officer master records and assignment coverage from Smart City Tiruppur.</p></div>
 <?php if (in_array($user['role'],['Super Admin','Admin'],true)): ?>
 <a class="btn btn-primary" href="<?php echo e(url('employee/masters.php?section=officers')); ?>"><i class="bi bi-person-plus me-1"></i> Manage Officers</a>
 <?php endif; ?>
</div>
<div class="alert alert-info border-0"><i class="bi bi-info-circle me-2"></i>Officer designations may be blank. Escalation roles must be verified separately before automatic escalation is enabled.</div>
<div class="card content-card p-4">
  <form method="get" class="row g-2 mb-4">
    <div class="col-lg-6"><label for="officerSearch" class="form-label">Find officer</label><input class="form-control" id="officerSearch" name="q" value="<?php echo e($search); ?>" placeholder="Search by name, designation or ID"></div>
    <div class="col-md-3"><label for="status" class="form-label">Officer status</label><select name="status" id="status" class="form-select"><?php foreach(['active'=>'Active','inactive'=>'Inactive / historical','all'=>'All records'] as $k=>$label):?><option value="<?=$k?>" <?=($status===$k?'selected':'' )?>><?=e($label)?></option><?php endforeach;?></select></div>
    <div class="col-auto align-self-end"><button class="btn btn-primary" type="submit"><i class="bi bi-search me-1"></i> Search</button></div>
    <div class="col-auto align-self-end"><a class="btn btn-outline-secondary" href="<?php echo e(url('employee/officers.php')); ?>">Clear</a></div>
  </form>
  <div class="table-responsive">
  <table class="table table-hover align-middle mb-0"><thead><tr><th>ID</th><th>Officer</th><th>Designation</th><th>Departments</th><th>Categories</th><th>Wards</th><?php if($global):?><th>Pending</th><th>Officer login</th><?php endif;?><th>Status</th><?php if(in_array($user['role'],['Super Admin','Admin'],true)&&role_feature_allowed($user,'officer-transfer')&&can_access_permission($user,'masters.manage')&&can_access_permission($user,'complaints.update')):?><th>Action</th><?php endif;?></tr></thead><tbody>
  <?php if (!$officers): ?><tr><td colspan="10" class="admin-empty">No matching officers.</td></tr><?php endif; ?>
  <?php foreach ($officers as $row): ?><tr>
    <td><?php echo (int)$row['id']; ?></td><td class="fw-semibold"><?php echo e(trim((string)$row['officer_name'])?:('Name not recorded (#'.$row['id'].')')); ?></td>
    <td><?php echo $row['designation'] ? e($row['designation']) : '<span class="text-warning">Not recorded</span>'; ?></td>
    <td><?php echo (int)$row['departments']; ?></td><td><?php echo (int)$row['categories']; ?></td><td><?php echo (int)$row['wards']; ?></td>
    <?php if($global):?><td><?=(int)$row['pending']?></td><td><?=($row['login_ready']?'Active':'Check login')?></td><?php endif;?>
    <td><span class="badge <?php echo (int)$row['is_active'] === 1 ? 'text-bg-success' : 'text-bg-secondary'; ?>"><?php echo (int)$row['is_active'] === 1 ? 'Active' : 'Inactive'; ?></span></td>
    <?php if(in_array($user['role'],['Super Admin','Admin'],true)&&role_feature_allowed($user,'officer-transfer')&&can_access_permission($user,'masters.manage')&&can_access_permission($user,'complaints.update')):?><td><a class="btn btn-sm btn-outline-primary" href="<?=e(url('employee/officer-transfer.php?source='.(int)$row['id']))?>">Transfer</a></td><?php endif;?>
  </tr><?php endforeach; ?>
  </tbody></table>
  </div><p class="text-muted small mb-0 mt-3">Showing <?=($total?$offset+1:0)?>–<?=min($offset+$perPage,$total)?> of <?=$total?> records. Historical records are retained.</p>
  <div class="d-flex gap-2 align-items-center mt-3"><?php if($page>1):?><a class="btn btn-sm btn-outline-primary" href="?<?=e(http_build_query(['q'=>$search,'status'=>$status,'page'=>$page-1]))?>">Previous</a><?php endif;?><span>Page <?=$page?> of <?=$pages?></span><?php if($page<$pages):?><a class="btn btn-sm btn-outline-primary" href="?<?=e(http_build_query(['q'=>$search,'status'=>$status,'page'=>$page+1]))?>">Next</a><?php endif;?></div>
</div>
<?php include __DIR__ . '/../includes/employee-footer.php'; ?>
