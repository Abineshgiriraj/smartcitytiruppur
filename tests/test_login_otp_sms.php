<?php
declare(strict_types=1);
require_once __DIR__.'/../includes/login-otp-sms.php';
function otp_check(bool $ok):void{if(!$ok)throw new RuntimeException('Login OTP routing test failed.');}
$cfg=['mode'=>'test','api_key'=>'offline-test-only','sender_id'=>'PGTSCL','entity_id'=>scsms_known_entity_id(),'login_otp'=>['enabled'=>true,'template_id'=>'1234567890123456789','approved_text'=>'Your login OTP is {#var#}. Do not share it.']];
foreach(['7094569940','9952555316','9876543210'] as $mobile){
 $params=scotp_parameters($cfg,$mobile,'482913');
 otp_check($params['number']==='91'.$mobile);
 otp_check($params['text']==='Your login OTP is 482913. Do not share it.');
 otp_check($params['DLTTemplateId']==='1234567890123456789');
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
$auto=$cfg;
$auto['login_otp']=['enabled'=>true,'provider_template_match'=>true,'template_id'=>'','approved_text'=>scotp_tscl_template()];
otp_check(scotp_config_valid($auto));
foreach(['7094569940','9876543210'] as $mobile){
 $params=scotp_parameters($auto,$mobile,'482913');
 otp_check($params['number']==='91'.$mobile);
 otp_check($params['text']==='Your OTP for TSCL app login is 482913. The OTP is valid for 5 Mins');
 otp_check(!array_key_exists('DLTTemplateId',$params));
}
foreach([['enabled'=>false],['provider_template_match'=>false],['template_id'=>'1007157894429878024'],['approved_text'=>'Other text {#var#}']] as $change){
 $bad=$auto;$bad['login_otp']=array_replace($auto['login_otp'],$change);
 otp_check(!scotp_config_valid($bad));
 $blocked=false;try{scotp_parameters($bad,'9876543210','482913');}catch(RuntimeException $e){$blocked=true;}
 otp_check($blocked);
}
echo "PASS: Employee OTP registered mobile, explicit DLT and exact TSCL provider matching. No SMS sent.\n";
