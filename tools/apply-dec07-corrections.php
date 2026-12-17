<?php
declare(strict_types=1);
// Reviewed initial allocation corrections only. Preserve the existing handover proof format.
if(PHP_SAPI!=='cli'){http_response_code(403);exit(2);}
$root=strtolower(str_replace('\\','/',(string)realpath(dirname(__DIR__))));
$opt=getopt('', ['expect-db:','report:','actor-id:','reference:','dry-run','apply-reviewed']);
$write=isset($opt['apply-reviewed']);$report=$opt['report']??'';$actor=$opt['actor-id']??'';$ref=$opt['reference']??null;
if($root!=='d:/xampp/htdocs/smartcitytiruppur'||strtoupper(gethostname())!=='ICCCSERVER1'||
 ($opt['expect-db']??'')!=='smartcitytiruppur'||$write===isset($opt['dry-run'])||
 !is_string($actor)||!ctype_digit($actor)||(int)$actor<1||
 !is_string($report)||!preg_match('~^D:[/\\\\]xampp[/\\\\]backups[/\\\\]dec07-handover-[0-9-]+\.json$~iD',$report)||
 ($ref!==null&&(!is_string($ref)||!preg_match('/^[A-Za-z0-9-]{1,40}$/D',$ref)))){
 fwrite(STDERR,"LIVE project, one operation mode, reviewed report and actual approving administrator user ID required.\n");exit(2);
}
$actor=(int)$actor;
require_once dirname(__DIR__).'/includes/bootstrap.php';
require_once dirname(__DIR__).'/includes/officer-authority.php';
require_once dirname(__DIR__).'/includes/pdf-escalation-policy.php';
require_once dirname(__DIR__).'/includes/officer-handover.php';
$pdo=db();
if(DB_NAME!=='smartcitytiruppur'||!in_array(strtolower(DB_HOST),['localhost','127.0.0.1','::1'],true)||
 $pdo->query('SELECT DATABASE()')->fetchColumn()!=='smartcitytiruppur'||
 strtoupper((string)$pdo->query('SELECT @@hostname')->fetchColumn())!=='ICCCSERVER1'){
 fwrite(STDERR,"Wrong database.\n");exit(2);
}
function caq(PDO $p,string $s,array $a=[]):array{$q=$p->prepare($s);$q->execute($a);return $q->fetchAll(PDO::FETCH_ASSOC);}
function ca_actor(PDO $p,int $actor,bool $lock):void{
 $u=caq($p,"SELECT * FROM users WHERE id=? AND is_active=1 AND role IN ('Super Admin','Admin')".($lock?' FOR UPDATE':''),[$actor])[0]??null;
 if(!$u||!can_access_permission($u,'masters.manage')||!can_access_permission($u,'complaints.update'))throw new RuntimeException('Approving administrator is not authorized.');
}
function ca_check(PDO $p,array $x,bool $write,bool $sms):array{
 $id=(int)$x['complaint_id'];$from=(int)$x['from_id'];$to=(int)$x['to_id'];
 $lock=$write?' FOR UPDATE':'';
 $c=caq($p,'SELECT id,reference_no,status,is_deleted,department_id,category_id,zone_id,ward_id,assigned_officer_id,created_at,due_at FROM complaints WHERE id=?'.$lock,[$id])[0]??null;
 if(!$c||(string)$c['reference_no']!==(string)$x['reference'])throw new RuntimeException('Complaint identity changed.');
 if((int)$c['assigned_officer_id']===$to){
  if((int)$c['is_deleted']===0&&$c['status']==='Assigned'&&officer_handover_proof($p,$c,1,null))return ['already'=>true];
  throw new RuntimeException('Already assigned to target; review history separately.');
 }
 if((int)$c['is_deleted']!==0||$c['status']!=='Assigned'||(int)$c['assigned_officer_id']!==$from||
    $c['created_at']!==$x['created_at']||$c['due_at']!==$x['due_at']||empty($c['due_at']))throw new RuntimeException('Complaint or deadline changed.');
 $dep=(int)$c['department_id'];$cat=(int)$c['category_id'];$zone=(int)$c['zone_id'];$ward=(int)$c['ward_id'];
 $rules=caq($p,'SELECT id,officer_id,escalation_days,is_active FROM department_allocations WHERE department_id=? AND category_id=? AND zone_id=? AND ward_id=? AND stage_no=1'.$lock,[$dep,$cat,$zone,$ward]);
 $active=array_values(array_filter($rules,fn($v)=>(int)$v['is_active']===1));
 if(count($active)!==1||(int)$active[0]['id']!==(int)$x['rule_id']||(int)$active[0]['officer_id']!==$to)throw new RuntimeException('Reviewed exact rule changed.');
 $policy=pdf_policy_routing_ready($p,$cat);$step=$policy?pdf_policy_stage($policy,1):null;
 if(!$step||pdf_stage1_quarantined_reason($cat)!==null||(int)$step['period_days']!==(int)$active[0]['escalation_days'])throw new RuntimeException('Stage 1 policy or SLA changed.');
 $logins=caq($p,"SELECT o.id,o.officer_name FROM officers o JOIN users u ON u.id=o.user_id WHERE o.id=? AND o.is_active=1 AND u.is_active=1 AND u.role IN ('Officer','Field Officer')".$lock,[$to]);
 if(count($logins)!==1||$logins[0]['officer_name']!==$x['to_name'])throw new RuntimeException('Replacement officer or personal login changed.');
 $elig=handover_manual_review($p,$c,1,$to,[$to=>true]);
 if(!$elig['candidate'])throw new RuntimeException($elig['reason']?:'Replacement no longer authorized.');
 $a=caq($p,'SELECT id,officer_id,assigned_at,is_current FROM complaint_assignments WHERE complaint_id=?'.$lock,[$id]);
 if(count($a)!==1||(int)$a[0]['id']!==(int)$x['assignment_id']||(int)$a[0]['officer_id']!==$from||(int)$a[0]['is_current']!==1)throw new RuntimeException('Initial assignment history changed.');
 if(caq($p,'SELECT id FROM complaint_escalations WHERE complaint_id=?'.$lock,[$id]))throw new RuntimeException('Complaint has escalated.');
 if(!caq($p,"SELECT id FROM complaint_status_history WHERE complaint_id=? AND new_status='Assigned' AND changed_by IS NULL AND remarks LIKE 'Automatically allocated to %' LIMIT 1",[$id]))throw new RuntimeException('Initial automatic allocation evidence missing.');
 $ctx=handover_current_context($p,$c);
 if($ctx['stage']!==1||$ctx['intake']||$ctx['start']!==$x['stage_started_at']||(int)$ctx['assignment_id']!==(int)$x['assignment_id'])throw new RuntimeException('Original stage history changed.');
 if($sms&&caq($p,"SELECT id FROM complaint_sms_test_queue WHERE complaint_id=? AND status IN ('Queued','Processing')".$lock,[$id]))throw new RuntimeException('Pending SMS needs separate review before transfer.');
 return ['already'=>false,'complaint'=>$c,'context'=>$ctx];
}
$locked=false;$done=0;$already=0;$ready=0;$batches=[];$issues=[];$journal=null;
try{
 $raw=file_get_contents($report);if(!is_string($raw)||strlen($raw)>5000000)throw new RuntimeException('Invalid reviewed report.');
 $review=json_decode($raw,true,512,JSON_THROW_ON_ERROR);
 if(($review['schema_ready']??false)!==true||($review['ready_if_authorized']??0)!==95||($review['report_candidates']??0)!==95||($review['other_review']??-1)!==0||count($review['batches']??[])!==19)throw new RuntimeException('Expected the fully validated 95-complaint / 19-group report.');
 $seen=[];$groups=[];
 foreach($review['batches'] as $g){
  if(($g['ready']??false)!==true||count($g['complaints']??[])!==(int)$g['count']||!empty($g['blocked'])||!empty($g['issues']))throw new RuntimeException('Unready preview group.');
  $items=[];
  foreach($g['complaints'] as $x){
   foreach(['complaint_id','from_id','to_id','rule_id','assignment_id'] as $k)if(!isset($x[$k])||!is_int($x[$k])||$x[$k]<1)throw new RuntimeException('Invalid reviewed item ID.');
   foreach(['reference','from_name','to_name','created_at','due_at','stage_started_at'] as $k)if(!isset($x[$k])||!is_string($x[$k])||$x[$k]==='')throw new RuntimeException('Missing reviewed field.');
   if(!preg_match('/^[A-Za-z0-9-]{1,40}$/D',$x['reference'])||isset($seen[$x['complaint_id']])||$x['from_id']===$x['to_id']||$x['from_id']!==(int)$g['source']||$x['to_id']!==(int)$g['target'])throw new RuntimeException('Invalid reviewed item or duplicate.');
   $seen[$x['complaint_id']]=true;
   if($ref===null||$ref===$x['reference'])$items[]=$x;
  }
  if($items)$groups[]=['source'=>(int)$g['source'],'target'=>(int)$g['target'],'items'=>$items];
 }
 if(count($seen)!==95||!$groups||($ref!==null&&array_sum(array_map(fn($g)=>count($g['items']),$groups))!==1))throw new RuntimeException('Review scope mismatch.');
 $required=['complaints','complaint_assignments','complaint_status_history','officer_transfers','officer_transfer_complaints','complaint_escalations','department_allocations','officers','users'];
 $rows=caq($pdo,"SELECT TABLE_NAME,ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()");
 $engines=array_column($rows,'ENGINE','TABLE_NAME');
 foreach($required as $t)if(strtoupper((string)($engines[$t]??''))!=='INNODB')throw new RuntimeException('Transactional table required: '.$t);
 $sms=isset($engines['complaint_sms_test_queue']);
 if($sms&&strtoupper((string)$engines['complaint_sms_test_queue'])!=='INNODB')throw new RuntimeException('SMS queue table needs review.');
 if(!handover_schema_ready($pdo))throw new RuntimeException('Handover schema missing.');
 $worker=file_get_contents(dirname(__DIR__).'/pdf-escalate-complaints.php');
 if(!is_string($worker)||strpos($worker,'officer_handover_proof(')===false||strpos($worker,'original_stage_started_at')===false||strpos($worker,'smartcity_pdf_escalation')===false)throw new RuntimeException('LIVE escalation worker handover support requires verification.');
 ca_actor($pdo,$actor,false);
 $pdo->exec('SET SESSION innodb_lock_wait_timeout=5');
 if($write){
  if((int)$pdo->query("SELECT GET_LOCK('smartcity_pdf_escalation',5)")->fetchColumn()!==1)throw new RuntimeException('Escalation worker busy. Retry later.');
  $locked=true;
  $journal='D:/xampp/backups/dec07-correction-'.date('Ymd-His').'-'.bin2hex(random_bytes(4)).'.jsonl';
  if(file_put_contents($journal,json_encode(['review_sha256'=>hash('sha256',$raw),'actor'=>$actor,'reference'=>$ref],JSON_THROW_ON_ERROR)."\n",LOCK_EX)===false)throw new RuntimeException('Cannot create correction journal.');
 }
 foreach($groups as $g){
  try{
   if($write)$pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');else $pdo->exec('SET TRANSACTION READ ONLY');
   $pdo->beginTransaction();ca_actor($pdo,$actor,$write);
   if($write)caq($pdo,'SELECT id FROM officers WHERE id IN (?,?) ORDER BY id FOR UPDATE',[$g['source'],$g['target']]);
   $pending=[];
   foreach($g['items'] as $x){
    $v=ca_check($pdo,$x,$write,$sms);
    if($v['already']){$already++;continue;}
    $pending[]=['review'=>$x,'live'=>$v];
   }
   if(!$write||!$pending){$ready+=count($pending);$pdo->rollBack();continue;}
   $at=(string)$pdo->query('SELECT NOW()')->fetchColumn();
   $pdo->prepare("INSERT INTO officer_transfers(source_officer_id,reason,remarks,method,selection_scope,disposition,approved_by,created_at,routing_changes)
     VALUES(?,'Incorrect Allocation','Reviewed exact Stage 1 allocation correction','single','selected','keep',?,?,'[]')")->execute([$g['source'],$actor,$at]);
   $batch=(int)$pdo->lastInsertId();$ids=[];
   foreach($pending as $v){
    $c=$v['live']['complaint'];$ctx=$v['live']['context'];$id=(int)$c['id'];$target=$g['target'];
    $q=$pdo->prepare('UPDATE complaint_assignments SET is_current=0,unassigned_at=? WHERE id=? AND complaint_id=? AND officer_id=? AND is_current=1');
    $q->execute([$at,$ctx['assignment_id'],$id,$g['source']]);if($q->rowCount()!==1)throw new RuntimeException('Current assignment changed.');
    $pdo->prepare('INSERT INTO complaint_assignments(complaint_id,officer_id,assigned_by,assigned_at,is_current) VALUES(?,?,?,?,1)')->execute([$id,$target,$actor,$at]);
    $new=(int)$pdo->lastInsertId();
    $q=$pdo->prepare("UPDATE complaints SET assigned_officer_id=?,updated_at=? WHERE id=? AND assigned_officer_id=? AND status='Assigned' AND is_deleted=0");
    $q->execute([$target,$at,$id,$g['source']]);if($q->rowCount()!==1)throw new RuntimeException('Complaint changed.');
    $pdo->prepare('INSERT INTO officer_transfer_complaints(transfer_id,complaint_id,previous_officer_id,new_officer_id,previous_assignment_id,new_assignment_id,original_status,escalation_stage,original_stage_started_at,original_due_at,transferred_at) VALUES(?,?,?,?,?,?,?,?,?,?,?)')
     ->execute([$batch,$id,$g['source'],$target,$ctx['assignment_id'],$new,$c['status'],1,$ctx['start'],$c['due_at'],$at]);
    $pdo->prepare('INSERT INTO complaint_status_history(complaint_id,old_status,new_status,remarks,changed_by,changed_at) VALUES(?,?,?,?,?,?)')
     ->execute([$id,$c['status'],$c['status'],'Administrative officer handover #'.$batch.'. Stage and deadline preserved.',$actor,$at]);
    $after=caq($pdo,'SELECT id,assigned_officer_id,created_at,due_at,status FROM complaints WHERE id=?',[$id])[0];
    $proof=officer_handover_proof($pdo,$after,1,null);
    if((int)$after['assigned_officer_id']!==$target||$after['created_at']!==$c['created_at']||$after['due_at']!==$c['due_at']||$after['status']!==$c['status']||!$proof||$proof['original_stage_started_at']!==$ctx['start'])throw new RuntimeException('Post-transfer invariant failed.');
    $ids[]=['reference'=>$v['review']['reference'],'complaint_id'=>$id,'old_assignment'=>$ctx['assignment_id'],'new_assignment'=>$new];
   }
   if(file_put_contents($journal,json_encode(['state'=>'prepared','transfer_id'=>$batch,'items'=>$ids],JSON_THROW_ON_ERROR)."\n",FILE_APPEND|LOCK_EX)===false)throw new RuntimeException('Cannot record correction journal.');
   $pdo->commit();$done+=count($ids);$batches[]=$batch;
   if(file_put_contents($journal,json_encode(['state'=>'committed','transfer_id'=>$batch],JSON_THROW_ON_ERROR)."\n",FILE_APPEND|LOCK_EX)===false)throw new RuntimeException('Commit succeeded, journal marker failed. Verify transfer before continuing.');
  }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();$issues[]=['source'=>$g['source'],'target'=>$g['target'],'references'=>array_column($g['items'],'reference'),'reason'=>$e->getMessage()];if($write)break;}
 }
 echo json_encode(['mode'=>$write?'APPLY':'DRY RUN','selected'=>array_sum(array_map(fn($g)=>count($g['items']),$groups)),'ready'=>$ready,'transferred'=>$done,'already_completed'=>$already,'transfer_ids'=>$batches,'blocked_groups'=>$issues,'journal'=>$journal],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR)."\n";
 echo "No SMS sent; no allocation rules, officer accounts or scheduler settings changed. Apply preserves registration, status and original deadline.\n";
 if($issues)exit(1);
}catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();fwrite(STDERR,"Correction stopped: ".$e->getMessage()."\n");exit(1);}
finally{if($locked)$pdo->query("SELECT RELEASE_LOCK('smartcity_pdf_escalation')");}
