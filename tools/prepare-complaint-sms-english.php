<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(403);exit;}
require_once __DIR__.'/../includes/bootstrap.php';
require_once __DIR__.'/../includes/complaint-sms.php';
try{
 if(!scsms_local_target())throw new RuntimeException('LOCAL only.');
 $pdo=db();
 if((string)$pdo->query('SELECT DATABASE()')->fetchColumn()!=='smartcitytiruppur'||strtoupper((string)$pdo->query('SELECT @@hostname')->fetchColumn())==='ICCCSERVER1')throw new RuntimeException('Wrong database.');
 $ref=$argv[1]??'';
 if(!preg_match('/^[A-Za-z0-9-]{1,40}$/D',$ref))throw new RuntimeException('Provide exact test complaint reference.');
 if((int)$pdo->query("SELECT GET_LOCK('smartcity_sms_test_worker',0)")->fetchColumn()!==1)throw new RuntimeException('SMS worker busy.');
 try{
  $pdo->beginTransaction();
  $q=$pdo->prepare("SELECT q.id,q.event_type,q.destination,q.message,c.reference_no,c.mobile_no,cc.category_name FROM complaint_sms_test_queue q JOIN complaints c ON c.id=q.complaint_id JOIN complaint_categories cc ON cc.id=c.category_id WHERE c.reference_no=? AND c.is_deleted=0 AND q.status='Queued' AND q.processed_at IS NULL AND q.provider_message_id IS NULL FOR UPDATE");
  $q->execute([$ref]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
  $update=$pdo->prepare("UPDATE complaint_sms_test_queue SET message=? WHERE id=? AND status='Queued' AND processed_at IS NULL AND provider_message_id IS NULL");
  $count=0;
  foreach($rows as $row){
   if($row['destination']!==scsms_test_number()||scsms_mobile($row['mobile_no'])!==scsms_test_number())throw new RuntimeException('Test recipient guard failed.');
   $new=scsms_message($row['event_type'],$row['reference_no'],scsms_english_category($row['category_name']));
   if($new===null)throw new RuntimeException('Invalid category or reference.');
   if($row['message']===$new)continue;
   if(!preg_match('/[\x{0B80}-\x{0BFF}]/u',$row['message']))throw new RuntimeException('Unexpected existing message; no change.');
   $update->execute([$new,$row['id']]);$count+=$update->rowCount();
  }
  $pdo->commit();
  echo "English queue messages updated: {$count}. No SMS sent.\n";
 }finally{if($pdo->inTransaction())$pdo->rollBack();$pdo->query("SELECT RELEASE_LOCK('smartcity_sms_test_worker')");}
}catch(Throwable $e){fwrite(STDERR,"English queue preparation stopped. No SMS sent.\n");exit(1);}
