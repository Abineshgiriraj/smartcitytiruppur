<?php
declare(strict_types=1);

/**
 * Reusable service for on-demand retrieval, indexing, optional local caching,
 * and authorization-safe streaming of historical ICTS complaint attachments.
 */
final class RemoteAttachmentService
{
    private PDO $pdo;
    private array $config;
    private ?bool $reachableMemo = null;

    private const PREFIX_ORDER = [
        'one'    => 1,
        'two'    => 2,
        'third'  => 3,
        'fouth'  => 4,
        'fourth' => 4,
    ];

    public function __construct(?PDO $pdo = null, ?array $config = null)
    {
        $this->pdo = $pdo ?? db();
        $baseConfig = require __DIR__ . '/../config/remote_attachments.php';
        $this->config = $config ? array_replace($baseConfig, $config) : $baseConfig;

        // Optional runtime path override from system_settings (non-credential path only)
        if ($config === null) {
            try {
                $dbPath = setting('remote_attachments_path', '');
                if ($dbPath !== '') {
                    $this->config['share_path'] = $dbPath;
                }
                $dbEnabled = setting('remote_attachments_enabled', '');
                if ($dbEnabled !== '') {
                    $this->config['enabled'] = in_array(strtolower($dbEnabled), ['1', 'true', 'yes', 'on'], true);
                }
            } catch (Throwable) {
                // Keep file config if system_settings is unavailable
            }
        }
    }

    public function isEnabled(): bool
    {
        return !empty($this->config['enabled']) && trim((string)($this->config['share_path'] ?? '')) !== '';
    }

    public function getSharePath(): string
    {
        return rtrim((string)($this->config['share_path'] ?? ''), "\\/");
    }

    public function getCacheDir(): string
    {
        return rtrim((string)($this->config['cache_dir'] ?? ''), "\\/");
    }

    /**
     * Validate a historical filename strictly against verified ICTS naming rules:
     *   <prefix><exact_numeric_reference>.<allowed_ext>
     * Explicitly rejects _closed_ (which uses ComplaintID), path separators, traversal, or unnumbered files.
     */
    public function parseVerifiedFilename(string $filename): ?array
    {
        if ($filename === '' || strlen($filename) > 255) {
            return null;
        }
        // Reject any path separators, traversal, or control characters
        if (preg_match('/[\/\\\\\x00-\x1f\x7f]/', $filename) || str_contains($filename, '..')) {
            return null;
        }
        if (!preg_match('/^(one|two|third|fouth|fourth)([0-9]+)\.([a-z0-9]+)$/i', $filename, $m)) {
            return null;
        }

        $prefix = $m[1];
        $prefixLower = strtolower($prefix);
        $referenceNo = $m[2];
        $ext = strtolower($m[3]);

        $allowed = $this->config['allowed_extensions'] ?? [];
        if (!isset($allowed[$ext])) {
            return null;
        }

        return [
            'filename'     => $filename,
            'prefix'       => $prefix,
            'prefix_order' => self::PREFIX_ORDER[$prefixLower] ?? 99,
            'reference_no' => $referenceNo,
            'ext'          => $ext,
            'mime_type'    => $allowed[$ext],
        ];
    }

    /**
     * Ensure remote_attachment_index table exists (idempotent).
     */
    public function ensureIndexTable(): void
    {
        static $checked = false;
        if ($checked) {
            return;
        }
        $this->pdo->exec("
            CREATE TABLE IF NOT EXISTS remote_attachment_index (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                reference_no VARCHAR(64) NOT NULL,
                prefix VARCHAR(20) NOT NULL,
                prefix_order TINYINT UNSIGNED NOT NULL DEFAULT 99,
                filename VARCHAR(255) NOT NULL,
                file_ext VARCHAR(16) NOT NULL,
                mime_type VARCHAR(120) NOT NULL,
                file_size INT UNSIGNED NULL DEFAULT NULL,
                indexed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uq_remote_filename (filename),
                KEY idx_remote_ref_order (reference_no, prefix_order, filename)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
        $checked = true;
    }

    /**
     * Check whether the remote host/share is quickly reachable without triggering long Windows SMB hangs.
     */
    public function isRemoteReachable(): bool
    {
        if (!$this->isEnabled()) {
            return false;
        }
        if ($this->reachableMemo !== null) {
            return $this->reachableMemo;
        }

        $sharePath = $this->getSharePath();

        // Check UNC host reachability via fast TCP port 445 probe before any SMB filesystem call
        if (preg_match('/^\\\\\\\\([^\\\\]+)\\\\/', $sharePath, $m)) {
            $host = $m[1];
            $cooldownFile = $this->getCooldownFile($host);
            $cooldown = max(5, (int)($this->config['unavailable_cooldown'] ?? 60));

            if (is_file($cooldownFile) && (time() - (int)filemtime($cooldownFile)) < $cooldown) {
                $this->reachableMemo = false;
                return false;
            }

            $timeout = max(0.1, (float)($this->config['connect_timeout'] ?? 0.5));
            $errno = 0;
            $errstr = '';
            $fp = @fsockopen($host, 445, $errno, $errstr, $timeout);
            if (!$fp) {
                @file_put_contents($cooldownFile, date('c') . ' ' . $errstr);
                $this->reachableMemo = false;
                return false;
            }
            fclose($fp);
            if (is_file($cooldownFile)) {
                @unlink($cooldownFile);
            }
        }

        $ok = @is_dir($sharePath) && @is_readable($sharePath);
        if (!$ok && preg_match('/^\\\\\\\\([^\\\\]+)\\\\/', $sharePath, $m)) {
            @file_put_contents($this->getCooldownFile($m[1]), date('c') . ' share unreadable');
        }
        $this->reachableMemo = $ok;
        return $ok;
    }

    private function getCooldownFile(string $host): string
    {
        $safeKey = md5($this->getSharePath() . '|' . $host);
        return rtrim(sys_get_temp_dir(), "\\/") . DIRECTORY_SEPARATOR . 'sc_remote_att_down_' . $safeKey . '.flag';
    }

    /**
     * Confirm that a complaint corresponds to an original ICTS record in raw_complaints
     * matching both ComplaintID and ComplaintReferenceNo (prevents matching post-fork local test IDs).
     */
    public function isVerifiedOriginalIctsComplaint(array $complaint): bool
    {
        $complaintId = (int)($complaint['id'] ?? 0);
        $referenceNo = trim((string)($complaint['reference_no'] ?? ''));

        if ($complaintId <= 0 || !preg_match('/^[0-9]+$/', $referenceNo)) {
            return false;
        }

        try {
            $stmt = $this->pdo->prepare(
                'SELECT 1 FROM raw_complaints WHERE ComplaintID = ? AND ComplaintReferenceNo = ? LIMIT 1'
            );
            $stmt->execute([$complaintId, $referenceNo]);
            return $stmt->fetchColumn() !== false;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Sync filename index from remote share in a single fast opendir/readdir pass (no file contents copied).
     * Only verified <prefix><ref>.<ext> filenames are indexed.
     */
    public function syncIndex(): array
    {
        $this->ensureIndexTable();
        if (!$this->isRemoteReachable()) {
            return ['ok' => false, 'indexed' => 0, 'message' => 'Remote share is unavailable.'];
        }

        $sharePath = $this->getSharePath();
        $dh = @opendir($sharePath);
        if (!$dh) {
            return ['ok' => false, 'indexed' => 0, 'message' => 'Unable to open remote proofs directory.'];
        }

        $entries = [];
        while (($f = readdir($dh)) !== false) {
            if ($f === '.' || $f === '..') {
                continue;
            }
            $parsed = $this->parseVerifiedFilename($f);
            if ($parsed !== null) {
                $entries[$f] = $parsed;
            }
        }
        closedir($dh);

        $existing = $this->pdo->query('SELECT filename FROM remote_attachment_index')->fetchAll(PDO::FETCH_COLUMN);
        $existingSet = array_flip($existing);

        $toInsert = [];
        foreach ($entries as $fname => $meta) {
            if (!isset($existingSet[$fname])) {
                $toInsert[] = $meta;
            }
        }

        // Remove stale entries no longer present on the remote share
        $toDelete = [];
        foreach ($existing as $fname) {
            if (!isset($entries[$fname])) {
                $toDelete[] = $fname;
            }
        }

        if ($toInsert) {
            $sqlPrefix = 'INSERT IGNORE INTO remote_attachment_index (reference_no, prefix, prefix_order, filename, file_ext, mime_type, indexed_at) VALUES ';
            foreach (array_chunk($toInsert, 500) as $chunk) {
                $placeholders = [];
                $params = [];
                foreach ($chunk as $item) {
                    $placeholders[] = '(?, ?, ?, ?, ?, ?, NOW())';
                    $params[] = $item['reference_no'];
                    $params[] = $item['prefix'];
                    $params[] = $item['prefix_order'];
                    $params[] = $item['filename'];
                    $params[] = $item['ext'];
                    $params[] = $item['mime_type'];
                }
                $this->pdo->prepare($sqlPrefix . implode(',', $placeholders))->execute($params);
            }
        }

        if ($toDelete) {
            foreach (array_chunk($toDelete, 250) as $chunk) {
                $placeholders = implode(',', array_fill(0, count($chunk), '?'));
                $this->pdo->prepare("DELETE FROM remote_attachment_index WHERE filename IN ({$placeholders})")->execute($chunk);
            }
        }

        $this->recordLastSyncTimestamp();

        return [
            'ok' => true,
            'total_valid' => count($entries),
            'inserted' => count($toInsert),
            'removed' => count($toDelete),
        ];
    }

    private function getLastSyncFile(): string
    {
        $safeKey = md5($this->getSharePath());
        return rtrim(sys_get_temp_dir(), "\\/") . DIRECTORY_SEPARATOR . 'sc_remote_att_sync_' . $safeKey . '.ts';
    }

    private function recordLastSyncTimestamp(): void
    {
        @file_put_contents($this->getLastSyncFile(), (string)time(), LOCK_EX);
    }

    /**
     * Check whether the index has already been populated and is within TTL.
     */
    private function ensureIndexReady(): bool
    {
        $this->ensureIndexTable();
        $cnt = (int)$this->pdo->query('SELECT COUNT(*) FROM remote_attachment_index')->fetchColumn();
        $syncFile = $this->getLastSyncFile();
        $lastSyncTs = is_file($syncFile) ? (int)@file_get_contents($syncFile) : 0;
        if ($lastSyncTs <= 0 && $cnt > 0) {
            $maxIndexed = $this->pdo->query('SELECT MAX(indexed_at) FROM remote_attachment_index')->fetchColumn();
            $lastSyncTs = $maxIndexed ? (int)strtotime((string)$maxIndexed) : 0;
        }
        $ttl = max(60, (int)($this->config['index_ttl'] ?? 3600));

        if ($cnt === 0 || (time() - $lastSyncTs) > $ttl) {
            if ($this->isRemoteReachable()) {
                $res = $this->syncIndex();
                return !empty($res['ok']);
            }
        }
        return $cnt > 0;
    }

    /**
     * Probe exact verified filenames for a single reference when not found in index.
     */
    private function probeExactReferenceFiles(string $referenceNo): array
    {
        if (!$this->isRemoteReachable()) {
            return [];
        }

        $sharePath = $this->getSharePath();
        $prefixes = $this->config['prefixes'] ?? ['one', 'two', 'third', 'Fouth'];
        // Common historical extensions first
        $exts = ['jpg', 'png', 'jpeg', 'pdf', 'docx'];
        $found = [];

        foreach ($prefixes as $prefix) {
            foreach ($exts as $ext) {
                $candidate = $prefix . $referenceNo . '.' . $ext;
                $fullPath = $sharePath . DIRECTORY_SEPARATOR . $candidate;
                if (@is_file($fullPath)) {
                    $size = @filesize($fullPath);
                    if ($size !== false && $size > 0) {
                        $parsed = $this->parseVerifiedFilename($candidate);
                        if ($parsed !== null) {
                            $parsed['file_size'] = (int)$size;
                            $found[strtolower($candidate)] = $parsed;
                        }
                    }
                }
            }
        }

        return array_values($found);
    }

    /**
     * Retrieve verified remote attachments for a complaint, deduplicated against local attachments.
     *
     * @param array $complaint         Must include 'id' and 'reference_no'
     * @param array $localAttachments  Existing rows from complaint_attachments
     * @return array                   Normalized attachment entries ready to merge into UI
     */
    public function getAttachmentsForComplaint(array $complaint, array $localAttachments = []): array
    {
        if (!$this->isEnabled() || !$this->isVerifiedOriginalIctsComplaint($complaint)) {
            return [];
        }

        $complaintId = (int)$complaint['id'];
        $referenceNo = trim((string)$complaint['reference_no']);

        // Build lowercase filename set of already-present local attachments to avoid duplicates
        $localNames = [];
        foreach ($localAttachments as $local) {
            $name = strtolower(trim((string)($local['original_name'] ?? '')));
            if ($name !== '') {
                $localNames[$name] = true;
            }
        }

        $indexReady = $this->ensureIndexReady();
        $rows = [];

        if ($indexReady) {
            $stmt = $this->pdo->prepare(
                'SELECT id, reference_no, prefix, prefix_order, filename, file_ext, mime_type, file_size
                 FROM remote_attachment_index
                 WHERE reference_no = ?
                 ORDER BY prefix_order ASC, filename ASC'
            );
            $stmt->execute([$referenceNo]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } elseif ($this->isRemoteReachable()) {
            // Index unavailable/empty -> probe only exact candidate filenames for this reference
            $rows = $this->probeExactReferenceFiles($referenceNo);
        }

        if (!$rows) {
            return [];
        }

        $remoteReachable = null;
        $result = [];
        $seenNames = [];

        foreach ($rows as $row) {
            $filename = (string)$row['filename'];
            $lowerName = strtolower($filename);

            if (isset($localNames[$lowerName]) || isset($seenNames[$lowerName])) {
                continue;
            }
            $seenNames[$lowerName] = true;

            $cachedPath = $this->getCacheFilePath($complaintId, $filename);
            $hasCached = is_file($cachedPath) && filesize($cachedPath) > 0;

            $fileSize = isset($row['file_size']) && $row['file_size'] !== null ? (int)$row['file_size'] : null;
            if ($hasCached && ($fileSize === null || $fileSize <= 0)) {
                $fileSize = (int)filesize($cachedPath);
            }

            if (!$hasCached) {
                if ($remoteReachable === null) {
                    $remoteReachable = $this->isRemoteReachable();
                }
                if (!$remoteReachable) {
                    // Remote server offline and this file isn't cached yet: skip cleanly without broken img or delay
                    continue;
                }
                $remoteFile = $this->resolveSafeRemoteFile($filename);
                if (!$remoteFile || !@is_file($remoteFile)) {
                    continue;
                }
                $actualSize = @filesize($remoteFile);
                if ($actualSize === false || $actualSize <= 0) {
                    continue;
                }
                if ($fileSize === null || $fileSize !== (int)$actualSize) {
                    $fileSize = (int)$actualSize;
                    if (!empty($row['id'])) {
                        $this->pdo->prepare('UPDATE remote_attachment_index SET file_size = ? WHERE id = ?')
                            ->execute([$fileSize, (int)$row['id']]);
                    }
                }
            }

            $result[] = [
                'id'           => 0,
                'complaint_id' => $complaintId,
                'reference_no' => $referenceNo,
                'file_path'    => '',
                'original_name'=> $filename,
                'mime_type'    => (string)$row['mime_type'],
                'file_size'    => $fileSize ?? 0,
                'is_remote'    => true,
                'is_cached'    => $hasCached,
            ];
        }

        return $result;
    }

    /**
     * Merge local and remote attachments without duplicates.
     */
    public function getCombinedAttachments(array $complaint, array $localAttachments): array
    {
        $remote = $this->getAttachmentsForComplaint($complaint, $localAttachments);
        if (!$remote) {
            return $localAttachments;
        }
        return array_merge($localAttachments, $remote);
    }

    /**
     * Securely resolve cache path inside storage/cache/remote_attachments/{complaintId}/{filename}.
     */
    public function getCacheFilePath(int $complaintId, string $filename): string
    {
        $safeName = basename($filename);
        return $this->getCacheDir() . DIRECTORY_SEPARATOR . $complaintId . DIRECTORY_SEPARATOR . $safeName;
    }

    /**
     * Strictly resolve a remote file path inside share_path without traversal or escape.
     */
    public function resolveSafeRemoteFile(string $filename): ?string
    {
        if (!$this->isEnabled()) {
            return null;
        }
        $parsed = $this->parseVerifiedFilename($filename);
        if ($parsed === null) {
            return null;
        }
        $sharePath = $this->getSharePath();
        $candidate = $sharePath . DIRECTORY_SEPARATOR . $parsed['filename'];

        $realRoot = @realpath($sharePath);
        $realFile = @realpath($candidate);
        if (!$realRoot || !$realFile) {
            return null;
        }
        $normRoot = rtrim($realRoot, "\\/") . DIRECTORY_SEPARATOR;
        if (!str_starts_with(strtolower($realFile), strtolower($normRoot))) {
            return null;
        }
        return $realFile;
    }

    /**
     * Resolve and prepare a verified remote file for authorized download/inline viewing.
     * Validates:
     *   - Complaint is an original ICTS complaint
     *   - Filename strictly parses as <prefix><exact_reference_no>.<allowed_ext>
     *   - Serves from local cache if present, or streams/caches on-demand from remote share
     *
     * @return array|null ['path' => string, 'mime_type' => string, 'original_name' => string, 'file_size' => int]
     */
    public function resolveForServing(array $complaint, string $requestedFilename): ?array
    {
        if (!$this->isEnabled() || !$this->isVerifiedOriginalIctsComplaint($complaint)) {
            return null;
        }

        $parsed = $this->parseVerifiedFilename($requestedFilename);
        if ($parsed === null) {
            return null;
        }

        $referenceNo = trim((string)($complaint['reference_no'] ?? ''));
        if ($parsed['reference_no'] !== $referenceNo) {
            // Strict guard against accessing another complaint's attachment
            return null;
        }

        $complaintId = (int)$complaint['id'];
        $cacheEnabled = !empty($this->config['cache_enabled']);
        $cachePath = $this->getCacheFilePath($complaintId, $parsed['filename']);

        // 1. Check local cache first (fast, works even if remote server goes offline)
        if ($cacheEnabled && is_file($cachePath) && filesize($cachePath) > 0) {
            $realCacheRoot = @realpath($this->getCacheDir());
            $realCacheFile = @realpath($cachePath);
            if ($realCacheRoot && $realCacheFile && str_starts_with(strtolower($realCacheFile), strtolower(rtrim($realCacheRoot, "\\/") . DIRECTORY_SEPARATOR))) {
                return [
                    'path'          => $realCacheFile,
                    'mime_type'     => $parsed['mime_type'],
                    'original_name' => $parsed['filename'],
                    'file_size'     => (int)filesize($realCacheFile),
                ];
            }
        }

        // 2. Otherwise verify remote availability and resolve file from share
        if (!$this->isRemoteReachable()) {
            return null;
        }

        $remoteFile = $this->resolveSafeRemoteFile($parsed['filename']);
        if (!$remoteFile || !is_file($remoteFile)) {
            return null;
        }

        $size = @filesize($remoteFile);
        if ($size === false || $size <= 0) {
            return null;
        }

        // Validate image integrity for image types
        if (str_starts_with($parsed['mime_type'], 'image/')) {
            $imgInfo = @getimagesize($remoteFile);
            if ($imgInfo === false) {
                return null;
            }
        }

        // 3. On-demand cache write (single file only) if caching enabled
        if ($cacheEnabled) {
            $cacheRoot = $this->getCacheDir();
            if (!is_dir($cacheRoot)) {
                @mkdir($cacheRoot, 0750, true);
            }
            $htaccess = $cacheRoot . DIRECTORY_SEPARATOR . '.htaccess';
            if (!is_file($htaccess)) {
                @file_put_contents($htaccess, "Require all denied\n", LOCK_EX);
            }

            $complaintCacheDir = $cacheRoot . DIRECTORY_SEPARATOR . $complaintId;
            if (!is_dir($complaintCacheDir)) {
                @mkdir($complaintCacheDir, 0750, true);
            }

            $tmpTarget = $cachePath . '.tmp.' . bin2hex(random_bytes(4));
            if (@copy($remoteFile, $tmpTarget)) {
                if (@rename($tmpTarget, $cachePath) && is_file($cachePath)) {
                    return [
                        'path'          => $cachePath,
                        'mime_type'     => $parsed['mime_type'],
                        'original_name' => $parsed['filename'],
                        'file_size'     => (int)filesize($cachePath),
                    ];
                }
                @unlink($tmpTarget);
            }
        }

        // Fallback: stream directly from remote share if cache disabled or non-writable
        return [
            'path'          => $remoteFile,
            'mime_type'     => $parsed['mime_type'],
            'original_name' => $parsed['filename'],
            'file_size'     => (int)$size,
        ];
    }
}

/**
 * Shared secure file streaming helper for authorized local and remote attachments.
 */
function complaint_attachment_stream_file(string $path, string $mimeType, string $originalName, bool $inlineRequested = false): never
{
    $disposition = ($inlineRequested && str_starts_with($mimeType, 'image/')) ? 'inline' : 'attachment';

    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store');
    header('Content-Type: ' . $mimeType);
    header('Content-Length: ' . (string)filesize($path));
    $safeName = preg_replace('/[^a-zA-Z0-9._-]/', '_', basename($originalName));
    header('Content-Disposition: ' . $disposition . '; filename="' . $safeName . '"; filename*=UTF-8\'\'' . rawurlencode($originalName));
    readfile($path);
    exit;
}
