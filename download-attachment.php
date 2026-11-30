<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/complaint-evidence.php';

$attachmentId = (int)($_GET['id'] ?? 0);

if ($attachmentId <= 0) {
    http_response_code(400);
    exit('Invalid attachment request.');
}

$stmt = db()->prepare(
    'SELECT a.*
     FROM complaint_attachments a
     JOIN complaints c ON c.id = a.complaint_id
     WHERE a.id = ? AND c.is_deleted = 0
     LIMIT 1'
);
$stmt->execute([$attachmentId]);
$attachment = $stmt->fetch();

if (!$attachment || !complaint_evidence_access(db(),$attachment)['public']) {
    http_response_code(404);
    exit('Attachment not found.');
}

$path = realpath(__DIR__ . '/' . $attachment['file_path']);
$storageRoot = realpath(__DIR__ . '/storage/uploads/complaints');

if (!$path || !$storageRoot || !str_starts_with($path, rtrim($storageRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR) || !is_file($path)) {
    http_response_code(404);
    exit('Attachment file not found.');
}

$disposition = (isset($_GET['view']) && $_GET['view'] === 'inline' && str_starts_with((string)$attachment['mime_type'], 'image/')) ? 'inline' : 'attachment';

header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');
header('Content-Type: ' . $attachment['mime_type']);
header('Content-Length: ' . filesize($path));
$safeName=preg_replace('/[^a-zA-Z0-9._-]/','_',basename((string)$attachment['original_name']));
header('Content-Disposition: ' . $disposition . '; filename="' . $safeName . '"; filename*=UTF-8\'\''.rawurlencode((string)$attachment['original_name']));
readfile($path);
exit;
