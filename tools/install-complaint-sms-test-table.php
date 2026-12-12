<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(403);exit;}
require_once __DIR__.'/../includes/bootstrap.php';
require_once __DIR__.'/../includes/complaint-sms.php';
try{
 if(!scsms_test_target())throw new RuntimeException('Unexpected application target.');
 $pdo=db();
 if(!scsms_database_target($pdo))throw new RuntimeException('Unexpected database target.');
 $file=__DIR__.'/../database/migrations/2026_12_complaint_sms_test.sql';
 $sql=file_get_contents($file);
 if(!is_string($sql)||!preg_match('/^\s*CREATE TABLE IF NOT EXISTS complaint_sms_test_queue\s*\(/i',$sql)||substr_count($sql,';')!==1)throw new RuntimeException('Unexpected migration SQL.');
 $pdo->exec($sql);
 $columns=$pdo->query('SHOW COLUMNS FROM complaint_sms_test_queue')->fetchAll(PDO::FETCH_COLUMN);
 foreach(['id','complaint_id','officer_id','recipient_type','event_type','stage_no','destination','message','status','result_code','provider_message_id','created_at','processed_at'] as $column){
  if(!in_array($column,$columns,true))throw new RuntimeException('Existing SMS queue schema mismatch.');
 }
 $unique=$pdo->query("SHOW INDEX FROM complaint_sms_test_queue WHERE Key_name='uk_sms_test_event'")->fetchAll(PDO::FETCH_ASSOC);
 usort($unique,static fn($a,$b)=>(int)$a['Seq_in_index']<=>(int)$b['Seq_in_index']);
 if(array_column($unique,'Column_name')!==['complaint_id','event_type','stage_no']||array_filter($unique,static fn($r)=>(int)$r['Non_unique']!==0))throw new RuntimeException('SMS queue unique key mismatch.');
 echo (scsms_live_test_target()?'LIVE TEST':'LOCAL')." database guard: OK\n";
 echo "SMS queue table: OK. No complaint data modified. No SMS sent.\n";
}catch(Throwable $e){fwrite(STDERR,"SMS queue installation failed. Check target, migration and table schema. No SMS sent.\n");exit(1);}
