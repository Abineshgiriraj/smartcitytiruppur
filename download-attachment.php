<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/complaint-evidence.php';
require_once __DIR__ . '/includes/remote-attachments.php';

$inlineRequested = isset($_GET['view']) && $_GET['view'] === 'inline';

if (isset($_GET['remote'])) {
    $complaintId = (int)($_GET['complaint_id'] ?? 0);
    $requestedFile = trim((string)($_GET['file'] ?? ''));
    if ($complaintId <= 0 || $requestedFile === '') {
        http_response_code(400);
        exit('Invalid attachment request.');
    }

    $cStmt = db()->prepare('SELECT id, reference_no FROM complaints WHERE id = ? AND is_deleted = 0 LIMIT 1');
    $cStmt->execute([$complaintId]);
    $complaint = $cStmt->fetch();
    if (!$complaint) {
        http_response_code(404);
        exit('Attachment not found.');
    }

    $remoteService = new RemoteAttachmentService(db());
    $resolved = $remoteService->resolveForServing($complaint, $requestedFile, false);
    if (!$resolved) {
        http_response_code(404);
        exit('Attachment file not found.');
    }

    complaint_attachment_stream_file(
        $resolved['path'],
        $resolved['mime_type'],
        $resolved['original_name'],
        $inlineRequested
    );
}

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

complaint_attachment_stream_file(
    $path,
    (string)$attachment['mime_type'],
    (string)$attachment['original_name'],
    $inlineRequested
);
