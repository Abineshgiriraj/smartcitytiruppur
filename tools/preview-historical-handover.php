<?php
declare(strict_types=1);
// Read-only review of remaining historical Stage 1 assignment differences.
if(PHP_SAPI!=='cli'){http_response_code(403);exit(2);}
$root=strtolower(str_replace('\\','/',(string)realpath(dirname(__DIR__))));
$opt=getopt('', ['expect-db:','output:']);
$out=$opt['output']??'';
if($root!=='d:/xampp/htdocs/smartcitytiruppur'||strtoupper(gethostname())!=='ICCCSERVER1'||
 ($opt['expect-db']??'')!=='smartcitytiruppur'||!is_string($out)||
 !preg_match('~^D:[/\\\\]xampp[/\\\\]backups[/\\\\]historical-handover-[0-9-]+\.json$~iD',$out)){
 fwrite(STDERR,"LIVE server, database and new historical-handover JSON path required.\n");exit(2);
}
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
function hhq(PDO $p,string $s,array $a=[]):array{$q=$p->prepare($s);$q->execute($a);return $q->fetchAll(PDO::FETCH_ASSOC);}
$fh=null;
try{
 $pdo->exec('SET TRANSACTION READ ONLY');$pdo->beginTransaction();
 if(!handover_schema_ready($pdo))throw new RuntimeException('Handover schema missing.');
 $now=(string)$pdo->query('SELECT NOW()')->fetchColumn();
 $sms=(bool)hhq($pdo,"SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='complaint_sms_test_queue'");
 $activeLogins=[];
 foreach(hhq($pdo,"SELECT o.id FROM officers o JOIN users u ON u.id=o.user_id WHERE o.is_active=1 AND u.is_active=1 AND u.role IN ('Officer','Field Officer')") as $v)$activeLogins[(int)$v['id']]=true;
 $rows=hhq($pdo,"SELECT c.id,c.reference_no,c.status,c.department_id,c.category_id,c.zone_id,c.ward_id,c.assigned_officer_id,c.created_at,c.due_at,
    o.officer_name AS from_name,d.department_name,cc.category_name,w.ward_no
    FROM complaints c
    LEFT JOIN officers o ON o.id=c.assigned_officer_id
    LEFT JOIN departments d ON d.id=c.department_id
    LEFT JOIN complaint_categories cc ON cc.id=c.category_id
    LEFT JOIN wards w ON w.id=c.ward_id
    WHERE c.is_deleted=0 AND c.status IN ('Registered','Assigned','Acknowledged','In Progress','Reopened')
    AND c.assigned_officer_id IS NOT NULL
    AND EXISTS(SELECT 1 FROM department_allocations da JOIN officers eo ON eo.id=da.officer_id AND eo.is_active=1
      WHERE da.department_id=c.department_id AND da.category_id=c.category_id AND da.zone_id=c.zone_id AND da.ward_id=c.ward_id
      AND da.stage_no=1 AND da.is_active=1 AND da.officer_id<>c.assigned_officer_id)
    AND NOT EXISTS(SELECT 1 FROM complaint_escalations e WHERE e.complaint_id=c.id)
    ORDER BY c.id");
 if(count($rows)>1000)throw new RuntimeException('Scope exceeded 1,000; review first.');
 $items=[];$groups=[];$counts=[];$overdue=0;$ready=0;$readyOverdue=0;
 foreach($rows as $c){
  $id=(int)$c['id'];$from=(int)$c['assigned_officer_id'];
  $item=['complaint_id'=>$id,'reference'=>(string)$c['reference_no'],'status'=>$c['status'],'department'=>$c['department_name'],'category'=>$c['category_name'],'ward'=>$c['ward_no'],
    'from_id'=>$from,'from_name'=>$c['from_name'],'to_id'=>null,'to_name'=>null,'rule_id'=>null,'created_at'=>$c['created_at'],'due_at'=>$c['due_at'],
    'assignment_id'=>null,'stage_started_at'=>null,'overdue'=>!empty($c['due_at'])&&$c['due_at']<=$now,'state'=>'REVIEW','reason'=>''];
  if($item['overdue'])++$overdue;
  try{
   $rules=hhq($pdo,"SELECT da.id,da.officer_id,da.escalation_days,o.officer_name,o.is_active FROM department_allocations da LEFT JOIN officers o ON o.id=da.officer_id
     WHERE da.department_id=? AND da.category_id=? AND da.zone_id=? AND da.ward_id=? AND da.stage_no=1 AND da.is_active=1",
     [(int)$c['department_id'],(int)$c['category_id'],(int)$c['zone_id'],(int)$c['ward_id']]);
   if(count($rules)!==1)throw new RuntimeException('Multiple or missing active exact rules.');
   $rule=$rules[0];$target=(int)$rule['officer_id'];
   $item['to_id']=$target;$item['to_name']=$rule['officer_name'];$item['rule_id']=(int)$rule['id'];
   if($target===$from||(int)$rule['is_active']!==1||trim((string)$rule['officer_name'])==='')throw new RuntimeException('Exact owner not eligible.');
   if($c['status']==='Reopened'){$item['state']='REVIEW_REOPENED';throw new RuntimeException('Review reopening evidence separately.');}
   if($c['status']!=='Registered'){$item['state']='REVIEW_STATUS';throw new RuntimeException('This historical batch covers Registered only.');}
   if(hhq($pdo,'SELECT id FROM officer_transfer_complaints WHERE complaint_id=? LIMIT 1',[$id])){$item['state']='REVIEW_PREVIOUS_TRANSFER';throw new RuntimeException('Prior administrative transfer exists.');}
   $a=hhq($pdo,'SELECT id,officer_id,assigned_at,is_current FROM complaint_assignments WHERE complaint_id=?',[$id]);
   if(!$a){$item['state']='MISSING_ASSIGNMENT_HISTORY';throw new RuntimeException('No recorded assignment.');}
   if(count($a)!==1||(int)$a[0]['officer_id']!==$from||(int)$a[0]['is_current']!==1){$item['state']='HISTORY_MISMATCH';throw new RuntimeException('Not a single matching current assignment.');}
   $item['assignment_id']=(int)$a[0]['id'];$item['stage_started_at']=$a[0]['assigned_at'];
   if(!isset($activeLogins[$target])){$item['state']='REVIEW_OFFICER_LOGIN';throw new RuntimeException('Target personal officer login not active.');}
   $ctx=handover_current_context($pdo,$c);
   if($ctx['stage']!==1||$ctx['intake'])throw new RuntimeException('Not a Stage 1 specialist assignment with a valid deadline.');
   $policy=pdf_policy_routing_ready($pdo,(int)$c['category_id']);$step=$policy?pdf_policy_stage($policy,1):null;
   if(!$step||(int)$step['period_days']!==(int)$rule['escalation_days'])throw new RuntimeException('Exact rule and PDF SLA differ.');
   $v=handover_manual_review($pdo,$c,1,$target,$activeLogins);
   if(!$v['candidate'])throw new RuntimeException($v['reason']?:'Replacement authority denied.');
   if($sms&&hhq($pdo,"SELECT id FROM complaint_sms_test_queue WHERE complaint_id=? AND status IN ('Queued','Processing') LIMIT 1",[$id])){$item['state']='REVIEW_PENDING_SMS';throw new RuntimeException('Pending SMS must be reconciled before transfer.');}
   $item['stage_started_at']=$ctx['start'];$item['state']='HANDOVER_VALIDATED';$item['reason']='Technical validation only; confirm historical ownership before approving.';
   ++$ready;if($item['overdue'])++$readyOverdue;
   $key=$from.':'.$target;
   $groups[$key]['source']=$from;$groups[$key]['target']=$target;$groups[$key]['references'][]=$item['reference'];
  }catch(RuntimeException $e){$item['reason']=$e->getMessage();}
  $counts[$item['state']]=($counts[$item['state']]??0)+1;$items[]=$item;
 }
 $pdo->rollBack();
 $summary=['checked_at'=>$now,'candidates'=>count($items),'classification'=>$counts,'validated_for_review'=>$ready,'overdue_total'=>$overdue,'overdue_validated'=>$readyOverdue,'groups'=>count($groups),'output'=>$out];
 $fh=fopen($out,'xb');if(!$fh)throw new RuntimeException('Choose a new report filename.');
 $json=json_encode(['summary'=>$summary,'groups'=>array_values($groups),'complaints'=>$items],JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
 if(fwrite($fh,$json)!==strlen($json))throw new RuntimeException('Report write failed.');
 fclose($fh);$fh=null;
 echo json_encode($summary,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR)."\nREAD ONLY. No complaint, assignment, rule, SMS or scheduler changed.\n";
}catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();fwrite(STDERR,"Historical review stopped: ".$e->getMessage()."\n");exit(1);}
finally{if(is_resource($fh))fclose($fh);}
