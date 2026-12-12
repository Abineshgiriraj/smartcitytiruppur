<?php
if(empty($canPreview))return;
?>
<section id="igc-activation" class="card content-card p-3 mb-3">
<h2 class="h5"><?=!empty($comparisonOnly)?'Exact Level 1 Configuration Preview — LIVE (read-only)':'Apply Configuration Changes — local trial'?></h2>
<p>Only exact Level 1 category/ward rules and eligible pending Level 1 handovers. This does not replace general ward, department, category, designation or zone mappings. Higher stages, closed and rejected complaints remain unchanged.</p>
<?php if(!$activationReady&&empty($comparisonOnly)):?><div class="alert alert-warning">Activation setup is not ready. Install the two local migrations and verify all required tables use InnoDB, the exact-rule unique key exists and no unreviewed write-table triggers are installed. Do not remove triggers automatically.</div><?php endif;?>
<?php if($activationError):?><div class="alert alert-warning"><?=e($activationError)?></div><?php endif;?>
<?php if(isset($_GET['activation'])&&$activationReady):
 $aid=max(0,(int)$_GET['activation']);$record=handover_query($pdo,'SELECT id,order_reference,applied_at,plan_json FROM iccc_configuration_activations WHERE id=?',[$aid])[0]??null;
 if($record):$audit=json_decode($record['plan_json'],true);?>
<div class="alert alert-success">Activation #<?=(int)$record['id']?> · <?=e($record['order_reference'])?> · <?=e($record['applied_at'])?>. <?=count($audit['rules'])?> exact rules; <?=count($audit['items'])?> pending handovers; <?=count($audit['higher'])?> higher-stage complaints left unchanged.</div>
<?php endif;endif;?>
<?php if(($activationReady||!empty($comparisonOnly))&&$activationOptions):?>
<form method="post" action="routing-configuration.php#igc-activation" id="igc-rule-form">
<?=csrf_field()?><input type="hidden" name="source_type" value="validate_iccc_activation"><input type="hidden" name="slot_keys_json" id="igc-slot-json" value="">
<p class="small text-muted">Select the exact categories and wards authorized by the official order. A blank department in the source is provisional. Verify names and department authority; selection is not automatic approval. Select up to <?=igc_max_rule_options()?> generated exact rules per batch. Conflicting slots or blocked handovers stop the entire batch. Maximum 1,000 pending transfers per activation.</p>
<input class="form-control mb-2" type="search" id="igc-slot-search" placeholder="Filter officer, department, category or ward">
<div class="d-flex gap-2 flex-wrap mb-2"><button class="btn btn-sm btn-primary" type="button" id="igc-slot-all">Select all rules (<?=count($activationOptions)?>)</button><button class="btn btn-sm btn-outline-primary" type="button" id="igc-slot-visible">Select filtered rules</button><button class="btn btn-sm btn-outline-secondary" type="button" id="igc-slot-clear">Clear selection</button><span class="small align-self-center" id="igc-slot-count" aria-live="polite"></span></div>
<div class="table-responsive" style="max-height:420px;overflow:auto"><table class="table table-sm table-bordered" id="igc-slot-table"><thead><tr><th>Select</th><th>Officer</th><th>Department / category</th><th>Zone / ward</th><th>Source</th></tr></thead><tbody>
<?php foreach($activationOptions as $key=>$r):?><tr><td><input type="checkbox" value="<?=e($key)?>" <?=in_array($key,$activationSelectedKeys??[],true)?'checked':''?> data-slot="<?=e(igc_slot_key($r))?>" aria-label="Select <?=e($r['name'].' '.$r['category_name'].' '.$r['ward_no'])?>"></td><td><?=e($r['name'].' (#'.$r['new_officer_id'].')')?> <small><?=e($r['designation'])?></small></td><td><?=e($r['department_name'])?><div><?=e($r['category_name'])?></div></td><td><?=e($r['zone_no'].' / '.$r['ward_no'])?></td><td>Comparison row <?=(int)$r['source_row']+1?><?=$r['department_provisional']?' — provisional department':''?></td></tr><?php endforeach;?>
</tbody></table></div>
<?php if(empty($comparisonOnly)):?><label class="form-label mt-2">Official order reference</label><input class="form-control" name="activation_reference" required minlength="8" maxlength="255" value="<?=e($activationRef)?>">
<label class="d-block mt-2"><input type="checkbox" name="verified" value="1" required> I have verified the officer identity and official category/ward authority for every selected rule.</label>
<?php else:?><p class="small text-muted mt-2">This preview does not approve any officer or authorize any transfer. Live publishing is disabled.</p><?php endif;?>
<button class="btn btn-primary mt-2"><?=!empty($comparisonOnly)?'Preview Exact Rules &amp; Pending Transfers':'Validate Configuration Changes'?></button></form>
<noscript><p class="text-danger">Enable JavaScript to select and validate routing rules.</p></noscript>
<script>(function(){
const s=document.getElementById('igc-slot-search'),rows=Array.from(document.querySelectorAll('#igc-slot-table tbody tr')),checks=rows.map(r=>r.querySelector('input[type=checkbox]')),count=document.getElementById('igc-slot-count'),form=document.getElementById('igc-rule-form'),payload=document.getElementById('igc-slot-json');
function refresh(){
 const selected=checks.filter(c=>c.checked),seen=new Set(),conflicts=new Set();
 selected.forEach(c=>{if(seen.has(c.dataset.slot))conflicts.add(c.dataset.slot);seen.add(c.dataset.slot);});
 payload.value=JSON.stringify(selected.map(c=>c.value));
 count.textContent=selected.length+' / '+checks.length+' selected'+(conflicts.size?' · '+conflicts.size+' conflicting slot(s) — resolve before validating':'');
 count.classList.toggle('text-danger',conflicts.size>0);
 return {selected,conflicts};
}
s.addEventListener('input',()=>rows.forEach(r=>r.hidden=!r.textContent.toLowerCase().includes(s.value.toLowerCase())));
checks.forEach(c=>c.addEventListener('change',refresh));
document.getElementById('igc-slot-all').addEventListener('click',()=>{checks.forEach(c=>c.checked=true);refresh();});
document.getElementById('igc-slot-visible').addEventListener('click',()=>{rows.filter(r=>!r.hidden).forEach(r=>r.querySelector('input').checked=true);refresh();});
document.getElementById('igc-slot-clear').addEventListener('click',()=>{checks.forEach(c=>c.checked=false);refresh();});
form.addEventListener('submit',event=>{
 const state=refresh();
 if(!state.selected.length||state.conflicts.size){event.preventDefault();count.textContent=state.conflicts.size?'Resolve '+state.conflicts.size+' conflicting slot(s): select only one officer for each category, ward and stage.':'Select at least one rule.';count.classList.add('text-danger');count.scrollIntoView({block:'nearest'});}
});
refresh();
})();</script>
<?php elseif($activationReady||!empty($comparisonOnly)):?><p>Upload and compare the responsibility files to generate exact rule options. Only known active phone candidates with new ward coverage, valid policy role and current department/category authority qualify.</p><?php endif;?>
<?php if($activationPlan!==null):?>
<hr><h3 class="h6">Validated activation preview</h3>
<p><?=count($activationPlan['rules'])?> exact rules · <?=count($activationPlan['items'])?> pending transfers · <?=count($activationPlan['higher'])?> higher-stage cases unchanged · <?=count($activationPlan['blocked'])?> blocks.</p>
<?php if(!$activationPlan['rules']&&!$activationPlan['blocked']):?><div class="alert alert-info">These exact rules already point to the selected officers and no Level 1 handover is needed. Nothing to apply.</div><?php endif;?>
<?php if($activationPlan['blocked']):?><div class="alert alert-danger"><?php foreach($activationPlan['blocked'] as $reason):?><div><?=e($reason)?></div><?php endforeach;?></div><?php endif;?>
<div class="table-responsive"><table class="table table-sm"><thead><tr><th>Rule</th><th>Prior exact officer</th><th>New officer</th><th>Stage days</th></tr></thead><tbody><?php foreach($activationPlan['rules'] as $r):?><tr><td><?=e($r['department_name'].' / '.$r['category_name'].' / '.$r['ward_no'])?></td><td><?=e($r['prior']?'#'.$r['prior']['officer_id']:'No exact rule')?></td><td><?=e($r['name'].' (#'.$r['new_officer_id'].')')?></td><td><?=(int)$r['days']?></td></tr><?php endforeach;?></tbody></table></div>
<div class="table-responsive"><table class="table table-sm"><thead><tr><th>Pending reference</th><th>Current officer ID</th><th>Replacement</th><th>Original deadline</th></tr></thead><tbody><?php foreach($activationPlan['items'] as $i):?><tr><td><?=e($i['case']['reference_no'])?></td><td><?=(int)$i['case']['assigned_officer_id']?></td><td><?=e($i['name'])?></td><td><?=e($i['case']['due_at'])?></td></tr><?php endforeach;?></tbody></table></div>
<?php if($activationPlan['higher']):?><details><summary>Higher-stage complaints not transferred (<?=count($activationPlan['higher'])?>)</summary><?php foreach($activationPlan['higher'] as $c):?><div><?=e($c['reference_no'])?> · L<?=(int)$c['stage']?> · officer #<?=(int)$c['officer']?></div><?php endforeach;?></details><?php endif;?>
<?php if(!empty($comparisonOnly)&&!empty($liveExportToken)):?><form method="post" action="routing-configuration.php" class="mt-3"><?=csrf_field()?><input type="hidden" name="source_type" value="export_iccc_preview"><input type="hidden" name="export_token" value="<?=e($liveExportToken)?>"><button class="btn btn-outline-primary">Download Reviewed LIVE Plan (JSON)</button><p class="small text-muted mt-2">Confidential internal review file. Contains exact officer and complaint IDs, deadlines and plan fingerprint. Not approval. A server operator must verify the official order and revalidate this exact plan during controlled maintenance.</p></form><?php endif;?>
<?php if($activationReady&&$activationToken!==''):?><form method="post" action="routing-configuration.php#igc-activation" class="mt-3"><?=csrf_field()?><input type="hidden" name="source_type" value="apply_iccc_activation"><input type="hidden" name="activation_token" value="<?=e($activationToken)?>"><label class="d-block"><input type="checkbox" name="confirmed" value="1" required> Confirm this exact preview. I am using an isolated local database with no concurrent registration or manual master changes.</label><button class="btn btn-success mt-2">Approve &amp; Apply Configuration</button></form><?php endif;?>
<?php endif;?>
<?php if($activationReady):$history=handover_query($pdo,'SELECT id,order_reference,applied_at,approved_by FROM iccc_configuration_activations ORDER BY id DESC LIMIT 50');if($history):?><details class="mt-3"><summary>Local activation history</summary><div class="table-responsive"><table class="table table-sm"><thead><tr><th>Batch</th><th>Order</th><th>Applied at</th><th>Approved by</th></tr></thead><tbody><?php foreach($history as $r):?><tr><td><a href="?activation=<?=(int)$r['id']?>#igc-activation">#<?=(int)$r['id']?></a></td><td><?=e($r['order_reference'])?></td><td><?=e($r['applied_at'])?></td><td>#<?=(int)$r['approved_by']?></td></tr><?php endforeach;?></tbody></table></div></details><?php endif;endif;?>
</section>
