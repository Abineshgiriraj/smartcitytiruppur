<?php
declare(strict_types=1);
/**
 * Read-only potential impact, not a reassignment plan.
 * Only review known ward differences for existing active officer candidates.
 * Missing wards: open cases in current mapped departments, narrowed to explicit
 * matching sheet departments when present. Other wards: only cases currently
 * owned by the candidate. No removals or future stage rules inferred.
 */
function igc_impact_scopes(array $comparison):array{
 $scopes=[];
 foreach($comparison as $i=>$r){
  if(empty($r['scope_valid'])||empty($r['officer_id'])||(!($r['missing']??[])&&!($r['extra']??[])))continue;
  if(!empty($r['department_difference']))continue;
  $deps=array_values(array_unique($r['departments']??[]));
  if(trim((string)($r['department']??''))!==''){
   $wanted=igc_department_keys($r['department']);
   $deps=array_values(array_filter($deps,static fn($n)=>count(array_intersect(igc_department_keys($n),$wanted))>0));
  }
  if(!$deps)continue;
  $scopes[$i]=['officer_id'=>(int)$r['officer_id'],'name'=>$r['current_name'],'zone'=>(int)$r['zone'],'missing'=>array_map('intval',$r['missing']??[]),'extra'=>array_map('intval',$r['extra']??[]),'departments'=>$deps,'department_inferred'=>trim((string)($r['department']??''))===''];
 }
 return $scopes;
}
function igc_impact_match(array $scopes,array $cases):array{
 $out=[];
 foreach($cases as $c){
  if((int)$c['is_deleted']!==0||in_array(strtolower((string)$c['status']),['resolved','closed','rejected'],true))continue;
  if(!preg_match('/\d+/',$c['ward_no'],$w)||!preg_match('/\d+/',$c['zone_no'],$z))continue;
  $ward=(int)$w[0];$zone=(int)$z[0];$matches=[];
  foreach($scopes as $i=>$s){
   if(!in_array($c['department_name'],$s['departments'],true))continue;
   if($zone===$s['zone']&&in_array($ward,$s['missing'],true))$matches[(string)$i]='New ward coverage';
   elseif((int)$c['assigned_officer_id']===$s['officer_id']&&in_array($ward,$s['extra'],true))$matches[(string)$i]='Existing coverage — review only';
  }
  if(!$matches)continue;
  $c['matches']=$matches;$out[]=$c;
  if(count($out)>5000)throw new RuntimeException('Impact exceeds 5,000 complaints. Compare a smaller source batch.');
 }
 return $out;
}
function igc_pending_impact(PDO $pdo,array $comparison):array{
 $scopes=igc_impact_scopes($comparison);
 if(!$scopes)return ['scopes'=>[],'cases'=>[]];
 if($pdo->inTransaction())throw new RuntimeException('Impact preview needs its own read-only transaction.');
 $pdo->exec('START TRANSACTION READ ONLY');
 try{
  // Ward/zone labels are read from authoritative active masters. No citizen details are selected.
  $sql="SELECT c.id,c.reference_no,c.status,c.is_deleted,c.assigned_officer_id,c.created_at,c.due_at,
  d.department_name,cc.category_name,z.zone_no,w.ward_no,o.officer_name,
  COALESCE((SELECT ce.level_no FROM complaint_escalations ce WHERE ce.complaint_id=c.id ORDER BY ce.escalated_at DESC,ce.id DESC LIMIT 1),1) AS stage_no
  FROM complaints c
  JOIN departments d ON d.id=c.department_id AND d.is_active=1
  JOIN complaint_categories cc ON cc.id=c.category_id AND cc.department_id=d.id AND cc.is_active=1
  JOIN wards w ON w.id=c.ward_id AND w.zone_id=c.zone_id AND w.is_active=1
  JOIN zones z ON z.id=c.zone_id AND z.is_active=1
  LEFT JOIN officers o ON o.id=c.assigned_officer_id
  WHERE c.is_deleted=0 AND c.status NOT IN ('Resolved','Closed','Rejected')
  ORDER BY c.created_at DESC,c.id DESC LIMIT 20001";
  $cases=$pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
  if(count($cases)>20000)throw new RuntimeException('Open workload exceeds preview safety limit. No partial preview returned.');
  return ['scopes'=>$scopes,'cases'=>igc_impact_match($scopes,$cases)];
 }finally{$pdo->exec('ROLLBACK');}
}
