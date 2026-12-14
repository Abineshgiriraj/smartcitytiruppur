<?php
declare(strict_types=1);
require_once __DIR__.'/../includes/tracking-otp.php';
function tracking_check(bool $ok):void{if(!$ok)throw new RuntimeException('Tracking scope test failed.');}
$now=time();$a=['id'=>123,'reference_no'=>'A123','mobile_no'=>'9876543210'];$b=['id'=>456,'reference_no'=>'B456','mobile_no'=>'+91 9876543210'];$c=['id'=>789,'reference_no'=>'C789','mobile_no'=>'9123456789'];
$ref=['id'=>1,'mode'=>'reference','mobile'=>'9876543210','complaint_id'=>123,'reference'=>'A123','until'=>$now+1800];
$mobile=$ref;$mobile['mode']='mobile';
tracking_check(sctrack_grant_matches($ref,$a,$now));
tracking_check(!sctrack_grant_matches($ref,$b,$now));
tracking_check(sctrack_grant_matches($mobile,$a,$now));
tracking_check(sctrack_grant_matches($mobile,$b,$now));
tracking_check(!sctrack_grant_matches($mobile,$c,$now));
tracking_check(!sctrack_grant_matches($ref,$a,$now+1800));
tracking_check(!sctrack_grant_matches([],$a,$now));
$_SESSION=['otp_verified_mobile'=>['tracking'=>'9876543210']];
sctrack_clear();tracking_check(!isset($_SESSION['otp_verified_mobile']['tracking']));
echo "PASS: reference scope, mobile scope, expiry, legacy grant rejection. No SMS sent.\n";
