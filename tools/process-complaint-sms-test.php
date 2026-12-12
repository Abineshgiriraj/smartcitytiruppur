<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(403);exit;}
require_once __DIR__.'/../includes/bootstrap.php';
require_once __DIR__.'/../includes/complaint-sms.php';
try{
 if(!scsms_test_target())throw new RuntimeException('Authorized SMS test project only.');
 $cfg=scsms_config();$pdo=db();
 if(!scsms_database_target($pdo))throw new RuntimeException('Wrong database.');
 $send=in_array('--send',$argv,true);$simulate=in_array('--simulate',$argv,true);
 if($send&&$simulate)throw new RuntimeException('Choose one mode.');
 if($send&&($cfg['mode']??'')!=='test')throw new RuntimeException('Test mode not enabled.');
 if($simulate&&($cfg['mode']??'')!=='simulate')throw new RuntimeException('Simulation mode not enabled.');
 // Do not redirect or replay queued notifications for an earlier test recipient.
 $skipped=$pdo->prepare("SELECT COUNT(*) FROM complaint_sms_test_queue WHERE status='Queued' AND destination<>?");
 $skipped->execute([scsms_test_number()]);
 $oldCount=(int)$skipped->fetchColumn();
 if($oldCount>0)echo "Queued rows for previous/other destinations ignored: {$oldCount}.\n";
 $q=$pdo->prepare("SELECT id,event_type,stage_no,destination,message FROM complaint_sms_test_queue WHERE status='Queued' AND destination=? ORDER BY id LIMIT 10");
 $q->execute([scsms_test_number()]);
 $rows=$q->fetchAll(PDO::FETCH_ASSOC);
 if(!$rows&&($send||$simulate)){echo "No queued SMS for current test destination. No SMS sent.\n";exit;}
 if(!$send&&!$simulate){foreach($rows as $row)echo json_encode($row,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR).PHP_EOL;echo "READ ONLY. No SMS sent.\n";exit;}
 if($send&&!function_exists('curl_init'))throw new RuntimeException('Enable PHP cURL.');
 if((int)$pdo->query("SELECT GET_LOCK('smartcity_sms_test_worker',0)")->fetchColumn()!==1)throw new RuntimeException('Another SMS worker is running.');
 try{
  foreach($rows as $row){
   if($row['destination']!==scsms_test_number())throw new RuntimeException('Unexpected destination. No send.');
   if($send){
    $issues=scsms_configuration_issues($cfg,$row['event_type']);
    if($issues){fwrite(STDERR,'#'.$row['id'].' BLOCKED: '.implode(', ',$issues)."\n");throw new RuntimeException('SMS configuration incomplete.'); }
   }
   $params=$send?scsms_api_parameters($cfg,$row):[];
   $q=$pdo->prepare("UPDATE complaint_sms_test_queue SET status='Processing' WHERE id=? AND status='Queued'");$q->execute([$row['id']]);if($q->rowCount()!==1)continue;
   $status='Unknown';$code='AMBIGUOUS_RESULT_NO_AUTO_RETRY';$messageId=null;
   if($simulate){$status='Simulated';$code='NO_NETWORK_REQUEST';}
   else{
    // Fixed HTTPS host; no redirects, TLS verification on. Never log URL or response body.
    $ch=curl_init(scsms_api_endpoint().'?'.http_build_query($params,'','&',PHP_QUERY_RFC3986));
    curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>15,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2]);
    $response=curl_exec($ch);$http=curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);
    if(is_string($response)&&$http>=200&&$http<300){
     $j=json_decode($response,true);$err=$j['ErrorCode']??null;
     if((string)$err==='000'){$status='Accepted';$code='000';}
     elseif((string)$err==='006'&&is_string($j['ErrorMessage']??null)&&stripos($j['ErrorMessage'],'Invalid template text')!==false){$status='Failed';$code='PROVIDER_006_INVALID_TEMPLATE_TEXT';}
     elseif(is_scalar($err)&&preg_match('/^[0-9]{1,8}$/D',(string)$err)){$status='Failed';$code='PROVIDER_'.(string)$err;}
     // The legacy pushsms response nests IDs under MessageData/MessageParts.
     // Keep the first segment ID for manual reconciliation (not proof of delivery).
     $mid=$j['MessageId']??$j['MessageID']??$j['MessageData'][0]['MessageParts'][0]['MessageId']??$j['MessageData'][0]['MessageId']??null;
     if(is_scalar($mid)&&preg_match('/^[A-Za-z0-9_-]{1,100}$/D',(string)$mid))$messageId=(string)$mid;
    }
   }
   $pdo->prepare('UPDATE complaint_sms_test_queue SET status=?,result_code=?,provider_message_id=?,processed_at=NOW() WHERE id=? AND status=\'Processing\'')->execute([$status,$code,$messageId,$row['id']]);
   echo "#{$row['id']} {$status} {$code}\n";
   // Stop on any rejection or ambiguous result; leave remaining rows queued.
   if($send&&$status!=='Accepted')break;
  }
 }finally{$pdo->query("SELECT RELEASE_LOCK('smartcity_sms_test_worker')");}
}catch(Throwable $e){fwrite(STDERR,"SMS test stopped. Check local configuration and queue state. No automatic retry of Processing or Unknown rows.\n");exit(1);}
