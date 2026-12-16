<?php
declare(strict_types=1);
// First release deliberately cannot send to real citizen or officer numbers.
function scsms_test_number():string{return '9952555316';}
function scsms_local_target():bool{
 $root=strtolower(str_replace('\\','/',(string)realpath(__DIR__.'/..')));
 return $root==='d:/xampp/htdocs/test/smartcitytiruppur'
  &&strtoupper((string)gethostname())!=='ICCCSERVER1'
  &&defined('APP_ENV')&&APP_ENV==='local'
  &&defined('DB_HOST')&&in_array(DB_HOST,['127.0.0.1','localhost'],true)
  &&defined('DB_NAME')&&DB_NAME==='smartcitytiruppur';
}
function scsms_live_test_target():bool{
 $root=strtolower(str_replace('\\','/',(string)realpath(__DIR__.'/..')));
 return $root==='d:/xampp/htdocs/smartcitytiruppur'
  &&strtoupper((string)gethostname())==='ICCCSERVER1'
  // The deployed ICCCSERVER1 config currently says local; do not change global APP_ENV for SMS.
  &&defined('APP_ENV')&&in_array(APP_ENV,['local','production'],true)
  &&defined('DB_HOST')&&in_array(DB_HOST,['127.0.0.1','localhost'],true)
  &&defined('DB_NAME')&&DB_NAME==='smartcitytiruppur';
}
function scsms_test_target():bool{return scsms_local_target()||scsms_live_test_target();}
function scsms_database_target(PDO $pdo):bool{
 if(!scsms_test_target()||(string)$pdo->query('SELECT DATABASE()')->fetchColumn()!=='smartcitytiruppur')return false;
 $host=strtoupper((string)$pdo->query('SELECT @@hostname')->fetchColumn());
 return scsms_live_test_target()?$host==='ICCCSERVER1':$host!=='ICCCSERVER1';
}
function scsms_config():array{
 if(!scsms_test_target())return ['mode'=>'off'];
 $live=scsms_live_test_target();
 $file=$live?'D:/SmartCity_SMS/live-test.json':'D:/SmartCity_SMS/test.json';
 if(!is_file($file)||!is_readable($file)||filesize($file)>16384)return ['mode'=>'off'];
 $cfg=json_decode((string)file_get_contents($file),true);
 if(!is_array($cfg)||!in_array($cfg['mode']??'', ['simulate','test'],true))return ['mode'=>'off'];
 if($live&&($cfg['allow_live_test']??false)!==true)return ['mode'=>'off'];
 return $cfg;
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
function scsms_tamil_message(string $kind,string $ref,?string $category):?string{
 if(!preg_match('/^[A-Za-z0-9-]{1,40}$/D',$ref))return null;
 $phone=scsms_test_number();$footer=' - திருப்பூர் மாநகராட்சி';
 if($kind==='public')return "உங்கள் புகார் எண் {$ref} இந்த {$phone} க்கு அனுப்பப்பட்டது. தீர்க்கப்படாவிட்டால் தொடர்பு கொள்ளவும்.".$footer;
 if($category===null)return null;
 if($kind==='allocation')return "{$category} தொடர்பான புகார் எண் {$ref} தங்களுக்கு ஒதுக்கப்பட்டுள்ளது. புகார்தாரரின் தொடர்பு எண்: {$phone}.".$footer;
 if($kind==='escalation')return "{$category} தொடர்பான புகார் எண் {$ref} தீர்க்கப்படாததால் தங்களுக்கு மேல்நடவடிக்கைக்காக ஒதுக்கப்பட்டுள்ளது. புகார்தாரரின் தொடர்பு எண்: {$phone}.".$footer;
 return null;
}
function scsms_english_category(string $category):?string{
 $category=trim($category);
 return preg_match('~^[A-Za-z0-9][A-Za-z0-9 ,().&/\-]{0,79}$~D',$category)?$category:null;
}
function scsms_message(string $kind,string $ref,?string $category,?array $cfg=null):?string{
 if(!preg_match('/^[A-Za-z0-9-]{1,40}$/D',$ref))return null;
 $phone=scsms_test_number();
 if($kind==='public')return "Your Complaint refno {$ref} has been forwarded to {$phone}. If not resolved please contact. Tiruppur City Municipal Corporation TCMC";
 if(!in_array($kind,['allocation','escalation'],true)||$category===null||scsms_english_category($category)!==$category)return null;
 $cfg=$cfg??scsms_config();
 if($kind==='escalation'&&scsms_escalation_category_enabled($cfg))$category.=scsms_escalation_category_suffix();
 return vsprintf(str_replace('{#var#}', '%s', scsms_template($kind,$cfg)),[$ref,$category,$phone]);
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
  if(!scsms_database_target($pdo))return;
  if($event==='registration'&&$stage===1)$kinds=['public','allocation'];
  elseif($event==='escalation'&&$stage>=2&&$stage<=6){
   // Existing complaints never become enrolled merely because a worker runs.
   $q=$pdo->prepare("SELECT COUNT(*) FROM complaint_sms_test_queue WHERE complaint_id=? AND event_type='public' AND stage_no=1");$q->execute([$id]);if(!(int)$q->fetchColumn())return;
   $kinds=['escalation'];
  }else return;
  $category=scsms_english_category((string)$c['category_name']);
  $ins=$pdo->prepare('INSERT INTO complaint_sms_test_queue(complaint_id,officer_id,recipient_type,event_type,stage_no,destination,message,status,result_code) VALUES(?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE id=id');
  foreach($kinds as $kind){
   $msg=scsms_message($kind,(string)$c['reference_no'],$category,$cfg);
   $ins->execute([$id,$officer,$kind==='public'?'Public':'Officer',$kind,$stage,scsms_test_number(),$msg??'', $msg===null?'Blocked':'Queued',$msg===null?'INVALID_ENGLISH_CATEGORY_OR_REFERENCE':null]);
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
 if(!scsms_test_target()||scsms_config()['mode']==='off')return null;
 try{if(!scsms_database_target($pdo))return null;$q=$pdo->prepare('SELECT recipient_type,event_type,stage_no,destination,message,status,result_code,created_at FROM complaint_sms_test_queue WHERE complaint_id=? ORDER BY id');$q->execute([$id]);return $q->fetchAll(PDO::FETCH_ASSOC);}catch(Throwable $e){return null;}
}
// Recovered from the existing PGP controller; its two known templates are English.
function scsms_known_entity_id():string{return '1001821773487954916';}
function scsms_known_english_templates():array{return ['1007157894429878024','1007318363221524065'];}
function scsms_api_endpoint():string{return 'https://cloud.smsindiahub.in/api/mt/SendSMS';}
function scsms_configuration_issues(array $cfg,string $kind):array{
 $issues=[];
 if(!is_string($cfg['api_key']??null)||trim($cfg['api_key'])==='')$issues[]='API_KEY_MISSING';
 if(($cfg['sender_id']??'')!=='PGTSCL')$issues[]='SENDER_ID_MISMATCH';
 if(($cfg['entity_id']??'')!==scsms_known_entity_id())$issues[]='ENTITY_ID_MISMATCH';
 if(!in_array($kind,['public','allocation','escalation'],true))return ['UNKNOWN_EVENT'];
 if($kind==='escalation'&&scsms_distinct_escalation_enabled($cfg)&&($cfg['escalation_category_suffix_enabled']??false)===true)$issues[]='CONFLICTING_ESCALATION_MODES';
 if($kind==='escalation'&&scsms_distinct_escalation_enabled($cfg)){
  $id=$cfg['template_ids']['escalation']??null;
  if(!is_string($id)||!preg_match('/^[0-9]{10,25}$/D',$id)||in_array($id,scsms_known_english_templates(),true))$issues[]='ESCALATION_TEMPLATE_ID_REQUIRED';
 }elseif(($cfg['template_ids'][$kind]??'')!==scsms_known_english_templates()[$kind==='public'?0:1])$issues[]='ENGLISH_TEMPLATE_ID_MISMATCH';
 if(($cfg['approved_texts'][$kind]??null)!==scsms_template($kind,$cfg))$issues[]='ENGLISH_TEMPLATE_TEXT_MISMATCH';
 if(($cfg['language']??'')!=='en')$issues[]='ENGLISH_CONFIG_REQUIRED';
 return $issues;
}
function scsms_api_parameters(array $cfg,array $row):array{
 if(($cfg['mode']??'')!=='test'||($row['destination']??'')!==scsms_test_number())throw new RuntimeException('Test destination guard failed.');
 $kind=$row['event_type']??'';
 $issues=scsms_configuration_issues($cfg,$kind);
 if($issues)throw new RuntimeException(implode(', ',$issues));
 $msg=$row['message']??null;
 if(!is_string($msg)||!preg_match('/^[\x20-\x7E]+$/D',$msg))throw new RuntimeException('English message required; prepare existing Tamil queue first.');
 $messageCfg=$cfg;
 // Already queued legacy escalation messages keep their original wording and ID.
 if($kind==='escalation'&&scsms_distinct_escalation_enabled($cfg)&&str_starts_with($msg,'A new complaint with refno ')){
  $messageCfg['escalation_distinct_enabled']=false;
  $messageCfg['template_ids']['escalation']=scsms_known_english_templates()[1];
  $messageCfg['approved_texts']['escalation']=scsms_template('allocation',$cfg);
 }
 $pattern=str_replace(preg_quote('{#var#}','~'),'(.+?)',preg_quote(scsms_template($kind,$messageCfg),'~'));
 if(!preg_match('~^'.$pattern.'$~D',$msg,$vars))throw new RuntimeException('Queued message does not match expected English template.');
 $category=$kind==='public'?null:$vars[2];
 if($kind==='escalation'&&scsms_escalation_category_enabled($messageCfg)){
  $suffix=scsms_escalation_category_suffix();
  if(str_ends_with($category,$suffix)){
   $category=substr($category,0,-strlen($suffix));
  }else{
   // Already queued messages without the suffix keep the original approved text.
   $messageCfg['escalation_category_suffix_enabled']=false;
  }
 }
 if(scsms_message($kind,$vars[1],$category,$messageCfg)!==$msg)throw new RuntimeException('Queued message does not match expected English template or test contact.');
 return ['APIKey'=>trim($cfg['api_key']),'senderid'=>$cfg['sender_id'],'channel'=>'Trans','DCS'=>0,'flashsms'=>0,'number'=>'91'.scsms_test_number(),'text'=>$msg,'DLTTemplateId'=>$messageCfg['template_ids'][$kind],'PEId'=>$cfg['entity_id']];
}
function scsms_escalation_category_suffix():string{
 return ' - This complaint has been escalated to you';
}
function scsms_escalation_category_enabled(array $cfg):bool{
 return ($cfg['escalation_category_suffix_enabled']??false)===true&&!scsms_distinct_escalation_enabled($cfg);
}
function scsms_distinct_escalation_enabled(array $cfg):bool{
 return ($cfg['escalation_distinct_enabled']??false)===true;
}
function scsms_escalation_template():string{
 return 'Complaint with refno {#var#} has been escalated to you regarding {#var#}. Contact number {#var#} - Tiruppur City Municipal Corporation TCMC';
}
function scsms_template(string $kind,?array $cfg=null):string{
 if($kind==='escalation'&&scsms_distinct_escalation_enabled($cfg??scsms_config()))return scsms_escalation_template();
 return match($kind){
 'public'=>'Your Complaint refno {#var#} has been forwarded to {#var#}. If not resolved please contact. Tiruppur City Municipal Corporation TCMC',
 'allocation','escalation'=>'A new complaint with refno {#var#} has been assigned to you regarding {#var#}. Contact number {#var#} - Tiruppur City Municipal Corporation TCMC',
 default=>throw new RuntimeException('Unknown template')};
}
