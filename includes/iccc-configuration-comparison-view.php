<?php
/** Included by routing-configuration.php only after role/CSRF checks. */
if(!isset($canEdit,$comparisonSummary)||!$canEdit)return;
// A null comparison is the initial GET state, not a reason to hide the form.
$comparison=$comparison??null;
?>
<section class="card content-card p-3 mb-3" id="igc-compare">
 <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-2">
  <h2 class="h5 mb-0">ICCC Grievance — Compare officer responsibilities</h2><span class="badge bg-success">Read-only</span>
 </div>
 <p class="text-muted">Upload the existing spreadsheet without converting it to database IDs. No effective date or official order is needed just to compare. Prefer the three CSV exports to avoid uploading unrelated complaint or contact tabs.</p>
 <div class="border rounded p-3 mb-3">
 <h3 class="h6">Officer responsibility reference templates</h3>
 <div class="d-flex flex-wrap gap-2 mb-2">
 <?php if(class_exists('ZipArchive')&&class_exists('DOMDocument')):?><a class="btn btn-outline-success" href="?download=xlsx">Download Excel template</a><?php endif;?>
 <a class="btn btn-outline-success" href="?download=csv">Download CSV template</a>
 </div>
 <div class="table-responsive"><table class="table table-sm table-bordered mb-2"><thead><tr><?php foreach(igc_reference_headers() as $label):?><th><?=e($label)?></th><?php endforeach;?></tr></thead><tbody><tr><td>1</td><td>Example officer</td><td>AE/JE</td><td>Enter official number</td><td>1, 9, 10</td><td>Engineering - Works</td></tr></tbody></table></div>
 <p class="small text-muted mb-0">Example only. Both downloads have the same blank headers. Enter a zone, employee name, designation, contact, wards and department per row. Use comma-separated ward numbers or ZONE 1 FULL, changing the zone number as needed. No database IDs required.</p>
 </div>
 <form method="post" enctype="multipart/form-data" action="routing-configuration.php#igc-compare">
 <?=csrf_field()?><input type="hidden" name="source_type" value="compare_iccc">
 <div class="mb-3"><label class="form-label" for="igc_reference">Common officer responsibility CSV (new template)</label><input type="file" class="form-control" name="igc_reference" id="igc_reference" accept=".csv"></div>
 <h3 class="h6">OR existing ICCC Grievance CSV exports</h3>
 <div class="row g-3">
  <?php foreach(['igc_si'=>['SI','si'],'igc_ae'=>['AE/JE','ae'],'igc_bc'=>['BILL COLLECTORS','bc']] as $key=>$opt):?>
   <div class="col-md-4"><label class="form-label" for="<?=$key?>"><?=e($opt[0])?> CSV</label><input class="form-control" id="<?=$key?>" name="<?=$key?>" type="file" accept=".csv"><a class="small" href="?download=iccc-<?=$opt[1]?>">Download blank CSV format</a></div>
  <?php endforeach;?>
 </div>
 <?php if(class_exists('ZipArchive')&&class_exists('DOMDocument')):?><div class="mt-3"><label for="igc_workbook" class="form-label">OR Excel workbook (.xlsx)</label><input class="form-control" type="file" id="igc_workbook" name="igc_workbook" accept=".xlsx"><p class="small text-muted mt-1">Reads the new Officer Responsibilities sheet or the existing SI, AE/JE and BILL COLLECTORS columns A:F. Other tabs are not compared. Max 8 MB, subject to PHP upload limits. If a full workbook is too large, export the individual tabs as CSV.</p></div><?php endif;?>
 <p class="small text-muted">Choose only one mode: common CSV, original CSV tabs, or Excel workbook.</p>
 <button class="btn btn-primary mt-2" type="submit"><i class="bi bi-search"></i> Analyse &amp; Compare Configuration</button>
 </form>
 <p class="small text-muted mt-2 mb-0">Uploaded files are temporary. No officer or complaint records, draft rows or mappings are saved by this comparison.</p>
 <?php if($comparison!==null):?>
 <hr><h3 class="h5">Comparison results</h3>
 <div class="row g-2 mb-3">
 <?php foreach(['rows'=>'Source rows','active_ids'=>'Unique active phone candidates','ward_diff'=>'Valid-scope ward differences','identity_review'=>'Identity review rows','invalid_scope'=>'Unclear / invalid scope','department_diff'=>'Department text differences','designation_diff'=>'Designation review rows','zone_diff'=>'Zone differences'] as $key=>$label):?>
 <div class="col-6 col-md-3"><div class="border rounded p-2 h-100"><div class="small text-muted"><?=e($label)?></div><div class="h4 mb-0"><?=(int)$comparisonSummary[$key]?></div></div></div>
 <?php endforeach;?>
 </div>
 <p class="small text-muted">Identity review includes active phone matches with name differences. Counts may overlap. Extra wards are not removal instructions. No category-level change is inferred from these sheets.</p>
 <div class="row g-2 mb-3"><div class="col-md-5"><label class="form-label" for="igc-filter">Filter results</label><select class="form-select" id="igc-filter"><option value="all">All rows</option><option value="ward">Ward differences</option><option value="zone">Zone differences</option><option value="department">Department differences</option><option value="designation">Designation differences</option><option value="identity">Identity review</option><option value="scope">Unclear or invalid scope</option></select></div><div class="col-md-7"><label class="form-label" for="igc-search">Search officer / source / ward</label><input type="search" class="form-control" id="igc-search" placeholder="Search comparison results"></div></div>
 <div class="table-responsive"><table class="table table-bordered align-middle" id="igc-table"><thead><tr><th>Source</th><th>Spreadsheet officer / identity</th><th>Current officer / designation</th><th>Current zone / wards</th><th>Uploaded zone / wards</th><th>Missing wards / other existing wards</th><th>Department / categories</th><th>Review notes</th></tr></thead><tbody>
 <?php foreach($comparison as $r):
 $flags=[];if($r['scope_valid']&&$r['officer_id']&&($r['missing']||$r['extra']))$flags[]='ward';if($r['zone_difference'])$flags[]='zone';if($r['department_difference'])$flags[]='department';if($r['designation_difference'])$flags[]='designation';if($r['status']!=='Phone and normalized name match')$flags[]='identity';if(!$r['scope_valid'])$flags[]='scope';?>
 <tr data-flags="<?=e(implode(' ',$flags))?>">
 <td><?=e($r['tab'])?><div class="small text-muted">Row <?=(int)$r['row']?></div></td>
 <td><strong><?=e($r['name']?:'Missing name')?></strong><div><?=e($r['role']?:'Not stated')?></div><div class="small text-muted"><?=e($r['status'])?></div><?php if($r['candidate_ids']):?><div class="small">Candidate IDs: <?=e(implode(', ',$r['candidate_ids']))?></div><?php endif;?></td>
 <td><?=e($r['current_name']?:'Not resolved')?><?php if($r['officer_id']):?> <small>#<?=(int)$r['officer_id']?></small><?php endif;?><div class="small"><?=e($r['designation'])?></div></td>
 <td>Zone: <?=e(implode(', ',$r['current_zones'])?:'—')?><div>Wards: <?=e(implode(', ',$r['current_wards'])?:'—')?></div></td>
 <td>Zone: <?=e($r['zone']?(string)$r['zone']:'Unknown')?><div><?=e($r['scope']?:'Not stated')?></div><?php if(!$r['scope_valid']):?><span class="badge bg-warning text-dark">Review scope</span><?php endif;?></td>
 <td><?php if($r['scope_valid']&&$r['officer_id']):?><div>Not mapped: <?=e(implode(', ',$r['missing'])?:'—')?></div><div class="small text-muted">Other existing: <?=e(implode(', ',$r['extra'])?:'—')?></div><?php else:?>Not comparable<?php endif;?></td>
 <td><div>Sheet: <?=e($r['department']?:'Not explicit')?></div><div>Current: <?=e(implode(' | ',$r['departments'])?:'—')?></div><?php if($r['categories']):?><details class="small"><summary>Current categories (<?=count($r['categories'])?>)</summary><?=e(implode(' | ',$r['categories']))?></details><?php endif;?></td>
 <td class="small"><?=e(implode(' · ',$r['notes'])?:'No additional flags; verify official responsibility before approval.')?></td>
 </tr>
 <?php endforeach;?>
 </tbody></table></div>
 <p class="small text-muted" id="igc-visible" aria-live="polite"></p>
 <div class="alert alert-info mb-0">Comparison only — existing complaints modified: 0. Publishing new configuration remains disabled until version-aware routing is implemented and verified.</div>
 <script>
 (function(){const filter=document.getElementById('igc-filter'),search=document.getElementById('igc-search'),rows=Array.from(document.querySelectorAll('#igc-table tbody tr')),status=document.getElementById('igc-visible');function refresh(){let n=0;const q=search.value.trim().toLowerCase();rows.forEach(r=>{const ok=(filter.value==='all'||r.dataset.flags.split(' ').includes(filter.value))&&(!q||r.textContent.toLowerCase().includes(q));r.hidden=!ok;if(ok)n++;});status.textContent=n+' of '+rows.length+' source rows shown';}filter.addEventListener('change',refresh);search.addEventListener('input',refresh);refresh();})();
 </script>
 <?php endif;?>
</section>
