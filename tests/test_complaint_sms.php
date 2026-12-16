<?php
declare(strict_types=1);
require_once __DIR__.'/../includes/complaint-sms.php';
function sms_check(bool $b):void{if(!$b)throw new RuntimeException('SMS test failed');}
sms_check(scsms_mobile('+91 9952555316')===scsms_test_number());
sms_check(scsms_english_category('Maintenance/Repairs Of Roads')==='Maintenance/Repairs Of Roads');
sms_check(scsms_english_category('புதிய சாலை')===null);
sms_check(scsms_message('public','46711',null)==='Your Complaint refno 46711 has been forwarded to 9952555316. If not resolved please contact. Tiruppur City Municipal Corporation TCMC');
sms_check(scsms_message('allocation','46711','Maintenance/Repairs Of Roads')==='A new complaint with refno 46711 has been assigned to you regarding Maintenance/Repairs Of Roads. Contact number 9952555316 - Tiruppur City Municipal Corporation TCMC');
sms_check(scsms_message('allocation','46711','New Road')===scsms_message('escalation','46711','New Road'));
$cfg=['mode'=>'test','language'=>'en','api_key'=>'unit-test-not-a-real-key','sender_id'=>'PGTSCL','entity_id'=>scsms_known_entity_id(),'template_ids'=>['public'=>scsms_known_english_templates()[0],'allocation'=>scsms_known_english_templates()[1],'escalation'=>scsms_known_english_templates()[1]],'approved_texts'=>['public'=>scsms_template('public'),'allocation'=>scsms_template('allocation'),'escalation'=>scsms_template('escalation')]];
foreach(['public','allocation','escalation'] as $kind){
 $row=['destination'=>scsms_test_number(),'event_type'=>$kind,'message'=>scsms_message($kind,'46711','New Road')];
 $p=scsms_api_parameters($cfg,$row);
 sms_check($p['DCS']===0&&$p['number']==='919952555316'&&$p['DLTTemplateId']===$cfg['template_ids'][$kind]&&$p['text']===$row['message']);
 foreach([array_replace($row,['destination'=>'7094569940']),array_replace($row,['message'=>str_replace('9952555316','7094569940',$row['message'])]),array_replace($row,['message'=>scsms_tamil_message($kind,'46711','புதிய சாலை')])] as $bad){
  $blocked=false;try{scsms_api_parameters($cfg,$bad);}catch(RuntimeException $e){$blocked=true;}sms_check($blocked);
 }
}
$new=$cfg;
$new['escalation_distinct_enabled']=true;
$new['template_ids']['escalation']='1234567890123456789'; // Offline fixture only.
$new['approved_texts']['escalation']=scsms_escalation_template();
$newMsg=scsms_message('escalation','46711','New Road',$new);
sms_check($newMsg==='Complaint with refno 46711 has been escalated to you regarding New Road. Contact number 9952555316 - Tiruppur City Municipal Corporation TCMC');
$row=['destination'=>scsms_test_number(),'event_type'=>'escalation','message'=>$newMsg];
sms_check(scsms_api_parameters($new,$row)['DLTTemplateId']===$new['template_ids']['escalation']);
$row['message']=scsms_message('escalation','46711','New Road',$cfg);
sms_check(scsms_api_parameters($new,$row)['DLTTemplateId']===$cfg['template_ids']['escalation']);
$bad=$new;$bad['template_ids']['escalation']=$cfg['template_ids']['allocation'];
sms_check(in_array('ESCALATION_TEMPLATE_ID_REQUIRED',scsms_configuration_issues($bad,'escalation'),true));
$same=$cfg;
$same['escalation_category_suffix_enabled']=true;
$sameMsg=scsms_message('escalation','46711','Garbage',$same);
sms_check($sameMsg==='A new complaint with refno 46711 has been assigned to you regarding Garbage - This complaint has been escalated to you. Contact number 9952555316 - Tiruppur City Municipal Corporation TCMC');
$row=['destination'=>scsms_test_number(),'event_type'=>'escalation','message'=>$sameMsg];
sms_check(scsms_api_parameters($same,$row)['DLTTemplateId']===$cfg['template_ids']['allocation']);
$row['message']=scsms_message('escalation','46711','Garbage',$cfg);
sms_check(scsms_api_parameters($same,$row)['text']===$row['message']);
sms_check(scsms_message('allocation','46711','Garbage',$same)===scsms_message('allocation','46711','Garbage',$cfg));
$bad=$same;$bad['escalation_distinct_enabled']=true;
sms_check(in_array('CONFLICTING_ESCALATION_MODES',scsms_configuration_issues($bad,'escalation'),true));
echo "PASS: existing-template escalation suffix, distinct opt-in, queued message compatibility, and test destination guard. No SMS sent.\n";
