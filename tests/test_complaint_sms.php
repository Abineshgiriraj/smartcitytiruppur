<?php
declare(strict_types=1);
require_once __DIR__.'/../includes/complaint-sms.php';
function sms_check(bool $b):void{if(!$b)throw new RuntimeException('SMS test failed');}
sms_check(scsms_mobile('+91 7094569940')===scsms_test_number());
sms_check(scsms_english_category('Maintenance/Repairs Of Roads')==='Maintenance/Repairs Of Roads');
sms_check(scsms_english_category('புதிய சாலை')===null);
sms_check(scsms_message('public','46711',null)==='Your Complaint refno 46711 has been forwarded to 7094569940. If not resolved please contact. Tiruppur City Municipal Corporation TCMC');
sms_check(scsms_message('allocation','46711','Maintenance/Repairs Of Roads')==='A new complaint with refno 46711 has been assigned to you regarding Maintenance/Repairs Of Roads. Contact number 7094569940 - Tiruppur City Municipal Corporation TCMC');
sms_check(scsms_message('allocation','46711','New Road')===scsms_message('escalation','46711','New Road'));
$cfg=['mode'=>'test','language'=>'en','api_key'=>'unit-test-not-a-real-key','sender_id'=>'PGTSCL','entity_id'=>scsms_known_entity_id(),'template_ids'=>['public'=>scsms_known_english_templates()[0],'allocation'=>scsms_known_english_templates()[1],'escalation'=>scsms_known_english_templates()[1]],'approved_texts'=>['public'=>scsms_template('public'),'allocation'=>scsms_template('allocation'),'escalation'=>scsms_template('escalation')]];
foreach(['public','allocation','escalation'] as $kind){
 $row=['destination'=>scsms_test_number(),'event_type'=>$kind,'message'=>scsms_message($kind,'46711','New Road')];
 $p=scsms_api_parameters($cfg,$row);
 sms_check($p['DCS']===0&&$p['number']==='917094569940'&&$p['DLTTemplateId']===$cfg['template_ids'][$kind]&&$p['text']===$row['message']);
 foreach([array_replace($row,['destination'=>'9999999999']),array_replace($row,['message'=>str_replace('7094569940','9999999999',$row['message'])]),array_replace($row,['message'=>scsms_tamil_message($kind,'46711','புதிய சாலை')])] as $bad){
  $blocked=false;try{scsms_api_parameters($cfg,$bad);}catch(RuntimeException $e){$blocked=true;}sms_check($blocked);
 }
}
echo "PASS: English templates, category, REST parameters and test destination guard.\n";
