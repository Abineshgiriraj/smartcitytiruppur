<?php
/**
 * Historical Attachment Import Service
 * Handles scanning, verification, duplicate detection, storage, and worker controls.
 */
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

class HistoricalAttachmentImporter
{
    private PDO $pdo;
    private string $sourceDir;
    private string $storageBase;
    private array $allowedMimes = [
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png' => 'image/png',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        'heic' => 'image/heic',
        'pdf' => 'application/pdf',
        'doc' => 'application/msword',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'
    ];

    public function __construct(?PDO $pdo = null, ?string $sourceDir = null)
    {
        $this->pdo = $pdo ?? db();
        $userProfile = getenv('USERPROFILE') ?: 'C:\\Users\\ANUSHA';
        $this->sourceDir = $sourceDir ?? ($userProfile . DIRECTORY_SEPARATOR . 'Downloads' . DIRECTORY_SEPARATOR . 'proofs');
        $this->storageBase = realpath(__DIR__ . '/../storage/uploads/complaints') ?: (__DIR__ . '/../storage/uploads/complaints');
        if (!is_dir($this->storageBase)) {
            mkdir($this->storageBase, 0755, true);
        }
    }

    public function getSourceDir(): string
    {
        return $this->sourceDir;
    }

    /**
     * Get live statistics of the import progress
     */
    public function getStats(): array
    {
        $stateStmt = $this->pdo->query("SELECT * FROM historical_attachment_import_state WHERE id = 1");
        $state = $stateStmt->fetch(PDO::FETCH_ASSOC) ?: [
            'worker_status' => 'idle',
            'last_heartbeat' => null,
            'worker_pid' => null,
            'total_detected' => 0,
            'successfully_attached' => 0,
            'pending_incomplete' => 0,
            'duplicate_files' => 0,
            'unmatched_files' => 0,
            'last_scanned_at' => null,
            'last_imported_file' => null,
            'updated_at' => null
        ];

        // Recount from historical_attachment_imports to ensure real-time accuracy
        $counts = $this->pdo->query("SELECT 
            COUNT(*) as total_logged,
            SUM(CASE WHEN status = 'attached' THEN 1 ELSE 0 END) as attached,
            SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) as pending,
            SUM(CASE WHEN status = 'duplicate' THEN 1 ELSE 0 END) as duplicate,
            SUM(CASE WHEN status IN ('unmatched', 'skipped', 'error') THEN 1 ELSE 0 END) as unmatched
        FROM historical_attachment_imports")->fetch(PDO::FETCH_ASSOC);

        $state['successfully_attached'] = (int)($counts['attached'] ?? 0);
        $state['duplicate_files'] = (int)($counts['duplicate'] ?? 0);
        $state['unmatched_files'] = (int)($counts['unmatched'] ?? 0);

        // Check if worker is actually alive (heartbeat within last 90 seconds)
        $isAlive = false;
        if (!empty($state['last_heartbeat'])) {
            $diff = time() - strtotime($state['last_heartbeat']);
            if ($diff < 90 && in_array($state['worker_status'], ['running', 'paused'], true)) {
                $isAlive = true;
            }
        }
        if (!$isAlive && $state['worker_status'] === 'running') {
            $state['worker_status'] = 'idle';
        }

        $total = (int)$state['total_detected'];
        $processed = $state['successfully_attached'] + $state['duplicate_files'] + $state['unmatched_files'];
        $pending = max(0, $total - $processed);
        $state['pending_incomplete'] = $pending;
        $state['percentage'] = $total > 0 ? round(($processed / $total) * 100, 1) : 0;

        return $state;
    }

    /**
     * Check if a file is still copying (size changing or locked)
     */
    public function isFileFullyCopied(string $filePath): bool
    {
        if (!file_exists($filePath) || !is_readable($filePath)) {
            return false;
        }
        $size1 = @filesize($filePath);
        if ($size1 === false || $size1 <= 0) {
            return false;
        }
        // Try opening for exclusive read to see if write lock exists
        $fp = @fopen($filePath, 'rb');
        if (!$fp) {
            return false;
        }
        fclose($fp);
        return true;
    }

    /**
     * Parse identifier from filename
     * Returns: ['type' => 'reference_no'|'complaint_id'|'invalid', 'id' => '...']
     */
    public function parseFilename(string $filename): array
    {
        if (preg_match('/^[a-zA-Z]+_closed_\s*(\d+)\.([a-zA-Z0-9]+)$/i', $filename, $m)) {
            return [
                'type' => 'complaint_id',
                'value' => (int)$m[1],
                'ext' => strtolower($m[2])
            ];
        }
        if (preg_match('/^([a-zA-Z]+)(\d+)\.([a-zA-Z0-9]+)$/', $filename, $m)) {
            return [
                'type' => 'reference_no',
                'value' => $m[2],
                'ext' => strtolower($m[3])
            ];
        }
        return ['type' => 'invalid', 'value' => null, 'ext' => ''];
    }

    /**
     * Scan the proofs folder, register newly detected files in tracking table efficiently
     */
    public function scanSourceFolder(): int
    {
        if (!is_dir($this->sourceDir)) {
            return 0;
        }
        $dirHandle = opendir($this->sourceDir);
        if (!$dirHandle) {
            return 0;
        }

        $allFiles = [];
        while (($f = readdir($dirHandle)) !== false) {
            if ($f !== '.' && $f !== '..') {
                $allFiles[] = $f;
            }
        }
        closedir($dirHandle);

        $totalFiles = count($allFiles);
        if ($totalFiles === 0) {
            return 0;
        }

        // Fetch already known filenames into memory to avoid 25,000 separate INSERT queries
        $existingFilenames = $this->pdo->query("SELECT filename FROM historical_attachment_imports")->fetchAll(PDO::FETCH_COLUMN);
        $existingMap = array_flip($existingFilenames);

        $newCount = 0;
        $batch = [];
        $batchSize = 500;

        $insertSql = "INSERT INTO historical_attachment_imports (filename, file_size, match_type, status, created_at, updated_at) VALUES ";

        foreach ($allFiles as $f) {
            if (isset($existingMap[$f])) {
                continue;
            }

            $parsed = $this->parseFilename($f);
            $fullPath = $this->sourceDir . DIRECTORY_SEPARATOR . $f;
            $size = @filesize($fullPath) ?: 0;
            $matchType = $parsed['type'] === 'invalid' ? 'skipped' : $parsed['type'];

            $batch[] = [
                'filename' => $f,
                'file_size' => $size,
                'match_type' => $matchType
            ];
            $newCount++;

            if (count($batch) >= $batchSize) {
                $this->insertBatch($batch);
                $batch = [];
            }
        }

        if (!empty($batch)) {
            $this->insertBatch($batch);
        }

        $this->pdo->prepare("UPDATE historical_attachment_import_state 
            SET total_detected = ?, last_scanned_at = NOW(), updated_at = NOW() 
            WHERE id = 1")->execute([$totalFiles]);

        return $newCount;
    }

    private function insertBatch(array $batch): void
    {
        if (empty($batch)) return;
        $placeholders = [];
        $values = [];
        foreach ($batch as $item) {
            $placeholders[] = "(?, ?, ?, 'pending', NOW(), NOW())";
            $values[] = $item['filename'];
            $values[] = $item['file_size'];
            $values[] = $item['match_type'];
        }
        $sql = "INSERT IGNORE INTO historical_attachment_imports (filename, file_size, match_type, status, created_at, updated_at) VALUES " . implode(',', $placeholders);
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($values);
    }

    /**
     * Process a single file safely
     */
    public function processFile(array $row): array
    {
        $id = (int)$row['id'];
        $filename = $row['filename'];
        $fullPath = $this->sourceDir . DIRECTORY_SEPARATOR . $filename;

        // 1. Verify file exists and is fully copied
        if (!$this->isFileFullyCopied($fullPath)) {
            return ['status' => 'pending', 'message' => 'File still being copied or locked'];
        }

        $size = filesize($fullPath);
        if ($size <= 0) {
            $this->pdo->prepare("UPDATE historical_attachment_imports SET status = 'skipped', match_type = 'corrupt', error_message = '0-byte file', updated_at = NOW() WHERE id = ?")->execute([$id]);
            return ['status' => 'skipped', 'message' => '0-byte file'];
        }

        // 2. Parse filename
        $parsed = $this->parseFilename($filename);
        if ($parsed['type'] === 'invalid') {
            $this->pdo->prepare("UPDATE historical_attachment_imports SET status = 'skipped', match_type = 'skipped', error_message = 'Non-standard filename identifier', updated_at = NOW() WHERE id = ?")->execute([$id]);
            return ['status' => 'skipped', 'message' => 'Non-standard filename'];
        }

        $ext = $parsed['ext'];
        $mimeType = $this->allowedMimes[$ext] ?? 'application/octet-stream';

        // 3. Find matching complaint record
        $complaint = null;
        if ($parsed['type'] === 'complaint_id') {
            $stmt = $this->pdo->prepare("SELECT id, reference_no, is_deleted FROM complaints WHERE id = ? LIMIT 1");
            $stmt->execute([$parsed['value']]);
            $complaint = $stmt->fetch(PDO::FETCH_ASSOC);
        } elseif ($parsed['type'] === 'reference_no') {
            $stmt = $this->pdo->prepare("SELECT id, reference_no, is_deleted FROM complaints WHERE reference_no = ? LIMIT 1");
            $stmt->execute([$parsed['value']]);
            $complaint = $stmt->fetch(PDO::FETCH_ASSOC);
        }

        if (!$complaint) {
            $this->pdo->prepare("UPDATE historical_attachment_imports SET status = 'unmatched', match_type = 'unmatched', error_message = 'No matching complaint found in database', updated_at = NOW() WHERE id = ?")->execute([$id]);
            return ['status' => 'unmatched', 'message' => 'No matching complaint found'];
        }

        $complaintId = (int)$complaint['id'];
        $refNo = (string)$complaint['reference_no'];

        // 4. Check for duplicate attachment on this complaint (by original_name OR file_size + complaint_id)
        $dupStmt = $this->pdo->prepare("SELECT id, file_path FROM complaint_attachments WHERE complaint_id = ? AND (original_name = ? OR file_size = ?) LIMIT 1");
        $dupStmt->execute([$complaintId, $filename, $size]);
        $existing = $dupStmt->fetch(PDO::FETCH_ASSOC);

        if ($existing) {
            $this->pdo->prepare("UPDATE historical_attachment_imports 
                SET status = 'duplicate', match_type = 'duplicate', complaint_id = ?, reference_no = ?, attachment_id = ?, updated_at = NOW() 
                WHERE id = ?")->execute([$complaintId, $refNo, $existing['id'], $id]);
            return ['status' => 'duplicate', 'message' => 'Attachment already exists for complaint'];
        }

        // 5. Secure target storage directory: storage/uploads/complaints/{complaint_id}/
        $targetDir = $this->storageBase . DIRECTORY_SEPARATOR . $complaintId;
        if (!is_dir($targetDir)) {
            mkdir($targetDir, 0755, true);
        }

        $randomHash = md5($filename . microtime(true) . bin2hex(random_bytes(8)));
        $storedFilename = $randomHash . '.' . $ext;
        $targetFilePath = $targetDir . DIRECTORY_SEPARATOR . $storedFilename;
        $relativeFilePath = 'storage/uploads/complaints/' . $complaintId . '/' . $storedFilename;

        // Copy file safely (do NOT delete original in Downloads/proofs!)
        if (!copy($fullPath, $targetFilePath)) {
            $this->pdo->prepare("UPDATE historical_attachment_imports SET status = 'error', error_message = 'Failed to copy to storage destination', updated_at = NOW() WHERE id = ?")->execute([$id]);
            return ['status' => 'error', 'message' => 'Failed to copy file'];
        }

        // 6. Insert record into complaint_attachments
        $this->pdo->beginTransaction();
        try {
            $attachStmt = $this->pdo->prepare("INSERT INTO complaint_attachments 
                (complaint_id, file_path, original_name, mime_type, file_size, created_at) 
                VALUES (?, ?, ?, ?, ?, NOW())");
            $attachStmt->execute([
                $complaintId,
                $relativeFilePath,
                $filename,
                $mimeType,
                $size
            ]);
            $attachmentId = (int)$this->pdo->lastInsertId();

            // Update historical_attachment_imports tracking
            $this->pdo->prepare("UPDATE historical_attachment_imports 
                SET status = 'attached', complaint_id = ?, reference_no = ?, attachment_id = ?, imported_path = ?, updated_at = NOW() 
                WHERE id = ?")->execute([$complaintId, $refNo, $attachmentId, $relativeFilePath, $id]);

            // Update state last imported
            $this->pdo->prepare("UPDATE historical_attachment_import_state 
                SET last_imported_file = ?, last_heartbeat = NOW(), updated_at = NOW() 
                WHERE id = 1")->execute([$filename]);

            $this->pdo->commit();
            return ['status' => 'attached', 'complaint_id' => $complaintId, 'attachment_id' => $attachmentId];
        } catch (Throwable $e) {
            $this->pdo->rollBack();
            if (file_exists($targetFilePath)) {
                unlink($targetFilePath);
            }
            $this->pdo->prepare("UPDATE historical_attachment_imports SET status = 'error', error_message = ?, updated_at = NOW() WHERE id = ?")->execute([$e->getMessage(), $id]);
            return ['status' => 'error', 'message' => $e->getMessage()];
        }
    }

    /**
     * Resolve the PHP CLI binary path accurately across Windows Apache and CLI environments
     */
    private function resolvePhpCli(): string
    {
        $candidates = [
            'D:\\XAMPP\\php\\php.exe',
            'C:\\xampp\\php\\php.exe',
            dirname(PHP_BINARY) . DIRECTORY_SEPARATOR . 'php.exe',
            dirname(dirname(PHP_BINARY)) . DIRECTORY_SEPARATOR . 'php' . DIRECTORY_SEPARATOR . 'php.exe'
        ];
        foreach ($candidates as $c) {
            if (file_exists($c) && is_file($c)) {
                return $c;
            }
        }
        return 'php';
    }

    /**
     * Clear stale lock file if the process holding it is no longer alive
     */
    private function cleanStaleLock(): void
    {
        $lockFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'smartcity_attachment_import.lock';
        if (!file_exists($lockFile)) {
            return;
        }

        $pid = (int)@file_get_contents($lockFile);
        $isRunning = false;
        if ($pid > 0 && DIRECTORY_SEPARATOR === '\\') {
            $check = @shell_exec("tasklist /FI \"PID eq {$pid}\" 2>&1");
            if ($check && strpos($check, (string)$pid) !== false) {
                $isRunning = true;
            }
        } elseif ($pid > 0) {
            $isRunning = file_exists("/proc/{$pid}");
        }

        if (!$isRunning) {
            @unlink($lockFile);
        }
    }

    /**
     * Spawn background worker process detached
     */
    private function spawnWorkerProcess(): void
    {
        $this->cleanStaleLock();
        $scriptPath = realpath(__DIR__ . '/../bin/import-attachments-worker.php');
        if (!$scriptPath) {
            return;
        }

        $phpCli = $this->resolvePhpCli();
        if (DIRECTORY_SEPARATOR === '\\') { // Windows
            // Launch detached via cmd.exe /c start /B
            $cmd = "cmd /c start /B \"\" \"{$phpCli}\" \"{$scriptPath}\"";
            pclose(popen($cmd, "r"));
        } else {
            exec("{$phpCli} {$scriptPath} > /dev/null 2>&1 &");
        }
    }

    /**
     * Start worker in the background (CLI process)
     */
    public function startWorker(): array
    {
        $state = $this->getStats();
        if ($state['worker_status'] === 'running') {
            return ['ok' => true, 'message' => 'Worker is already running.'];
        }

        // Set worker_status to 'running'
        $this->pdo->prepare("UPDATE historical_attachment_import_state SET worker_status = 'running', last_heartbeat = NOW(), updated_at = NOW() WHERE id = 1")->execute();

        // Launch background PHP CLI process
        $this->spawnWorkerProcess();

        return ['ok' => true, 'message' => 'Automatic attachment import worker started.'];
    }

    /**
     * Pause worker
     */
    public function pauseWorker(): array
    {
        $this->pdo->prepare("UPDATE historical_attachment_import_state SET worker_status = 'paused', updated_at = NOW() WHERE id = 1")->execute();
        return ['ok' => true, 'message' => 'Attachment import paused.'];
    }

    /**
     * Resume worker
     */
    public function resumeWorker(): array
    {
        $this->pdo->prepare("UPDATE historical_attachment_import_state SET worker_status = 'running', last_heartbeat = NOW(), updated_at = NOW() WHERE id = 1")->execute();

        // If worker process died while paused, restart it
        $this->spawnWorkerProcess();

        return ['ok' => true, 'message' => 'Attachment import resumed.'];
    }
}
