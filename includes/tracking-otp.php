<?php
declare(strict_types=1);
require_once __DIR__.'/login-otp-sms.php';
require_once __DIR__.'/complaint-reference.php';

function sctrack_config():array {
    $cfg=scsms_config();
    $cfg['login_otp']=$cfg['tracking_otp']??[];
    return scotp_config_valid($cfg)?$cfg:[];
}
function sctrack_clear():void {
    unset($_SESSION['tracking_sms_issued'],$_SESSION['tracking_sms_verified'],
        $_SESSION['otp_verified_mobile']['tracking'],$_SESSION['latest_otp_request']['tracking']);
}
function sctrack_mobile_sql(string $column):string {
    // Column is supplied only by server-side query construction.
    if (!in_array($column,['mobile_no','c.mobile_no'],true)) throw new InvalidArgumentException('Invalid mobile column.');
    return "REGEXP_REPLACE(COALESCE(".$column.",''),'[[:space:]()+-]+','')";
}
function sctrack_target(PDO $pdo,string $mode,string $value):?array {
    if ($mode==='reference') {
        $normalized=normalize_complaint_reference_input($value);
        if (!preg_match('/^[A-Za-z0-9-]{1,50}$/D',$normalized)) return null;
        $q=$pdo->prepare('SELECT id,reference_no,mobile_no FROM complaints WHERE reference_no=? AND is_deleted=0 LIMIT 2');
        $q->execute([$normalized]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
        if(count($rows)!==1 || !($mobile=scsms_mobile($rows[0]['mobile_no'])))return null;
        return ['mode'=>'reference','complaint_id'=>(int)$rows[0]['id'],'reference'=>(string)$rows[0]['reference_no'],'mobile'=>$mobile];
    }
    if($mode==='mobile' && preg_match('/^[6-9][0-9]{9}$/D',$value)){
        $q=$pdo->prepare('SELECT id FROM complaints WHERE is_deleted=0 AND '.sctrack_mobile_sql('mobile_no').' IN (?,?) LIMIT 1');
        $q->execute([$value,'91'.$value]);
        return $q->fetchColumn()?['mode'=>'mobile','mobile'=>$value]:null;
    }
    return null;
}
function sctrack_send(PDO $pdo, string $mode, string $value): array {
    $fail = ['ok'=>false,'message'=>'Unable to send verification OTP. Please try again later.'];
    $target=sctrack_target($pdo,$mode,$value);
    if (!$target) return $fail;
    $mobile=$target['mobile'];
    $cfg = sctrack_config();
    if (!$cfg || !scsms_database_target($pdo) || !function_exists('curl_init') ||
        !preg_match('/^[6-9][0-9]{9}$/D', $mobile)) return $fail;
    if ((int)($_SESSION['tracking_sms_last_request'] ?? 0) > time()-OTP_RESEND_SECONDS)
        return ['ok'=>false,'message'=>'Please wait 60 seconds before requesting another OTP.'];
    // Serialize quota checks and issuance, not the network call.
    $lock = 'smartcity_tracking_otp_issue';
    $q = $pdo->prepare('SELECT GET_LOCK(?, 1)'); $q->execute([$lock]);
    if ((int)$q->fetchColumn() !== 1) return $fail;
    try {
        $q = $pdo->prepare("SELECT COUNT(*) FROM otp_requests WHERE purpose='tracking' AND mobile_no=? AND created_at >= NOW()-INTERVAL 60 SECOND");
        $q->execute([$mobile]);
        if ((int)$q->fetchColumn() > 0) return ['ok'=>false,'message'=>'Please wait 60 seconds before requesting another OTP.'];
        $q = $pdo->prepare("SELECT COUNT(*) FROM otp_requests WHERE purpose='tracking' AND mobile_no=? AND created_at >= NOW()-INTERVAL 1 DAY");
        $q->execute([$mobile]);
        if ((int)$q->fetchColumn() >= 10) return ['ok'=>false,'message'=>'Daily OTP request limit reached.'];
        $q = $pdo->query("SELECT COUNT(*) FROM otp_requests WHERE purpose='tracking' AND created_at >= NOW()-INTERVAL 1 MINUTE");
        if ((int)$q->fetchColumn() >= 20) return $fail;
        $q = $pdo->query("SELECT COUNT(*) FROM otp_requests WHERE purpose='tracking' AND created_at >= NOW()-INTERVAL 1 DAY");
        if ((int)$q->fetchColumn() >= 500) return $fail;
        sctrack_clear();
        $_SESSION['tracking_sms_last_request'] = time();
        $otp = (string)random_int(100000,999999);
        $q = $pdo->prepare("INSERT INTO otp_requests(mobile_no,purpose,otp_hash,expires_at,verified_at,attempt_count,created_at) VALUES(?,'tracking',?,?,NULL,0,NOW())");
        $q->execute([$mobile,password_hash($otp,PASSWORD_DEFAULT),date('Y-m-d H:i:s',time()+OTP_TTL_SECONDS)]);
        $id = (int)$pdo->lastInsertId();
    } finally {
        $q=$pdo->prepare('SELECT RELEASE_LOCK(?)'); $q->execute([$lock]);
    }
    $params=scotp_parameters($cfg,$mobile,$otp);
    $ch=curl_init(scsms_api_endpoint().'?'.http_build_query($params,'','&',PHP_QUERY_RFC3986));
    curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>15,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2]);
    $raw=curl_exec($ch); $http=curl_getinfo($ch,CURLINFO_HTTP_CODE); curl_close($ch);
    $result=is_string($raw)?json_decode($raw,true):null;
    if ($http<200 || $http>=300 || !is_array($result) || (string)($result['ErrorCode']??'')!=='000') {
        $pdo->prepare("UPDATE otp_requests SET expires_at=NOW()-INTERVAL 1 SECOND WHERE id=?")->execute([$id]);
        error_log('Tracking verification SMS not accepted or result unknown; no automatic retry.');
        return $fail;
    }
    $_SESSION['tracking_sms_issued']=$target+['id'=>$id,'issued_at'=>time()];
    return ['ok'=>true,'message'=>'OTP sent to the registered mobile number.'];
}

function sctrack_verify(PDO $pdo,string $otp):array {
    $fail=['ok'=>false,'message'=>'Invalid or expired OTP. Please request a new OTP.'];
    $issued=$_SESSION['tracking_sms_issued']??[];
    $id=(int)($issued['id']??0);
    $mobile=(string)($issued['mobile']??'');
    if (!sctrack_config() || !scsms_database_target($pdo) || $id<1 ||
        ($issued['mobile']??'')!==$mobile || !preg_match('/^[6-9][0-9]{9}$/D',$mobile) ||
        !preg_match('/^[0-9]{6}$/D',$otp)) return $fail;
    if (($issued['mode']??'')==='reference') {
        $target=sctrack_target($pdo,'reference',normalize_complaint_reference_input((string)($issued['reference']??'')));
        if (!$target || $target['mobile']!==$mobile || $target['complaint_id']!==($issued['complaint_id']??0)) return $fail;
    }
    $q=$pdo->prepare("SELECT otp_hash FROM otp_requests WHERE id=? AND mobile_no=? AND purpose='tracking' AND verified_at IS NULL AND expires_at>=NOW() AND attempt_count<5");
    $q->execute([$id,$mobile]); $hash=$q->fetchColumn();
    if (!$hash) return $fail;
    $q=$pdo->prepare("UPDATE otp_requests SET attempt_count=attempt_count+1 WHERE id=? AND mobile_no=? AND purpose='tracking' AND verified_at IS NULL AND expires_at>=NOW() AND attempt_count<5");
    $q->execute([$id,$mobile]);
    if ($q->rowCount()!==1 || !password_verify($otp,(string)$hash)) return $fail;
    // A verified OTP cannot be verified again. Extend only the submission grant, not the OTP.
    $q=$pdo->prepare("UPDATE otp_requests SET verified_at=NOW(), expires_at=NOW()+INTERVAL 30 MINUTE WHERE id=? AND mobile_no=? AND purpose='tracking' AND verified_at IS NULL AND expires_at>=NOW()");
    $q->execute([$id,$mobile]);
    if ($q->rowCount()!==1) return $fail;
    unset($_SESSION['tracking_sms_issued']);
    $_SESSION['tracking_sms_verified']=$issued;
    $_SESSION['tracking_sms_verified']['until']=time()+1800;
    if (session_status()===PHP_SESSION_ACTIVE && !headers_sent()) session_regenerate_id(true);
    return ['ok'=>true,'message'=>'Mobile number verified successfully.','valid_seconds'=>1800,'redirect'=>($issued['mode']==='reference' ? 'complaint-view.php?reference_no='.rawurlencode($issued['reference']) : 'complaint-status.php')];
}

function sctrack_grant_matches(array $grant,array $complaint,int $now):bool {
    $mobile=scsms_mobile($complaint['mobile_no']??'');
    if($mobile==='' || ($grant['mobile']??'')!==$mobile || (int)($grant['until']??0)<=$now ||
       (int)($grant['id']??0)<1 || (int)($complaint['id']??0)<1)return false;
    if(($grant['mode']??'')==='mobile')return true;
    return ($grant['mode']??'')==='reference' &&
        (int)($grant['complaint_id']??0)===(int)$complaint['id'] &&
        normalize_complaint_reference_input((string)($grant['reference']??''))===normalize_complaint_reference_input((string)($complaint['reference_no']??''));
}
function sctrack_grant(PDO $pdo):array {
    $grant=$_SESSION['tracking_sms_verified']??[];
    if(!is_array($grant)||!in_array($grant['mode']??'',['reference','mobile'],true)||
       (int)($grant['until']??0)<=time()||(int)($grant['id']??0)<1||
       !preg_match('/^[6-9][0-9]{9}$/D',(string)($grant['mobile']??''))||
       !sctrack_config()||!scsms_database_target($pdo))return [];
    $q=$pdo->prepare("SELECT id FROM otp_requests WHERE id=? AND mobile_no=? AND purpose='tracking' AND verified_at IS NOT NULL AND verified_at>=NOW()-INTERVAL 30 MINUTE AND expires_at>NOW()");
    $q->execute([$grant['id'],$grant['mobile']]);
    return $q->fetchColumn()?$grant:[];
}
function sctrack_can_view(PDO $pdo,array $complaint):bool {
    return sctrack_grant_matches(sctrack_grant($pdo),$complaint,time());
}
