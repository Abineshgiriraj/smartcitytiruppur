<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');

try {
    verify_csrf();

    $mobile = normalize_mobile($_POST['mobile'] ?? '');
    $purpose = trim($_POST['purpose'] ?? 'complaint');
    $allowedPurposes = ['complaint', 'tracking', 'login'];

    if (!preg_match('/^[6-9]\d{9}$/', $mobile) || !in_array($purpose, $allowedPurposes, true)) {
        echo json_encode(['ok' => false, 'message' => 'Invalid mobile number or OTP purpose.']);
        exit;
    }

    if ($purpose === 'tracking') {
        echo json_encode(['ok'=>false,'message'=>'Use the complaint tracking page to request an SMS OTP.']);
        exit;
    }
    if ($purpose === 'complaint') {
        require_once __DIR__ . '/../includes/complaint-mobile-otp.php';
        echo json_encode(sccomplaint_otp_send(db(), $mobile));
        exit;
    }

    if ($purpose === 'login') {
        require_once __DIR__ . '/../includes/login-otp-sms.php';
        if (scotp_config() !== []) {
            echo json_encode(scotp_send_login(db(), $mobile));
            exit;
        }
        if (!scotp_local_development_allowed() || !scsms_database_target(db())) {
            echo json_encode(['ok'=>false,'message'=>'Mobile OTP delivery is not configured. Please use Password Login.']);
            exit;
        }
        $q = db()->prepare('SELECT id, is_active FROM users WHERE mobile_no = ? LIMIT 2');
        $q->execute([$mobile]);
        $accounts = $q->fetchAll(PDO::FETCH_ASSOC);
        if (count($accounts) !== 1 || !(int)$accounts[0]['is_active']) {
            echo json_encode(['ok'=>false,'message'=>'No unique active employee account found. Contact the administrator.']);
            exit;
        }
    }

    $rateStmt = db()->prepare(
        'SELECT created_at FROM otp_requests
         WHERE mobile_no = ? AND purpose = ?
         ORDER BY id DESC LIMIT 1'
    );
    $rateStmt->execute([$mobile, $purpose]);
    $lastCreated = $rateStmt->fetchColumn();

    if ($lastCreated && strtotime((string)$lastCreated) > time() - OTP_RESEND_SECONDS) {
        echo json_encode([
            'ok' => false,
            'message' => 'Please wait before requesting another OTP.',
        ]);
        exit;
    }

    $otp = (string)random_int(100000, 999999);
    $hash = password_hash($otp, PASSWORD_DEFAULT);
    $expiresAt = date('Y-m-d H:i:s', time() + OTP_TTL_SECONDS);

    $stmt = db()->prepare(
        'INSERT INTO otp_requests
         (mobile_no, purpose, otp_hash, expires_at, verified_at, attempt_count, created_at)
         VALUES (?, ?, ?, ?, NULL, 0, NOW())'
    );
    $stmt->execute([$mobile, $purpose, $hash, $expiresAt]);

    $_SESSION['latest_otp_request'][$purpose] = (int)db()->lastInsertId();
    if ($purpose === 'login') {
        $_SESSION['sms_login_otp'] = ['id'=>$_SESSION['latest_otp_request']['login'],'mobile'=>$mobile,'user_id'=>(int)$accounts[0]['id'],'channel'=>'local'];
    }

    // Integrate an approved SMS provider here on the live server.
    $response = [
        'ok' => true,
        'message' => APP_ENV === 'local'
            ? 'Local testing OTP generated for ' . mask_mobile($mobile) . '.'
            : 'OTP request created (SMS delivery requires a configured gateway).',
    ];

    if (APP_ENV === 'local') {
        $response['dev_otp'] = $otp;
        $response['message'] .= ' Local development OTP: ' . $otp;
    }

    echo json_encode($response);
} catch (Throwable $exception) {
    log_message('Send OTP failed.');
    http_response_code(500);
    echo json_encode(['ok' => false, 'message' => 'Unable to send OTP.']);
}
