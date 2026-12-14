<?php
declare(strict_types=1);
require_once __DIR__.'/complaint-sms.php';

// Login OTP goes to the exact registered employee mobile, independently of the complaint SMS test recipient.
// SMS activation requires private opt-in and either explicit DLT ID or the exact tested TSCL template.
function scotp_local_development_allowed():bool{
 return PHP_SAPI!=='cli'&&scsms_local_target()&&in_array($_SERVER['REMOTE_ADDR']??'',['127.0.0.1','::1'],true)
  &&empty($_SERVER['HTTP_X_FORWARDED_FOR'])&&empty($_SERVER['HTTP_FORWARDED']);
}
function scotp_tscl_template():string{
 return 'Your OTP for TSCL app login is {#var#}. The OTP is valid for 5 Mins';
}
function scotp_config_valid(array $cfg):bool{
 $otp=$cfg['login_otp']??[];
 if(($cfg['mode']??'')!=='test'||!is_array($otp)||($otp['enabled']??false)!==true)return false;
 $id=$otp['template_id']??null;$text=$otp['approved_text']??null;
 if(!is_string($text)||substr_count($text,'{#var#}')!==1||!preg_match('/^[\x20-\x7E]{20,350}$/D',$text))return false;
 if(($otp['provider_template_match']??false)===true){
  if($id!==''||$text!==scotp_tscl_template())return false;
 }elseif(!is_string($id)||!preg_match('/^[0-9]{10,25}$/D',$id)||in_array($id,scsms_known_english_templates(),true))return false;
 return ($cfg['sender_id']??'')==='PGTSCL'&&($cfg['entity_id']??'')===scsms_known_entity_id()&&is_string($cfg['api_key']??null)&&trim($cfg['api_key'])!=='';
}
function scotp_config():array{
 $cfg=scsms_config();
 return scotp_config_valid($cfg)?$cfg:[];
}
function scotp_login_available():bool{
 return scotp_config()!==[] || scotp_local_development_allowed();
}
function scotp_issued_channel_allowed(array $issued):bool{
 return match($issued['channel']??''){
  'sms'=>scotp_config()!==[],
  'local'=>scotp_local_development_allowed()&&scotp_config()===[],
  default=>false
 };
}
function scotp_parameters(array $cfg,string $mobile,string $otp):array{
 if(!preg_match('/^[6-9][0-9]{9}$/D',$mobile)||!preg_match('/^[0-9]{6}$/D',$otp))throw new RuntimeException('Invalid OTP destination or code.');
 if(!scotp_config_valid($cfg))throw new RuntimeException('Invalid OTP configuration.');
 $params=['APIKey'=>trim($cfg['api_key']),'senderid'=>$cfg['sender_id'],'channel'=>'Trans','DCS'=>0,'flashsms'=>0,'number'=>'91'.$mobile,'text'=>str_replace('{#var#}',$otp,$cfg['login_otp']['approved_text']),'PEId'=>$cfg['entity_id']];
 if(($cfg['login_otp']['provider_template_match']??false)!==true)$params['DLTTemplateId']=$cfg['login_otp']['template_id'];
 return $params;
}
function scotp_send_login(PDO $pdo,string $mobile):array{
 $generic=['ok'=>false,'message'=>'Unable to send login OTP. Use password login or contact the administrator.'];
 $cfg=scotp_config();
 if(!$cfg||!preg_match('/^[6-9][0-9]{9}$/D',$mobile)||!scsms_database_target($pdo)||!function_exists('curl_init'))return $generic;
 $lock='smartcity_login_otp_'.hash('sha256',$mobile);
 $lock=substr($lock,0,64);
 $q=$pdo->prepare('SELECT GET_LOCK(?,0)');$q->execute([$lock]);
 if((int)$q->fetchColumn()!==1)return ['ok'=>false,'message'=>'Please wait before requesting another OTP.'];
 try{
  $q=$pdo->prepare("SELECT id,is_active FROM users WHERE mobile_no=? LIMIT 2");$q->execute([$mobile]);$users=$q->fetchAll(PDO::FETCH_ASSOC);
  if(count($users)!==1||!(int)$users[0]['is_active'])return $generic;
  $q=$pdo->prepare("SELECT created_at FROM otp_requests WHERE mobile_no=? AND purpose='login' ORDER BY id DESC LIMIT 1");$q->execute([$mobile]);$last=$q->fetchColumn();
  if($last&&strtotime((string)$last)>time()-OTP_RESEND_SECONDS)return ['ok'=>false,'message'=>'Please wait before requesting another OTP.'];
  $q=$pdo->prepare("SELECT COUNT(*) FROM otp_requests WHERE mobile_no=? AND purpose='login' AND created_at>=NOW()-INTERVAL 1 DAY");$q->execute([$mobile]);
  if((int)$q->fetchColumn()>=10)return ['ok'=>false,'message'=>'Daily OTP request limit reached. Use password login.'];
  unset($_SESSION['latest_otp_request']['login'],$_SESSION['sms_login_otp']);
  $otp=(string)random_int(100000,999999);
  $q=$pdo->prepare("INSERT INTO otp_requests(mobile_no,purpose,otp_hash,expires_at,verified_at,attempt_count,created_at) VALUES(?,'login',?,?,NULL,0,NOW())");
  $q->execute([$mobile,password_hash($otp,PASSWORD_DEFAULT),date('Y-m-d H:i:s',time()+OTP_TTL_SECONDS)]);
  $id=(int)$pdo->lastInsertId();
  $params=scotp_parameters($cfg,$mobile,$otp);
  $ch=curl_init(scsms_api_endpoint().'?'.http_build_query($params,'','&',PHP_QUERY_RFC3986));
  curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>15,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2]);
  $raw=curl_exec($ch);$http=curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);
  $result=is_string($raw)?json_decode($raw,true):null;
  if($http<200||$http>=300||!is_array($result)||(string)($result['ErrorCode']??'')!=='000'){
   $pdo->prepare("UPDATE otp_requests SET expires_at=NOW()-INTERVAL 1 SECOND WHERE id=?")->execute([$id]);
   error_log('Employee OTP SMS not accepted or result unknown; no automatic retry.');
   return $generic;
  }
  $_SESSION['latest_otp_request']['login']=$id;
  $_SESSION['sms_login_otp']=['id'=>$id,'mobile'=>$mobile,'user_id'=>(int)$users[0]['id'],'channel'=>'sms'];
  return ['ok'=>true,'message'=>'OTP sent to your registered mobile number.'];
 }finally{
  $q=$pdo->prepare('SELECT RELEASE_LOCK(?)');$q->execute([$lock]);
 }
}
