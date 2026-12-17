<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(403);exit(2);}
$base=strtolower(str_replace('\\','/',(string)realpath(dirname(__DIR__))));
if($base!=='d:/xampp/htdocs/smartcitytiruppur'||strtoupper(gethostname())!=='ICCCSERVER1'){
 fwrite(STDERR,"LIVE server and project path required.\n");exit(2);
}
$opts=getopt('', ['expect-db:','reference:','all-statuses','report:']);
if(($opts['expect-db']??'')!=='smartcitytiruppur'){fwrite(STDERR,"--expect-db=smartcitytiruppur required.\n");exit(2);}
$ref=$opts['reference']??null;$file=$opts['report']??null;
if(($ref!==null&&(!is_string($ref)||!preg_match('/^[A-Za-z0-9-]{1,25}$/D',$ref)))||
 ($file!==null&&(!is_string($file)||!preg_match('~^D:[/\\\\]xampp[/\\\\]backups[/\\\\][A-Za-z0-9_-]+\.csv$~iD',$file)))||
 ($ref===null&&$file===null)){fwrite(STDERR,"Use --reference=REF or --report=D:/xampp/backups/NAME.csv.\n");exit(2);}
require_once dirname(__DIR__).'/includes/bootstrap.php';
require_once dirname(__DIR__).'/includes/officer-authority.php';
require_once dirname(__DIR__).'/includes/pdf-escalation-policy.php';
require_once dirname(__DIR__).'/includes/allocation-workspace.php';
$pdo=db();
if(DB_NAME!=='smartcitytiruppur'||!in_array(strtolower(DB_HOST),['localhost','127.0.0.1','::1'],true)||
 $pdo->query('SELECT DATABASE()')->fetchColumn()!=='smartcitytiruppur'||
 strtoupper((string)$pdo->query('SELECT @@hostname')->fetchColumn())!=='ICCCSERVER1'){
 fwrite(STDERR,"Wrong database.\n");exit(2);
}
function route_audit_query(PDO $pdo,string $sql,array $params):array{
 $q=$pdo->prepare($sql);$q->execute($params);return $q->fetchAll(PDO::FETCH_ASSOC);
}
function route_audit_context(PDO $pdo,array $c):array{
 $dep=(int)$c['department_id'];$cat=(int)$c['category_id'];$zone=(int)$c['zone_id'];$ward=(int)$c['ward_id'];
 $policy=pdf_policy_routing_ready($pdo,$cat);$stage=$policy?pdf_policy_stage($policy,1):null;
 $rules=route_audit_query($pdo,"SELECT da.id,da.officer_id,o.officer_name,o.designation,o.is_active AS officer_active,da.is_active,da.escalation_days
 FROM department_allocations da LEFT JOIN officers o ON o.id=da.officer_id
 WHERE da.department_id=? AND da.category_id=? AND da.zone_id=? AND da.ward_id=? AND da.stage_no=1 ORDER BY da.id",[$dep,$cat,$zone,$ward]);
 $active=array_values(array_filter($rules,fn($x)=>(int)$x['is_active']===1));
 $candidates=pdf_routing_candidates($pdo,$cat,1,$dep,$ward);
 $rank=$candidates?min(array_column($candidates,'ward_rank')):null;
 $best=array_values(array_filter($candidates,fn($x)=>$rank!==null&&(int)$x['ward_rank']===(int)$rank));
 foreach($candidates as &$x){
  $q=route_audit_query($pdo,"SELECT COUNT(*) AS open_count FROM complaints WHERE assigned_officer_id=? AND is_deleted=0 AND status NOT IN ('Closed','Resolved','Rejected')",[(int)$x['id']]);
  $x['open_count']=(int)$q[0]['open_count'];
 }
 unset($x);
 $preview=allocation_preview_initial($pdo,$dep,$cat,$zone,$ward);
 $owner=null;
 if(!valid_complaint_routing_context($pdo,$dep,$cat,$zone,$ward)||!$stage||pdf_stage1_quarantined_reason($cat)!==null)$state='INVALID_CONTEXT_OR_POLICY';
 elseif(count($active)>1)$state='CONFLICTING_EXACT_RULES';
 elseif(count($active)===1){
  $x=$active[0];
  if((int)$x['officer_active']===1&&trim((string)$x['officer_name'])!==''&&
    officer_stage_authorized($pdo,$cat,1,(int)$x['officer_id'],$dep,$ward)&&
    (int)$x['escalation_days']===(int)$stage['period_days']){
   $state='EXACT_RULE';$owner=(int)$x['officer_id'];
  }else $state='INVALID_EXACT_RULE';
 }elseif(count($best)>1)$state='AMBIGUOUS_MAPPED_OFFICERS';
 elseif(count($best)===1){$state='SINGLE_BEST_MAPPED';$owner=(int)$best[0]['id'];}
 else $state='NO_SPECIALIST';
 return ['state'=>$state,'owner'=>$owner,'role'=>$stage['role_label']??null,'days'=>$stage['period_days']??null,
 'rules'=>$rules,'candidates'=>$candidates,'best_ids'=>array_map('intval',array_column($best,'id')),
 'preview_state'=>$preview['state'],'preview_id'=>$preview['officer']['id']??null,
 'preview_name'=>$preview['officer']['officer_name']??null,'preview_source'=>$preview['source']];
}
function route_audit_csv($fh,array $row):void{
 foreach($row as &$v){if(is_string($v)&&preg_match('/^[=+@\-\t\r]/',$v))$v="'".$v;}unset($v);
 if(fputcsv($fh,$row)===false)throw new RuntimeException('Report write failed.');
}
$fh=null;
try{
 $pdo->exec('SET TRANSACTION READ ONLY');$pdo->beginTransaction();
 $columns="c.id,c.reference_no,c.status,c.department_id,c.category_id,c.zone_id,c.ward_id,c.assigned_officer_id,c.created_at,c.due_at,
 d.department_name,cc.category_name,w.ward_no,z.zone_no,o.officer_name";
 $joins="FROM complaints c LEFT JOIN departments d ON d.id=c.department_id LEFT JOIN complaint_categories cc ON cc.id=c.category_id
 LEFT JOIN wards w ON w.id=c.ward_id LEFT JOIN zones z ON z.id=c.zone_id LEFT JOIN officers o ON o.id=c.assigned_officer_id";
 if($ref!==null){
  $rows=route_audit_query($pdo,"SELECT $columns $joins WHERE c.is_deleted=0 AND c.reference_no=?",[$ref]);
  if(count($rows)!==1)throw new RuntimeException('Reference missing or ambiguous.');
  $c=$rows[0];$id=(int)$c['id'];
  echo json_encode(['complaint'=>$c,'current_routing'=>route_audit_context($pdo,$c),
   'assignments'=>route_audit_query($pdo,"SELECT a.id,a.officer_id,o.officer_name,a.assigned_at,a.unassigned_at,a.is_current FROM complaint_assignments a LEFT JOIN officers o ON o.id=a.officer_id WHERE a.complaint_id=? ORDER BY a.assigned_at,a.id",[$id]),
   'escalations'=>route_audit_query($pdo,"SELECT level_no,officer_id,escalated_at FROM complaint_escalations WHERE complaint_id=? ORDER BY level_no,id",[$id]),
   'allocation_events'=>route_audit_query($pdo,"SELECT id,new_status,remarks,changed_at FROM complaint_status_history WHERE complaint_id=? AND new_status='Assigned' AND changed_by IS NULL AND remarks LIKE 'Automatically allocated to %' ORDER BY id",[$id])],JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)."\n";
 }else{
  $fh=fopen($file,'xb');if(!$fh)throw new RuntimeException('Choose a new report filename.');
  route_audit_csv($fh,['department_id','category_id','zone_id','ward_id','department','category','zone','ward','complaints','open_complaints','routing_state','rule_or_unique_officer_id','current_preview_id','current_preview_name','stage1_role','stage1_days','best_candidate_ids','eligible_candidates','recorded_current_officer_counts','open_unescalated_exact_mismatch_count']);
  $scope=isset($opts['all-statuses'])?'':"AND c.status NOT IN ('Closed','Resolved','Rejected')";
  $groups=$pdo->query("SELECT c.department_id,c.category_id,c.zone_id,c.ward_id,MAX(d.department_name) department_name,MAX(cc.category_name) category_name,MAX(z.zone_no) zone_no,MAX(w.ward_no) ward_no,COUNT(*) total,SUM(c.status NOT IN ('Closed','Resolved','Rejected')) open_count $joins WHERE c.is_deleted=0 $scope GROUP BY c.department_id,c.category_id,c.zone_id,c.ward_id ORDER BY c.department_id,c.category_id,c.zone_id,c.ward_id")->fetchAll(PDO::FETCH_ASSOC);
  $stats=[];$mismatches=0;$n=0;
  foreach($groups as $c){
   $a=route_audit_context($pdo,$c);$keys=[(int)$c['department_id'],(int)$c['category_id'],(int)$c['zone_id'],(int)$c['ward_id']];
   $owners=route_audit_query($pdo,"SELECT c.assigned_officer_id,COUNT(*) total FROM complaints c WHERE c.is_deleted=0 $scope AND c.department_id=? AND c.category_id=? AND c.zone_id=? AND c.ward_id=? GROUP BY c.assigned_officer_id ORDER BY c.assigned_officer_id",$keys);
   $wrong=0;
   if($a['state']==='EXACT_RULE'){
    $x=route_audit_query($pdo,"SELECT COUNT(*) total FROM complaints c WHERE c.is_deleted=0 AND c.status IN ('Registered','Assigned','Acknowledged','In Progress','Reopened') AND c.department_id=? AND c.category_id=? AND c.zone_id=? AND c.ward_id=? AND c.assigned_officer_id IS NOT NULL AND c.assigned_officer_id<>? AND NOT EXISTS(SELECT 1 FROM complaint_escalations e WHERE e.complaint_id=c.id)",array_merge($keys,[$a['owner']]));
    $wrong=(int)$x[0]['total'];$mismatches+=$wrong;
   }
   route_audit_csv($fh,array_merge($keys,[$c['department_name'],$c['category_name'],$c['zone_no'],$c['ward_no'],$c['total'],$c['open_count'],$a['state'],$a['owner'],$a['preview_id'],$a['preview_name'],$a['role'],$a['days'],implode(';',$a['best_ids']),json_encode($a['candidates'],JSON_UNESCAPED_UNICODE),json_encode($owners),$wrong]));
   $stats[$a['state']]=($stats[$a['state']]??0)+1;
   if(++$n%100===0)echo "Checked {$n} routing groups\n";
  }
  fclose($fh);$fh=null;
  echo json_encode(['routing_groups'=>$n,'group_counts'=>$stats,'open_unescalated_exact_mismatch_candidates'=>$mismatches,'report'=>$file],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR)."\n";
 }
 $pdo->rollBack();echo "READ ONLY. No complaint, officer, mapping, queue or scheduler changes.\n";
}catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();fwrite(STDERR,"Audit failed: ".$e->getMessage()."\n");exit(1);}
finally{if(is_resource($fh))fclose($fh);}
