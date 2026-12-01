<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';

echo "=========================================================\n";
echo " Smart City Tiruppur - New Complaint Form & Voice Input  \n";
echo "=========================================================\n\n";

$pass = 0;
$fail = 0;

function assertCheck(bool $condition, string $label, string $extra = ''): void {
    global $pass, $fail;
    if ($condition) {
        $pass++;
        echo " [PASS] {$label}\n";
    } else {
        $fail++;
        echo " [FAIL] {$label}" . ($extra ? " - {$extra}" : '') . "\n";
    }
}

$pdo = db();

// -------------------------------------------------------------
// 1. Schema Nullability Verification
// -------------------------------------------------------------
echo "--- 1. Testing Schema Modifications (Nullable Address & Street) ---\n";

$colStmt = $pdo->query("
    SELECT COLUMN_NAME, IS_NULLABLE 
    FROM information_schema.COLUMNS 
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'complaints' 
      AND COLUMN_NAME IN ('communication_address', 'location_address', 'street_id')
");
$nullCols = $colStmt->fetchAll(PDO::FETCH_KEY_PAIR);

assertCheck(($nullCols['communication_address'] ?? '') === 'YES', "complaints.communication_address IS NULLABLE");
assertCheck(($nullCols['location_address'] ?? '') === 'YES', "complaints.location_address IS NULLABLE");
assertCheck(($nullCols['street_id'] ?? '') === 'YES', "complaints.street_id IS NULLABLE");

// -------------------------------------------------------------
// 2. Testing GPS Endpoint (ajax/street-gps.php)
// -------------------------------------------------------------
echo "\n--- 2. Testing Direct GPS to Ward/Zone Resolution (ajax/street-gps.php) ---\n";

function callGpsEndpoint(array $post): array {
    $session = ['csrf_token' => 'test_csrf_token_999'];
    $post['csrf_token'] = 'test_csrf_token_999';

    $script = "
        require 'includes/bootstrap.php';
        \$_SESSION = " . var_export($session, true) . ";
        \$_POST = " . var_export($post, true) . ";
        \$_SERVER['REQUEST_METHOD'] = 'POST';
        require 'ajax/street-gps.php';
    ";
    $temp = __DIR__ . '/../scratch/temp_gps_call.php';
    file_put_contents($temp, "<?php\n" . $script);
    $out = shell_exec('d:\\XAMPP\\php\\php.exe ' . escapeshellarg($temp));
    @unlink($temp);
    return json_decode((string)$out, true) ?: ['raw' => $out];
}

// A. Test get_wards action
$wardsRes = callGpsEndpoint(['action' => 'get_wards']);
assertCheck(($wardsRes['ok'] ?? false) === true, "get_wards returned successfully");
assertCheck(count($wardsRes['wards'] ?? []) === 60, "get_wards returned all 60 municipal wards");

// B. Test GPS Coordinates inside Tiruppur (Near Tiruppur Station: 11.1085, 77.3411)
$gpsInTiruppur = callGpsEndpoint([
    'latitude' => 11.1085,
    'longitude' => 77.3411,
    'accuracy' => 20
]);
assertCheck(($gpsInTiruppur['ok'] ?? false) === true, "GPS lookup succeeded for Tiruppur coordinates");
assertCheck(!empty($gpsInTiruppur['ward_no']), "GPS directly resolved Ward: " . ($gpsInTiruppur['ward_no'] ?? ''));
assertCheck(!empty($gpsInTiruppur['zone_no']), "GPS directly resolved Zone: " . ($gpsInTiruppur['zone_no'] ?? ''));
assertCheck(empty($gpsInTiruppur['streets']), "Table location suggestions removed from GPS response");

// C. Test User Location Coordinates (Corporation Office: 11.10092, 77.34587)
$gpsUserLocation = callGpsEndpoint([
    'latitude' => 11.10092,
    'longitude' => 77.34587,
    'accuracy' => 10
]);
assertCheck(($gpsUserLocation['ok'] ?? false) === true, "GPS lookup succeeded for user coordinates (11.10092, 77.34587)");
assertCheck(($gpsUserLocation['source'] ?? '') === 'gis_polygon', "GIS vector polygon boundary source used");
assertCheck(($gpsUserLocation['ward_no'] ?? '') === 'WARD-(44)', "User coordinates accurately resolved to Ward 44 (not Ward 12)");
assertCheck(($gpsUserLocation['zone_no'] ?? '') === 'ZONE - 03', "User coordinates accurately resolved to Zone 3 (not Zone 1)");
assertCheck(!empty($gpsUserLocation['locality']), "Real locality resolved: " . ($gpsUserLocation['locality'] ?? ''));

// D. Test GPS Coordinates outside Tiruppur (Chennai: 13.0827, 80.2707)
$gpsOutside = callGpsEndpoint([
    'latitude' => 13.0827,
    'longitude' => 80.2707,
    'accuracy' => 10
]);
assertCheck(($gpsOutside['result'] ?? '') === 'outside', "GPS lookup correctly flagged out-of-bounds coordinates");
assertCheck(($gpsOutside['confident'] ?? true) === false, "Out-of-bounds coordinates marked unconfident");

// -------------------------------------------------------------
// 3. Testing HTML Rendering of new-complaint.php
// -------------------------------------------------------------
echo "\n--- 3. Testing new-complaint.php UI & Elements ---\n";

$_SESSION['csrf_token'] = bin2hex(random_bytes(16));
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['SCRIPT_NAME'] = '/test/smartcitytiruppur/new-complaint.php';
$_SERVER['HTTP_HOST'] = 'localhost';

ob_start();
include __DIR__ . '/../new-complaint.php';
$html = ob_get_clean();

// Check removal of old fields & suggestions
assertCheck(!str_contains($html, 'name="communication_address"'), "Communication Address field REMOVED from form");
assertCheck(!str_contains($html, 'name="location_address"'), "Enter Address field REMOVED from form");
assertCheck(!str_contains($html, 'Nearby Registered Localities'), "Nearby Registered Localities suggestion chips REMOVED");
assertCheck(!str_contains($html, 'Complaint Description (in English)'), "Separate Complaint Description (in English) REMOVED");
assertCheck(!str_contains($html, 'Complaint Description (in Tamil)'), "Separate Complaint Description (in Tamil) REMOVED");
assertCheck(!str_contains($html, 'id="manual_ward_select"'), "Separate 'Select / Change Ward' container REMOVED");
assertCheck(!str_contains($html, 'Select / Change Ward:'), "Separate 'Select / Change Ward' text REMOVED");

// Check presence of new features
assertCheck(str_contains($html, 'name="location_name"'), "Location / Area / Landmark text input present");
assertCheck(str_contains($html, '<select class="form-select form-select-lg" id="ward_id" name="ward_id"'), "Direct Ward select dropdown present");
assertCheck(str_contains($html, '<select class="form-select form-select-lg" id="zone_id" name="zone_id"'), "Direct Zone select dropdown present");
assertCheck(str_contains($html, 'name="description"'), "Single Complaint Description textarea present");
assertCheck(str_contains($html, 'Voice Input'), "Voice Input button present on description");
assertCheck(str_contains($html, 'id="voiceInputModal"'), "Voice Input & Recording modal present");
assertCheck(str_contains($html, 'English (India)'), "English (India) voice language option present");
assertCheck(str_contains($html, 'Tamil (தமிழ்)'), "Tamil (தமிழ்) voice language option present");
assertCheck(str_contains($html, 'id="btnVoiceReRecord"'), "Voice Re-record button present");
assertCheck(str_contains($html, 'id="btnVoiceUseText"'), "Voice Use Text button present");
assertCheck(str_contains($html, 'id="btnVoiceSaveRecording"'), "Voice Save Recording button present");
assertCheck(str_contains($html, 'id="dropzoneContainer"'), "Unified multi-file dropzone present");
assertCheck(str_contains($html, 'id="use-complaint-location"'), "GPS Capture Location button present");

// -------------------------------------------------------------
// 4. Testing End-to-End Submission with Single Description & Voice Input
// -------------------------------------------------------------
echo "\n--- 4. Testing End-to-End Submission (Voice Text + Direct GPS + Multi-File) ---\n";

$streetsCountBefore = (int)$pdo->query("SELECT COUNT(*) FROM streets")->fetchColumn();

// Create sample test attachments (DOCX, PDF, XLSX, PNG)
$scratchDir = __DIR__ . '/../scratch/test_files';
if (!is_dir($scratchDir)) mkdir($scratchDir, 0777, true);

$dummyPdf = $scratchDir . '/test_doc.pdf';
$dummyDocx = $scratchDir . '/test_spec.docx';
$dummyXlsx = $scratchDir . '/test_data.xlsx';
$dummyJpg = $scratchDir . '/test_photo.jpg';

file_put_contents($dummyPdf, "%PDF-1.4\n%test pdf content");
file_put_contents($dummyDocx, "PK\x03\x04\n[Content_Types].xml test docx");
file_put_contents($dummyXlsx, "PK\x03\x04\n[Content_Types].xml test xlsx");
file_put_contents($dummyJpg, "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00\x01\x01\x01\x00`\x00`\x00\x00\xFF\xDB");

// Target ward & zone
$targetWard = $pdo->query("SELECT w.id, w.zone_id FROM wards w WHERE w.is_active = 1 LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$targetWardId = (int)$targetWard['id'];
$targetZoneId = (int)$targetWard['zone_id'];

// Pick an active department and category
$cat = $pdo->query("SELECT id, department_id, sla_days FROM complaint_categories WHERE is_active = 1 LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$deptId = (int)$cat['department_id'];
$catId = (int)$cat['id'];

$captcha = 'voice44';
$_SESSION['complaint_captcha'] = $captcha;
$_SESSION['csrf_token'] = 'test_post_token_voice';

// Simulated voice transcribed text (bilingual English + Tamil voice text)
$voiceTranscription = "Broken water pipeline on main cross road causing heavy waterlogging. குடிநீர் குழாய் உடைந்து தண்ணீர் வீணாகிறது.";

// Prepare POST
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = [
    'csrf_token' => 'test_post_token_voice',
    'name' => 'Voice Citizen Test',
    'mobile_no' => '9898989898',
    'email' => 'voice.citizen@example.com',
    'location_name' => 'Kumaran Nagar Near Bus Stand',
    'ward_id' => $targetWardId,
    'zone_id' => $targetZoneId,
    'door_no' => 'No. 55-C, Ground Floor',
    'assessment_no' => 'TAX-2026-99',
    'latitude' => '11.1085000',
    'longitude' => '77.3411000',
    'department_id' => $deptId,
    'complaint_category_id' => $catId,
    'description' => $voiceTranscription,
    'captcha_answer' => $captcha,
];

// Multi-file upload with PDF, DOCX, XLSX, JPG
$_FILES = [
    'attachments' => [
        'name' => ['complaint_proof.pdf', 'inspection_notes.docx', 'damage_log.xlsx', 'site_photo.jpg'],
        'type' => [
            'application/pdf',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'image/jpeg'
        ],
        'tmp_name' => [$dummyPdf, $dummyDocx, $dummyXlsx, $dummyJpg],
        'error' => [UPLOAD_ERR_OK, UPLOAD_ERR_OK, UPLOAD_ERR_OK, UPLOAD_ERR_OK],
        'size' => [filesize($dummyPdf), filesize($dummyDocx), filesize($dummyXlsx), filesize($dummyJpg)],
    ]
];

ob_start();
include __DIR__ . '/../new-complaint.php';
$postOutput = ob_get_clean();

// Verify in DB
$complaintRow = $pdo->query("
    SELECT c.*, o.officer_name, o.designation
    FROM complaints c
    LEFT JOIN officers o ON o.id = c.assigned_officer_id
    WHERE c.mobile_no = '9898989898' AND c.citizen_name = 'Voice Citizen Test'
    ORDER BY c.id DESC LIMIT 1
")->fetch(PDO::FETCH_ASSOC);

assertCheck(!empty($complaintRow), "Complaint was registered successfully in database");
assertCheck(!empty($complaintRow['reference_no']), "Complaint assigned reference number: " . ($complaintRow['reference_no'] ?? ''));
assertCheck($complaintRow['street_id'] === null, "street_id is NULL (no streets table dependence)");
assertCheck($complaintRow['landmark'] === 'Kumaran Nagar Near Bus Stand', "Location name preserved in landmark");
assertCheck(str_contains((string)$complaintRow['location_address'], 'Kumaran Nagar Near Bus Stand'), "location_address contains location name");
assertCheck($complaintRow['description_english'] === $voiceTranscription, "Single description saved in description_english");
assertCheck(!empty($complaintRow['description_tamil']), "Tamil portion saved in description_tamil");
assertCheck($complaintRow['latitude'] === '11.1085000', "GPS latitude captured");
assertCheck($complaintRow['longitude'] === '77.3411000', "GPS longitude captured");
assertCheck((int)$complaintRow['assigned_officer_id'] > 0, "Officer automatically allocated: " . ($complaintRow['officer_name'] ?? '') . " (" . ($complaintRow['designation'] ?? '') . ")");

// Verify master streets table was NOT touched
$streetsCountAfter = (int)$pdo->query("SELECT COUNT(*) FROM streets")->fetchColumn();
assertCheck($streetsCountBefore === $streetsCountAfter, "Master streets table count unchanged ({$streetsCountBefore} == {$streetsCountAfter})");

// Verify attachments
$savedAttachments = $pdo->query("
    SELECT original_name, mime_type, file_size FROM complaint_attachments WHERE complaint_id = {$complaintRow['id']}
")->fetchAll(PDO::FETCH_ASSOC);
assertCheck(count($savedAttachments) === 4, "All 4 multi-format attachments saved (PDF, DOCX, XLSX, JPG)");

// Verify public tracking and employee view load cleanly
$refNo = $complaintRow['reference_no'];
$stmtPublicView = $pdo->prepare("
    SELECT c.*, d.department_name, cc.category_name, cc.sla_days,
            z.zone_no, w.ward_no, COALESCE(s.street_name, c.landmark, c.location_address, 'Not Specified') AS street_name
    FROM complaints c
    JOIN departments d ON d.id = c.department_id
    JOIN complaint_categories cc ON cc.id = c.category_id
    JOIN zones z ON z.id = c.zone_id
    JOIN wards w ON w.id = c.ward_id
    LEFT JOIN streets s ON s.id = c.street_id
    WHERE c.reference_no = ? LIMIT 1
");
$stmtPublicView->execute([$refNo]);
$viewRecord = $stmtPublicView->fetch(PDO::FETCH_ASSOC);
assertCheck(!empty($viewRecord), "Public complaint view query succeeded");
assertCheck($viewRecord['street_name'] === 'Kumaran Nagar Near Bus Stand', "View displays location name: " . ($viewRecord['street_name'] ?? ''));

// Cleanup test attachments on disk
@unlink($dummyPdf);
@unlink($dummyDocx);
@unlink($dummyXlsx);
@unlink($dummyJpg);
@rmdir($scratchDir);

// -------------------------------------------------------------
// Final Results
// -------------------------------------------------------------
echo "\n=========================================================\n";
echo " RESULTS: {$pass} Passed, {$fail} Failed\n";
echo "=========================================================\n";

if ($fail > 0) {
    exit(1);
}
