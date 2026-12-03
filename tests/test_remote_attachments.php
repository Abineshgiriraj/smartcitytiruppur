<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/complaint-evidence.php';
require_once __DIR__ . '/../includes/remote-attachments.php';

$pdo = db();
$passed = 0;
$failed = 0;

function test_assert(bool $cond, string $label): void
{
    global $passed, $failed;
    if ($cond) {
        echo "  [PASS] {$label}\n";
        $passed++;
    } else {
        echo "  [FAIL] {$label}\n";
        $failed++;
    }
}

echo "=== 1. RemoteAttachmentService Convention & Security Tests ===\n";
$service = new RemoteAttachmentService($pdo);

test_assert($service->isEnabled(), 'Remote attachment service is enabled');
test_assert($service->isRemoteReachable(), 'Remote share \\\\192.168.0.7\\proofs is reachable from PHP CLI');

// Valid citizen filenames
test_assert($service->parseVerifiedFilename('one10021.jpg')['reference_no'] === '10021', 'Parses one10021.jpg -> 10021');
test_assert($service->parseVerifiedFilename('two10021.jpg')['reference_no'] === '10021', 'Parses two10021.jpg -> 10021');
test_assert($service->parseVerifiedFilename('third10021.jpg')['reference_no'] === '10021', 'Parses third10021.jpg -> 10021');
test_assert($service->parseVerifiedFilename('Fouth10021.jpg')['reference_no'] === '10021', 'Parses Fouth10021.jpg -> 10021');
test_assert($service->parseVerifiedFilename('one10000.png')['mime_type'] === 'image/png', 'Parses PNG mime type');
test_assert($service->parseVerifiedFilename('one20237.pdf')['mime_type'] === 'application/pdf', 'Parses PDF mime type');

// Valid closure filenames (matched strictly by source_complaint_id, never reference_no)
$c1 = $service->parseVerifiedFilename('two_closed_10236.jpeg');
test_assert($c1 !== null && $c1['attachment_kind'] === 'closure' && $c1['source_complaint_id'] === 10236 && $c1['reference_no'] === null, 'Parses two_closed_10236.jpeg as closure ComplaintID=10236');
$c2 = $service->parseVerifiedFilename('one_closed_ 317991.jpg');
test_assert($c2 !== null && $c2['attachment_kind'] === 'closure' && $c2['source_complaint_id'] === 317991 && $c2['reference_no'] === null, 'Parses one_closed_ 317991.jpg (with space) as closure ComplaintID=317991');

// Rejected filenames (traversal, unnumbered, bad extensions)
test_assert($service->parseVerifiedFilename('Fouth.jpg') === null, 'Rejects unnumbered Fouth.jpg');
test_assert($service->parseVerifiedFilename('../one10021.jpg') === null, 'Rejects path traversal ../one10021.jpg');
test_assert($service->parseVerifiedFilename('..\\one10021.jpg') === null, 'Rejects backslash traversal');
test_assert($service->parseVerifiedFilename("one10021.jpg\0.png") === null, 'Rejects null-byte injection');
test_assert($service->parseVerifiedFilename('one10021.php') === null, 'Rejects disallowed .php extension');
test_assert($service->parseVerifiedFilename('one_closed_ 340806.heic') === null, 'Rejects unsupported .heic extension');

echo "\n=== 2. Target References 10021, 10050, 10175 Deduplication & Retrieval ===\n";
foreach (['10021', '10050', '10175'] as $ref) {
    $c = $pdo->query("SELECT id, reference_no FROM complaints WHERE reference_no = '{$ref}' AND is_deleted = 0 LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    test_assert($c !== false, "Complaint ref {$ref} exists");

    $localStmt = $pdo->prepare('SELECT id, complaint_id, file_path, original_name, mime_type, file_size FROM complaint_attachments WHERE complaint_id = ? ORDER BY id');
    $localStmt->execute([(int)$c['id']]);
    $local = $localStmt->fetchAll(PDO::FETCH_ASSOC);

    $combined = $service->getCombinedAttachments($c, $local);
    $names = array_map(static fn($x) => $x['original_name'], $combined);
    sort($names);
    $expected = ["Fouth{$ref}.jpg", "one{$ref}.jpg", "third{$ref}.jpg", "two{$ref}.jpg"];
    sort($expected);

    test_assert($names === $expected, "Ref {$ref} yields exact 4 unique attachments without duplicates: " . implode(', ', $names));
}

echo "\n=== 3. Non-ICTS Collision & Cross-Complaint Guards ===\n";
// 46704 is a 2026 local complaint not in raw_complaints
$c46704 = $pdo->query("SELECT id, reference_no FROM complaints WHERE reference_no = '46704' AND is_deleted = 0 LIMIT 1")->fetch(PDO::FETCH_ASSOC);
if ($c46704) {
    $remote46704 = $service->getAttachmentsForComplaint($c46704, []);
    test_assert(count($remote46704) === 0, 'Ref 46704 (non-ICTS 2026 complaint) receives 0 remote historical files');
    test_assert($service->resolveForServing($c46704, 'one46704.jpg') === null, 'Ref 46704 cannot serve one46704.jpg');
}

// Cross-complaint mismatch check
$c10050 = $pdo->query("SELECT id, reference_no FROM complaints WHERE reference_no = '10050' AND is_deleted = 0 LIMIT 1")->fetch(PDO::FETCH_ASSOC);
test_assert($service->resolveForServing($c10050, 'one10021.jpg') === null, 'Ref 10050 cannot serve one10021.jpg');

// Partial match guard: check if ref 1002 exists or test with synthetic ref '1002'
$c1002 = $pdo->query("SELECT id, reference_no FROM complaints WHERE reference_no = '1002' AND is_deleted = 0 LIMIT 1")->fetch(PDO::FETCH_ASSOC);
if ($c1002) {
    $rem1002 = $service->getAttachmentsForComplaint($c1002, []);
    $badPartial = array_filter($rem1002, static fn($x) => str_contains($x['original_name'], '10021'));
    test_assert(count($badPartial) === 0, 'Ref 1002 never matches 10021 partial filename');
}

echo "\n=== 3b. Historical Closure Attachments (ComplaintID Resolution & Collision Guards) ===\n";
// Ref 437 has ComplaintID 10236 -> should retrieve one_closed_10236.jpeg and two_closed_10236.jpeg
$c437 = $pdo->query("SELECT id, reference_no FROM complaints WHERE reference_no = '437' AND is_deleted = 0 LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$closure437 = $service->getClosureAttachmentsForComplaint($c437, [], false);
$names437 = array_map(static fn($x) => $x['original_name'], $closure437);
sort($names437);
test_assert($names437 === ['one_closed_10236.jpeg', 'two_closed_10236.jpeg'], 'Complaint 437 (ID 10236) retrieves both closure photos: ' . implode(', ', $names437));

// Colliding Ref 10236 (ComplaintID 340889) MUST NEVER receive two_closed_10236.jpeg or one_closed_10236.jpeg
$cRef10236 = $pdo->query("SELECT id, reference_no FROM complaints WHERE reference_no = '10236' AND is_deleted = 0 LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$closureRef10236 = $service->getClosureAttachmentsForComplaint($cRef10236, [], true);
$badCollide = array_filter($closureRef10236, static fn($x) => str_contains($x['original_name'], '10236'));
test_assert(count($badCollide) === 0, 'Ref 10236 (ID 340889) never receives 10236 ComplaintID closure files');
test_assert($service->resolveForServing($cRef10236, 'two_closed_10236.jpeg', true) === null, 'resolveForServing blocks two_closed_10236.jpeg on Ref 10236');

// Multiple closure files with spacing variant (ComplaintID 360724)
$c360724 = $pdo->query("SELECT id, reference_no FROM complaints WHERE id = 360724 AND is_deleted = 0 LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$closure360724 = $service->getClosureAttachmentsForComplaint($c360724, [], false);
$names360724 = array_map(static fn($x) => $x['original_name'], $closure360724);
sort($names360724);
test_assert($names360724 === ['one_closed_ 360724.jpg', 'one_closed_360724.jpg', 'two_closed_360724.jpg'], 'ID 360724 preserves all 3 distinct closure photos');

// Confidential PDF guard: ID 340127 (Ref 9477) has one_closed_ 340127.pdf (notice + phone list)
$c340127 = $pdo->query("SELECT id, reference_no FROM complaints WHERE id = 340127 AND is_deleted = 0 LIMIT 1")->fetch(PDO::FETCH_ASSOC);
test_assert(count($service->getClosureAttachmentsForComplaint($c340127, [], false)) === 0, 'Public closure query hides PDF documents (ID 340127)');
test_assert($service->resolveForServing($c340127, 'one_closed_ 340127.pdf', false) === null, 'Public resolveForServing blocks closure PDF (ID 340127)');
$staffClosure340127 = $service->getClosureAttachmentsForComplaint($c340127, [], true);
test_assert(count($staffClosure340127) === 1 && $staffClosure340127[0]['original_name'] === 'one_closed_ 340127.pdf', 'Staff closure query sees one_closed_ 340127.pdf');

echo "\n=== 4. Remote Server Unavailable Fallback & Performance Test ===\n";
$offlineService = new RemoteAttachmentService($pdo, [
    'share_path' => '\\\\192.0.2.1\\proofs',
    'connect_timeout' => 0.2,
    'unavailable_cooldown' => 5,
]);
$t0 = microtime(true);
$reachable = $offlineService->isRemoteReachable();
$elapsed = microtime(true) - $t0;
test_assert($reachable === false, 'Unreachable remote share detected quickly as false');
test_assert($elapsed < 1.5, "Unreachable probe finished without hang in " . round($elapsed, 3) . "s");

$c10021 = $pdo->query("SELECT id, reference_no FROM complaints WHERE reference_no = '10021' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$local10021 = $pdo->query("SELECT id, complaint_id, file_path, original_name, mime_type, file_size FROM complaint_attachments WHERE complaint_id = {$c10021['id']}")->fetchAll(PDO::FETCH_ASSOC);
$fallbackCombined = $offlineService->getCombinedAttachments($c10021, $local10021);
test_assert(count($fallbackCombined) >= count($local10021), 'Offline remote share still preserves all local attachments');

echo "\n=== 5. Live Apache Web & Authorization End-to-End Tests ===\n";
$httpFetch = static function (string $url, string $cookie = '', bool $headOnly = false): array {
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HEADER, true);
    if ($headOnly) {
        curl_setopt($ch, CURLOPT_NOBODY, true);
    }
    if ($cookie !== '') {
        curl_setopt($ch, CURLOPT_COOKIE, $cookie);
    }
    $raw = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $headerSize = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);
    return [
        'status' => $status,
        'headers' => substr((string)$raw, 0, $headerSize),
        'body' => substr((string)$raw, $headerSize),
    ];
};

$baseUrl = 'http://localhost' . BASE_URL;

// Public views for 10021, 10050, 10175
foreach (['10021', '10050', '10175'] as $ref) {
    $res = $httpFetch("{$baseUrl}/complaint-view.php?reference_no={$ref}");
    test_assert($res['status'] === 200, "HTTP 200 on public complaint-view.php?reference_no={$ref}");
    test_assert(strpos($res['body'], '<span class="scd-count">4 files</span>') !== false, "Public view {$ref} reports exactly 4 files");
    foreach (["one{$ref}.jpg", "two{$ref}.jpg", "third{$ref}.jpg", "Fouth{$ref}.jpg"] as $expectedFile) {
        $labelCount = substr_count($res['body'], ">{$expectedFile}</strong>");
        test_assert($labelCount === 1, "Public page for {$ref} displays {$expectedFile} exactly once (no duplicates)");
    }
    test_assert(stripos($res['body'], '192.168.0.7') === false && stripos($res['body'], '\\proofs') === false, "Public page {$ref} never exposes direct SMB share path");
}

// Verify 46704 does not pull remote files
$res46704 = $httpFetch("{$baseUrl}/complaint-view.php?reference_no=46704");
test_assert($res46704['status'] === 200 && strpos($res46704['body'], 'Fouth46704.jpg') === false && strpos($res46704['body'], 'one46704.jpg') === false, 'Public view for 2026 complaint 46704 does not leak ICTS files');

// Fetch remote attachment through download-attachment.php (inline + triggers cache)
$dlRes = $httpFetch("{$baseUrl}/download-attachment.php?remote=1&complaint_id=340674&file=two10021.jpg&view=inline");
test_assert($dlRes['status'] === 200, 'Public download-attachment.php serves remote two10021.jpg (HTTP 200)');
test_assert(stripos($dlRes['headers'], 'Content-Type: image/jpeg') !== false, 'Serves image/jpeg Content-Type');
test_assert(stripos($dlRes['headers'], 'X-Content-Type-Options: nosniff') !== false, 'Includes nosniff header');
test_assert(strlen($dlRes['body']) === 131240, 'Response body length matches exact 131240 bytes');

// Cross-complaint & traversal HTTP rejection
$crossRes = $httpFetch("{$baseUrl}/download-attachment.php?remote=1&complaint_id=340703&file=two10021.jpg");
test_assert($crossRes['status'] === 404, 'Cross-complaint remote request returns HTTP 404');
$travRes = $httpFetch("{$baseUrl}/download-attachment.php?remote=1&complaint_id=340674&file=../one10021.jpg");
test_assert($travRes['status'] === 404, 'Path traversal remote request returns HTTP 404');

// Verify cache file was created and direct URL access is 403 Forbidden
$expectedCacheFile = $service->getCacheFilePath(340674, 'two10021.jpg');
test_assert(is_file($expectedCacheFile) && filesize($expectedCacheFile) === 131240, 'On-demand cache file saved locally for two10021.jpg');

$directCacheRes = $httpFetch("{$baseUrl}/storage/cache/remote_attachments/340674/two10021.jpg");
test_assert($directCacheRes['status'] === 403, 'Direct HTTP request to storage/cache/ is blocked (HTTP 403 Forbidden)');

// Unauthorized staff endpoint check (no login -> redirects to login or 302/403)
$unauthStaff = $httpFetch("{$baseUrl}/employee/download-attachment.php?remote=1&complaint_id=340674&file=two10021.jpg");
test_assert($unauthStaff['status'] === 302 || $unauthStaff['status'] === 401 || $unauthStaff['status'] === 403, "Unauthenticated employee download blocked (HTTP {$unauthStaff['status']})");

// Authenticated staff tests over real Apache HTTP using valid PHP session files
$adminUser = $pdo->query("SELECT * FROM users WHERE role IN ('Super Admin','Admin') AND is_active = 1 LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$assignedId = (int)$pdo->query("SELECT assigned_officer_id FROM complaints WHERE id = 340674")->fetchColumn();
$assignedOfficerUser = $pdo->query("SELECT u.*, o.id AS officer_id FROM users u JOIN officers o ON o.user_id = u.id WHERE u.is_active = 1 AND o.is_active = 1 AND o.id = {$assignedId} LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$otherOfficerUser = $pdo->query("SELECT u.*, o.id AS officer_id FROM users u JOIN officers o ON o.user_id = u.id WHERE u.is_active = 1 AND o.is_active = 1 AND u.role IN ('Field Officer','Officer') AND o.id != {$assignedId} LIMIT 1")->fetch(PDO::FETCH_ASSOC);

if ($adminUser && $assignedOfficerUser && $otherOfficerUser) {
    $sessDir = rtrim(session_save_path() ?: (ini_get('session.save_path') ?: sys_get_temp_dir()), "\\/");
    $makeSession = static function (int $userId) use ($sessDir): string {
        $sid = bin2hex(random_bytes(16));
        file_put_contents($sessDir . DIRECTORY_SEPARATOR . 'sess_' . $sid, 'user_id|i:' . $userId . ';');
        return $sid;
    };

    $adminSid = $makeSession((int)$adminUser['id']);
    $assignedSid = $makeSession((int)$assignedOfficerUser['id']);
    $officerSid = $makeSession((int)$otherOfficerUser['id']);

    $adminView = $httpFetch("{$baseUrl}/employee/complaint-view.php?id=340674", "PHPSESSID={$adminSid}");
    test_assert($adminView['status'] === 200 && strpos($adminView['body'], 'two10021.jpg') !== false && strpos($adminView['body'], 'third10021.jpg') !== false, 'Authenticated Admin views all remote attachments on employee/complaint-view.php');

    $adminDl = $httpFetch("{$baseUrl}/employee/download-attachment.php?remote=1&complaint_id=340674&file=third10021.jpg&view=inline", "PHPSESSID={$adminSid}");
    test_assert($adminDl['status'] === 200 && strlen($adminDl['body']) === 212174, 'Authenticated Admin downloads remote third10021.jpg via employee/download-attachment.php');

    $assignedView = $httpFetch("{$baseUrl}/employee/complaint-view.php?id=340674", "PHPSESSID={$assignedSid}");
    test_assert($assignedView['status'] === 200 && strpos($assignedView['body'], 'two10021.jpg') !== false, 'Assigned Officer views remote attachments on employee/complaint-view.php');

    $assignedDl = $httpFetch("{$baseUrl}/employee/download-attachment.php?remote=1&complaint_id=340674&file=two10021.jpg", "PHPSESSID={$assignedSid}");
    test_assert($assignedDl['status'] === 200 && strlen($assignedDl['body']) === 131240, 'Assigned Officer downloads remote two10021.jpg via employee/download-attachment.php');

    $otherDl = $httpFetch("{$baseUrl}/employee/download-attachment.php?remote=1&complaint_id=340674&file=third10021.jpg", "PHPSESSID={$officerSid}");
    test_assert($otherDl['status'] === 403, 'Unauthorized unrelated Field Officer receives HTTP 403 on employee/download-attachment.php');

    // Public vs Staff UI & downloads for Closure Evidence
    $pub386 = $httpFetch("{$baseUrl}/complaint-view.php?reference_no=386");
    test_assert($pub386['status'] === 200 && strpos($pub386['body'], 'Action Taken – Closure Evidence') !== false && strpos($pub386['body'], 'one_closed_10185.jpg') !== false, 'Public view for ref 386 displays Action Taken – Closure Evidence with one_closed_10185.jpg');
    $pubClosureDl = $httpFetch("{$baseUrl}/download-attachment.php?remote=1&complaint_id=10185&file=one_closed_10185.jpg&view=inline");
    test_assert($pubClosureDl['status'] === 200 && stripos($pubClosureDl['headers'], 'Content-Type: image/jpeg') !== false, 'Public download serves closure photo one_closed_10185.jpg (HTTP 200)');

    $pub437 = $httpFetch("{$baseUrl}/complaint-view.php?reference_no=437");
    test_assert($pub437['status'] === 200 && strpos($pub437['body'], 'Action Taken – Closure Evidence') !== false && strpos($pub437['body'], 'one_closed_10236.jpeg') !== false && strpos($pub437['body'], 'two_closed_10236.jpeg') !== false, 'Public view for ref 437 displays both closure photos');

    $pubRef10236 = $httpFetch("{$baseUrl}/complaint-view.php?reference_no=10236");
    test_assert($pubRef10236['status'] === 200 && strpos($pubRef10236['body'], 'two_closed_10236.jpeg') === false && strpos($pubRef10236['body'], 'one_closed_10236.jpeg') === false, 'Public view for ref 10236 never shows ID=10236 closure photos');

    // Public vs Staff confidential closure PDF test (Ref 9477 / ID 340127)
    $pub9477 = $httpFetch("{$baseUrl}/complaint-view.php?reference_no=9477");
    test_assert($pub9477['status'] === 200 && strpos($pub9477['body'], 'one_closed_ 340127.pdf') === false, 'Public view for ref 9477 hides confidential closure PDF');
    $pubPdfDl = $httpFetch("{$baseUrl}/download-attachment.php?remote=1&complaint_id=340127&file=" . rawurlencode('one_closed_ 340127.pdf'));
    test_assert($pubPdfDl['status'] === 404, 'Public download blocks confidential closure PDF (HTTP 404)');

    $adminPdfView = $httpFetch("{$baseUrl}/employee/complaint-view.php?id=340127", "PHPSESSID={$adminSid}");
    test_assert($adminPdfView['status'] === 200 && strpos($adminPdfView['body'], 'Action Taken – Closure Evidence') !== false && strpos($adminPdfView['body'], 'one_closed_ 340127.pdf') !== false, 'Authenticated Admin sees closure PDF in Action Taken – Closure Evidence');
    $adminPdfDl = $httpFetch("{$baseUrl}/employee/download-attachment.php?remote=1&complaint_id=340127&file=" . rawurlencode('one_closed_ 340127.pdf'), "PHPSESSID={$adminSid}");
    test_assert($adminPdfDl['status'] === 200 && stripos($adminPdfDl['headers'], 'Content-Type: application/pdf') !== false, 'Authenticated Admin can download closure PDF (HTTP 200)');

    @unlink($sessDir . DIRECTORY_SEPARATOR . 'sess_' . $adminSid);
    @unlink($sessDir . DIRECTORY_SEPARATOR . 'sess_' . $assignedSid);
    @unlink($sessDir . DIRECTORY_SEPARATOR . 'sess_' . $officerSid);
}

// Clean up any test flag files
$flagFiles = glob(sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'sc_remote_att_down_*.flag');
foreach ($flagFiles ?: [] as $ff) {
    @unlink($ff);
}

echo "\n=== SUMMARY: {$passed} PASSED, {$failed} FAILED ===\n";
exit($failed > 0 ? 1 : 0);
