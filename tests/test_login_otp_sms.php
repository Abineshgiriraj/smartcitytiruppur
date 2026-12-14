<?php
declare(strict_types=1);
require_once __DIR__.'/../includes/login-otp-sms.php';
function otp_check(bool $ok):void{if(!$ok)throw new RuntimeException('Login OTP routing test failed.');}
$cfg=['api_key'=>'offline-test-only','sender_id'=>'PGTSCL','entity_id'=>scsms_known_entity_id(),'login_otp'=>['template_id'=>'1234567890123456789','approved_text'=>'Your login OTP is {#var#}. Do not share it.']];
foreach(['7094569940','9952555316','9876543210'] as $mobile){
 $params=scotp_parameters($cfg,$mobile,'482913');
 otp_check($params['number']==='91'.$mobile);
 otp_check($params['text']==='Your login OTP is 482913. Do not share it.');
}
foreach([['1234567890','482913'],['+919876543210','482913'],['9876543210','12345']] as [$mobile,$code]){
 $blocked=false;
 try{scotp_parameters($cfg,$mobile,$code);}catch(RuntimeException $e){$blocked=true;}
 otp_check($blocked);
}
$testDestination = scsms_test_number();
otp_check(scotp_parameters($cfg,'9876543210','482913')['number']==='919876543210');
otp_check(scsms_test_number()===$testDestination);
otp_check(!scotp_issued_channel_allowed([]));
otp_check(!scotp_issued_channel_allowed(['channel'=>'untrusted']));
echo "PASS: Employee OTP uses entered registered mobile; complaint SMS test guard unchanged. No SMS sent.\n";
