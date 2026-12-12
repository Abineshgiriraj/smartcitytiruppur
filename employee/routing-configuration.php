<?php
declare(strict_types=1);
require_once __DIR__.'/../includes/bootstrap.php';
require_once __DIR__.'/../includes/administration-workspace.php';
require_once __DIR__.'/../includes/officer-authority.php';
require_once __DIR__.'/../includes/routing-configuration-drafts.php';
require_once __DIR__.'/../includes/iccc-configuration-comparison.php';
require_once __DIR__.'/../includes/iccc-pending-impact.php';
require_once __DIR__.'/../includes/iccc-configuration-activation.php';
$user=require_roles(['Super Admin','Admin']);require_permission('masters.view');
if(!role_feature_allowed($user,'routing-config-drafts'))role_feature_deny();
header('Cache-Control: no-store');
$pdo=db();$pageTitle='Officer & Escalation Configuration';
$canEdit=can_access_permission($user,'masters.manage')&&role_feature_allowed($user,'master-write');
$ready=(int)$pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('routing_configuration_drafts','routing_configuration_draft_rows')")->fetchColumn()===2;
$download=(string)($_GET['download']??'');
if($download!==''){
 if(!$canEdit)role_feature_deny();
 if(in_array($download,['iccc-si','iccc-ae','iccc-bc'],true)){
  $tab=['iccc-si'=>'SI','iccc-ae'=>'AE/JE','iccc-bc'=>'BILL COLLECTORS'][$download];
  header('Content-Type: text/csv; charset=utf-8');header('Content-Disposition: attachment; filename="'.$download.'-template.csv"');header('Cache-Control: no-store');
  $out=fopen('php://output','wb');fwrite($out,"\xEF\xBB\xBF");foreach(igc_template($tab) as $row)fputcsv($out,$row,',','"','');fclose($out);exit;
 }
 if(in_array($download,['xlsx','draft-xlsx'],true)&&!class_exists('ZipArchive')){http_response_code(503);exit('Enable PHP zip or download the CSV template.');}
 if(in_array($download,['xlsx','draft-xlsx'],true)){
  $isDraft=$download==='draft-xlsx';$path=$isDraft?rcd_template_xlsx():igc_reference_xlsx();header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');header('Content-Disposition: attachment; filename="'.($isDraft?'Routing_Rule_Draft_Template.xlsx':'Officer_Responsibility_Template.xlsx').'"');header('Cache-Control: no-store');readfile($path);unlink($path);exit;
 }
 if(in_array($download,['csv','draft-csv','masters'],true)){
  header('Content-Type: text/csv; charset=utf-8');header('Content-Disposition: attachment; filename="'.(match($download){'csv'=>'Officer_Responsibility_Template.csv','draft-csv'=>'Routing_Rule_Draft_Template.csv',default=>'Configuration_Master_Reference.csv'}).'"');header('Cache-Control: no-store');
  $out=fopen('php://output','wb');fwrite($out,"\xEF\xBB\xBF");
  if($download==='csv'||$download==='draft-csv')fputcsv($out,$download==='csv'?igc_reference_headers():rcd_fields(),',','"','');
  else{
   fputcsv($out,['type','id','name','parent_id','designation'],',','"','');
   $queries=['department'=>'SELECT id,department_name name,NULL parent_id,NULL designation FROM departments WHERE is_active=1','category'=>'SELECT id,category_name name,department_id parent_id,NULL designation FROM complaint_categories WHERE is_active=1','zone'=>'SELECT id,zone_no name,NULL parent_id,NULL designation FROM zones WHERE is_active=1','ward'=>'SELECT id,ward_no name,zone_id parent_id,NULL designation FROM wards WHERE is_active=1','officer'=>'SELECT id,officer_name name,NULL parent_id,designation FROM officers WHERE is_active=1'];
   foreach($queries as $kind=>$sql)foreach($pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $row){
    $v=array_map(static function($x){$s=(string)$x;return preg_match('/^\s*[=+\-@]/u',$s)?"'".$s:$s;},array_values($row));
    fputcsv($out,array_merge([$kind],$v),',','"','');
   }
  }
  fclose($out);exit;
 }
 http_response_code(400);exit('Unsupported download.');
}
$error='';$comparison=null;$comparisonSummary=[];$impact=null;$impactError='';
$activationOptions=[];$activationPlan=null;$activationToken='';$activationRef='';$activationError='';$activationSelectedKeys=[];$liveExportToken='';
$canPreview=$canEdit&&$user['role']==='Super Admin'&&can_manage_all_complaints($user)&&can_access_permission($user,'complaints.view')&&can_access_permission($user,'complaints.update')&&role_feature_allowed($user,'complaints')&&role_feature_allowed($user,'detail');
$canActivate=$canPreview&&igc_apply_local();
$activationReady=$canActivate&&igc_apply_ready($pdo);
// Production rollout is comparison-only until concurrency-safe activation is reviewed.
$comparisonOnly=!igc_apply_local();
if(($_SERVER['REQUEST_METHOD']??'GET')==='POST'&&empty($_POST)&&empty($_FILES)&&(int)($_SERVER['CONTENT_LENGTH']??0)>0){http_response_code(413);exit('Upload exceeds PHP request size limit. Select fewer or smaller files.');}
if(($_SERVER['REQUEST_METHOD']??'GET')==='POST'){
 require_permission('masters.manage');if(!$canEdit)role_feature_deny();verify_csrf();
 try{
  $action=$_POST['source_type']??'';
  if($comparisonOnly&&!in_array($action,['compare_iccc','validate_iccc_activation','export_iccc_preview'],true))throw new RuntimeException('Production preview-only mode: no configuration changes or drafts may be saved.');
  if($action==='export_iccc_preview'){
   if(!$comparisonOnly||!$canPreview||!igc_live_target($pdo))role_feature_deny();
   $export=$_SESSION['igc_live_preview']??null;
   if(!$export||$export['actor']!==(int)$user['id']||$export['expires']<time()||!hash_equals($export['token'],(string)($_POST['export_token']??'')))throw new RuntimeException('Preview expired. Validate again.');
   header('Content-Type: application/json; charset=utf-8');header('Content-Disposition: attachment; filename="ICCC_LIVE_Reviewed_Preview.json"');
   echo json_encode($export['package'],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT);exit;
  }elseif(in_array($action,['validate_iccc_activation','apply_iccc_activation'],true)){
   if(!$canPreview||($action==='apply_iccc_activation'&&!$activationReady)||(!$comparisonOnly&&!$activationReady))throw new RuntimeException('Configuration preview or local activation permission unavailable.');
   $saved=$_SESSION['igc_activation_options']??null;
   if(!$saved||$saved['actor']!==(int)$user['id']||$saved['expires']<time())throw new RuntimeException('Comparison expired. Upload again.');
   $activationOptions=$saved['options'];
   if($action==='validate_iccc_activation'){
    unset($_SESSION['igc_activation_plan'],$_SESSION['igc_live_preview']);
    if(!$comparisonOnly&&($_POST['verified']??'')!=='1')throw new RuntimeException('Confirm identity, category and official ward authority.');
    $activationRef=trim((string)($_POST['activation_reference']??''));
    if(!$comparisonOnly&&(mb_strlen($activationRef)<8||mb_strlen($activationRef)>255))throw new RuntimeException('Enter an order reference (8–255 characters).');
    $activationSelectedKeys=igc_decode_selection($_POST['slot_keys_json']??null);
    $slots=igc_select_slots($activationOptions,$activationSelectedKeys);
    $pdo->exec('START TRANSACTION READ ONLY');
    try{$activationPlan=igc_activation_plan($pdo,$slots);}finally{$pdo->exec('ROLLBACK');}
    if($comparisonOnly&&!$activationPlan['blocked']&&$activationPlan['rules']&&igc_live_target($pdo)){
     $liveExportToken=bin2hex(random_bytes(24));
     $_SESSION['igc_live_preview']=['actor'=>(int)$user['id'],'expires'=>time()+1800,'token'=>$liveExportToken,'package'=>igc_preview_package($slots,$activationPlan,(int)$user['id'])];
    }
    if($activationReady&&!$activationPlan['blocked']&&$activationPlan['rules']){
     $activationToken=bin2hex(random_bytes(24));
     $_SESSION['igc_activation_plan']=['actor'=>(int)$user['id'],'expires'=>time()+600,'token'=>$activationToken,'slots'=>$slots,'fingerprint'=>igc_activation_fingerprint($activationPlan),'reference'=>$activationRef];
    }
   }else{
    $review=$_SESSION['igc_activation_plan']??null;unset($_SESSION['igc_activation_plan']);
    if(!$review||$review['actor']!==(int)$user['id']||$review['expires']<time()||!hash_equals($review['token'],(string)($_POST['activation_token']??''))||($_POST['confirmed']??'')!=='1')throw new RuntimeException('Confirm a fresh validated preview.');
    $batch=igc_activation_apply($pdo,$review['slots'],$review['fingerprint'],$review['reference'],(int)$user['id']);
    unset($_SESSION['igc_activation_options']);
    flash('success','Local configuration activation #'.$batch.' committed. Exact Level 1 rules and eligible pending handovers updated.');
    redirect('employee/routing-configuration.php?activation='.$batch);
   }
  }elseif($action==='compare_iccc'){
   unset($_SESSION['igc_activation_options'],$_SESSION['igc_activation_plan'],$_SESSION['igc_live_preview']);
   $comparison=igc_compare($pdo,igc_from_uploads());$comparisonSummary=igc_summary($comparison);
   if(can_manage_all_complaints($user)&&can_access_permission($user,'complaints.view')&&role_feature_allowed($user,'complaints')&&role_feature_allowed($user,'detail')){
    try{$impact=igc_pending_impact($pdo,$comparison);}
    catch(Throwable $impactException){log_message('ICCC impact preview failed: '.$impactException->getMessage());$impactError=$impactException instanceof PDOException?'Pending impact could not be calculated from the database.':$impactException->getMessage();}
   }else $impactError='Citywide complaint-view permission is required for the pending impact preview.';
   if($canPreview&&($comparisonOnly||$activationReady)&&$impact!==null){
    try{
     $pdo->exec('START TRANSACTION READ ONLY');
     try{$activationOptions=igc_slot_options($pdo,$impact['scopes']);}finally{$pdo->exec('ROLLBACK');}
     $_SESSION['igc_activation_options']=['actor'=>(int)$user['id'],'expires'=>time()+1800,'options'=>$activationOptions];
    }catch(Throwable $err){log_message('ICCC activation options: '.$err->getMessage());$activationError='Exact rule options could not be prepared. No changes applied.';}
   }
  }else{
  if(!$ready)throw new RuntimeException('Install the additive draft migration first.');
  $date=(string)($_POST['effective_date']??'');$reference=trim((string)($_POST['order_reference']??''));
  $source=(string)($_POST['source_type']??'');
  if($source==='manual'){
   $cells=[];foreach(rcd_fields() as $f){$v=$_POST[$f]??'';if(!is_string($v))throw new RuntimeException('Invalid manual input.');$cells[]=$v;}
   $matrix=[rcd_fields(),$cells];$hash=hash('sha256',json_encode($matrix,JSON_THROW_ON_ERROR));
  }elseif($source==='upload'){
   $f=$_FILES['changes']??null;
   if(!$f||$f['error']!==UPLOAD_ERR_OK||!is_uploaded_file($f['tmp_name'])||$f['size']<1||$f['size']>2000000)throw new RuntimeException('Upload one CSV or XLSX file, maximum 2 MB.');
   $source=strtolower(pathinfo($f['name'],PATHINFO_EXTENSION));
   $matrix=match($source){'csv'=>rcd_csv_matrix($f['tmp_name']),'xlsx'=>rcd_xlsx_matrix($f['tmp_name']),default=>throw new RuntimeException('Only CSV and single-sheet XLSX are supported in this phase.')};
   $hash=hash_file('sha256',$f['tmp_name']);
  }else throw new RuntimeException('Unknown draft action.');
  if(!isset($matrix[0])||array_map(static fn($v)=>trim((string)$v),$matrix[0])!==rcd_fields())throw new RuntimeException('This is the advanced ID-based draft form. For the ICCC Grievance or officer responsibility templates, use Analyse & Compare Configuration above. No draft was saved.');
  $rows=rcd_normalize($matrix);$id=rcd_save($pdo,$rows,$source,$reference,$date,$hash,(int)$user['id']);
  flash('success','Draft #'.$id.' saved. No routing or complaints changed.');
  redirect('employee/routing-configuration.php?draft='.$id);
  }
 }catch(Throwable $e){
  log_message('Routing configuration request rejected: '.$e->getMessage());
  $error=$e instanceof PDOException?'Database comparison or draft validation failed.':$e->getMessage();
 }
}
$masters=[];
foreach(['department_id'=>'SELECT id,department_name label FROM departments WHERE is_active=1 ORDER BY department_name','category_id'=>'SELECT cc.id,CONCAT(d.department_name," / ",cc.category_name) label FROM complaint_categories cc JOIN departments d ON d.id=cc.department_id WHERE cc.is_active=1 AND d.is_active=1 ORDER BY label','zone_id'=>'SELECT id,zone_no label FROM zones WHERE is_active=1 ORDER BY zone_no','ward_id'=>'SELECT w.id,CONCAT(z.zone_no," / ",w.ward_no) label FROM wards w JOIN zones z ON z.id=w.zone_id WHERE w.is_active=1 AND z.is_active=1 ORDER BY z.zone_no,w.ward_no','new_officer_id'=>'SELECT id,CONCAT(officer_name," / ",designation) label FROM officers WHERE is_active=1 ORDER BY officer_name'] as $field=>$sql)$masters[$field]=$pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
$drafts=[];$details=[];$selected=null;
if($ready){
 $drafts=$pdo->query('SELECT d.*, (SELECT COUNT(*) FROM routing_configuration_draft_rows r WHERE r.draft_id=d.id) AS row_count FROM routing_configuration_drafts d ORDER BY d.id DESC LIMIT 100')->fetchAll(PDO::FETCH_ASSOC);
 $id=max(0,(int)($_GET['draft']??0));
 if($id){
  $q=$pdo->prepare('SELECT * FROM routing_configuration_drafts WHERE id=?');$q->execute([$id]);$selected=$q->fetch(PDO::FETCH_ASSOC);
  if($selected){$q=$pdo->prepare('SELECT r.*,d.department_name,cc.category_name,z.zone_no,w.ward_no,o.officer_name,old.officer_name previous_name FROM routing_configuration_draft_rows r LEFT JOIN departments d ON d.id=r.department_id LEFT JOIN complaint_categories cc ON cc.id=r.category_id LEFT JOIN zones z ON z.id=r.zone_id LEFT JOIN wards w ON w.id=r.ward_id LEFT JOIN officers o ON o.id=r.new_officer_id LEFT JOIN officers old ON old.id=r.previous_officer_id WHERE r.draft_id=? ORDER BY r.row_no');$q->execute([$id]);$details=$q->fetchAll(PDO::FETCH_ASSOC);}
 }
}
include __DIR__.'/../includes/employee-header.php';
administration_workspace($user,'settings','routing-configuration.php','Officer & Escalation Configuration','Prepare validated future routing changes from one place.');
?>
<?php if($comparisonOnly):?><div class="alert alert-info"><strong>Live comparison only.</strong> Upload and compare against current responsibilities and preview potentially affected pending complaints. No officer mappings, routing rules, drafts or complaints can be changed from this page in this release.</div><?php else:?><div class="alert alert-warning"><strong>Local activation trial.</strong> The comparison and ordinary drafts are read-only or proposals. Verified exact Level 1 rule changes can be applied in the isolated local test environment only; no general officer mapping changes or higher-stage transfers.</div><?php endif;?>
<?php if(!$ready&&!$comparisonOnly):?><div class="alert alert-danger">Draft tables are not installed. Apply database/migrations/2026_12_routing_configuration_drafts.sql to the local database only.</div><?php endif;?>
<?php if($error!==''):?><div class="alert alert-danger"><?=e($error)?></div><?php endif;?>
<?php if($canEdit):?>
<?php $configTab=!$comparisonOnly&&(isset($_GET['draft'])||in_array($_POST['source_type']??'',['manual','upload'],true)); ?>
<div class="card content-card p-3 mb-3">
 <div class="d-flex flex-wrap gap-2" role="group" aria-label="Configuration workflow">
  <button type="button" class="btn <?= $configTab?'btn-outline-primary':'btn-primary' ?>" id="rcd-tab-compare" aria-pressed="<?= $configTab?'false':'true' ?>" aria-controls="rcd-compare-pane">1. Upload &amp; compare</button>
  <button type="button" class="btn <?= $configTab?'btn-primary':'btn-outline-primary' ?>" id="rcd-tab-config" <?=$comparisonOnly?'disabled title="Local-only drafts"':''?> aria-pressed="<?= $configTab?'true':'false' ?>" aria-controls="rcd-config-pane">2. Configuration drafts</button>
 </div>
 <p class="small text-muted mt-2 mb-0"><?=$comparisonOnly?'Production comparison only; configuration publishing is not enabled.':'Compare the uploaded responsibility list first. Configuration drafts are separate proposals. Use the local exact-rule approval section for verified activation.'?></p>
</div>
<section id="rcd-compare-pane"<?= $configTab?' class="d-none"':'' ?>>
<?php include __DIR__.'/../includes/iccc-configuration-comparison-view.php'; ?>
<?php include __DIR__.'/../includes/iccc-configuration-activation-view.php'; ?>
</section>
<section id="rcd-config-pane"<?= !$configTab?' class="d-none"':'' ?>>
<div class="alert alert-info"><strong>Manual and ID-based drafts remain proposals.</strong> The local exact-rule activation trial is available from Upload &amp; Compare after verifying spreadsheet responsibilities.</div>
<?php if($ready):?><div class="row g-3 mb-3">
<div class="col-lg-12"><form class="card content-card p-3 h-100" method="post"><?=csrf_field()?><input type="hidden" name="source_type" value="manual"><h2 class="h5">Manual routing change</h2>
<?php foreach(['department_id'=>'Department','category_id'=>'Category','zone_id'=>'Zone','ward_id'=>'Ward','stage_no'=>'Escalation stage','new_officer_id'=>'Proposed officer'] as $field=>$label):?>
<label class="form-label mt-2" for="rcd-<?=$field?>"><?=e($label)?></label><select class="form-select" id="rcd-<?=$field?>" name="<?=$field?>" required><option value="">Select</option><?php foreach($field==='stage_no'?array_map(static fn($n)=>['id'=>$n,'label'=>'Level '.$n],range(1,6)):$masters[$field] as $m):?><option value="<?=(int)$m['id']?>"><?=e($m['label'].' (#'.$m['id'].')')?></option><?php endforeach;?></select>
<?php endforeach;?>
<label class="form-label mt-2">Proposed effective date</label><input class="form-control" type="date" name="effective_date" min="<?=e(date('Y-m-d'))?>" required>
<label class="form-label mt-2">Official order reference</label><input class="form-control" name="order_reference" minlength="8" maxlength="255" required>
<button class="btn btn-primary mt-3">Validate & save draft</button></form></div>
</div><?php endif;?>
<details class="card content-card p-3 mb-3"><summary class="h5 mb-2">Advanced routing drafts & master IDs</summary><div class="d-flex flex-wrap gap-2">
<?php if(class_exists('ZipArchive')&&class_exists('DOMDocument')):?><a class="btn btn-outline-success" href="?download=draft-xlsx">Download ID-based draft Excel</a><?php endif;?>
<a class="btn btn-outline-success" href="?download=draft-csv">Download ID-based draft CSV</a><a class="btn btn-outline-secondary" href="?download=masters">Download master reference CSV</a>
<button type="button" class="btn btn-outline-secondary" onclick="window.print()">Print instructions / Save PDF</button></div>
<p class="small text-muted mt-2 mb-0">Advanced draft files require exact database IDs per category/ward/stage. They save proposals only, not actual officer mappings. PDF import is not yet available.</p>
<?php if($ready):?><div class="mt-3"><form class="card content-card p-3 h-100" method="post" enctype="multipart/form-data"><?=csrf_field()?><input type="hidden" name="source_type" value="upload"><h2 class="h5">Import exact routing-rule proposals</h2><p>Optional advanced method. Only the ID-based draft templates are supported here. Saving a draft does not activate any rules. Up to 1,000 proposed rules.</p><label class="form-label">Configuration file</label><input type="file" class="form-control" name="changes" accept=".xlsx,.csv" required>
<label class="form-label mt-2">Proposed effective date</label><input class="form-control" type="date" name="effective_date" min="<?=e(date('Y-m-d'))?>" required>
<label class="form-label mt-2">Official order reference</label><input class="form-control" name="order_reference" minlength="8" maxlength="255" required>
<button class="btn btn-primary mt-3">Validate & save draft</button><p class="small text-muted mt-3">No officer, ward or zone master is overwritten. The uploaded source is not retained; its SHA-256 and normalized rows are recorded.</p></form></div><?php endif;?></details>

<?php endif;?>
<?php if($selected):?><div class="card content-card p-3 mb-3"><h2 class="h5">Draft #<?=(int)$selected['id']?> — proposed changes</h2><p><?=e($selected['order_reference'])?> · <?=e($selected['effective_date'])?> · <?=e($selected['source_type'])?></p><div class="table-responsive"><table class="table table-bordered align-middle"><thead><tr><th>Department / Category</th><th>Zone / Ward</th><th>Stage / Days</th><th>Previous exact rule officer</th><th>Proposed officer</th><th>Eligibility at draft creation</th></tr></thead><tbody><?php foreach($details as $r):?><tr><td><?=e($r['department_name'].' / '.$r['category_name'])?></td><td><?=e($r['zone_no'].' / '.$r['ward_no'])?></td><td>L<?=(int)$r['stage_no']?> / <?=(int)$r['period_days']?> days</td><td><?=e($r['previous_name']??($r['previous_officer_id']?'Officer #'.$r['previous_officer_id']:'No exact rule — dynamic routing'))?></td><td><?=e(($r['officer_name']??'Unknown').' (#'.$r['new_officer_id'].')')?></td><td><?=((int)$r['eligibility_now']?'Eligible under current rules':'Requires mapping / authority review')?></td></tr><?php endforeach;?></tbody></table></div><p class="small text-muted">This is a proposal, not a full routing-chain snapshot or proof of future eligibility. Existing assignments modified: 0. Publication unavailable.</p></div><?php endif;?>
<div class="card content-card p-3"><h2 class="h5">Draft history</h2><div class="table-responsive"><table class="table table-hover"><thead><tr><th>Draft</th><th>Source</th><th>Proposed effective date</th><th>Order reference</th><th>Rows</th><th>Status</th></tr></thead><tbody><?php foreach($drafts as $d):?><tr><td><a href="?draft=<?=(int)$d['id']?>">#<?=(int)$d['id']?></a></td><td><?=e($d['source_type'])?></td><td><?=e($d['effective_date'])?></td><td><?=e($d['order_reference'])?></td><td><?=(int)$d['row_count']?></td><td>Draft — not active</td></tr><?php endforeach;if(!$drafts):?><tr><td colspan="6">No drafts saved.</td></tr><?php endif;?></tbody></table></div></div>
<?php if($canEdit):?></section>
<script>
(function(){
 const compare=document.getElementById('rcd-tab-compare'),config=document.getElementById('rcd-tab-config');
 const cp=document.getElementById('rcd-compare-pane'),dp=document.getElementById('rcd-config-pane');
 function show(which){
  const c=which==='compare';cp.classList.toggle('d-none',!c);dp.classList.toggle('d-none',c);
  [[compare,c],[config,!c]].forEach(([btn,on])=>{btn.classList.toggle('btn-primary',on);btn.classList.toggle('btn-outline-primary',!on);btn.setAttribute('aria-pressed',String(on));});
 }
 compare.addEventListener('click',()=>show('compare'));config.addEventListener('click',()=>show('config'));
})();
</script>
<?php endif;?>
<?php include __DIR__.'/../includes/employee-footer.php';?>
