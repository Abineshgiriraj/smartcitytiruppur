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
echo "PASS: Tamil categories, templates and test destination guard.\n";
