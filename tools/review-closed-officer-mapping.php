<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(403);exit(2);}
$mode=$argv[1]??'';$file=$argv[2]??'';
$base=strtolower(str_replace('\\','/',(string)realpath(dirname(__DIR__))));
if(count($argv)!==4||$argv[3]!=='--expect-db=smartcitytiruppur'||!in_array($mode,['--preview','--apply-reviewed'],true)||
   strtoupper(gethostname())!=='ICCCSERVER1'||$base!=='d:/xampp/htdocs/smartcitytiruppur'||
   !preg_match('~^D:[/\\\\]xampp[/\\\\]backups[/\\\\][A-Za-z0-9_-]+\.csv$~iD',$file)){
    fwrite(STDERR,"Exact LIVE path/server and D:/xampp/backups/NAME.csv required.\n");exit(2);
}
require_once dirname(__DIR__).'/includes/bootstrap.php';
require_once dirname(__DIR__).'/includes/officer-authority.php';
require_once dirname(__DIR__).'/includes/pdf-escalation-policy.php';
$pdo=db();
if(DB_NAME!=='smartcitytiruppur'||!in_array(strtolower(DB_HOST),['localhost','127.0.0.1','::1'],true)||
   $pdo->query('SELECT DATABASE()')->fetchColumn()!=='smartcitytiruppur'||
   strtoupper((string)$pdo->query('SELECT @@hostname')->fetchColumn())!=='ICCCSERVER1'){
    fwrite(STDERR,"Wrong database.\n");exit(2);
}
$pdo->exec("SET SESSION time_zone='+05:30'");
$pdo->exec("SET SESSION innodb_lock_wait_timeout=5");
function closed_mapping_decide(PDO $pdo,array $c):array{
    $id=(int)$c['id'];$cat=(int)$c['category_id'];$dep=(int)$c['department_id'];$ward=(int)$c['ward_id'];$zone=(int)$c['zone_id'];
    $none=fn($reason)=>[0,'',$reason,0,''];
    if((int)$c['is_deleted']!==0||!in_array($c['status'],['Closed','Resolved','Rejected'],true)||$c['assigned_officer_id']!==null)return $none('REVIEW_EXISTING_OWNER_OR_STATUS');
    $q=$pdo->prepare('SELECT (SELECT COUNT(*) FROM complaint_assignments WHERE complaint_id=?)+(SELECT COUNT(*) FROM complaint_escalations WHERE complaint_id=?)');
    $q->execute([$id,$id]);if((int)$q->fetchColumn()>0)return $none('REVIEW_RECORDED_HISTORY');
    // A status-change actor is not evidence of operational assignment.
    $q=$pdo->prepare("SELECT DISTINCT o.id,o.officer_name FROM complaint_status_history h JOIN officers o ON o.user_id=h.changed_by WHERE h.complaint_id=? AND h.new_status IN ('Closed','Resolved','Rejected') ORDER BY o.id");
    $q->execute([$id]);$actors=$q->fetchAll(PDO::FETCH_ASSOC);
    $actorIds=implode(';',array_column($actors,'id'));
    if(!valid_complaint_routing_context($pdo,$dep,$cat,$zone,$ward))return [0,'','INVALID_CONTEXT',0,$actorIds];
    if(pdf_stage1_quarantined_reason($cat)!==null)return [0,'','QUARANTINED',0,$actorIds];
    $policy=pdf_policy_routing_ready($pdo,$cat);$stage=$policy?pdf_policy_stage($policy,1):null;
    if(!$stage||(int)$stage['period_days']<=0)return [0,'','INVALID_POLICY',0,$actorIds];
    $q=$pdo->prepare('SELECT da.officer_id,o.officer_name,o.designation,o.is_active,da.escalation_days FROM department_allocations da LEFT JOIN officers o ON o.id=da.officer_id WHERE da.department_id=? AND da.category_id=? AND da.zone_id=? AND da.ward_id=? AND da.stage_no=1 AND da.is_active=1');
    $q->execute([$dep,$cat,$zone,$ward]);$exact=$q->fetchAll(PDO::FETCH_ASSOC);
    if(count($exact)>1)return [0,'','CONFLICTING_EXACT_RULE',0,$actorIds];
    if($exact){
        $x=$exact[0];$oid=(int)$x['officer_id'];
        if((int)$x['is_active']!==1||trim((string)$x['officer_name'])===''||!officer_stage_authorized($pdo,$cat,1,$oid,$dep,$ward)||
           !pdf_policy_role_matches((string)$stage['role_label'],(string)$x['designation'])||
           (int)$x['escalation_days']!==(int)$stage['period_days'])return [0,'','INVALID_EXACT_RULE',0,$actorIds];
        return [$oid,$x['officer_name'],'MAPPED_EXACT_STAGE1',1,$actorIds];
    }
    // Stable selection independent of live workload, since this is not a work assignment.
    $candidates=array_values(array_filter(pdf_routing_candidates($pdo,$cat,1,$dep,$ward),fn($x)=>trim((string)$x['officer_name'])!==''));
    usort($candidates,fn($a,$b)=>[(int)$a['ward_rank'],(int)$a['id']]<=>[(int)$b['ward_rank'],(int)$b['id']]);
    if(!$candidates)return [0,'','NO_ELIGIBLE_SPECIALIST',0,$actorIds];
    return [(int)$candidates[0]['id'],$candidates[0]['officer_name'],'MAPPED_PDF_STAGE1',1,$actorIds];
}
function closed_mapping_row(PDO $pdo,array $c):array{
    [$oid,$name,$basis,$stage,$actors]=closed_mapping_decide($pdo,$c);
    // CSV formula-injection protection for names.
    if(preg_match('/^[=+@\-\t\r]/',$name))$name="'".$name;
    return [(string)$c['id'],(string)$c['reference_no'],(string)$c['status'],(string)$c['created_at'],(string)$c['closed_at'],
        (string)$c['department_id'],(string)$c['category_id'],(string)$c['zone_id'],(string)$c['ward_id'],
        (string)$oid,$name,$basis,(string)$stage,$actors];
}
$header=['complaint_id','reference_no','status','registered_at','closed_at','department_id','category_id','zone_id','ward_id','proposed_officer_id','officer_name','basis','stage','recorded_closure_actor_ids'];
$cols='id,reference_no,status,created_at,closed_at,department_id,category_id,zone_id,ward_id,assigned_officer_id,is_deleted';
$lock=false;$fh=null;
try{
    if($mode==='--preview'){
        $fh=fopen($file,'xb');if(!$fh)throw new RuntimeException('Cannot create report; choose a new filename.');
        fputcsv($fh,$header);
        $pdo->exec('SET TRANSACTION READ ONLY');$pdo->beginTransaction();
        $rows=$pdo->query("SELECT {$cols} FROM complaints WHERE is_deleted=0 AND status IN ('Closed','Resolved','Rejected') AND assigned_officer_id IS NULL ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
        $counts=[];foreach($rows as $c){$row=closed_mapping_row($pdo,$c);if(fputcsv($fh,$row)===false)throw new RuntimeException('CSV write failed.');$counts[$row[11]]=($counts[$row[11]]??0)+1;}
        $pdo->rollBack();fclose($fh);$fh=null;
        echo json_encode($counts,JSON_PRETTY_PRINT)."\nReport: {$file}\nREAD ONLY. No database rows changed.\n";exit(0);
    }
    $fh=fopen($file,'rb');if(!$fh||fgetcsv($fh)!==$header)throw new RuntimeException('Invalid reviewed CSV.');
    $plans=[];while(($row=fgetcsv($fh))!==false){
        if(count($row)!==count($header)||!ctype_digit($row[0])||isset($plans[$row[0]]))throw new RuntimeException('Invalid or duplicate row.');
        if(in_array($row[11],['MAPPED_EXACT_STAGE1','MAPPED_PDF_STAGE1'],true)&&ctype_digit($row[9])&&(int)$row[9]>0)$plans[$row[0]]=$row;
    }
    fclose($fh);$fh=null;
    if(!$plans||count($plans)>1000)throw new RuntimeException('No reviewed mappings or batch exceeds 1000.');
    $lock=(int)$pdo->query("SELECT GET_LOCK('smartcity_closed_mapping',0)")->fetchColumn()===1;
    if(!$lock)throw new RuntimeException('Another mapping process is running.');
    // Additive reporting-only table, deliberately not joined by authorization or performance queries.
    $pdo->exec("CREATE TABLE IF NOT EXISTS complaint_closed_officer_mapping (
      complaint_id BIGINT UNSIGNED NOT NULL PRIMARY KEY, officer_id INT UNSIGNED NOT NULL,
      mapping_basis VARCHAR(40) NOT NULL, calculated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      reference_no VARCHAR(25) NOT NULL, category_id INT UNSIGNED NOT NULL, department_id INT UNSIGNED NOT NULL,
      ward_id INT UNSIGNED NOT NULL, zone_id INT UNSIGNED NOT NULL,
      CONSTRAINT fk_ccom_complaint FOREIGN KEY(complaint_id) REFERENCES complaints(id) ON DELETE CASCADE,
      CONSTRAINT fk_ccom_officer FOREIGN KEY(officer_id) REFERENCES officers(id) ON DELETE RESTRICT
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $engine=$pdo->query("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='complaint_closed_officer_mapping'")->fetchColumn();
    if(strtoupper((string)$engine)!=='INNODB')throw new RuntimeException('Mapping table is not transactional.');
    $pdo->beginTransaction();$q=$pdo->prepare("SELECT {$cols} FROM complaints WHERE id=? FOR UPDATE");
    $exists=$pdo->prepare('SELECT officer_id,mapping_basis,reference_no,category_id,department_id,ward_id,zone_id FROM complaint_closed_officer_mapping WHERE complaint_id=? FOR UPDATE');
    $ins=$pdo->prepare('INSERT INTO complaint_closed_officer_mapping(complaint_id,officer_id,mapping_basis,reference_no,category_id,department_id,ward_id,zone_id) VALUES(?,?,?,?,?,?,?,?)');
    $inserted=0;$same=0;
    foreach($plans as $id=>$row){
        $q->execute([$id]);$c=$q->fetch(PDO::FETCH_ASSOC);
        if(!$c||closed_mapping_row($pdo,$c)!==$row)throw new RuntimeException('Reviewed mapping stale or changed for ID '.$id.'; rerun preview.');
        $exists->execute([$id]);$old=$exists->fetch(PDO::FETCH_NUM);
        $values=[$row[9],$row[11],$row[1],$row[6],$row[5],$row[8],$row[7]];
        if($old){if(array_map('strval',$old)!==$values)throw new RuntimeException('Existing mapping differs for ID '.$id);$same++;continue;}
        $ins->execute(array_merge([$id],$values));$inserted++;
    }
    $pdo->commit();echo "Calculated mappings stored={$inserted}; already present={$same}. Actual assignments, status, dates and history unchanged.\n";
}catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();fwrite(STDERR,$e->getMessage()."\n");exit(1);}
finally{if(is_resource($fh))fclose($fh);if($lock)$pdo->query("SELECT RELEASE_LOCK('smartcity_closed_mapping')");}
