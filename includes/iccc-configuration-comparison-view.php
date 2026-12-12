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
 <div class="border rounded p-3 mb-3 bg-light">
  <label class="form-label fw-semibold" for="igc-files">Upload officer responsibility files</label>
  <input class="form-control" id="igc-files" name="igc_files[]" type="file" accept=".csv,.xlsx" multiple required aria-describedby="igc-file-help">
  <div class="small text-muted mt-2" id="igc-file-help">Add up to five CSV or Excel files, one by one or together. Files already selected are retained until removed or submitted. Mix supported formats freely; CSV layout is detected from its contents, not its filename. Excel reads recognized responsibility tabs. CSV: 1 MB each; Excel: 8 MB each; total 16 MB (subject to PHP limits). Unsupported layouts are rejected for review. PDF import is not available yet.</div>
  <div id="igc-file-message" class="small mt-2" role="status"></div>
  <div id="igc-file-list" class="small mt-2" aria-live="polite"></div>
  <button type="button" class="btn btn-sm btn-outline-secondary mt-2" id="igc-clear-files" hidden>Clear all files</button>
 </div>
 <script>
 (function(){
  const input=document.getElementById('igc-files'),info=document.getElementById('igc-file-list'),message=document.getElementById('igc-file-message'),clear=document.getElementById('igc-clear-files');
  let queue=[],canAccumulate=false;
  try{const probe=new DataTransfer();input.files=probe.files;canAccumulate=true;}catch(e){}
  function tell(text,error){message.textContent=text;message.className='small mt-2 '+(error?'text-danger':'text-muted');}
  function key(f){return JSON.stringify([f.name,f.size,f.lastModified]);}
  function sync(){
   if(canAccumulate){const transfer=new DataTransfer();queue.forEach(f=>transfer.items.add(f));input.files=transfer.files;}
   input.setCustomValidity(queue.length>5?'Select at most five files.':'');
   info.replaceChildren();
   const heading=document.createElement('strong');heading.textContent=queue.length+' / 5 files selected';info.appendChild(heading);
   clear.hidden=queue.length===0;
   if(!queue.length)return;
   const ul=document.createElement('ul');ul.className='list-unstyled mb-0 mt-1';
   queue.forEach((f,i)=>{
    const li=document.createElement('li');li.className='d-flex align-items-center gap-2 py-1';
    const label=document.createElement('span');label.className='text-break';label.textContent=f.name+' ('+Math.max(1,Math.ceil(f.size/1024))+' KB)';li.appendChild(label);
    if(canAccumulate){
     const remove=document.createElement('button');remove.type='button';remove.className='btn btn-sm btn-outline-danger ms-auto';remove.textContent='Remove';remove.setAttribute('aria-label','Remove '+f.name);
     remove.addEventListener('click',function(){queue.splice(i,1);tell('',false);sync();});li.appendChild(remove);
    }
    ul.appendChild(li);
   });info.appendChild(ul);
  }
  input.addEventListener('change',function(){
   const picked=Array.from(input.files||[]);
   if(!canAccumulate){queue=picked;sync();tell('This browser requires selecting all files together.',false);return;}
   const next=queue.slice(),seen=new Set(queue.map(key));let duplicates=0;
   for(const f of picked){if(seen.has(key(f))){duplicates++;continue;}seen.add(key(f));next.push(f);}
   if(next.length>5){tell('Only five files can be selected. Your previous selection is retained. Remove a file first.',true);sync();return;}
   const invalid=next.find(f=>!/\.(csv|xlsx)$/i.test(f.name)||f.size<1||f.size>(/\.csv$/i.test(f.name)?1000000:8000000));
   if(invalid){tell('Unsupported or oversized file: '+invalid.name+'. Previous files retained.',true);sync();return;}
   if(next.reduce((n,f)=>n+f.size,0)>16000000){tell('Combined files exceed 16 MB. Previous files retained.',true);sync();return;}
   queue=next;sync();tell(duplicates?'Already-selected files were not added again.':'Choose Files again to add more, or remove a file below.',false);
  });
  clear.addEventListener('click',function(){queue=[];input.value='';sync();tell('',false);});
  sync();
  if(!canAccumulate)tell('This browser requires selecting all files together.',false);
 })();
 </script>
 <button class="btn btn-primary mt-2" type="submit"><i class="bi bi-search"></i> Analyse &amp; Compare Configuration</button>
 </form>
 <p class="small text-muted mt-2 mb-0">Files remain selected until submitted, removed or the page is refreshed. Comparison is temporary and read-only: no officer, complaint or draft records are saved.</p>
 <?php if($comparison!==null):?>
 <hr><h3 class="h5">Comparison results</h3><p class="small text-muted">Compared <?=count(array_unique(array_column($comparison,'source_file')))?> source file(s). Each row identifies its file, sheet format and original row number.</p>
 <div class="row g-2 mb-3">
 <?php foreach(['rows'=>'Source rows','active_ids'=>'Unique active phone candidates','ward_diff'=>'Valid-scope ward differences','identity_review'=>'Identity review rows','invalid_scope'=>'Unclear / invalid scope','department_diff'=>'Department text differences','designation_diff'=>'Designation review rows','zone_diff'=>'Zone differences'] as $key=>$label):?>
 <div class="col-6 col-md-3"><div class="border rounded p-2 h-100"><div class="small text-muted"><?=e($label)?></div><div class="h4 mb-0"><?=(int)$comparisonSummary[$key]?></div></div></div>
 <?php endforeach;?>
 </div>
 <p class="small text-muted">Identity review includes active phone matches with name differences. Counts may overlap. Extra wards are not removal instructions. No category-level change is inferred from these sheets.</p>
 <div class="row g-2 mb-3"><div class="col-md-5"><label class="form-label" for="igc-filter">Filter results</label><select class="form-select" id="igc-filter"><option value="all">All rows</option><option value="ward">Ward differences</option><option value="zone">Zone differences</option><option value="department">Department differences</option><option value="designation">Designation differences</option><option value="identity">Identity review</option><option value="scope">Unclear or invalid scope</option></select></div><div class="col-md-7"><label class="form-label" for="igc-search">Search officer / source / ward</label><input type="search" class="form-control" id="igc-search" placeholder="Search comparison results"></div></div>
 <div class="table-responsive"><table class="table table-bordered align-middle" id="igc-table"><thead><tr><th>Review</th><th>Source</th><th>Spreadsheet officer / identity</th><th>Current officer / designation</th><th>Current zone / wards</th><th>Uploaded zone / wards</th><th>Missing wards / other existing wards</th><th>Department / categories</th><th>Review notes</th></tr></thead><tbody>
 <?php foreach($comparison as $index=>$r):
 $flags=[];if($r['scope_valid']&&$r['officer_id']&&($r['missing']||$r['extra']))$flags[]='ward';if($r['zone_difference'])$flags[]='zone';if($r['department_difference'])$flags[]='department';if($r['designation_difference'])$flags[]='designation';if($r['status']!=='Phone and normalized name match')$flags[]='identity';if(!$r['scope_valid'])$flags[]='scope';?>
 <tr data-flags="<?=e(implode(' ',$flags))?>">
 <td><?php if(isset($impact['scopes'][$index])):?><input class="form-check-input igc-impact-select" type="checkbox" value="<?=(int)$index?>" aria-label="Include <?=e($r['name'])?> in pending impact preview"><?php else:?><span class="small text-muted">—</span><?php endif;?></td>
 <td><?=e($r['tab'])?><div class="small text-muted text-break"><?=e($r['source_file']??'')?></div><div class="small text-muted">Row <?=(int)$r['row']?></div></td>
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
 <?php include __DIR__.'/iccc-pending-impact-view.php'; ?>
 <div class="alert alert-info mb-0">Comparison and impact preview only — existing complaints modified: 0. <?=!empty($comparisonOnly)?'Live activation requires an approved maintenance window.':'Review the activation section below to validate exact Level 1 changes.'?></div>
 <script>
 (function(){const filter=document.getElementById('igc-filter'),search=document.getElementById('igc-search'),rows=Array.from(document.querySelectorAll('#igc-table tbody tr')),status=document.getElementById('igc-visible');function refresh(){let n=0;const q=search.value.trim().toLowerCase();rows.forEach(r=>{const ok=(filter.value==='all'||r.dataset.flags.split(' ').includes(filter.value))&&(!q||r.textContent.toLowerCase().includes(q));r.hidden=!ok;if(ok)n++;});status.textContent=n+' of '+rows.length+' source rows shown';}filter.addEventListener('change',refresh);search.addEventListener('input',refresh);refresh();})();
 </script>
 <?php endif;?>
</section>
