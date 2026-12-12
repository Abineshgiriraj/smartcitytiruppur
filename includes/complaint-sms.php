<?php
declare(strict_types=1);
// First release deliberately cannot send to real citizen or officer numbers.
function scsms_test_number():string{return '7094569940';}
function scsms_local_target():bool{
 $root=strtolower(str_replace('\\','/',(string)realpath(__DIR__.'/..')));
 return $root==='d:/xampp/htdocs/test/smartcitytiruppur'
  &&strtoupper((string)gethostname())!=='ICCCSERVER1'
  &&defined('APP_ENV')&&APP_ENV==='local'
  &&defined('DB_HOST')&&in_array(DB_HOST,['127.0.0.1','localhost'],true)
  &&defined('DB_NAME')&&DB_NAME==='smartcitytiruppur';
}
function scsms_config():array{
 if(!scsms_local_target())return ['mode'=>'off'];
 $file='D:/SmartCity_SMS/test.json';
 if(!is_file($file)||!is_readable($file)||filesize($file)>16384)return ['mode'=>'off'];
 $cfg=json_decode((string)file_get_contents($file),true);
 return is_array($cfg)&&in_array($cfg['mode']??'', ['simulate','test'],true)?$cfg:['mode'=>'off'];
}
function scsms_mobile($value):string{
 $n=preg_replace('/[\s()+-]+/','',(string)$value);
 if(strlen($n)===12&&str_starts_with($n,'91'))$n=substr($n,2);
 return preg_match('/^[6-9][0-9]{9}$/D',$n)?$n:'';
}
function scsms_tamil_category(string $category,array $dict):?string{
 $s=trim($dict[$category]??$category);
 if(!preg_match('/[\x{0B80}-\x{0BFF}]/u',$s)||preg_match('/[^\x{0B80}-\x{0BFF}0-9\s(),.\/\-–]/u',$s))return null;
 return $s;
}
function scsms_dictionary():array{
 $data=[];
 foreach(['public.json','public-ui-overlay.json'] as $f){
  $path=__DIR__.'/../languages/'.$f;
  if(is_readable($path)){$j=json_decode((string)file_get_contents($path),true);if(is_array($j['ta']??null))$data=array_replace($data,$j['ta']);}
 }
 return $data;
}
function scsms_message(string $kind,string $ref,?string $category):?string{
 if(!preg_match('/^[A-Za-z0-9-]{1,40}$/D',$ref))return null;
 $phone=scsms_test_number();$footer=' - திருப்பூர் மாநகராட்சி';
 if($kind==='public')return "உங்கள் புகார் எண் {$ref} இந்த {$phone} க்கு அனுப்பப்பட்டது. தீர்க்கப்படாவிட்டால் தொடர்பு கொள்ளவும்.".$footer;
 if($category===null)return null;
 if($kind==='allocation')return "{$category} தொடர்பான புகார் எண் {$ref} தங்களுக்கு ஒதுக்கப்பட்டுள்ளது. புகார்தாரரின் தொடர்பு எண்: {$phone}.".$footer;
 if($kind==='escalation')return "{$category} தொடர்பான புகார் எண் {$ref} தீர்க்கப்படாததால் தங்களுக்கு மேல்நடவடிக்கைக்காக ஒதுக்கப்பட்டுள்ளது. புகார்தாரரின் தொடர்பு எண்: {$phone}.".$footer;
 return null;
}
function scsms_capture(PDO $pdo,int $id,string $event,int $stage,int $officer):void{
 $cfg=scsms_config();if($cfg['mode']==='off')return;
 if(!$pdo->inTransaction())return;
 // No external API requests inside a complaint transaction.
 $pdo->exec('SAVEPOINT scsms_capture');
 try{
  $q=$pdo->prepare('SELECT c.reference_no,c.mobile_no,c.assigned_officer_id,c.is_deleted,cc.category_name FROM complaints c JOIN complaint_categories cc ON cc.id=c.category_id WHERE c.id=?');
  $q->execute([$id]);$c=$q->fetch(PDO::FETCH_ASSOC);
  if(!$c||(int)$c['is_deleted']!==0||$officer<1||(int)$c['assigned_officer_id']!==$officer||scsms_mobile($c['mobile_no'])!==scsms_test_number())return;
  if($event==='registration'&&$stage===1)$kinds=['public','allocation'];
  elseif($event==='escalation'&&$stage>=2&&$stage<=6){
   // Existing complaints never become enrolled merely because a worker runs.
   $q=$pdo->prepare("SELECT COUNT(*) FROM complaint_sms_test_queue WHERE complaint_id=? AND event_type='public' AND stage_no=1");$q->execute([$id]);if(!(int)$q->fetchColumn())return;
   $kinds=['escalation'];
  }else return;
  $category=scsms_tamil_category((string)$c['category_name'],scsms_dictionary());
  $ins=$pdo->prepare('INSERT INTO complaint_sms_test_queue(complaint_id,officer_id,recipient_type,event_type,stage_no,destination,message,status,result_code) VALUES(?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE id=id');
  foreach($kinds as $kind){
   $msg=scsms_message($kind,(string)$c['reference_no'],$category);
   $ins->execute([$id,$officer,$kind==='public'?'Public':'Officer',$kind,$stage,scsms_test_number(),$msg??'', $msg===null?'Blocked':'Queued',$msg===null?'MISSING_TAMIL_CATEGORY_OR_INVALID_REFERENCE':null]);
  }
 }catch(Throwable $ex){
  // Missing migration or queue failure must not break registration/escalation.
  // A deadlock may already have rolled back the outer transaction: propagate it.
  if(!$pdo->inTransaction())throw $ex;
  $pdo->exec('ROLLBACK TO SAVEPOINT scsms_capture');
  error_log('Complaint SMS test capture failed; complaint workflow continues.');
 }finally{
  if($pdo->inTransaction())$pdo->exec('RELEASE SAVEPOINT scsms_capture');
 }
}
function scsms_logs(PDO $pdo,int $id):?array{
 if(!scsms_local_target())return null;
 try{$q=$pdo->prepare('SELECT recipient_type,event_type,stage_no,destination,message,status,result_code,created_at FROM complaint_sms_test_queue WHERE complaint_id=? ORDER BY id');$q->execute([$id]);return $q->fetchAll(PDO::FETCH_ASSOC);}catch(Throwable $e){return null;}
}
// Recovered from the existing PGP controller; its two known templates are English.
function scsms_known_entity_id():string{return '1001821773487954916';}
function scsms_known_english_templates():array{return ['1007157894429878024','1007318363221524065'];}
function scsms_api_endpoint():string{return 'https://cloud.smsindiahub.in/api/mt/SendSMS';}
function scsms_configuration_issues(array $cfg,string $kind):array{
 $issues=[];
 if(!is_string($cfg['api_key']??null)||trim($cfg['api_key'])==='')$issues[]='API_KEY_MISSING';
 if(!preg_match('/^[A-Z]{6}$/D',(string)($cfg['sender_id']??'')))$issues[]='SENDER_ID_INVALID';
 if(!preg_match('/^[0-9]{10,25}$/D',(string)($cfg['entity_id']??'')))$issues[]='ENTITY_ID_MISSING_OR_INVALID';
 $id=$cfg['template_ids'][$kind]??'';
 if(!is_string($id)||!preg_match('/^[0-9]{10,25}$/D',$id))$issues[]='TAMIL_TEMPLATE_ID_MISSING_OR_INVALID';
 elseif(in_array($id,scsms_known_english_templates(),true))$issues[]='LEGACY_ENGLISH_TEMPLATE_NOT_ALLOWED';
 if(($cfg['approved_texts'][$kind]??null)!==scsms_template($kind))$issues[]='TAMIL_TEMPLATE_TEXT_MISMATCH';
 return $issues;
}
function scsms_api_parameters(array $cfg,array $row):array{
 if(($cfg['mode']??'')!=='test'||($row['destination']??'')!==scsms_test_number())throw new RuntimeException('Test destination guard failed.');
 $kind=$row['event_type']??'';
 $id=$cfg['template_ids'][$kind]??'';
 $issues=scsms_configuration_issues($cfg,$kind);
 if($issues)throw new RuntimeException(implode(', ',$issues));
 if(!is_string($row['message']??null)||!preg_match('/[\x{0B80}-\x{0BFF}]/u',$row['message']))throw new RuntimeException('Tamil message required.');
 // Current REST endpoint, not the legacy pushsms.aspx parameter convention.
 return ['APIKey'=>trim($cfg['api_key']),'senderid'=>$cfg['sender_id'],'channel'=>'Trans','DCS'=>8,'flashsms'=>0,'number'=>'91'.scsms_test_number(),'text'=>$row['message'],'DLTTemplateId'=>$id,'PEId'=>$cfg['entity_id']];
}
function scsms_template(string $kind):string{
 return match($kind){
 'public'=>'உங்கள் புகார் எண் {#var#} இந்த {#var#} க்கு அனுப்பப்பட்டது. தீர்க்கப்படாவிட்டால் தொடர்பு கொள்ளவும். - திருப்பூர் மாநகராட்சி',
 'allocation'=>'{#var#} தொடர்பான புகார் எண் {#var#} தங்களுக்கு ஒதுக்கப்பட்டுள்ளது. புகார்தாரரின் தொடர்பு எண்: {#var#}. - திருப்பூர் மாநகராட்சி',
 'escalation'=>'{#var#} தொடர்பான புகார் எண் {#var#} தீர்க்கப்படாததால் தங்களுக்கு மேல்நடவடிக்கைக்காக ஒதுக்கப்பட்டுள்ளது. புகார்தாரரின் தொடர்பு எண்: {#var#}. - திருப்பூர் மாநகராட்சி',
 default=>throw new RuntimeException('Unknown template')};
}
