<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(403);exit(2);}
$mode=$argv[1]??'';$ref=$argv[2]??'';$expected=$argv[3]??'';
$path=strtolower(str_replace('\\','/',(string)realpath(dirname(__DIR__))));
if(count($argv)!==5||!in_array($mode,['--dry-run','--live-execute'],true)||
 !preg_match('/^[A-Za-z0-9_-]{1,25}$/D',$ref)||!preg_match('/^[1-9][0-9]*$/D',$expected)||
 $argv[4]!=='--expect-db=smartcitytiruppur'||strtoupper(gethostname())!=='ICCCSERVER1'||
 $path!=='d:/xampp/htdocs/smartcitytiruppur'){fwrite(STDERR,"Invalid LIVE target or arguments.\n");exit(2);}
require_once dirname(__DIR__).'/includes/bootstrap.php';
require_once dirname(__DIR__).'/includes/officer-authority.php';
require_once dirname(__DIR__).'/includes/pdf-escalation-policy.php';
$pdo=db();
if(DB_NAME!=='smartcitytiruppur'||!in_array(strtolower(DB_HOST),['localhost','127.0.0.1','::1'],true)||
 $pdo->query('SELECT DATABASE()')->fetchColumn()!=='smartcitytiruppur'||
 strtoupper((string)$pdo->query('SELECT @@hostname')->fetchColumn())!=='ICCCSERVER1'){fwrite(STDERR,"Wrong database.\n");exit(2);}
$write=$mode==='--live-execute';$lock=false;
$pdo->exec("SET SESSION time_zone='+05:30'");
$pdo->exec("SET SESSION innodb_lock_wait_timeout=5");
try{
 if($write){
  $engines=$pdo->query("SELECT TABLE_NAME,ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('complaints','complaint_assignments','complaint_status_history','complaint_escalations')")->fetchAll(PDO::FETCH_KEY_PAIR);
  if(count($engines)!==4||count(array_filter($engines,fn($e)=>strtoupper((string)$e)==='INNODB'))!==4)throw new RuntimeException('Transactional tables not verified.');
  $lock=(int)$pdo->query("SELECT GET_LOCK('smartcity_pending_allocation',0)")->fetchColumn()===1;
  if(!$lock)throw new RuntimeException('Allocation retry already running.');
 }else{$pdo->exec('SET TRANSACTION READ ONLY');}
 $pdo->beginTransaction();
 $q=$pdo->prepare("SELECT id,reference_no,status,is_deleted,assigned_officer_id,department_id,category_id,zone_id,ward_id,created_at,due_at,closed_at,resolved_at FROM complaints WHERE reference_no=?".($write?' FOR UPDATE':''));
 $q->execute([$ref]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
 if(count($rows)!==1)throw new RuntimeException('Reference missing or ambiguous.');
 $c=$rows[0];$id=(int)$c['id'];$dep=(int)$c['department_id'];$cat=(int)$c['category_id'];$zone=(int)$c['zone_id'];$ward=(int)$c['ward_id'];
 if($c['status']!=='Registered'||(int)$c['is_deleted']!==0||$c['assigned_officer_id']!==null||$c['due_at']!==null||$c['closed_at']!==null||$c['resolved_at']!==null)
  throw new RuntimeException('Not a fresh Registered unassigned complaint without deadline.');
 $q=$pdo->prepare('SELECT (SELECT COUNT(*) FROM complaint_assignments WHERE complaint_id=?)+(SELECT COUNT(*) FROM complaint_escalations WHERE complaint_id=?)');
 $q->execute([$id,$id]);if((int)$q->fetchColumn()>0)throw new RuntimeException('Existing history requires review.');
 if(!valid_complaint_routing_context($pdo,$dep,$cat,$zone,$ward)||pdf_stage1_quarantined_reason($cat)!==null)throw new RuntimeException('Invalid or quarantined routing context.');
 // If a specialist is now available, use the specialist repair, not intake.
 $q=$pdo->prepare('SELECT COUNT(*) FROM department_allocations WHERE department_id=? AND category_id=? AND zone_id=? AND ward_id=? AND stage_no=1 AND is_active=1');
 $q->execute([$dep,$cat,$zone,$ward]);$exact=(int)$q->fetchColumn();
 if($exact>0||pdf_routing_candidates($pdo,$cat,1,$dep,$ward))throw new RuntimeException('Specialist or explicit mapping available; review using specialist recovery.');
 $selected=pdf_pick_least_loaded_officer($pdo,department_intake_candidates($pdo,$dep,$cat,$ward));
 if(!$selected)$selected=configured_central_intake_officer($pdo);
 if(!$selected||trim((string)$selected['officer_name'])===''||officer_stage_forbidden_title((string)$selected['designation'],1,(int)$selected['id'],(string)$selected['officer_name']))
  throw new RuntimeException('No authorized intake candidate.');
 echo "Reference {$ref}: proposed intake #{$selected['id']} {$selected['officer_name']}; specialist review required.\n";
 if((int)$selected['id']!==(int)$expected)throw new RuntimeException('Intake candidate changed; review before execution.');
 if(!$write){$pdo->rollBack();echo "READ ONLY. No rows changed.\n";exit(0);}
 $journal='D:/xampp/backups/intake-'.$id.'-'.date('Ymd-His').'-'.bin2hex(random_bytes(3)).'.json';
 if(file_put_contents($journal,json_encode(['before'=>$c,'proposed_officer_id'=>(int)$expected],JSON_THROW_ON_ERROR),LOCK_EX)===false)throw new RuntimeException('Cannot save recovery journal.');
 $oid=assign_complaint_to_intake($id,$dep,$cat,$ward,$zone);
 if($oid!==(int)$expected)throw new RuntimeException('Intake assignment changed or failed.');
 $q=$pdo->prepare('SELECT status,assigned_officer_id,created_at,due_at,closed_at,resolved_at FROM complaints WHERE id=?');$q->execute([$id]);$after=$q->fetch(PDO::FETCH_ASSOC);
 $q=$pdo->prepare('SELECT officer_id FROM complaint_assignments WHERE complaint_id=? AND is_current=1');$q->execute([$id]);$current=$q->fetchAll(PDO::FETCH_COLUMN);
 if(!$after||$after['status']!=='Assigned'||(int)$after['assigned_officer_id']!==$oid||$after['created_at']!==$c['created_at']||$after['due_at']!==null||$after['closed_at']!==null||$after['resolved_at']!==null||count($current)!==1||(int)$current[0]!==$oid)throw new RuntimeException('Assignment invariant failed.');
 $pdo->commit();echo "ALLOCATED TO INTAKE {$ref}: #{$oid}. No specialist deadline or SMS created. Journal: {$journal}\n";
}catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();fwrite(STDERR,$e->getMessage()."\n");exit(1);}
finally{if($lock)$pdo->query("SELECT RELEASE_LOCK('smartcity_pending_allocation')");}
