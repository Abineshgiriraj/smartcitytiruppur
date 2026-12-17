<?php
declare(strict_types=1);
// Read-only preflight of reviewed Stage 1 correction candidates. No apply mode.
if(PHP_SAPI!=='cli'){http_response_code(403);exit(2);}
$root=strtolower(str_replace('\\','/',(string)realpath(dirname(__DIR__))));
$opt=getopt('', ['expect-db:','report:','output:']);
$report=$opt['report']??'';$out=$opt['output']??'';
if($root!=='d:/xampp/htdocs/smartcitytiruppur'||strtoupper(gethostname())!=='ICCCSERVER1'||
 ($opt['expect-db']??'')!=='smartcitytiruppur'||!is_string($report)||!is_string($out)||
 !preg_match('~^D:[/\\\\]xampp[/\\\\]backups[/\\\\]dec07-post-install-[0-9-]+\.csv$~iD',$report)||
 !preg_match('~^D:[/\\\\]xampp[/\\\\]backups[/\\\\]dec07-handover-[0-9-]+\.json$~iD',$out)){
 fwrite(STDERR,"Expected LIVE project and post-install CSV, new handover JSON path and database.\n");exit(2);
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
function dcq(PDO $p,string $sql,array $args=[]):array{
 $q=$p->prepare($sql);$q->execute($args);return $q->fetchAll(PDO::FETCH_ASSOC);
}
$fh=null;$dest=null;
try{
 $fh=fopen($report,'rb');if(!$fh)throw new RuntimeException('Cannot open report.');
 $header=fgetcsv($fh);
 if($header!==['department_id','category_id','zone_id','ward_id','department','category','ward','source_officer_id','source_officer_name','source_sla_days','live_exact_rules','review_state','open_complaints','open_initial_assignment_review_count','review_references'])throw new RuntimeException('Unexpected report header.');
 $refs=[];$lines=0;
 while(($row=fgetcsv($fh))!==false){
  if(count($row)!==15)throw new RuntimeException('Malformed report.');
  ++$lines;
  if($row[11]!=='EXACT_RULE_MATCH'||(int)$row[13]===0)continue;
  $list=explode(';',$row[14]);if(count($list)!==(int)$row[13])throw new RuntimeException('Invalid candidate count.');
  foreach($list as $ref){
   if(!preg_match('/^[A-Za-z0-9-]{1,40}$/D',$ref)||isset($refs[$ref]))throw new RuntimeException('Invalid or duplicate reference.');
   foreach([0,1,2,3,7,9] as $i)if(!ctype_digit($row[$i])||(int)$row[$i]<1)throw new RuntimeException('Invalid rule data.');
   $refs[$ref]=array_map('intval',[$row[0],$row[1],$row[2],$row[3],$row[7],$row[9]]);
  }
 }
 fclose($fh);$fh=null;
 if($lines!==18000||count($refs)>1000)throw new RuntimeException('Expected complete 18,000-row comparison and at most 1,000 candidates.');
 $pdo->exec('SET TRANSACTION READ ONLY');$pdo->beginTransaction();
 $schema=handover_schema_ready($pdo);
 $engineRows=dcq($pdo,"SELECT TABLE_NAME,ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('complaints','complaint_assignments','complaint_status_history','officer_transfers','officer_transfer_complaints')");
 $engines=[];foreach($engineRows as $e)$engines[$e['TABLE_NAME']]=$e['ENGINE'];
 $schemaReady=$schema&&count($engines)===5&&count(array_filter($engines,fn($e)=>strtoupper((string)$e)==='INNODB'))===5;
 $groups=[];$skipped=[];$items=[];
 foreach($refs as $ref=>$expected){
  try{
   $rows=dcq($pdo,"SELECT c.id,c.reference_no,c.status,c.is_deleted,c.department_id,c.category_id,c.zone_id,c.ward_id,c.assigned_officer_id,c.due_at,c.created_at,o.officer_name
     FROM complaints c LEFT JOIN officers o ON o.id=c.assigned_officer_id WHERE c.reference_no=?",[(string)$ref]);
   if(count($rows)!==1)throw new RuntimeException('Reference not unique.');
   $c=$rows[0];[$dep,$cat,$zone,$ward,$target,$days]=$expected;$id=(int)$c['id'];$source=(int)$c['assigned_officer_id'];
   if(array_map('intval',[$c['department_id'],$c['category_id'],$c['zone_id'],$c['ward_id']])!==[$dep,$cat,$zone,$ward])throw new RuntimeException('Routing context changed.');
   if($source===$target)throw new RuntimeException('Already assigned to exact owner.');
   if((int)$c['is_deleted']!==0||$c['status']!=='Assigned'||$source<1||empty($c['due_at']))throw new RuntimeException('Not an active initial assigned complaint.');
   $rules=dcq($pdo,"SELECT da.id,da.officer_id,da.escalation_days,o.officer_name,o.is_active FROM department_allocations da LEFT JOIN officers o ON o.id=da.officer_id WHERE da.department_id=? AND da.category_id=? AND da.zone_id=? AND da.ward_id=? AND da.stage_no=1 AND da.is_active=1",[$dep,$cat,$zone,$ward]);
   if(count($rules)!==1||(int)$rules[0]['officer_id']!==$target||(int)$rules[0]['escalation_days']!==$days||(int)$rules[0]['is_active']!==1)throw new RuntimeException('Exact rule changed or inactive.');
   $history=dcq($pdo,'SELECT id,officer_id,assigned_at,is_current FROM complaint_assignments WHERE complaint_id=?',[$id]);
   if(count($history)!==1||(int)$history[0]['is_current']!==1||(int)$history[0]['officer_id']!==$source)throw new RuntimeException('Not a single initial assignment.');
   if(dcq($pdo,'SELECT id FROM complaint_escalations WHERE complaint_id=? LIMIT 1',[$id]))throw new RuntimeException('Already escalated.');
   if(!dcq($pdo,"SELECT id FROM complaint_status_history WHERE complaint_id=? AND new_status='Assigned' AND changed_by IS NULL AND remarks LIKE 'Automatically allocated to %' LIMIT 1",[$id]))throw new RuntimeException('Automatic allocation evidence missing.');
   $ctx=handover_current_context($pdo,$c);
   if($ctx['stage']!==1||$ctx['intake'])throw new RuntimeException('Not a specialist Stage 1 assignment.');
   $k=$source.':'.$target;
   $groups[$k]['source']=$source;$groups[$k]['target']=$target;$groups[$k]['ids'][]=$id;
   $items[$id]=['reference'=>(string)$ref,'complaint_id'=>$id,'from_id'=>$source,'from_name'=>$c['officer_name'],'to_id'=>$target,'to_name'=>$rules[0]['officer_name'],'rule_id'=>(int)$rules[0]['id'],'created_at'=>$c['created_at'],'due_at'=>$c['due_at'],'stage_started_at'=>$ctx['start'],'assignment_id'=>$ctx['assignment_id']];
  }catch(RuntimeException $e){$skipped[]=['reference'=>(string)$ref,'reason'=>$e->getMessage()];}
 }
 $batches=[];$ready=0;
 foreach($groups as $g){
  $input=handover_input(['source'=>$g['source'],'targets'=>[$g['target']],'reason'=>'Incorrect Allocation','method'=>'single','scope'=>'selected','disposition'=>'keep','ids'=>$g['ids'],'remarks'=>'Reviewed exact Stage 1 allocation correction']);
  $plan=handover_plan($pdo,$input);
  $detail=[];$blocked=[];
  foreach($plan['items'] as $item){
   $id=(int)$item['complaint']['id'];
   if(!isset($items[$id]))throw new RuntimeException('Unexpected plan complaint.');
   if(!$item['target']||(int)$item['target']['id']!==$g['target']||$item['context']['stage']!==1||$item['context']['intake']){
    $blocked[]=['reference'=>$items[$id]['reference'],'reason'=>$item['error']?:'Unexpected target or stage'];continue;
   }
   $detail[]=$items[$id];
  }
  $isReady=!$plan['issues']&&!$plan['blocked']&&!$blocked&&count($detail)===count($g['ids']);
  if($isReady)$ready+=count($detail);
  $batches[]=['ready'=>$isReady,'source'=>$g['source'],'target'=>$g['target'],'count'=>count($g['ids']),'complaints'=>$detail,'blocked'=>$blocked,'issues'=>$plan['issues']];
 }
 $pdo->rollBack();
 $result=['schema_ready'=>$schemaReady,'table_engines'=>$engines,'report_candidates'=>count($refs),'handover_validation_passed'=>$ready,'ready_if_authorized'=>$schemaReady?$ready:0,'other_review'=>count($refs)-$ready,'groups'=>count($batches),'skipped'=>$skipped,'batches'=>$batches];
 $dest=fopen($out,'xb');if(!$dest)throw new RuntimeException('Choose a new output filename.');
 $json=json_encode($result,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
 if(fwrite($dest,$json)!==strlen($json))throw new RuntimeException('Output write failed.');
 fclose($dest);$dest=null;
 echo json_encode(['schema_ready'=>$schemaReady,'table_engines'=>$engines,'report_candidates'=>count($refs),'handover_validation_passed'=>$ready,'ready_if_authorized'=>$schemaReady?$ready:0,'other_review'=>count($refs)-$ready,'groups'=>count($batches),'output'=>$out],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR)."\n";
 echo "READ ONLY. No complaints, assignment history, SMS or rules changed.\n";
}catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();fwrite(STDERR,"Handover preflight stopped: ".$e->getMessage()."\n");exit(1);}
finally{if(is_resource($fh))fclose($fh);if(is_resource($dest))fclose($dest);}
