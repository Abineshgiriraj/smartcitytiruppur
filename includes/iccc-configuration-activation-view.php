<?php
if(!isset($canActivate)||!$canActivate)return;
?>
<section id="igc-activation" class="card content-card p-3 mb-3">
<h2 class="h5">Apply Configuration Changes — local trial</h2>
<p>Only exact Level 1 category/ward rules and eligible pending Level 1 handovers. This does not replace general ward, department, category, designation or zone mappings. Higher stages, closed and rejected complaints remain unchanged.</p>
<?php if(!$activationReady):?><div class="alert alert-warning">Install the local officer handover and ICCC activation audit migrations before applying.</div><?php endif;?>
<?php if($activationError):?><div class="alert alert-warning"><?=e($activationError)?></div><?php endif;?>
<?php if(isset($_GET['activation'])&&$activationReady):
 $aid=max(0,(int)$_GET['activation']);$record=handover_query($pdo,'SELECT id,order_reference,applied_at,plan_json FROM iccc_configuration_activations WHERE id=?',[$aid])[0]??null;
 if($record):$audit=json_decode($record['plan_json'],true);?>
<div class="alert alert-success">Activation #<?=(int)$record['id']?> · <?=e($record['order_reference'])?> · <?=e($record['applied_at'])?>. <?=count($audit['rules'])?> exact rules; <?=count($audit['items'])?> pending handovers; <?=count($audit['higher'])?> higher-stage complaints left unchanged.</div>
<?php endif;endif;?>
<?php if($activationReady&&$activationOptions):?>
<form method="post" action="routing-configuration.php#igc-activation">
<?=csrf_field()?><input type="hidden" name="source_type" value="validate_iccc_activation">
<p class="small text-muted">Select the exact categories and wards authorized by the official order. A blank department in the source is provisional. Verify names and department authority; selection is not automatic approval. Maximum 200 rules per batch.</p>
<input class="form-control mb-2" type="search" id="igc-slot-search" placeholder="Filter officer, department, category or ward">
<div class="table-responsive" style="max-height:420px;overflow:auto"><table class="table table-sm table-bordered" id="igc-slot-table"><thead><tr><th>Select</th><th>Officer</th><th>Department / category</th><th>Zone / ward</th><th>Source</th></tr></thead><tbody>
<?php foreach($activationOptions as $key=>$r):?><tr><td><input type="checkbox" name="slot_keys[]" value="<?=e($key)?>" aria-label="Select <?=e($r['name'].' '.$r['category_name'].' '.$r['ward_no'])?>"></td><td><?=e($r['name'].' (#'.$r['new_officer_id'].')')?> <small><?=e($r['designation'])?></small></td><td><?=e($r['department_name'])?><div><?=e($r['category_name'])?></div></td><td><?=e($r['zone_no'].' / '.$r['ward_no'])?></td><td>Comparison row <?=(int)$r['source_row']+1?><?=$r['department_provisional']?' — provisional department':''?></td></tr><?php endforeach;?>
</tbody></table></div>
<label class="form-label mt-2">Official order reference</label><input class="form-control" name="activation_reference" required minlength="8" maxlength="255" value="<?=e($activationRef)?>">
<label class="d-block mt-2"><input type="checkbox" name="verified" value="1" required> I have verified the officer identity and official category/ward authority for every selected rule.</label>
<button class="btn btn-primary mt-2">Validate Configuration Changes</button></form>
<script>(function(){const s=document.getElementById('igc-slot-search');s.addEventListener('input',()=>document.querySelectorAll('#igc-slot-table tbody tr').forEach(r=>r.hidden=!r.textContent.toLowerCase().includes(s.value.toLowerCase())));})();</script>
<?php elseif($activationReady):?><p>Upload and compare the responsibility files to generate exact rule options. Only known active phone candidates with new ward coverage, valid policy role and current department/category authority qualify.</p><?php endif;?>
<?php if($activationPlan!==null):?>
<hr><h3 class="h6">Validated activation preview</h3>
<p><?=count($activationPlan['rules'])?> exact rules · <?=count($activationPlan['items'])?> pending transfers · <?=count($activationPlan['higher'])?> higher-stage cases unchanged · <?=count($activationPlan['blocked'])?> blocks.</p>
<?php if($activationPlan['blocked']):?><div class="alert alert-danger"><?php foreach($activationPlan['blocked'] as $reason):?><div><?=e($reason)?></div><?php endforeach;?></div><?php endif;?>
<div class="table-responsive"><table class="table table-sm"><thead><tr><th>Rule</th><th>Prior exact officer</th><th>New officer</th><th>Stage days</th></tr></thead><tbody><?php foreach($activationPlan['rules'] as $r):?><tr><td><?=e($r['department_name'].' / '.$r['category_name'].' / '.$r['ward_no'])?></td><td><?=e($r['prior']?'#'.$r['prior']['officer_id']:'No exact rule')?></td><td><?=e($r['name'].' (#'.$r['new_officer_id'].')')?></td><td><?=(int)$r['days']?></td></tr><?php endforeach;?></tbody></table></div>
<div class="table-responsive"><table class="table table-sm"><thead><tr><th>Pending reference</th><th>Current officer ID</th><th>Replacement</th><th>Original deadline</th></tr></thead><tbody><?php foreach($activationPlan['items'] as $i):?><tr><td><?=e($i['case']['reference_no'])?></td><td><?=(int)$i['case']['assigned_officer_id']?></td><td><?=e($i['name'])?></td><td><?=e($i['case']['due_at'])?></td></tr><?php endforeach;?></tbody></table></div>
<?php if($activationPlan['higher']):?><details><summary>Higher-stage complaints not transferred (<?=count($activationPlan['higher'])?>)</summary><?php foreach($activationPlan['higher'] as $c):?><div><?=e($c['reference_no'])?> · L<?=(int)$c['stage']?> · officer #<?=(int)$c['officer']?></div><?php endforeach;?></details><?php endif;?>
<?php if($activationToken!==''):?><form method="post" action="routing-configuration.php#igc-activation" class="mt-3"><?=csrf_field()?><input type="hidden" name="source_type" value="apply_iccc_activation"><input type="hidden" name="activation_token" value="<?=e($activationToken)?>"><label class="d-block"><input type="checkbox" name="confirmed" value="1" required> Confirm this exact preview. I am using an isolated local database with no concurrent registration or manual master changes.</label><button class="btn btn-success mt-2">Approve &amp; Apply Configuration</button></form><?php endif;?>
<?php endif;?>
</section>
