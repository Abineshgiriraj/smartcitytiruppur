<?php
declare(strict_types=1);
/**
 * Read-only officer inventory. Does not delete, archive, alter or update data.
 * IDs discovered in legacy tables are conservative evidence, not proof of identity.
 */
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/../includes/bootstrap.php';
$opts=getopt('', ['expect-db:']);
$expected=(string)($opts['expect-db']??'');
$pdo=db();
$actual=(string)$pdo->query('SELECT DATABASE()')->fetchColumn();
if($expected==='' || $actual!==$expected){fwrite(STDERR,"Database name mismatch; use --expect-db=smartcitytiruppur.\n");exit(1);}
function audit_ident(string $name): string {return "`".str_replace("`","``",$name)."`";}
try{
    $pdo->exec('START TRANSACTION READ ONLY');
    $officers=$pdo->query('SELECT id,is_active,user_id FROM officers')->fetchAll(PDO::FETCH_ASSOC);
    $inactive=[];$active=0;$other=0;
    foreach($officers as $o){$id=(int)$o['id'];if((int)$o['is_active']===1){$active++;continue;}
        if($o['is_active']===null || (int)$o['is_active']!==0){$other++;continue;}
        $inactive[$id]=['pending'=>false,'history'=>false,'refs'=>[],'linked'=>$o['user_id']!==null && (int)$o['user_id']!==0];
    }
    $historySources=['complaints'=>'assigned_officer_id','complaint_assignments'=>'officer_id','complaint_escalations'=>'officer_id'];
    $required=array_keys($historySources);
    $columns=$pdo->query("SELECT c.TABLE_NAME,c.COLUMN_NAME FROM information_schema.COLUMNS c
        JOIN information_schema.TABLES t ON t.TABLE_SCHEMA=c.TABLE_SCHEMA AND t.TABLE_NAME=c.TABLE_NAME AND t.TABLE_TYPE='BASE TABLE'
        WHERE c.TABLE_SCHEMA=DATABASE() ORDER BY c.TABLE_NAME,c.ORDINAL_POSITION")->fetchAll(PDO::FETCH_ASSOC);
    $available=[];$scan=[];
    foreach($columns as $col){$table=$col['TABLE_NAME'];$name=$col['COLUMN_NAME'];$available[$table][$name]=true;
        $normalized=strtolower(str_replace('_','',$name));
        if($table!=='officers' && (str_ends_with($normalized,'officerid') || $normalized==='officerids'))$scan[$table][$name]=true;
    }
    $fks=$pdo->query("SELECT TABLE_NAME,COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE
        WHERE TABLE_SCHEMA=DATABASE() AND REFERENCED_TABLE_SCHEMA=DATABASE() AND REFERENCED_TABLE_NAME='officers' AND REFERENCED_COLUMN_NAME='id'")->fetchAll(PDO::FETCH_ASSOC);
    foreach($fks as $fk)$scan[$fk['TABLE_NAME']][$fk['COLUMN_NAME']]=true;
    foreach($historySources as $t=>$c){if(!isset($available[$t][$c]))throw new RuntimeException('Required history field missing: '.$t.'.'.$c);$scan[$t][$c]=true;}
    foreach($pdo->query("SELECT DISTINCT assigned_officer_id FROM complaints WHERE is_deleted=0 AND status NOT IN ('Closed','Resolved','Rejected') AND assigned_officer_id IS NOT NULL") as $row){
        $id=(int)$row['assigned_officer_id'];if(isset($inactive[$id]))$inactive[$id]['pending']=true;
    }
    // Includes deleted complaints and inactive mappings: historical evidence must not be discarded.
    foreach($scan as $table=>$names)foreach(array_keys($names) as $column){
        $t=audit_ident($table);$c=audit_ident($column);$label=$table.'.'.$column;
        $q=$pdo->query("SELECT DISTINCT {$c} AS ref FROM {$t} WHERE {$c} IS NOT NULL");
        while($row=$q->fetch(PDO::FETCH_ASSOC)){
            $v=(string)$row['ref'];if(!ctype_digit($v))continue;$id=(int)$v;
            if(!isset($inactive[$id]))continue;
            $inactive[$id]['refs'][$label]=true;
            if(isset($historySources[$table]) && $historySources[$table]===$column)$inactive[$id]['history']=true;
            if(in_array($table,['officer_transfer_complaints'],true))$inactive[$id]['history']=true;
        }
        $q->closeCursor();
    }
    $stats=['total_officers'=>count($officers),'active_officers'=>$active,'inactive_officers'=>count($inactive),'other_status_records'=>$other,
        'inactive_with_pending_complaints'=>0,'inactive_with_history_no_pending'=>0,'inactive_other_detected_dependencies'=>0,'inactive_no_detected_dependencies'=>0];
    $refs=[];$reviewIds=[];
    foreach($inactive as $id=>$o){
        if($o['pending'])$stats['inactive_with_pending_complaints']++;
        elseif($o['history'])$stats['inactive_with_history_no_pending']++;
        elseif($o['linked']||$o['refs'])$stats['inactive_other_detected_dependencies']++;
        else{$stats['inactive_no_detected_dependencies']++;$reviewIds[]=$id;}
        foreach($o['refs'] as $label=>$v)$refs[$label]=($refs[$label]??0)+1;
        if($o['linked'])$refs['officers.user_id (linked account)']=($refs['officers.user_id (linked account)']??0)+1;
    }
    $pdo->exec('ROLLBACK');
    echo "Database: ".$actual."\nREAD-ONLY OFFICER CLEANUP AUDIT\n";
    foreach($stats as $k=>$v)printf("%-45s %d\n",$k,$v);
    echo "\nDetected reference columns (distinct inactive officers per column; overlap is expected):\n";ksort($refs);foreach($refs as $k=>$n)echo "$k: $n\n";
    echo "\nScanned reference columns: ".array_sum(array_map('count',$scan))."\n";
    echo "No detected dependency is NOT approval to delete. Legacy employee IDs, serialized data, external systems and other references require review. No rows were changed.\n";
}catch(Throwable $e){try{$pdo->exec('ROLLBACK');}catch(Throwable $ignored){}fwrite(STDERR,'Audit failed: '.$e->getMessage()."\n");exit(1);}
