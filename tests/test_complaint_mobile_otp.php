<?php
declare(strict_types=1);
require_once __DIR__.'/../includes/complaint-mobile-otp.php';
function check_otp(bool $ok):void{if(!$ok)throw new RuntimeException('Complaint OTP test failed.');}
$cfg=['mode'=>'test','api_key'=>'offline-test','sender_id'=>'PGTSCL','entity_id'=>scsms_known_entity_id(),'login_otp'=>['enabled'=>true,'provider_template_match'=>true,'template_id'=>'','approved_text'=>scotp_tscl_template()]];
foreach(['9876543210','7094569940'] as $mobile){
 $params=scotp_parameters($cfg,$mobile,'482913');
 check_otp($params['number']==='91'.$mobile);
 check_otp(!isset($params['DLTTemplateId']));
}
check_otp(sccomplaint_otp_required(null));
check_otp(sccomplaint_otp_required([]));
foreach(['Admin','Super Admin','Call Centre'] as $role){
    check_otp(!sccomplaint_otp_required(['id'=>1,'is_active'=>1,'role'=>$role]));
    check_otp(sccomplaint_otp_required(['id'=>1,'is_active'=>0,'role'=>$role]));
    check_otp(sccomplaint_otp_required(['id'=>0,'is_active'=>1,'role'=>$role]));
}
foreach(['Officer','Employee','Citizen','admin','Call Center',''] as $role){
    check_otp(sccomplaint_otp_required(['id'=>1,'is_active'=>1,'role'=>$role]));
}
$_SESSION=[];
check_otp(sccomplaint_otp_grant_id('9876543210')===0);
$_SESSION['otp_verified_mobile']['complaint']='9876543210';
check_otp(sccomplaint_otp_grant_id('9876543210')===0);
$_SESSION['complaint_sms_verified']=['id'=>7,'mobile'=>'9876543210'];
check_otp(sccomplaint_otp_grant_id('9876543210')===7);
check_otp(sccomplaint_otp_grant_id('7094569940')===0);
sccomplaint_otp_clear();
check_otp(sccomplaint_otp_grant_id('9876543210')===0);
echo "PASS: authenticated staff exemption, real recipient routing and session grant binding; no SMS sent. Full database/browser tests required.\n";
