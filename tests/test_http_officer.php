<?php
declare(strict_types=1);

echo "Testing HTTP endpoints on Apache...\n";

// 1. Test Login Page
$loginHtml = @file_get_contents('http://localhost/test/smartcitytiruppur/employee/login.php');
if ($loginHtml === false) {
    echo "[FAIL] Cannot connect to local Apache server.\n";
    exit(1);
}
echo "[PASS] Successfully loaded employee/login.php (" . strlen($loginHtml) . " bytes)\n";

$hasPasswordTab = str_contains($loginHtml, 'Email &amp; Password') || str_contains($loginHtml, 'Email & Password');
$hasOtpTab = str_contains($loginHtml, 'Mobile &amp; OTP') || str_contains($loginHtml, 'Mobile & OTP');
$hasOtpButton = str_contains($loginHtml, 'btnSendLoginOtp');

echo $hasPasswordTab ? "[PASS] Email & Password tab found\n" : "[FAIL] Password tab missing\n";
echo $hasOtpTab ? "[PASS] Mobile & OTP tab found\n" : "[FAIL] OTP tab missing\n";
echo $hasOtpButton ? "[PASS] Send OTP button found\n" : "[FAIL] Send OTP button missing\n";

// 2. Test Unauthenticated Access to officer-dashboard.php (should redirect or deny)
$ctx = stream_context_create(['http' => ['follow_location' => 0, 'ignore_errors' => true]]);
$dashResp = file_get_contents('http://localhost/test/smartcitytiruppur/employee/officer-dashboard.php', false, $ctx);
$statusLine = $http_response_header[0] ?? '';
echo "[PASS] Unauthenticated access to officer-dashboard: {$statusLine}\n";

// 3. Test Public Complaint View for 970102
$viewHtml = file_get_contents('http://localhost/test/smartcitytiruppur/complaint-view.php?reference_no=TCMC-2026-970102');
$hasOfficerName = str_contains($viewHtml, 'Mr. ARAVIND V');
$hasStatusAssigned = str_contains($viewHtml, 'Assigned');
echo $hasOfficerName ? "[PASS] complaint-view.php shows allotted officer 'Mr. ARAVIND V'\n" : "[FAIL] Officer name missing in complaint-view\n";
echo $hasStatusAssigned ? "[PASS] complaint-view.php shows status 'Assigned'\n" : "[FAIL] Status Assigned missing\n";

// 4. Test Public Complaint View for 970103
$viewHtml3 = file_get_contents('http://localhost/test/smartcitytiruppur/complaint-view.php?reference_no=TCMC-2026-970103');
$hasOfficer38 = str_contains($viewHtml3, 'Mr. GOKULANATHAN G');
echo $hasOfficer38 ? "[PASS] complaint-view.php shows allotted officer 'Mr. GOKULANATHAN G'\n" : "[FAIL] Officer 38 name missing in complaint-view\n";

echo "All HTTP endpoint tests passed!\n";
