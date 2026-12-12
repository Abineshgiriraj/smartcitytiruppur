<?php
if(!isset($impact)||$impact===null){
 if(!empty($impactError))echo '<div class="alert alert-warning mt-3">'.e($impactError).'</div>';
 return;
}
?>
<section class="border rounded p-3 my-3" id="igc-impact">
 <h3 class="h5">Pending complaint impact preview</h3>
 <p class="small text-muted">Select responsibility rows in the comparison table to see potentially affected pending complaints. Selection is for review only; it is not identity approval or transfer authorization. No officer is assigned by this preview.</p>
 <div class="d-flex gap-2 flex-wrap mb-3"><button type="button" class="btn btn-sm btn-outline-primary" id="igc-impact-all">Select all previewable rows</button><button type="button" class="btn btn-sm btn-outline-secondary" id="igc-impact-none">Clear selection</button></div>
 <div class="row g-2 mb-3">
 <div class="col-md-4"><div class="border rounded p-2"><div class="small text-muted">Selected responsibility rows</div><div class="h4" id="igc-impact-selected">0</div></div></div>
 <div class="col-md-4"><div class="border rounded p-2"><div class="small text-muted">Distinct potentially affected pending complaints</div><div class="h4" id="igc-impact-count">0</div></div></div>
 <div class="col-md-4"><div class="border rounded p-2"><div class="small text-muted">Complaints modified</div><div class="h4">0</div></div></div>
 </div>
 <div class="d-flex flex-wrap gap-3 mb-2" aria-label="Selected complaints by recorded stage"><?php for($stage=1;$stage<=6;$stage++):?><span class="border rounded px-2 py-1">L<?=$stage?>: <strong data-stage-count="<?=$stage?>">0</strong></span><?php endfor;?><span class="border rounded px-2 py-1">Other: <strong data-stage-count="other">0</strong></span></div>
 <p class="small text-muted">Preview covers missing ward mappings within current mapped departments (explicit sheet department narrows the scope when available), and currently owned complaints in other existing wards. Blank sheet departments use current mappings only as a provisional review scope. Other wards are not automatic removal instructions. Department mismatches and unresolved identities require separate review. Counts are not confirmed transfer counts.</p>
 <div class="table-responsive"><table class="table table-sm table-bordered" id="igc-impact-table"><thead><tr><th>Complaint</th><th>Department / category</th><th>Zone / ward</th><th>Current officer</th><th>Recorded stage</th><th>Registered / deadline</th><th>Candidate responsibility — review only</th></tr></thead><tbody>
 <?php foreach($impact['cases'] as $c):?>
 <tr hidden data-stage="<?=(int)$c['stage_no']?>" data-scope="<?=e(implode(' ',array_keys($c['matches'])))?>">
 <td><?=e((string)$c['reference_no'])?><div class="small">#<?=(int)$c['id']?> · <?=e((string)$c['status'])?></div></td>
 <td><?=e($c['department_name'])?><div><?=e($c['category_name'])?></div></td><td><?=e($c['zone_no'].' / '.$c['ward_no'])?></td>
 <td><?=e($c['officer_name']??'Unassigned')?><?php if($c['assigned_officer_id']):?> #<?=(int)$c['assigned_officer_id']?><?php endif;?></td>
 <td>L<?=(int)$c['stage_no']?></td><td><?=e((string)$c['created_at'])?><div><?=e($c['due_at']??'No deadline')?></div></td>
 <td><?php foreach($c['matches'] as $idx=>$kind):?><div data-review-scope="<?=(int)$idx?>" hidden><?=e($impact['scopes'][$idx]['name'].' — '.$kind)?><?php if($impact['scopes'][$idx]['department_inferred']):?> <span class="small text-muted">(department provisional)</span><?php endif;?></div><?php endforeach;?></td>
 </tr>
 <?php endforeach;?>
 </tbody></table></div>
 <p class="small text-muted" id="igc-impact-status" aria-live="polite">Select rows above to review potential impact.</p>
 <div class="alert alert-warning mb-0">Before applying changes, confirm identities, department/category authority, the correct current-stage officer, and original deadline. Closed and rejected complaints are excluded. No registration dates, assignments, stages or history are changed.</div>
</section>
<script>
(function(){
 const root=document.getElementById('igc-impact'),checks=Array.from(document.querySelectorAll('.igc-impact-select')),rows=Array.from(root.querySelectorAll('#igc-impact-table tbody tr'));
 function refresh(){
  const selected=new Set(checks.filter(x=>x.checked).map(x=>x.value));let n=0;const stages={1:0,2:0,3:0,4:0,5:0,6:0,other:0};
  rows.forEach(row=>{
   const match=row.dataset.scope.split(' ').some(x=>selected.has(x));row.hidden=!match;if(match){n++;const k=row.dataset.stage;stages[Object.prototype.hasOwnProperty.call(stages,k)?k:'other']++;}
   row.querySelectorAll('[data-review-scope]').forEach(x=>x.hidden=!selected.has(x.dataset.reviewScope));
  });
  root.querySelector('#igc-impact-selected').textContent=selected.size;root.querySelector('#igc-impact-count').textContent=n;
  root.querySelectorAll('[data-stage-count]').forEach(el=>el.textContent=stages[el.dataset.stageCount]);
  root.querySelector('#igc-impact-status').textContent=selected.size?(n+' distinct pending complaints in selected review scopes. No transfers applied.'):'Select rows above to review potential impact.';
 }
 checks.forEach(x=>x.addEventListener('change',refresh));
 root.querySelector('#igc-impact-all').addEventListener('click',()=>{checks.forEach(x=>x.checked=true);refresh();});
 root.querySelector('#igc-impact-none').addEventListener('click',()=>{checks.forEach(x=>x.checked=false);refresh();});
 refresh();
})();
</script>
