<?php
/**
 * CLI Background Worker for Historical Attachment Imports
 * Runs independently, scans folder, verifies files, and links attachments.
 * Polls for new copied files every 60 seconds, handles pause/resume, prevents duplicates.
 */
declare(strict_types=1);

// Disable execution time limit for long-running CLI worker
set_time_limit(0);
ini_set('memory_limit', '512M');

// Prevent running via web server
if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit("This worker can only be run via CLI.\n");
}

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/HistoricalAttachmentImporter.php';

$lockFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'smartcity_attachment_import.lock';
$lockFp = fopen($lockFile, 'c+');
if (!$lockFp || !flock($lockFp, LOCK_EX | LOCK_NB)) {
    echo "[Worker] Another instance of attachment import worker is already running. Exiting.\n";
    exit(0);
}

// Write PID to lockfile
ftruncate($lockFp, 0);
fwrite($lockFp, (string)getmypid());
fflush($lockFp);

$importer = new HistoricalAttachmentImporter();
$pdo = db();

echo "[Worker] Historical Attachment Import Worker started. PID: " . getmypid() . "\n";
echo "[Worker] Source directory: " . $importer->getSourceDir() . "\n";

// Update state with PID
$pdo->prepare("UPDATE historical_attachment_import_state 
    SET worker_status = 'running', worker_pid = ?, last_heartbeat = NOW(), updated_at = NOW() 
    WHERE id = 1")->execute([getmypid()]);

$lastScanTime = 0;
$scanInterval = 60; // 60 seconds

while (true) {
    try {
        // 1. Check worker state from DB
        $stateStmt = $pdo->query("SELECT worker_status FROM historical_attachment_import_state WHERE id = 1");
        $currentStatus = $stateStmt->fetchColumn() ?: 'idle';

        if ($currentStatus === 'stopped') {
            echo "[Worker] Stop requested. Shutting down cleanly.\n";
            break;
        }

        if ($currentStatus === 'paused') {
            $pdo->prepare("UPDATE historical_attachment_import_state SET last_heartbeat = NOW() WHERE id = 1")->execute();
            sleep(5);
            continue;
        }

        // Update heartbeat
        $pdo->prepare("UPDATE historical_attachment_import_state SET last_heartbeat = NOW() WHERE id = 1")->execute();

        // 2. Scan source folder every 60 seconds for newly copied files
        $now = time();
        if ($now - $lastScanTime >= $scanInterval) {
            $detected = $importer->scanSourceFolder();
            $lastScanTime = $now;
            if ($detected > 0) {
                echo "[Worker] Scanned folder: detected {$detected} new files.\n";
            }
        }

        // 3. Fetch pending files in batches of 100
        $pendingStmt = $pdo->query("SELECT * FROM historical_attachment_imports WHERE status = 'pending' ORDER BY id ASC LIMIT 100");
        $pendingFiles = $pendingStmt->fetchAll(PDO::FETCH_ASSOC);

        if (empty($pendingFiles)) {
            sleep(10);
            continue;
        }

        // 4. Process batch
        foreach ($pendingFiles as $fileRow) {
            $checkStatus = $pdo->query("SELECT worker_status FROM historical_attachment_import_state WHERE id = 1")->fetchColumn();
            if ($checkStatus !== 'running') {
                break;
            }

            $importer->processFile($fileRow);
        }

        usleep(10000); // 10ms yield
    } catch (Throwable $loopEx) {
        echo "[Worker Error] " . $loopEx->getMessage() . "\n";
        sleep(5);
    }
}

// Cleanup on exit
$pdo->prepare("UPDATE historical_attachment_import_state SET worker_status = 'idle', worker_pid = NULL, updated_at = NOW() WHERE id = 1")->execute();
flock($lockFp, LOCK_UN);
fclose($lockFp);
@unlink($lockFile);
echo "[Worker] Worker stopped.\n";
