<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/bootstrap.php';

// Hard role gate before querying, rendering or exporting any staff data.
require_roles(['Super Admin']);
header('Cache-Control: private, no-store, max-age=0');
$pageTitle = 'Staff Activity & Performance';
$pdo = db();
$read = static fn(string $key): string => is_string($_GET[$key] ?? null) ? trim($_GET[$key]) : '';
$today = new DateTimeImmutable('today');
$date = static function (string $value, DateTimeImmutable $fallback): DateTimeImmutable {
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    return $parsed && $parsed->format('Y-m-d') === $value ? $parsed : $fallback;
};
$from = $date($read('from'), $today);
$to = $date($read('to'), $today);
$filterError = '';
if ($from > $to || $from->diff($to)->days > 365) {
    $filterError = 'Choose a valid date range of at most 366 days.';
    $from = $to = $today;
}
$start = $from->format('Y-m-d');
$end = $to->format('Y-m-d');
$endExclusive = $to->modify('+1 day')->format('Y-m-d');
$roles = ['Super Admin','Admin','Call Centre'];
$role = $read('role');
if (!in_array($role, $roles, true)) $role = '';
$staffId = ctype_digit($read('staff')) ? (int)$read('staff') : 0;
$source = $read('source');
$pdo->exec("SET SESSION time_zone = '+05:30'");
$ready = true;
try {
    $pdo->query('SELECT complaint_id FROM complaint_registration_activity LIMIT 0');
} catch (PDOException $exception) {
    if ((string)$exception->getCode() !== '42S02') throw $exception;
    $ready = false;
}
if (!$ready) {
    include __DIR__ . '/../includes/employee-header.php';
    echo '<div class="alert alert-warning">Registration tracking is not installed. Run database/staff_registration_activity.sql on the correct database before deploying the updated registration form.</div>';
    include __DIR__ . '/../includes/employee-footer.php';
    exit;
}
$staffOptions = $pdo->query("SELECT id AS staff_id, full_name AS staff_name, role AS staff_role, is_active FROM users
    WHERE role IN ('Super Admin','Admin','Call Centre') ORDER BY full_name,id")->fetchAll(PDO::FETCH_ASSOC);
$knownStaff = [];
foreach ($staffOptions as $s) $knownStaff[(int)$s['staff_id']] = $s;
$historicalStaff = $pdo->query("SELECT registered_by_user_id AS staff_id, MAX(registered_by_name) AS staff_name,
    MAX(registered_by_role) AS staff_role FROM complaint_registration_activity WHERE registration_channel='Staff'
    AND registered_by_user_id IS NOT NULL GROUP BY registered_by_user_id")->fetchAll(PDO::FETCH_ASSOC);
foreach ($historicalStaff as $s) if (!isset($knownStaff[(int)$s['staff_id']])) $knownStaff[(int)$s['staff_id']] = $s + ['is_active'=>0];
if ($staffId && !isset($knownStaff[$staffId])) $staffId=0;
$sources = $pdo->query("SELECT DISTINCT submission_source FROM complaint_registration_activity
    WHERE registration_channel='Staff' ORDER BY submission_source")->fetchAll(PDO::FETCH_COLUMN);
if (!in_array($source, $sources, true)) $source='';
$where = ["a.registration_channel='Staff'", "a.registered_by_role IN ('Super Admin','Admin','Call Centre')",
    'a.registered_at >= ?', 'a.registered_at < ?', 'c.is_deleted=0'];
$params = [$start, $endExclusive];
if ($role !== '') { $where[]='a.registered_by_role=?'; $params[]=$role; }
if ($staffId) { $where[]='a.registered_by_user_id=?'; $params[]=$staffId; }
if ($source !== '') { $where[]='a.submission_source=?'; $params[]=$source; }
$base = ' FROM complaint_registration_activity a JOIN complaints c ON c.id=a.complaint_id WHERE '.implode(' AND ', $where);
$query = static function (string $sql, array $args) use ($pdo): PDOStatement {
    $stmt=$pdo->prepare($sql); $stmt->execute($args); return $stmt;
};
$link = static function(array $changes=[]) use ($start,$end,$role,$staffId,$source): string {
    $args=array_replace(['from'=>$start,'to'=>$end,'role'=>$role,'staff'=>$staffId ?: '', 'source'=>$source],$changes);
    return url('employee/staff-performance.php?'.http_build_query($args));
};
$detailsSql = "SELECT a.complaint_id,c.reference_no,a.registered_at,a.registered_by_name,a.registered_by_role,a.submission_source,
    d.department_name,cc.category_name,c.ward_id,c.zone_id,o.officer_name,c.status,c.due_at,c.resolved_at,c.closed_at,
    (SELECT ce.level_no FROM complaint_escalations ce WHERE ce.complaint_id=c.id ORDER BY ce.escalated_at DESC,ce.id DESC LIMIT 1) AS escalation_level
    FROM complaint_registration_activity a JOIN complaints c ON c.id=a.complaint_id
    LEFT JOIN departments d ON d.id=c.department_id LEFT JOIN complaint_categories cc ON cc.id=c.category_id
    LEFT JOIN officers o ON o.id=c.assigned_officer_id WHERE ".implode(' AND ', $where)." ORDER BY a.registered_at DESC,a.id DESC";
if ($read('export') === 'csv') {
    if ($filterError !== '') { http_response_code(400); exit($filterError); }
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="staff-registrations-'.$start.'-'.$end.'.csv"');
    $out=fopen('php://output','w'); fwrite($out,"\xEF\xBB\xBF");
    fputcsv($out,['Complaint ID','Reference','Registered at','Staff name','Role','Source','Department','Category','Ward ID','Zone ID','Current officer','Current status','Current deadline','Resolved at','Closed at','Last recorded escalation level']);
    $safe = static function ($v): string {
        $s=(string)$v; return preg_match('/^[\s\x00-\x1F]*[=+\-@]|^[\t\r\n]/u',$s) ? "'".$s : $s;
    };
    $rows=$query($detailsSql,$params);
    while ($row=$rows->fetch(PDO::FETCH_ASSOC)) fputcsv($out,array_map($safe,array_values($row)));
    fclose($out); exit;
}
$kpi=$query("SELECT COUNT(*) AS total, COUNT(DISTINCT a.registered_by_user_id) AS staff_count,
    COALESCE(SUM(a.registered_by_role='Call Centre'),0) AS call_count,
    COALESCE(SUM(a.registered_by_role IN ('Admin','Super Admin')),0) AS admin_count,
    COALESCE(SUM(c.assigned_officer_id IS NOT NULL),0) AS allocated,
    COALESCE(SUM(c.assigned_officer_id IS NULL AND c.status NOT IN ('Closed','Resolved','Rejected')),0) AS awaiting,
    COALESCE(SUM(c.status IN ('Closed','Resolved')),0) AS completed".$base,$params)->fetch(PDO::FETCH_ASSOC);
$staff=$query("SELECT a.registered_by_user_id AS staff_id,a.registered_by_role AS staff_role,
    MAX(a.registered_by_name) AS staff_name,COUNT(*) AS total,
    COALESCE(SUM(c.assigned_officer_id IS NOT NULL),0) AS allocated,
    COALESCE(SUM(c.status IN ('Closed','Resolved')),0) AS completed,MAX(a.registered_at) AS last_registration,
    COUNT(DISTINCT c.category_id) AS categories,COUNT(DISTINCT c.department_id) AS departments"
    .$base." GROUP BY a.registered_by_user_id,a.registered_by_role ORDER BY total DESC,staff_id",$params)->fetchAll(PDO::FETCH_ASSOC);
$seen=[];foreach($staff as $s)$seen[(int)$s['staff_id'].':'.$s['staff_role']]=true;
foreach ($staffOptions as $s) {
    if (!(int)$s['is_active'] || ($staffId && $staffId!==(int)$s['staff_id']) || ($role!=='' && $role!==$s['staff_role'])) continue;
    if (!isset($seen[(int)$s['staff_id'].':'.$s['staff_role']])) $staff[]=$s+['total'=>0,'allocated'=>0,'completed'=>0,'last_registration'=>null,'categories'=>0,'departments'=>0];
}
$bySource=$query('SELECT a.submission_source AS label,COUNT(*) AS total'.$base.' GROUP BY a.submission_source ORDER BY total DESC,label',$params)->fetchAll(PDO::FETCH_ASSOC);
$byStatus=$query('SELECT c.status AS label,COUNT(*) AS total'.$base.' GROUP BY c.status ORDER BY total DESC,label',$params)->fetchAll(PDO::FETCH_ASSOC);
$byCategory=$query("SELECT CONCAT(COALESCE(cc.category_name,'Unknown'),' (#',c.category_id,')') AS label,COUNT(*) AS total
    FROM complaint_registration_activity a JOIN complaints c ON c.id=a.complaint_id LEFT JOIN complaint_categories cc ON cc.id=c.category_id
    WHERE ".implode(' AND ',$where).' GROUP BY c.category_id,cc.category_name ORDER BY total DESC,label LIMIT 10',$params)->fetchAll(PDO::FETCH_ASSOC);
$daily=$query("SELECT DATE(a.registered_at) AS day,COUNT(*) AS total,
    SUM(a.registered_by_role='Call Centre') AS call_count,SUM(a.registered_by_role IN ('Admin','Super Admin')) AS admin_count"
    .$base.' GROUP BY DATE(a.registered_at) ORDER BY day',$params)->fetchAll(PDO::FETCH_ASSOC);
$days=[];foreach($daily as $row)$days[$row['day']]=$row;
$daily=[];for($d=$from;$d<=$to;$d=$d->modify('+1 day')){$key=$d->format('Y-m-d');$daily[]=$days[$key]??['day'=>$key,'total'=>0,'call_count'=>0,'admin_count'=>0];}
$hours=$query('SELECT HOUR(a.registered_at) AS hour,COUNT(*) AS total'.$base.' GROUP BY HOUR(a.registered_at) ORDER BY hour',$params)->fetchAll(PDO::FETCH_ASSOC);
$hourMap=array_fill(0,24,0);foreach($hours as $h)$hourMap[(int)$h['hour']]=(int)$h['total'];
$pageSize=50;$pageCount=max(1,(int)ceil((int)$kpi['total']/$pageSize));$page=min($pageCount,max(1,(int)$read('page')));$offset=($page-1)*$pageSize;
$details=$query($detailsSql." LIMIT {$pageSize} OFFSET {$offset}",$params)->fetchAll(PDO::FETCH_ASSOC);
$activity=$query($detailsSql.' LIMIT 12',$params)->fetchAll(PDO::FETCH_ASSOC);
// Login/logout events are not registrations. Only current staff roles can be classified from this older audit stream.
$loginWhere=["al.action IN ('login','login_otp','logout')","u.role IN ('Super Admin','Admin','Call Centre')",'al.created_at >= ?','al.created_at < ?'];
$loginArgs=[$start,$endExclusive];
if($role!==''){$loginWhere[]='u.role=?';$loginArgs[]=$role;}
if($staffId){$loginWhere[]='u.id=?';$loginArgs[]=$staffId;}
$logins=$source===''?$query('SELECT al.created_at,al.action,u.full_name,u.role FROM audit_logs al JOIN users u ON u.id=al.user_id WHERE '.implode(' AND ',$loginWhere).' ORDER BY al.created_at DESC,al.id DESC LIMIT 12',$loginArgs)->fetchAll(PDO::FETCH_ASSOC):[];
$unknown=(int)$query("SELECT COUNT(*) FROM complaints c LEFT JOIN complaint_registration_activity a ON a.complaint_id=c.id
    WHERE c.is_deleted=0 AND c.created_at>=? AND c.created_at<? AND (a.id IS NULL OR a.registration_channel='Unknown')",[$start,$endExclusive])->fetchColumn();
$renderBars=static function(array $rows,int $denominator):void {
    if (!$rows) { echo '<p class="text-muted small mb-0">No recorded registrations.</p>'; return; }
    foreach ($rows as $row) { $n=(int)$row['total']; $pct=$denominator?100*$n/$denominator:0; ?>
    <div class="mb-3"><div class="d-flex justify-content-between gap-2 small"><span><?=e($row['label'])?></span><strong><?=number_format($n)?></strong></div>
    <div class="progress mt-1" style="height:7px"><div class="progress-bar bg-info" style="width:<?=min(100,$pct)?>%"></div></div></div>
    <?php }
};
include __DIR__ . '/../includes/employee-header.php';
?>
<style>
.sp-card{border:1px solid #e0e9f1;border-radius:16px;background:#fff;box-shadow:0 4px 18px #123b5e09;padding:1.2rem;height:100%}
.sp-hero{background:linear-gradient(120deg,#103653,#17637e);border-radius:16px;color:#fff;padding:1.6rem}
.sp-kpi{font-size:2rem;font-weight:750;color:#123b5e;font-variant-numeric:tabular-nums}
.sp-bars{display:flex;align-items:end;gap:7px;min-height:155px;overflow:auto;padding:8px 0}
.sp-bar{flex:1 0 29px;min-width:29px;text-align:center;font-size:.65rem;color:#62778c}
.sp-track{height:108px;display:flex;flex-direction:column;justify-content:flex-end;border-bottom:1px solid #dce7ee;margin-bottom:5px}
.sp-call{background:#2879c9;border-radius:3px 3px 0 0}.sp-admin{background:#169d91;border-radius:3px 3px 0 0}
</style>
<div class="sp-hero mb-4"><div class="d-flex flex-wrap align-items-center justify-content-between gap-3"><div>
<div class="small text-white-50 mb-1">SUPER ADMIN • COMPLAINT INTAKE MONITORING</div>
<h1 class="h3 fw-bold mb-1">Staff Activity &amp; Performance</h1><p class="mb-0 text-white-50">Track who registers complaints, when, through which channels and their current outcomes.</p>
</div><a class="btn btn-light" href="<?=e($link(['export'=>'csv']))?>"><i class="bi bi-download me-1"></i> Export CSV (Excel)</a></div></div>
<?php if($filterError!==''):?><div class="alert alert-warning"><?=e($filterError)?></div><?php endif;?>
<div class="sp-card mb-4">
<div class="d-flex flex-wrap gap-2 mb-3">
<?php foreach(['Today'=>[$today,$today],'Yesterday'=>[$today->modify('-1 day'),$today->modify('-1 day')],'Last 7 days'=>[$today->modify('-6 days'),$today],'This month'=>[$today->modify('first day of this month'),$today],'Last month'=>[$today->modify('first day of last month'),$today->modify('last day of last month')]] as $label=>$dates):?>
<a class="btn btn-sm btn-outline-primary" href="<?=e($link(['from'=>$dates[0]->format('Y-m-d'),'to'=>$dates[1]->format('Y-m-d')]))?>"><?=e($label)?></a>
<?php endforeach;?>
</div>
<form method="get" class="row g-3 align-items-end">
<div class="col-md-3 col-xl-2"><label for="from" class="form-label small fw-bold">From</label><input type="date" name="from" id="from" value="<?=e($start)?>" class="form-control"></div>
<div class="col-md-3 col-xl-2"><label for="to" class="form-label small fw-bold">To</label><input type="date" name="to" id="to" value="<?=e($end)?>" class="form-control"></div>
<div class="col-md-3 col-xl-2"><label for="role" class="form-label small fw-bold">Login role</label><select name="role" id="role" class="form-select"><option value="">All roles</option><?php foreach($roles as $v):?><option <?= $role===$v?'selected':''?>><?=e($v)?></option><?php endforeach;?></select></div>
<div class="col-md-3 col-xl-3"><label for="staff" class="form-label small fw-bold">Staff member</label><select name="staff" id="staff" class="form-select"><option value="">All users</option><?php foreach($knownStaff as $id=>$v):?><option value="<?=$id?>" <?=$staffId===$id?'selected':''?>><?=e($v['staff_name'].' (#'.$id.')')?></option><?php endforeach;?></select></div>
<div class="col-md-4 col-xl-3"><label for="source" class="form-label small fw-bold">Submission source</label><select name="source" id="source" class="form-select"><option value="">All sources</option><?php foreach($sources as $v):?><option <?=$source===$v?'selected':''?>><?=e($v)?></option><?php endforeach;?></select></div>
<div class="col-12 d-flex gap-2"><button class="btn btn-primary"><i class="bi bi-funnel me-1"></i>Apply filters</button><a class="btn btn-outline-secondary" href="<?=e(url('employee/staff-performance.php'))?>">Reset</a></div>
</form></div>
<div class="row g-3 mb-4">
<?php foreach(['total'=>['Staff registrations','bi-clipboard-data'],'call_count'=>['Call Centre registrations','bi-headset'],'admin_count'=>['Admin registrations','bi-shield-check'],'staff_count'=>['Staff who registered','bi-people'],'allocated'=>['Currently allocated','bi-person-check'],'awaiting'=>['Open without allocation','bi-hourglass-split']] as $key=>$card):?>
<div class="col-6 col-lg-4 col-xxl-2"><div class="sp-card"><div class="small text-muted mb-2"><i class="bi <?=$card[1]?> text-primary me-1"></i><?=e($card[0])?></div><div class="sp-kpi"><?=number_format((int)$kpi[$key])?></div></div></div>
<?php endforeach;?>
</div>
<div class="alert alert-info small">Only verified staff registrations are counted. <?=$unknown?> complaint(s) in the selected date range have unknown or missing registration attribution (all channels, before staff/source filters). Historical records are not guessed. Outcomes reflect current complaint state, not staff resolution performance.</div>
<div class="row g-3 mb-4">
<div class="col-xl-8"><div class="sp-card"><h2 class="h5 fw-bold">Registration trend</h2><div class="small text-muted"><span class="text-primary">■ Call Centre</span> · <span style="color:#169d91">■ Admin / Super Admin</span></div>
<?php $max=max(1,...array_map(static fn($v)=>(int)$v['total'],$daily));?>
<div class="sp-bars" aria-label="Daily registration counts"><?php foreach($daily as $d):?><div class="sp-bar" title="<?=e($d['day'].' — '.$d['total'].' registrations')?>"><span><?= (int)$d['total']?></span><div class="sp-track"><div class="sp-admin" style="height:<?=100*(int)$d['admin_count']/$max?>%"></div><div class="sp-call" style="height:<?=100*(int)$d['call_count']/$max?>%"></div></div><?=e(substr($d['day'],5))?></div><?php endforeach;?></div>
</div></div>
<div class="col-xl-4"><div class="sp-card"><h2 class="h5 fw-bold mb-3">Submission sources</h2><?php $renderBars($bySource,(int)$kpi['total']);?></div></div>
<div class="col-xl-8"><div class="sp-card"><h2 class="h5 fw-bold">Hourly registrations (IST)</h2><p class="small text-muted">Aggregated across the selected dates; not a measure of hours worked.</p>
<?php $maxHour=max(1,...array_values($hourMap));?><div class="sp-bars"><?php foreach($hourMap as $hour=>$n):?><div class="sp-bar"><span><?=$n?></span><div class="sp-track"><div class="sp-call" style="height:<?=100*$n/$maxHour?>%"></div></div><?=sprintf('%02d',$hour)?></div><?php endforeach;?></div></div></div>
<div class="col-xl-4"><div class="sp-card"><h2 class="h5 fw-bold mb-3">Current complaint outcomes</h2><?php $renderBars($byStatus,(int)$kpi['total']);?></div></div>
</div>
<div class="sp-card mb-4"><h2 class="h5 fw-bold">Individual staff activity</h2><p class="small text-muted">Includes active intake staff with no registrations; names and roles on recorded activity are historical snapshots. Click a staff name to drill down.</p>
<div class="table-responsive"><table class="table table-hover align-middle"><thead><tr><th>Staff member</th><th>Role</th><th>Registered</th><th>Allocated now</th><th>Resolved / Closed now</th><th>Categories / Departments</th><th>Last registration</th></tr></thead><tbody>
<?php foreach($staff as $s):?><tr><td><a href="<?=e($link(['staff'=>(int)$s['staff_id'],'role'=>$s['staff_role']]))?>"><?=e($s['staff_name']??'Unknown')?></a><div class="small text-muted">#<?=(int)$s['staff_id']?></div></td><td><?=e($s['staff_role'])?></td><td class="fw-bold"><?=(int)$s['total']?></td><td><?=(int)$s['allocated']?></td><td><?=(int)$s['completed']?></td><td><?=(int)$s['categories']?> / <?=(int)$s['departments']?></td><td><?=e($s['last_registration']??'—')?></td></tr><?php endforeach;?>
<?php if(!$staff):?><tr><td colspan="7" class="text-muted">No matching staff.</td></tr><?php endif;?></tbody></table></div></div>
<div class="row g-3 mb-4"><div class="col-lg-4"><div class="sp-card"><h2 class="h5 fw-bold">Top complaint categories</h2><?php $renderBars($byCategory,(int)$kpi['total']);?></div></div>
<div class="col-lg-4"><div class="sp-card"><h2 class="h5 fw-bold">Recent registrations</h2><?php foreach($activity as $a):?><div class="border-bottom py-2 small"><strong><?=e($a['registered_by_name']??'Unknown')?></strong><div><a href="<?=e(url('employee/complaint-view.php?id='.(int)$a['complaint_id']))?>">#<?=e($a['reference_no']??'')?></a> · <?=e($a['submission_source'])?></div><div class="text-muted"><?=e($a['registered_at'])?></div></div><?php endforeach;?><?php if(!$activity):?><p class="small text-muted">No registration events.</p><?php endif;?></div></div>
<div class="col-lg-4"><div class="sp-card"><h2 class="h5 fw-bold">Recent login / logout activity</h2><p class="small text-muted">Current user roles; not attendance or time worked. Source filter does not apply to sign-ins.</p><?php foreach($logins as $a):?><div class="border-bottom py-2 small"><strong><?=e($a['full_name'])?></strong><div><?=e(['login'=>'Password login','login_otp'=>'OTP login','logout'=>'Logout'][$a['action']])?></div><div class="text-muted"><?=e($a['created_at'])?></div></div><?php endforeach;?><?php if(!$logins):?><p class="small text-muted"><?=$source!==''?'Clear the source filter to view login activity.':'No recorded login events.'?></p><?php endif;?></div></div></div>
<div class="sp-card mb-4"><h2 class="h5 fw-bold">Detailed complaint report</h2><div class="table-responsive"><table class="table table-hover align-middle"><thead><tr><th>Reference / Date</th><th>Registered by</th><th>Source</th><th>Category / Department</th><th>Ward / Zone</th><th>Current officer</th><th>Current status</th><th>Last escalation</th></tr></thead><tbody>
<?php foreach($details as $d):?><tr><td><a href="<?=e(url('employee/complaint-view.php?id='.(int)$d['complaint_id']))?>"><?=e($d['reference_no']??'')?></a><div class="small text-muted"><?=e($d['registered_at'])?></div></td><td><?=e($d['registered_by_name']??'Unknown')?><div class="small text-muted"><?=e($d['registered_by_role']??'')?></div></td><td><?=e($d['submission_source'])?></td><td><?=e($d['category_name']??'—')?><div class="small text-muted"><?=e($d['department_name']??'—')?></div></td><td><?=(int)$d['ward_id']?> / <?=(int)$d['zone_id']?></td><td><?=e($d['officer_name']??'Unassigned')?></td><td><?=e($d['status'])?></td><td><?= $d['escalation_level']===null?'—':'L'.(int)$d['escalation_level']?></td></tr><?php endforeach;?>
<?php if(!$details):?><tr><td colspan="8" class="text-muted">No recorded staff registrations for these filters.</td></tr><?php endif;?></tbody></table></div>
<div class="d-flex justify-content-between align-items-center"><small class="text-muted">Page <?=$page?> of <?=$pageCount?> · <?=number_format((int)$kpi['total'])?> records</small><div class="d-flex gap-2"><?php if($page>1):?><a class="btn btn-sm btn-outline-primary" href="<?=e($link(['page'=>$page-1]))?>">Previous</a><?php endif;?><?php if($page<$pageCount):?><a class="btn btn-sm btn-outline-primary" href="<?=e($link(['page'=>$page+1]))?>">Next</a><?php endif;?></div></div></div>
<?php include __DIR__ . '/../includes/employee-footer.php'; ?>
