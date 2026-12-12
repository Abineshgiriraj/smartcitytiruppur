<?php
declare(strict_types=1);
require_once __DIR__.'/../includes/iccc-configuration-activation.php';
function chk(bool $ok,string $m):void{if(!$ok)throw new RuntimeException($m);}
$a=['department_id'=>1,'category_id'=>2,'zone_id'=>3,'ward_id'=>4,'new_officer_id'=>8];
$b=array_replace($a,['new_officer_id'=>9]);
chk(igc_slot_key($a)==='1:2:3:4:1','Exact Level 1 scope');
chk(igc_select_slots(['a'=>$a,'b'=>$b],['a'])===[$a],'Known selection');
$bad=false;try{igc_select_slots(['a'=>$a,'b'=>$b],['a','b']);}catch(RuntimeException $e){$bad=true;}chk($bad,'Conflicting slot blocked');
$bad=false;try{igc_select_slots(['a'=>$a],['unknown']);}catch(RuntimeException $e){$bad=true;}chk($bad,'Unknown slot blocked');
chk(igc_activation_fingerprint(['x'=>1])!==igc_activation_fingerprint(['x'=>2]),'Stale plan fingerprint');
$many=[];for($i=1;$i<=3000;$i++)$many['key-'.$i]=array_replace($a,['ward_id'=>$i]);
$keys=array_keys($many);$decoded=igc_decode_selection(json_encode($keys,JSON_THROW_ON_ERROR));
chk(count($decoded)===3000&&count(igc_select_slots($many,$decoded))===3000,'All 3000 options preserved through JSON selection');
chk(count(igc_select_slots($many,array_slice($keys,0,201)))===201,'More than 200 rules accepted');
foreach(['{}','[1]',json_encode(array_fill(0,3001,'x')),'not-json','[]'] as $invalid){
 $bad=false;try{igc_decode_selection($invalid);}catch(RuntimeException $e){$bad=true;}chk($bad,'Invalid selection rejected');
}
$bad=false;try{igc_select_slots($many,array_merge($keys,['key-1']));}catch(RuntimeException $e){$bad=true;}chk($bad,'Over-limit selection rejected');
$bad=false;try{igc_select_slots($many,['key-1','key-1']);}catch(RuntimeException $e){$bad=true;}chk($bad,'Repeated slot rejected');
chk(!igc_apply_local(),'CLI cannot activate');
$public=['REMOTE_ADDR'=>'192.0.2.10','HTTP_HOST'=>'thiranmigutiruppur.com','HTTPS'=>'on'];
chk(igc_live_request_allowed($public,'apache2handler'),'Canonical live HTTPS browser allowed');
chk(igc_live_request_allowed(array_replace($public,['HTTP_HOST'=>'THIRANMIGUTIRUPPUR.COM:443']),'cgi-fcgi'),'HTTPS host case and port allowed');
chk(!igc_live_request_allowed($public,'cli'),'CLI denied');
chk(!igc_live_request_allowed(array_replace($public,['HTTP_HOST'=>'other.example']),'apache2handler'),'Wrong host denied');
chk(!igc_live_request_allowed(array_replace($public,['HTTPS'=>'off','HTTP_X_FORWARDED_PROTO'=>'https']),'apache2handler'),'Plain HTTP and spoofed forwarded header denied');
chk(igc_live_request_allowed(['REMOTE_ADDR'=>'127.0.0.1'],'apache2handler'),'Existing loopback browser allowed');
$now=1800000000;
$window=['server'=>'ICCCSERVER1','database'=>'smartcitytiruppur','expires'=>$now+900,'writers_isolated'=>true,'backup_verified'=>true,'integration_verified'=>true,'window_id'=>str_repeat('a',32)];
chk(igc_live_window_valid($window,$now),'Valid maintenance marker');
foreach(['expires'=>$now,'server'=>'OTHER','database'=>'other','writers_isolated'=>false,'backup_verified'=>false,'integration_verified'=>false,'window_id'=>'bad'] as $k=>$val)chk(!igc_live_window_valid(array_replace($window,[$k=>$val]),$now),'Reject invalid window '.$k);
chk(!igc_live_window_valid(array_replace($window,['expires'=>$now+3601]),$now),'Reject excessive window duration');
echo "PASS: activation selection and scope guards. Database integration and concurrency tests required.\n";
