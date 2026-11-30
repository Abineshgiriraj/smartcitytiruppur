<?php
/**
 * AJAX Controller for Historical Attachment Importer
 */
declare(strict_types=1);

require_once __DIR__ . '/../../includes/bootstrap.php';
require_once __DIR__ . '/../../includes/HistoricalAttachmentImporter.php';

header('Content-Type: application/json');

$currentUser = require_roles(['Super Admin', 'Admin']);
if (!can('users.manage')) {
    echo json_encode(['ok' => false, 'message' => 'Unauthorized action.']);
    exit;
}

$action = trim((string)($_POST['action'] ?? $_GET['action'] ?? ''));
$importer = new HistoricalAttachmentImporter();

try {
    switch ($action) {
        case 'get_stats':
            $stats = $importer->getStats();
            echo json_encode(['ok' => true, 'data' => $stats]);
            break;

        case 'scan_now':
            verify_csrf();
            $detected = $importer->scanSourceFolder();
            $stats = $importer->getStats();
            echo json_encode([
                'ok' => true,
                'message' => "Scanned source folder. Detected {$detected} new files.",
                'data' => $stats
            ]);
            break;

        case 'start_worker':
            verify_csrf();
            $res = $importer->startWorker();
            $stats = $importer->getStats();
            echo json_encode(array_merge($res, ['data' => $stats]));
            break;

        case 'pause_worker':
            verify_csrf();
            $res = $importer->pauseWorker();
            $stats = $importer->getStats();
            echo json_encode(array_merge($res, ['data' => $stats]));
            break;

        case 'resume_worker':
            verify_csrf();
            $res = $importer->resumeWorker();
            $stats = $importer->getStats();
            echo json_encode(array_merge($res, ['data' => $stats]));
            break;

        default:
            echo json_encode(['ok' => false, 'message' => 'Invalid action.']);
            break;
    }
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'message' => $e->getMessage()]);
}
