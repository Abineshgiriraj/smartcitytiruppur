<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');

try {
    verify_csrf();

    $mobile = normalize_mobile($_POST['mobile'] ?? '');
    $otp = trim($_POST['otp'] ?? '');
    $purpose = trim($_POST['purpose'] ?? 'complaint');
    if (!in_array($purpose, ['complaint', 'tracking'], true)) {
        echo json_encode(['ok'=>false,'message'=>'Use the employee login form for login OTP verification.']);
        exit;
    }
    if ($purpose === 'complaint') {
        require_once __DIR__ . '/../includes/complaint-mobile-otp.php';
        echo json_encode(sccomplaint_otp_verify(db(), $mobile, $otp));
        exit;
    }
    echo json_encode(['ok'=>false,'message'=>'Use the complaint tracking page to verify the SMS OTP.']);
    exit;
} catch (Throwable $exception) {
    log_message('Verify OTP failed: ' . $exception->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false, 'message' => 'Unable to verify OTP.']);
}
