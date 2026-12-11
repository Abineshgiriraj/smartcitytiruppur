<?php
declare(strict_types=1);
require_once __DIR__.'/../includes/bootstrap.php';
require_once __DIR__.'/../includes/officer-handover.php';
$user=require_roles(['Super Admin','Admin']);
if(!can_access_permission($user,'masters.manage')||!can_access_permission($user,'complaints.update'))role_feature_deny();
$pdo=db();$pageTitle='Officer & Complaint Transfer';
$ready=handover_schema_ready($pdo);
$source=max(0,(int)($_POST['source']??$_GET['source']??0));
$plan=null;$input=null;$token='';$error='';
if(($_SERVER['REQUEST_METHOD']??'GET')==='POST'){
    verify_csrf();
    try{
        if(!$ready)throw new RuntimeException('Install the handover migration first.');
        $action=(string)($_POST['action']??'');
        if($action==='preview'){
            unset($_SESSION['officer_handover_preview']);
            $submitted=$_POST;
            if(($submitted['method']??'')==='single'){
                $submitted['targets']=[(int)($submitted['target_single']??0)];
            }
            $input=handover_input($submitted);
            if($input['disposition']==='disable'&&!can_access_permission($user,'users.manage'))role_feature_deny();
            $plan=handover_plan($pdo,$input);
            $token=bin2hex(random_bytes(24));
            $_SESSION['officer_handover_preview']=['token'=>$token,'actor'=>(int)$user['id'],'expires'=>time()+600,
                'input'=>$input,'fingerprint'=>handover_fingerprint($plan)];
        }elseif($action==='apply'){
            $saved=$_SESSION['officer_handover_preview']??null;
            unset($_SESSION['officer_handover_preview']);
            if(!$saved||(int)$saved['actor']!==(int)$user['id']||$saved['expires']<time()
                ||!hash_equals($saved['token'],(string)($_POST['token']??'')))throw new RuntimeException('Preview expired. Create a fresh preview.');
            if(empty($_POST['confirmed']))throw new RuntimeException('Confirm the reviewed handover before applying.');
            if($saved['input']['disposition']==='disable'&&!can_access_permission($user,'users.manage'))role_feature_deny();
            $id=handover_apply($pdo,$saved['input'],$saved['fingerprint'],(int)$user['id']);
            flash('success','Officer handover #'.$id.' completed. Complaint dates, status and deadlines were preserved.');
            redirect('employee/officer-transfer.php?history='.$id);
        }else throw new RuntimeException('Invalid handover action.');
    }catch(Throwable $e){
        log_message('Officer handover: '.$e->getMessage());
        $error=$e instanceof PDOException?'Database operation failed. No partial transfer was committed; check the application log.':$e->getMessage();
    }
}
$officers=handover_query($pdo,"SELECT o.id,o.officer_name,o.designation,o.is_active,
    (SELECT COUNT(*) FROM complaints c WHERE c.assigned_officer_id=o.id AND c.is_deleted=0
      AND c.status NOT IN ('Resolved','Closed','Rejected')) pending,
    EXISTS(SELECT 1 FROM users u WHERE u.id=o.user_id AND u.is_active=1 AND u.role IN ('Officer','Field Officer')) login_ready
    FROM officers o WHERE o.is_active=1 OR EXISTS(SELECT 1 FROM complaints c WHERE c.assigned_officer_id=o.id AND c.is_deleted=0
      AND c.status NOT IN ('Resolved','Closed','Rejected')) ORDER BY o.officer_name,o.id");
$current=null;foreach($officers as $o)if((int)$o['id']===$source)$current=$o;
$pending=$current?handover_rows($pdo,$source):[];
$historyId=max(0,(int)($_GET['history']??0));
$history=$ready?handover_query($pdo,'SELECT t.*,o.officer_name,u.full_name,
    (SELECT COUNT(*) FROM officer_transfer_complaints i WHERE i.transfer_id=t.id) complaint_count
    FROM officer_transfers t LEFT JOIN officers o ON o.id=t.source_officer_id LEFT JOIN users u ON u.id=t.approved_by
    ORDER BY t.id DESC LIMIT 100'):[];
$detail=$ready&&$historyId?handover_query($pdo,'SELECT i.*,c.reference_no,o.officer_name AS replacement
    FROM officer_transfer_complaints i LEFT JOIN complaints c ON c.id=i.complaint_id
    LEFT JOIN officers o ON o.id=i.new_officer_id WHERE i.transfer_id=? ORDER BY i.id',[$historyId]):[];
$historyBatch=$ready&&$historyId?(handover_query($pdo,'SELECT * FROM officer_transfers WHERE id=?',[$historyId])[0]??null):null;
include __DIR__.'/../includes/employee-header.php';
?>
<?php require_once __DIR__.'/../includes/administration-workspace.php'; administration_workspace($user,'officers','officer-transfer.php','Hand over pending complaints','Choose the outgoing officer, reason and replacement. Preview every affected complaint before confirming. Keeping an officer active does not change their future responsibilities.'); ?>

<div class="admin-heading"><div><span class="admin-eyebrow">Officer Management</span>
<h1 class="fw-bold mb-1">Officer &amp; Complaint Transfer</h1>
<p>Hand over pending complaints without changing their original dates, status or escalation deadlines.</p></div>
<a class="btn btn-outline-primary" href="<?=e(url('employee/officers.php'))?>">Officer directory</a></div>
<?php if(!$ready):?><div class="alert alert-warning">Setup required: apply <code>database/migrations/2026_12_officer_handover.sql</code> to the verified test database. No tables are created automatically.</div><?php endif;?>
<?php if($error!==''):?><div class="alert alert-danger" role="alert"><?=e($error)?></div><?php endif;?>
<div class="card content-card p-3 p-lg-4 mb-4">
<form method="get" class="row g-3 align-items-end">
<div class="col-lg-8"><label for="source" class="form-label fw-semibold">From officer</label>
<select id="source" name="source" class="form-select" required><option value="">Select officer</option>
<?php foreach($officers as $o):?><option value="<?=(int)$o['id']?>" <?=((int)$o['id']===$source?'selected':'')?>><?=e($o['officer_name'].' — '.$o['designation'].' (#'.$o['id'].') — '.$o['pending'].' pending'.($o['is_active']?'':' — inactive'))?></option><?php endforeach;?>
</select></div><div class="col-lg-4"><button class="btn btn-primary" type="submit">Load pending complaints</button></div></form>
</div>
<?php if($current&&$ready):?>
<div class="card content-card p-3 p-lg-4 mb-4">
<h2 class="h5 fw-bold"><?=e($current['officer_name'])?></h2>
<p class="text-muted"><?=e($current['designation'])?> · <?=count($pending)?> pending complaints</p>
<form method="post" id="handover-form">
<?=csrf_field()?><input type="hidden" name="action" value="preview"><input type="hidden" name="source" value="<?=$source?>">
<div class="row g-3">
<div class="col-md-6"><label for="reason" class="form-label">Transfer reason</label><select id="reason" name="reason" class="form-select" required>
<?php foreach(handover_reasons() as $r):?><option <?=($input&&$input['reason']===$r?'selected':'')?>><?=e($r)?></option><?php endforeach;?></select></div>
<div class="col-md-6"><label for="disposition" class="form-label">Outgoing officer</label><select id="disposition" name="disposition" class="form-select">
<option value="keep">Keep active / no account change</option><option value="disable" <?=($input&&$input['disposition']==='disable'?'selected':'')?>>Disable officer and linked login after all handovers</option></select></div>
<div class="col-md-6"><label for="scope" class="form-label">Complaints to transfer</label><select id="scope" name="scope" class="form-select">
<?php foreach(['all'=>'All pending','selected'=>'Selected complaints','filtered'=>'Filter by department, category, zone or ward'] as $k=>$v):?><option value="<?=$k?>" <?=($input&&$input['scope']===$k?'selected':'')?>><?=e($v)?></option><?php endforeach;?></select></div>
<div class="col-md-6"><label for="method" class="form-label">Transfer method</label><select id="method" name="method" class="form-select">
<?php foreach(['single'=>'One replacement officer','multiple'=>'Multiple officers (balanced among selected)','automatic'=>'Automatic smart recommendations'] as $k=>$v):?><option value="<?=$k?>" <?=($input&&$input['method']===$k||!$input&&$k==='automatic'?'selected':'')?>><?=e($v)?></option><?php endforeach;?></select></div>
<div class="col-12" id="target-box">
<?php
$replacementOptions=array_values(array_filter($officers,static fn(array $o):bool=>(int)$o['id']!==$source&&(int)$o['is_active']===1&&(int)$o['login_ready']===1));
$selectedTargets=$input['targets']??[];
$replacementLabel=static fn(array $o):string=>$o['officer_name'].' — '.$o['designation'].' (#'.$o['id'].') — '.$o['pending'].' pending';
?>
<div class="mb-2"><label for="target-search" class="form-label">Search replacement officers</label>
<input type="search" id="target-search" class="form-control" placeholder="Type officer name, designation or ID" autocomplete="off">
<small id="target-search-count" class="text-muted" aria-live="polite"><?=count($replacementOptions)?> available officers</small></div>
<div id="target-single-box">
<label for="target-single" class="form-label fw-semibold">Replacement officer</label>
<select id="target-single" name="target_single" class="form-select" aria-describedby="target-single-help">
<option value="">Select a replacement officer</option>
<?php foreach($replacementOptions as $o):?><option value="<?=(int)$o['id']?>" <?=($input&&$input['method']==='single'&&in_array((int)$o['id'],$selectedTargets,true)?'selected':'')?>><?=e($replacementLabel($o))?></option><?php endforeach;?>
</select>
<small class="text-muted" id="target-single-help">Choose one officer from the dropdown.</small>
<div id="target-single-current" class="small fw-semibold mt-2" aria-live="polite"></div>
</div>
<div id="target-multiple-box" hidden>
<label class="form-label fw-semibold">Replacement officers</label>
<div class="border rounded p-2" style="max-height:300px;overflow:auto" role="group" aria-label="Replacement officers">
<?php foreach($replacementOptions as $o):$id=(int)$o['id'];?>
<label class="d-flex gap-2 align-items-start py-2 px-2 border-bottom" data-target-option>
<input class="form-check-input flex-shrink-0" type="checkbox" name="targets[]" value="<?=$id?>" <?=($input&&$input['method']==='multiple'&&in_array($id,$selectedTargets,true)?'checked':'')?>>
<span><?=e($replacementLabel($o))?></span></label><?php endforeach;?>
</div>
<div class="small text-muted mt-2" id="target-multiple-count" aria-live="polite"></div>
<small class="text-muted">Tick at least two officers. No Ctrl key required.</small>
</div>
<?php if(!$replacementOptions):?><div class="alert alert-warning mt-2 mb-0">No active officers with an active officer login are available.</div><?php endif;?>
<small class="d-block text-muted mt-2">Manual handover accepts any independently authorized officer for the current complaint. It does not change future automatic routing. The preview checks department, category, ward and escalation stage.</small>
</div>
<div class="col-12" id="filter-box"><div class="row g-2">
<?php foreach(['department_id'=>['departments','department_name','Department'],'category_id'=>['complaint_categories','category_name','Category'],
'zone_id'=>['zones','zone_no','Zone'],'ward_id'=>['wards','ward_no','Ward']] as $f=>$meta):
$values=handover_query($pdo,"SELECT id,{$meta[1]} AS label FROM {$meta[0]} WHERE is_active=1 ORDER BY {$meta[1]}");?>
<div class="col-md-3"><label for="<?=$f?>" class="form-label"><?=e($meta[2])?></label><select name="<?=$f?>" id="<?=$f?>" class="form-select"><option value="0">Any</option>
<?php foreach($values as $v):?><option value="<?=(int)$v['id']?>" <?=($input&&$input['filters'][$f]===(int)$v['id']?'selected':'')?>><?=e($v['label'])?></option><?php endforeach;?></select></div><?php endforeach;?></div></div>
<div class="col-12"><label for="remarks" class="form-label">Remarks / order reference (optional)</label>
<textarea id="remarks" name="remarks" class="form-control" rows="2" maxlength="500"><?=e($input['remarks']??'')?></textarea></div>
</div>
<div id="selection-box" class="mt-3"><h3 class="h6">Select pending complaints</h3>
<div class="table-responsive" style="max-height:420px;overflow:auto"><table class="table table-sm align-middle"><thead><tr><th>Select</th><th>Reference</th><th>Status</th><th>Ward ID</th><th>Due date</th></tr></thead><tbody>
<?php foreach(array_slice($pending,0,1000) as $c):?><tr><td><input type="checkbox" name="ids[]" value="<?=(int)$c['id']?>" aria-label="Select <?=e($c['reference_no'])?>" <?=($input&&in_array((int)$c['id'],$input['ids'],true)?'checked':'')?>></td><td><?=e($c['reference_no'])?></td><td><?=e($c['status'])?></td><td><?=(int)$c['ward_id']?></td><td><?=e($c['due_at']??'Not set')?></td></tr><?php endforeach;?></tbody></table></div>
<?php if(count($pending)>1000):?><p class="text-warning">Only the first 1,000 are shown for individual selection. Use filters for smaller batches.</p><?php endif;?></div>
<div class="alert alert-info mt-3 mb-3">A handover is immediate and does not change an officer's department, zone, ward or designation. When keeping the account active, review future routing and master mappings separately. Disabling requires all pending work and exact allocation rules to have eligible replacements.</div>
<button class="btn btn-primary" type="submit">Preview handover</button></form>
</div>
<?php endif;?>
<?php if($plan):?>
<div class="card content-card p-3 p-lg-4 mb-4">
<h2 class="h5 fw-bold">Review handover</h2>
<div class="row g-2 mb-3"><?php foreach(['Selected'=>count($plan['items']),'Eligible'=>count($plan['items'])-$plan['blocked'],'Blocked'=>$plan['blocked'],'Future rules'=>count($plan['routing'])] as $label=>$n):?>
<div class="col-6 col-lg-3"><div class="border rounded p-3"><div class="text-muted small"><?=e($label)?></div><strong class="fs-4"><?=$n?></strong></div></div><?php endforeach;?></div>
<?php if($plan['issues']):?><div class="alert alert-warning"><ul class="mb-0"><?php foreach($plan['issues'] as $issue):?><li><?=e($issue)?></li><?php endforeach;?></ul></div><?php endif;?>
<div class="table-responsive"><table class="table table-hover align-middle"><thead><tr><th>Reference</th><th>Status</th><th>Stage</th><th>Original deadline</th><th>Replacement / issue</th></tr></thead><tbody>
<?php foreach($plan['items'] as $i):?><tr><td><?=e($i['complaint']['reference_no'])?></td><td><?=e($i['complaint']['status'])?></td>
<td><?=e(isset($i['context']['stage'])?($i['context']['intake']?'Intake':$i['context']['stage']):'Review')?></td>
<td><?=e($i['complaint']['due_at']??'Not set')?></td><td><?php if($i['target']):?><span class="text-success fw-semibold"><?=e($i['target']['name'].' (#'.$i['target']['id'].')')?></span><?php else:?><div class="text-danger"><?=e($i['error'])?></div>
<?php if(!empty($i['diagnostics'])):?><div class="small mt-2 fw-semibold"><?=e($i['diagnostics']['scope'])?></div>
<ul class="small mb-2 ps-3"><?php foreach($i['diagnostics']['notes'] as $note):?><li><?=e($note)?></li><?php endforeach;?></ul>
<?php if($i['diagnostics']['nearby']):?><details class="small mb-2"><summary>Potential officers requiring mapping review (not eligible yet)</summary><ul class="ps-3"><?php foreach($i['diagnostics']['nearby'] as $note):?><li><?=e($note)?></li><?php endforeach;?></ul></details><?php endif;?>
<a class="small" href="<?=e(url('employee/masters.php?section=mappings'))?>">Review officer mappings</a><?php endif;?>
<?php if(!empty($i['alternatives'])):?><div class="mt-2 small text-success fw-semibold">Eligible alternatives:</div>
<?php foreach($i['alternatives'] as $alt):?><div class="small"><?=e($alt['name'].' (#'.$alt['id'].')')?></div><?php endforeach;?>
<?php else:?><div class="small text-muted mt-2">No verified alternative found for this complaint.</div><?php endif;?>
<?php endif;?></td></tr><?php endforeach;?></tbody></table></div>
<?php if($plan['routing']):?><h3 class="h6 mt-3">Future exact routing changes</h3><div class="table-responsive"><table class="table table-sm"><thead><tr><th>Rule ID</th><th>Category / ward / stage IDs</th><th>Replacement</th></tr></thead><tbody>
<?php foreach($plan['routing'] as $r):?><tr><td><?=(int)$r['rule']['id']?></td><td><?=e($r['rule']['category_id'].' / '.$r['rule']['ward_id'].' / '.$r['rule']['stage_no'])?></td><td><?=e($r['target']?$r['target']['name']:'Blocked')?></td></tr><?php endforeach;?></tbody></table></div><?php endif;?>
<?php if(!$plan['blocked']&&!$plan['issues']):?><form method="post" class="mt-3"><?=csrf_field()?>
<input type="hidden" name="action" value="apply"><input type="hidden" name="source" value="<?=$source?>"><input type="hidden" name="token" value="<?=e($token)?>">
<div class="form-check mb-3"><input id="confirmed" class="form-check-input" type="checkbox" name="confirmed" value="1" required><label for="confirmed" class="form-check-label">I confirm the displayed replacements and account action (<?=e($input['disposition'])?>).</label></div>
<button type="submit" class="btn btn-success">Confirm handover</button></form><?php else:?><p class="text-danger fw-semibold">Transfer blocked. Correct the reported issues or change the selection; no changes were made.</p><?php endif;?>
</div><?php endif;?>
<?php if($historyBatch):?><div class="card content-card p-3 p-lg-4 mb-4"><h2 class="h5">Transfer #<?=$historyId?> — <?=e($historyBatch['reason'])?></h2>
<p><?=e($historyBatch['created_at'])?> · <?=count($detail)?> complaints · <?=e($historyBatch['disposition'])?></p>
<?php if($historyBatch['remarks']!==''):?><p><?=e($historyBatch['remarks'])?></p><?php endif;?>
<div class="table-responsive"><table class="table table-sm"><thead><tr><th>Complaint</th><th>Replacement</th><th>Stage</th><th>Original deadline</th><th>Transferred</th></tr></thead><tbody>
<?php foreach($detail as $d):?><tr><td><?=e($d['reference_no']??$d['complaint_id'])?></td><td><?=e($d['replacement']??$d['new_officer_id'])?></td><td><?=(int)$d['escalation_stage']?></td><td><?=e($d['original_due_at']??'Not set')?></td><td><?=e($d['transferred_at'])?></td></tr><?php endforeach;?></tbody></table></div></div><?php endif;?>
<div class="card content-card p-3 p-lg-4"><h2 class="h5 fw-bold">Transfer history</h2><div class="table-responsive"><table class="table table-hover"><thead><tr><th>Transfer</th><th>Outgoing officer</th><th>Reason</th><th>Complaints</th><th>Approved by</th><th>Date</th><th></th></tr></thead><tbody>
<?php foreach($history as $h):?><tr><td>#<?=(int)$h['id']?></td><td><?=e($h['officer_name']??$h['source_officer_id'])?></td><td><?=e($h['reason'])?></td><td><?=(int)$h['complaint_count']?></td><td><?=e($h['full_name']??$h['approved_by'])?></td><td><?=e($h['created_at'])?></td><td><a href="<?=e(url('employee/officer-transfer.php?history='.(int)$h['id']))?>">View details</a></td></tr><?php endforeach;?>
<?php if(!$history):?><tr><td colspan="7" class="text-muted">No transfer records yet.</td></tr><?php endif;?></tbody></table></div></div>
<script>
(function(){
 const f=document.getElementById('handover-form'); if(!f)return;
 const reason=document.getElementById('reason'),disposition=document.getElementById('disposition'),scope=document.getElementById('scope'),method=document.getElementById('method');
 const search=document.getElementById('target-search'), single=document.getElementById('target-single');
 const singleBox=document.getElementById('target-single-box'),multiBox=document.getElementById('target-multiple-box');
 const checkboxes=Array.from(multiBox.querySelectorAll('input[type=checkbox]'));
 const options=Array.from(single.options).slice(1).map(o=>({value:o.value,label:o.textContent}));
 const labels=Array.from(multiBox.querySelectorAll('[data-target-option]'));
 const matches=(label,term)=>term.split(/\s+/).every(word=>label.toLowerCase().includes(word));
 const updateSelection=()=>{
   const selected=single.options[single.selectedIndex];
   document.getElementById('target-single-current').textContent=single.value&&selected?'Selected: '+selected.textContent:'';
   document.getElementById('target-multiple-count').textContent=checkboxes.filter(c=>c.checked).length+' officers selected';
 };
 const filter=()=>{
   const term=search.value.trim().toLowerCase(), value=single.value;
   let count=0;
   single.replaceChildren(new Option('Select a replacement officer',''));
   options.forEach(o=>{
     const match=matches(o.label,term);
     if(match)count++;
     if(match||o.value===value)single.add(new Option(o.label,o.value,false,o.value===value));
   });
   labels.forEach(label=>{label.hidden=!matches(label.textContent,term)&&!label.querySelector('input').checked;
     label.style.setProperty('display',label.hidden?'none':'flex','important');});
   document.getElementById('target-search-count').textContent=count+' matching officers';
   updateSelection();
 };
 const sync=()=>{
   const depart=['Retirement','Resignation','Suspension'].includes(reason.value);if(depart)disposition.value='disable';
   if(disposition.value==='disable')scope.value='all';
   document.getElementById('target-box').hidden=method.value==='automatic';
   singleBox.hidden=method.value!=='single';
   multiBox.hidden=method.value!=='multiple';
   single.disabled=method.value!=='single';single.required=method.value==='single';
   checkboxes.forEach(c=>c.disabled=method.value!=='multiple');
   document.getElementById('filter-box').hidden=scope.value!=='filtered';
   document.getElementById('selection-box').hidden=scope.value!=='selected';
   updateSelection();
 };
 [reason,disposition,scope,method].forEach(e=>e.addEventListener('change',sync));
 search.addEventListener('input',filter);
 single.addEventListener('change',updateSelection);
 checkboxes.forEach(c=>c.addEventListener('change',filter));
 f.addEventListener('submit',e=>{
   if(method.value==='multiple'&&checkboxes.filter(c=>c.checked).length<2){e.preventDefault();alert('Select at least two replacement officers.');return;}
   if(scope.value==='selected'&&!f.querySelector('input[name="ids[]"]:checked')){e.preventDefault();alert('Select at least one pending complaint from the list.');}
 });
 sync();
})();
</script>
<?php include __DIR__.'/../includes/employee-footer.php';?>
