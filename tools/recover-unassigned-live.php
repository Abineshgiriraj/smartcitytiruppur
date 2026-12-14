<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(403);exit(2);}
$mode=null;$expected=null;$limit=500;$reference=null;
foreach(array_slice($argv,1) as $arg){
    if(in_array($arg,['--dry-run','--live-execute'],true)&&$mode===null){$mode=$arg;continue;}
    if($arg==='--expect-db=smartcitytiruppur'){$expected='smartcitytiruppur';continue;}
    if(preg_match('/^--limit=([1-9][0-9]{0,2})$/D',$arg,$m)&&(int)$m[1]<=500){$limit=(int)$m[1];continue;}
    if(preg_match('/^--reference=([A-Za-z0-9_-]{1,50})$/D',$arg,$m)){$reference=$m[1];continue;}
    fwrite(STDERR,"Invalid argument.\n");exit(2);
}
$path=strtolower(str_replace('\\','/',(string)realpath(dirname(__DIR__))));
if(!$mode||!$expected||strtoupper(gethostname())!=='ICCCSERVER1'||$path!=='d:/xampp/htdocs/smartcitytiruppur'){
    fwrite(STDERR,"Exact LIVE server/path and explicit mode required.\n");exit(2);
}
require_once dirname(__DIR__).'/includes/bootstrap.php';
require_once dirname(__DIR__).'/includes/officer-authority.php';
require_once dirname(__DIR__).'/includes/pdf-escalation-policy.php';
$pdo=db();
if(DB_NAME!==$expected||!in_array(strtolower(DB_HOST),['localhost','127.0.0.1','::1'],true)||
   $pdo->query('SELECT DATABASE()')->fetchColumn()!==$expected||
   strtoupper((string)$pdo->query('SELECT @@hostname')->fetchColumn())!=='ICCCSERVER1'){
    fwrite(STDERR,"Wrong database or database host.\n");exit(2);
}
$pdo->exec("SET SESSION time_zone='+05:30'");
$pdo->exec("SET SESSION innodb_lock_wait_timeout=5");
$write=$mode==='--live-execute';
$engines=$pdo->query("SELECT TABLE_NAME,ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('complaints','complaint_assignments','complaint_status_history','complaint_escalations')")->fetchAll(PDO::FETCH_KEY_PAIR);
if(count($engines)!==4||count(array_filter($engines,fn($e)=>strtoupper((string)$e)==='INNODB'))!==4){fwrite(STDERR,"Required transactional tables not verified.\n");exit(2);}
function recovery_decision(PDO $pdo,array $c):array{
    $skip=fn($why)=>['reason'=>$why];
    if($c['status']!=='Registered'||$c['assigned_officer_id']!==null||(int)$c['is_deleted']!==0)return $skip('NOT_UNASSIGNED_REGISTERED');
    $id=(int)$c['id'];$dep=(int)$c['department_id'];$cat=(int)$c['category_id'];$ward=(int)$c['ward_id'];$zone=(int)$c['zone_id'];
    $q=$pdo->prepare('SELECT (SELECT COUNT(*) FROM complaint_assignments WHERE complaint_id=?) AS a,(SELECT COUNT(*) FROM complaint_escalations WHERE complaint_id=?) AS e');
    $q->execute([$id,$id]);$h=$q->fetch(PDO::FETCH_ASSOC);
    if((int)$h['a']||(int)$h['e'])return $skip('EXISTING_HISTORY_REVIEW');
    if(!valid_complaint_routing_context($pdo,$dep,$cat,$zone,$ward))return $skip('INVALID_CONTEXT');
    if(pdf_stage1_quarantined_reason($cat)!==null)return $skip('QUARANTINED');
    $policy=pdf_policy_routing_ready($pdo,$cat);$stage=$policy?pdf_policy_stage($policy,1):null;
    if(!$stage||(int)$stage['period_days']<=0)return $skip('INVALID_PDF_POLICY');
    $q=$pdo->prepare('SELECT da.officer_id,da.escalation_days,o.officer_name,o.designation,o.is_active FROM department_allocations da LEFT JOIN officers o ON o.id=da.officer_id WHERE da.department_id=? AND da.category_id=? AND da.ward_id=? AND da.zone_id=? AND da.stage_no=1 AND da.is_active=1');
    $q->execute([$dep,$cat,$ward,$zone]);$exact=$q->fetchAll(PDO::FETCH_ASSOC);
    if(count($exact)>1)return $skip('CONFLICTING_EXACT_RULES');
    if($exact){
        $x=$exact[0];$oid=(int)$x['officer_id'];
        if((int)$x['is_active']!==1||trim((string)$x['officer_name'])===''||!officer_stage_authorized($pdo,$cat,1,$oid,$dep,$ward))return $skip('INVALID_EXACT_OFFICER');
        if((int)$x['escalation_days']!==(int)$stage['period_days'])return $skip('EXACT_SLA_CONFLICT');
        return ['officer'=>$oid,'days'=>(int)$stage['period_days'],'name'=>$x['officer_name']];
    }
    $x=pdf_pick_least_loaded_officer($pdo,pdf_routing_candidates($pdo,$cat,1,$dep,$ward));
    if(!$x||trim((string)$x['officer_name'])==='')return $skip('NO_ELIGIBLE_SPECIALIST');
    return ['officer'=>(int)$x['id'],'days'=>(int)$stage['period_days'],'name'=>$x['officer_name']];
}
$lock=false;$log=null;$ready=0;$assigned=0;$skip=0;$errors=0;
$columns='id,reference_no,status,is_deleted,assigned_officer_id,department_id,category_id,ward_id,zone_id,created_at,due_at,updated_at';
try{
    if($write){
        $lock=(int)$pdo->query("SELECT GET_LOCK('smartcity_pending_allocation',0)")->fetchColumn()===1;
        if(!$lock)throw new RuntimeException('Allocation retry already running.');
        $dir='D:/xampp/backups/allocation-recovery-'.date('Ymd-His').'-'.bin2hex(random_bytes(3));
        if(!mkdir($dir,0700,true))throw new RuntimeException('Cannot create backup directory.');
        $log=fopen($dir.'/allocation-journal.jsonl','xb');
        if(!$log)throw new RuntimeException('Cannot open recovery journal.');
        echo "Recovery journal: {$dir}/allocation-journal.jsonl\n";
    }
    $sql="SELECT {$columns} FROM complaints WHERE is_deleted=0 AND status='Registered' AND assigned_officer_id IS NULL";
    $params=[];if($reference!==null){$sql.=' AND reference_no=?';$params[]=$reference;}
    $sql.=" ORDER BY id LIMIT {$limit}";
    $q=$pdo->prepare($sql);$q->execute($params);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
    echo ($write?'LIVE EXECUTE':'READ ONLY')."; examined=".count($rows)."\n";
    foreach($rows as $c){
        $ref=$c['reference_no'];$id=(int)$c['id'];
        try{
            if($write){
                $pdo->beginTransaction();
                $q=$pdo->prepare("SELECT {$columns} FROM complaints WHERE id=? FOR UPDATE");
                $q->execute([$id]);$c=$q->fetch(PDO::FETCH_ASSOC);
                if(!$c){$pdo->rollBack();$skip++;continue;}
            }else{
                $pdo->exec('SET TRANSACTION READ ONLY');$pdo->beginTransaction();
            }
            $d=recovery_decision($pdo,$c);
            if(isset($d['reason'])){$pdo->rollBack();$skip++;echo "[REVIEW] {$ref}: {$d['reason']}\n";continue;}
            $ready++;
            if(!$write){$pdo->rollBack();echo "[READY] {$ref}: #{$d['officer']} {$d['name']}; {$d['days']}d\n";continue;}
            $entry=json_encode(['event'=>'before','complaint'=>$c,'decision'=>$d],JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE)."\n";
            if(fwrite($log,$entry)!==strlen($entry)||!fflush($log))throw new RuntimeException('Cannot save recovery snapshot.');
            $oid=assign_officer_for_complaint($id,(int)$c['department_id'],(int)$c['category_id'],(int)$c['ward_id'],(int)$c['zone_id']);
            if($oid===null||$oid!==$d['officer'])throw new RuntimeException('Allocator decision changed; rolled back.');
            $q=$pdo->prepare("SELECT {$columns} FROM complaints WHERE id=?");$q->execute([$id]);$after=$q->fetch(PDO::FETCH_ASSOC);
            $q=$pdo->prepare('SELECT id,officer_id,assigned_at FROM complaint_assignments WHERE complaint_id=? AND is_current=1');$q->execute([$id]);$a=$q->fetchAll(PDO::FETCH_ASSOC);
            if(!$after||$after['status']!=='Assigned'||(int)$after['assigned_officer_id']!==$oid||
               $after['created_at']!==$c['created_at']||$after['reference_no']!==$c['reference_no']||
               count($a)!==1||(int)$a[0]['officer_id']!==$oid||
               $after['due_at']!==date('Y-m-d H:i:s',strtotime($a[0]['assigned_at'].' +'.$d['days'].' days')))
                throw new RuntimeException('Post-allocation invariant failed; rolled back.');
            $entry=json_encode(['event'=>'prepared','complaint'=>$after,'assignment'=>$a[0]],JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE)."\n";
            if(fwrite($log,$entry)!==strlen($entry)||!fflush($log))throw new RuntimeException('Cannot save recovery result.');
            $pdo->commit();$assigned++;
            $entry=json_encode(['event'=>'committed','id'=>$id])."\n";
            if(fwrite($log,$entry)!==strlen($entry)||!fflush($log)){fwrite(STDERR,"Journal commit marker failed; stopping. Check DB for {$ref}.\n");$errors++;break;}
            echo "[ALLOCATED] {$ref}: #{$oid}; SLA {$d['days']}d\n";
        }catch(Throwable $e){
            if($pdo->inTransaction())$pdo->rollBack();
            $errors++;fwrite(STDERR,"[ERROR] {$ref}: ".$e->getMessage()."\n");
            if($write)break;
        }
    }
    $remaining=$pdo->query("SELECT COUNT(*) FROM complaints WHERE is_deleted=0 AND status NOT IN ('Closed','Resolved','Rejected') AND COALESCE(assigned_officer_id,0)=0")->fetchColumn();
    echo "Ready={$ready}; allocated={$assigned}; review={$skip}; errors={$errors}; remaining_unassigned={$remaining}\n";
    echo "No SMS capture or escalation invoked by this worker. Registration dates retained; new Stage 1 SLA starts at actual allocation.\n";
}catch(Throwable $e){$errors++;fwrite(STDERR,$e->getMessage()."\n");}
finally{if($pdo->inTransaction())$pdo->rollBack();if(is_resource($log))fclose($log);if($lock)$pdo->query("SELECT RELEASE_LOCK('smartcity_pending_allocation')");}
exit($errors?1:0);
