<?php
declare(strict_types=1);
require_once __DIR__.'/../includes/complaint-sms.php';
function sms_check(bool $b):void{if(!$b)throw new RuntimeException('SMS test failed');}
sms_check(scsms_mobile('+91 7094569940')===scsms_test_number());
sms_check(scsms_mobile('123')==='');
sms_check(scsms_tamil_category('New Road',['New Road'=>'புதிய சாலை'])==='புதிய சாலை');
sms_check(scsms_tamil_category('Unknown',[])===null);
sms_check(scsms_tamil_category('Mixed',['Mixed'=>'New சாலை'])===null);
sms_check(str_contains(scsms_message('allocation','41743','குப்பை அகற்றுதல்'),'குப்பை அகற்றுதல்'));
sms_check(!str_contains(scsms_message('allocation','41743','குப்பை அகற்றுதல்'),'புதிய சாலை'));
sms_check(scsms_message('escalation','41743',null)===null);
sms_check(str_contains(scsms_message('public','41743',null),scsms_test_number()));
$blocked=false;try{scsms_api_parameters(['mode'=>'test'],['destination'=>'9999999999']);}catch(RuntimeException $e){$blocked=true;}sms_check($blocked);
$fixture=['mode'=>'test','api_key'=>'unit-test-not-a-real-key','sender_id'=>'PGTSCL','entity_id'=>scsms_known_entity_id(),'template_ids'=>['public'=>'1234567890123456789'],'approved_texts'=>['public'=>scsms_template('public')]];
$row=['destination'=>scsms_test_number(),'event_type'=>'public','message'=>scsms_message('public','41743',null)];
$params=scsms_api_parameters($fixture,$row);
sms_check(scsms_api_endpoint()==='https://cloud.smsindiahub.in/api/mt/SendSMS');
sms_check($params['number']==='917094569940'&&$params['DCS']===8&&$params['channel']==='Trans');
sms_check($params['text']===$row['message']&&$params['PEId']===scsms_known_entity_id()&&$params['DLTTemplateId']===$fixture['template_ids']['public']);
sms_check(!isset($params['msisdn'],$params['msg']));
$fixture['template_ids']['public']=scsms_known_english_templates()[0];
sms_check(in_array('LEGACY_ENGLISH_TEMPLATE_NOT_ALLOWED',scsms_configuration_issues($fixture,'public'),true));
$blocked=false;try{scsms_api_parameters($fixture,$row);}catch(RuntimeException $e){$blocked=true;}sms_check($blocked);
echo "PASS: Tamil categories, templates, REST parameters and test destination guard.\n";
