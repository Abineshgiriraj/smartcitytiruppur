<?php
declare(strict_types=1);
require_once __DIR__.'/login-otp-sms.php';

// Only pass the authenticated current_user() record, never submitted form values.
function sccomplaint_otp_required(?array $user):bool {
    return $user === null || (int)($user['id'] ?? 0) <= 0 || (int)($user['is_active'] ?? 0) !== 1
        || !in_array($user['role'] ?? '', ['Super Admin', 'Admin', 'Call Centre'], true);
}
// Independent private opt-in; complaint notification test recipients are never used.
function sccomplaint_otp_config(): array {
    $cfg = scsms_config();
    $cfg['login_otp'] = $cfg['complaint_otp'] ?? [];
    return scotp_config_valid($cfg) ? $cfg : [];
}
function sccomplaint_otp_clear(): void {
    unset($_SESSION['complaint_sms_issued'], $_SESSION['complaint_sms_verified'],
          $_SESSION['latest_otp_request']['complaint'], $_SESSION['otp_verified_mobile']['complaint']);
}
function sccomplaint_otp_send(PDO $pdo, string $mobile): array {
    $fail = ['ok'=>false,'message'=>'Unable to send verification OTP. Please try again later.'];
    $cfg = sccomplaint_otp_config();
    if (!$cfg || !scsms_database_target($pdo) || !function_exists('curl_init') ||
        !preg_match('/^[6-9][0-9]{9}$/D', $mobile)) return $fail;
    if ((int)($_SESSION['complaint_sms_last_request'] ?? 0) > time()-OTP_RESEND_SECONDS)
        return ['ok'=>false,'message'=>'Please wait 60 seconds before requesting another OTP.'];
    // Serialize quota checks and issuance, not the network call.
    $lock = 'smartcity_complaint_otp_issue';
    $q = $pdo->prepare('SELECT GET_LOCK(?, 1)'); $q->execute([$lock]);
    if ((int)$q->fetchColumn() !== 1) return $fail;
    try {
        $q = $pdo->prepare("SELECT COUNT(*) FROM otp_requests WHERE purpose='complaint' AND mobile_no=? AND created_at >= NOW()-INTERVAL 60 SECOND");
        $q->execute([$mobile]);
        if ((int)$q->fetchColumn() > 0) return ['ok'=>false,'message'=>'Please wait 60 seconds before requesting another OTP.'];
        $q = $pdo->prepare("SELECT COUNT(*) FROM otp_requests WHERE purpose='complaint' AND mobile_no=? AND created_at >= NOW()-INTERVAL 1 DAY");
        $q->execute([$mobile]);
        if ((int)$q->fetchColumn() >= 10) return ['ok'=>false,'message'=>'Daily OTP request limit reached.'];
        $q = $pdo->query("SELECT COUNT(*) FROM otp_requests WHERE purpose='complaint' AND created_at >= NOW()-INTERVAL 1 MINUTE");
        if ((int)$q->fetchColumn() >= 20) return $fail;
        $q = $pdo->query("SELECT COUNT(*) FROM otp_requests WHERE purpose='complaint' AND created_at >= NOW()-INTERVAL 1 DAY");
        if ((int)$q->fetchColumn() >= 500) return $fail;
        sccomplaint_otp_clear();
        $_SESSION['complaint_sms_last_request'] = time();
        $otp = (string)random_int(100000,999999);
        $q = $pdo->prepare("INSERT INTO otp_requests(mobile_no,purpose,otp_hash,expires_at,verified_at,attempt_count,created_at) VALUES(?,'complaint',?,?,NULL,0,NOW())");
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
        error_log('Complaint verification SMS not accepted or result unknown; no automatic retry.');
        return $fail;
    }
    $_SESSION['complaint_sms_issued']=['id'=>$id,'mobile'=>$mobile];
    return ['ok'=>true,'message'=>'OTP sent to your mobile number.'];
}
function sccomplaint_otp_verify(PDO $pdo,string $mobile,string $otp):array {
    $fail=['ok'=>false,'message'=>'Invalid or expired OTP. Please request a new OTP.'];
    $issued=$_SESSION['complaint_sms_issued']??[];
    $id=(int)($issued['id']??0);
    if (!sccomplaint_otp_config() || !scsms_database_target($pdo) || $id<1 ||
        ($issued['mobile']??'')!==$mobile || !preg_match('/^[6-9][0-9]{9}$/D',$mobile) ||
        !preg_match('/^[0-9]{6}$/D',$otp)) return $fail;
    $q=$pdo->prepare("SELECT otp_hash FROM otp_requests WHERE id=? AND mobile_no=? AND purpose='complaint' AND verified_at IS NULL AND expires_at>=NOW() AND attempt_count<5");
    $q->execute([$id,$mobile]); $hash=$q->fetchColumn();
    if (!$hash) return $fail;
    $q=$pdo->prepare("UPDATE otp_requests SET attempt_count=attempt_count+1 WHERE id=? AND mobile_no=? AND purpose='complaint' AND verified_at IS NULL AND expires_at>=NOW() AND attempt_count<5");
    $q->execute([$id,$mobile]);
    if ($q->rowCount()!==1 || !password_verify($otp,(string)$hash)) return $fail;
    // A verified OTP cannot be verified again. Extend only the submission grant, not the OTP.
    $q=$pdo->prepare("UPDATE otp_requests SET verified_at=NOW(), expires_at=NOW()+INTERVAL 30 MINUTE WHERE id=? AND mobile_no=? AND purpose='complaint' AND verified_at IS NULL AND expires_at>=NOW()");
    $q->execute([$id,$mobile]);
    if ($q->rowCount()!==1) return $fail;
    unset($_SESSION['complaint_sms_issued']);
    $_SESSION['complaint_sms_verified']=['id'=>$id,'mobile'=>$mobile];
    return ['ok'=>true,'message'=>'Mobile number verified successfully.','valid_seconds'=>1800];
}
function sccomplaint_otp_grant_id(string $mobile):int {
    $grant=$_SESSION['complaint_sms_verified']??[];
    return preg_match('/^[6-9][0-9]{9}$/D',$mobile) && ($grant['mobile']??'')===$mobile
        ? max(0,(int)($grant['id']??0)):0;
}
function sccomplaint_otp_remaining(PDO $pdo,string $mobile):int {
    $id=sccomplaint_otp_grant_id($mobile);
    if (!$id || !sccomplaint_otp_config() || !scsms_database_target($pdo)) return 0;
    $q=$pdo->prepare("SELECT TIMESTAMPDIFF(SECOND,NOW(),expires_at) FROM otp_requests WHERE id=? AND mobile_no=? AND purpose='complaint' AND verified_at IS NOT NULL AND expires_at>NOW()");
    $q->execute([$id,$mobile]);
    return max(0,(int)$q->fetchColumn());
}
function sccomplaint_otp_consume(PDO $pdo,string $mobile):void {
    $id=sccomplaint_otp_grant_id($mobile);
    if (!$pdo->inTransaction() || !$id || !sccomplaint_otp_config() || !scsms_database_target($pdo))
        throw new RuntimeException('Verify your mobile number before submitting.');
    $q=$pdo->prepare("UPDATE otp_requests SET expires_at=NOW()-INTERVAL 1 SECOND WHERE id=? AND mobile_no=? AND purpose='complaint' AND verified_at IS NOT NULL AND expires_at>NOW()");
    $q->execute([$id,$mobile]);
    if ($q->rowCount()!==1) throw new RuntimeException('Mobile verification expired or already used.');
}
