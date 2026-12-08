<?php
declare(strict_types=1);

/**
 * Reusable service for on-demand retrieval, indexing, optional local caching,
 * and authorization-safe streaming of historical ICTS complaint & closure attachments.
 */
final class RemoteAttachmentService
{
    private PDO $pdo;
    private array $config;
    private ?bool $reachableMemo = null;

    private const PREFIX_ORDER = [
        'one'         => 1,
        'two'         => 2,
        'third'       => 3,
        'fouth'       => 4,
        'fourth'      => 4,
        'one_closed_' => 1,
        'two_closed_' => 2,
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
     *   1) Citizen/complaint files: <one|two|third|Fouth|fourth><exact_reference_no>.<ext>
     *   2) Closure files:           <one|two>_closed_[ ]<exact_ComplaintID>.<ext>
     * Rejects path separators, traversal, null bytes, unnumbered files, or unknown prefixes.
     */
    public function parseVerifiedFilename(string $filename): ?array
    {
        if ($filename === '' || strlen($filename) > 255) {
            return null;
        }
        if (preg_match('/[\/\\\\\x00-\x1f\x7f]/', $filename) || str_contains($filename, '..')) {
            return null;
        }

        $allowed = $this->config['allowed_extensions'] ?? [];

        if (preg_match('/^(one|two)_closed_\s*([0-9]+)\.([a-z0-9]+)$/i', $filename, $m)) {
            $ext = strtolower($m[3]);
            if (!isset($allowed[$ext])) {
                return null;
            }
            $prefixKey = strtolower($m[1]) . '_closed_';
            $complaintId = (int)$m[2];
            if ($complaintId <= 0) {
                return null;
            }
            return [
                'filename'            => $filename,
                'attachment_kind'     => 'closure',
                'prefix'              => $prefixKey,
                'prefix_order'        => self::PREFIX_ORDER[$prefixKey] ?? 99,
                'reference_no'        => null,
                'source_complaint_id' => $complaintId,
                'ext'                 => $ext,
                'mime_type'           => $allowed[$ext],
            ];
        }

        if (preg_match('/^(one|two|third|fouth|fourth)([0-9]+)\.([a-z0-9]+)$/i', $filename, $m)) {
            $ext = strtolower($m[3]);
            if (!isset($allowed[$ext])) {
                return null;
            }
            $prefix = $m[1];
            $prefixLower = strtolower($prefix);
            return [
                'filename'            => $filename,
                'attachment_kind'     => 'citizen',
                'prefix'              => $prefix,
                'prefix_order'        => self::PREFIX_ORDER[$prefixLower] ?? 99,
                'reference_no'        => $m[2],
                'source_complaint_id' => null,
                'ext'                 => $ext,
                'mime_type'           => $allowed[$ext],
            ];
        }

        return null;
    }

    /**
     * Ensure remote_attachment_index table exists and has v2 closure columns (idempotent).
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
                attachment_kind VARCHAR(20) NOT NULL DEFAULT 'citizen',
                source_complaint_id BIGINT UNSIGNED NULL DEFAULT NULL,
                prefix VARCHAR(20) NOT NULL,
                prefix_order TINYINT UNSIGNED NOT NULL DEFAULT 99,
                filename VARCHAR(255) NOT NULL,
                file_ext VARCHAR(16) NOT NULL,
                mime_type VARCHAR(120) NOT NULL,
                file_size INT UNSIGNED NULL DEFAULT NULL,
                indexed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uq_remote_filename (filename),
                KEY idx_remote_ref_order (reference_no, prefix_order, filename),
                KEY idx_remote_kind_cid (attachment_kind, source_complaint_id, prefix_order, filename)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        // Upgrade existing v1 index table seamlessly if needed
        $cols = $this->pdo->query("SHOW COLUMNS FROM remote_attachment_index")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('attachment_kind', $cols, true)) {
            $this->pdo->exec("ALTER TABLE remote_attachment_index ADD COLUMN attachment_kind VARCHAR(20) NOT NULL DEFAULT 'citizen' AFTER reference_no");
        }
        if (!in_array('source_complaint_id', $cols, true)) {
            $this->pdo->exec("ALTER TABLE remote_attachment_index ADD COLUMN source_complaint_id BIGINT UNSIGNED NULL DEFAULT NULL AFTER attachment_kind");
            $this->pdo->exec("ALTER TABLE remote_attachment_index ADD KEY idx_remote_kind_cid (attachment_kind, source_complaint_id, prefix_order, filename)");
        }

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
     * Indexes both citizen reference files and raw_complaints-verified closure files.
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

        // Load verified ComplaintID -> ComplaintReferenceNo map for resolving closure attachments
        $rawIdToRef = [];
        $rawStmt = $this->pdo->query(
            'SELECT ComplaintID, ComplaintReferenceNo FROM raw_complaints WHERE ComplaintReferenceNo IS NOT NULL AND ComplaintReferenceNo <> ""'
        );
        while ($row = $rawStmt->fetch(PDO::FETCH_ASSOC)) {
            $rawIdToRef[(int)$row['ComplaintID']] = (string)$row['ComplaintReferenceNo'];
        }

        $entries = [];
        $skippedUnmatchedClosure = 0;

        while (($f = readdir($dh)) !== false) {
            if ($f === '.' || $f === '..') {
                continue;
            }
            $parsed = $this->parseVerifiedFilename($f);
            if ($parsed === null) {
                continue;
            }

            if ($parsed['attachment_kind'] === 'closure') {
                $cid = (int)$parsed['source_complaint_id'];
                if (!isset($rawIdToRef[$cid])) {
                    // Never attach closure files whose ComplaintID does not exist in raw_complaints
                    $skippedUnmatchedClosure++;
                    continue;
                }
                $parsed['reference_no'] = $rawIdToRef[$cid];
            }

            $entries[$f] = $parsed;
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

        // A scan cannot prove that a file was intentionally deleted. Preserve old index rows.
        $notSeen = count(array_diff($existing, array_keys($entries)));

        if ($toInsert) {
            $sqlPrefix = 'INSERT IGNORE INTO remote_attachment_index (reference_no, attachment_kind, source_complaint_id, prefix, prefix_order, filename, file_ext, mime_type, indexed_at) VALUES ';
            foreach (array_chunk($toInsert, 500) as $chunk) {
                $placeholders = [];
                $params = [];
                foreach ($chunk as $item) {
                    $placeholders[] = '(?, ?, ?, ?, ?, ?, ?, ?, NOW())';
                    $params[] = $item['reference_no'];
                    $params[] = $item['attachment_kind'];
                    $params[] = $item['source_complaint_id'];
                    $params[] = $item['prefix'];
                    $params[] = $item['prefix_order'];
                    $params[] = $item['filename'];
                    $params[] = $item['ext'];
                    $params[] = $item['mime_type'];
                }
                $this->pdo->prepare($sqlPrefix . implode(',', $placeholders))->execute($params);
            }
        }

        // Never delete index entries or originals during synchronization.

        $this->recordLastSyncTimestamp();

        return [
            'ok'                        => true,
            'total_valid'               => count($entries),
            'inserted'                  => count($toInsert),
            'removed'                   => 0,
            'previously_indexed_not_seen' => $notSeen,
            'skipped_unmatched_closure' => $skippedUnmatchedClosure,
        ];
    }

    private function getLastSyncFile(): string
    {
        $safeKey = md5('v2|' . $this->getSharePath());
        return rtrim(sys_get_temp_dir(), "\\/") . DIRECTORY_SEPARATOR . 'sc_remote_att_sync_' . $safeKey . '.ts';
    }

    private function recordLastSyncTimestamp(): void
    {
        @file_put_contents($this->getLastSyncFile(), (string)time(), LOCK_EX);
    }

    /**
     * Check whether the index has already been populated (v2) and is within TTL.
     */
    private function ensureIndexReady(): bool
    {
        $this->ensureIndexTable();
        $cnt = (int)$this->pdo->query('SELECT COUNT(*) FROM remote_attachment_index')->fetchColumn();
        $syncFile = $this->getLastSyncFile();
        $lastSyncTs = is_file($syncFile) ? (int)@file_get_contents($syncFile) : 0;
        $ttl = max(60, (int)($this->config['index_ttl'] ?? 3600));

        if ($cnt === 0 || $lastSyncTs <= 0 || (time() - $lastSyncTs) > $ttl) {
            if ($this->isRemoteReachable()) {
                $res = $this->syncIndex();
                return !empty($res['ok']) || $cnt > 0;
            }
        }
        return $cnt > 0;
    }

    /**
     * Probe exact verified citizen reference filenames when index is empty.
     */
    private function probeExactReferenceFiles(string $referenceNo): array
    {
        if (!$this->isRemoteReachable()) {
            return [];
        }

        $sharePath = $this->getSharePath();
        $prefixes = $this->config['prefixes'] ?? ['one', 'two', 'third', 'Fouth'];
        $exts = array_keys($this->config['allowed_extensions'] ?? []);
        $found = [];

        foreach ($prefixes as $prefix) {
            foreach ($exts as $ext) {
                $candidate = $prefix . $referenceNo . '.' . $ext;
                $fullPath = $sharePath . DIRECTORY_SEPARATOR . $candidate;
                if (@is_file($fullPath)) {
                    $size = @filesize($fullPath);
                    if ($size !== false && $size > 0) {
                        $parsed = $this->parseVerifiedFilename($candidate);
                        if ($parsed !== null && $parsed['attachment_kind'] === 'citizen') {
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
     * Probe exact verified closure filenames using strictly raw_complaints.ComplaintID (never reference_no).
     */
    private function probeExactClosureFiles(int $complaintId): array
    {
        if (!$this->isRemoteReachable() || $complaintId <= 0) {
            return [];
        }

        $sharePath = $this->getSharePath();
        $prefixes = ['one_closed_', 'one_closed_ ', 'two_closed_', 'two_closed_ '];
        $exts = array_keys($this->config['allowed_extensions'] ?? []);
        $found = [];

        foreach ($prefixes as $prefix) {
            foreach ($exts as $ext) {
                $candidate = $prefix . $complaintId . '.' . $ext;
                $fullPath = $sharePath . DIRECTORY_SEPARATOR . $candidate;
                if (@is_file($fullPath)) {
                    $size = @filesize($fullPath);
                    if ($size !== false && $size > 0) {
                        $parsed = $this->parseVerifiedFilename($candidate);
                        if ($parsed !== null && $parsed['attachment_kind'] === 'closure') {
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
     * Hydrate candidate index/probe rows against local cache, deduplicating against existing local rows.
     */
    private function hydrateRemoteRows(
        int $complaintId,
        string $referenceNo,
        array $rows,
        array $localAttachments,
        string $attachmentKind,
        bool $allowDocuments
    ): array {
        if (!$rows) {
            return [];
        }

        $localNames = [];
        foreach ($localAttachments as $local) {
            $name = strtolower(trim((string)($local['original_name'] ?? '')));
            if ($name !== '') {
                $localNames[$name] = true;
            }
        }

        $remoteReachable = null;
        $result = [];
        $seenNames = [];

        foreach ($rows as $row) {
            $filename = (string)$row['filename'];
            $mimeType = (string)$row['mime_type'];
            $isImage = str_starts_with($mimeType, 'image/');

            // Protect confidential closure documents (e.g. notices/phone lists in PDFs) from public views
            if (!$allowDocuments && !$isImage) {
                continue;
            }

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
                'id'              => 0,
                'complaint_id'    => $complaintId,
                'reference_no'    => $referenceNo,
                'file_path'       => '',
                'original_name'   => $filename,
                'mime_type'       => $mimeType,
                'file_size'       => $fileSize ?? 0,
                'is_remote'       => true,
                'is_cached'       => $hasCached,
                'attachment_kind' => $attachmentKind,
                'public'          => $isImage || $attachmentKind === 'citizen',
            ];
        }

        return $result;
    }

    /**
     * Retrieve verified citizen/registration remote attachments matched strictly by original reference_no.
     */
    public function getAttachmentsForComplaint(array $complaint, array $localAttachments = []): array
    {
        if (!$this->isEnabled() || !$this->isVerifiedOriginalIctsComplaint($complaint)) {
            return [];
        }

        $complaintId = (int)$complaint['id'];
        $referenceNo = trim((string)$complaint['reference_no']);

        $indexReady = $this->ensureIndexReady();
        $rows = [];

        if ($indexReady) {
            $stmt = $this->pdo->prepare(
                "SELECT id, reference_no, prefix, prefix_order, filename, file_ext, mime_type, file_size
                 FROM remote_attachment_index
                 WHERE attachment_kind = 'citizen' AND reference_no = ?
                 ORDER BY prefix_order ASC, filename ASC"
            );
            $stmt->execute([$referenceNo]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }
        // A populated index does not imply that this reference has all its files.
        $rows = $this->mergeCachedCandidates($complaintId, $referenceNo, 'citizen', $rows);
        $orders = array_unique(array_column($rows, 'prefix_order'));
        if (count($orders) < 4 && $this->isRemoteReachable()) {
            $rows = array_merge($rows, $this->probeExactReferenceFiles($referenceNo));
        }
        usort($rows, static fn($a,$b) => ((int)$a['prefix_order'] <=> (int)$b['prefix_order']) ?: strcasecmp($a['filename'],$b['filename']));
        return $this->hydrateRemoteRows($complaintId, $referenceNo, $rows, $localAttachments, 'citizen', true);
    }

    /**
     * Retrieve verified closure evidence matched strictly by raw_complaints.ComplaintID.
     * Public audiences receive verified closure photographs only (never confidential PDF notices).
     */
    public function getClosureAttachmentsForComplaint(array $complaint, array $localAttachments = [], bool $isStaff = false): array
    {
        if (!$this->isEnabled() || !$this->isVerifiedOriginalIctsComplaint($complaint)) {
            return [];
        }

        $complaintId = (int)$complaint['id'];
        $referenceNo = trim((string)$complaint['reference_no']);

        $indexReady = $this->ensureIndexReady();
        $rows = [];

        if ($indexReady) {
            $stmt = $this->pdo->prepare(
                "SELECT id, reference_no, prefix, prefix_order, filename, file_ext, mime_type, file_size
                 FROM remote_attachment_index
                 WHERE attachment_kind = 'closure' AND source_complaint_id = ? AND reference_no = ?
                 ORDER BY prefix_order ASC, filename ASC"
            );
            $stmt->execute([$complaintId, $referenceNo]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }
        $rows = $this->mergeCachedCandidates($complaintId, $referenceNo, 'closure', $rows);
        $orders = array_unique(array_column($rows, 'prefix_order'));
        if (count($orders) < 2 && $this->isRemoteReachable()) {
            $rows = array_merge($rows, $this->probeExactClosureFiles($complaintId));
        }
        usort($rows, static fn($a,$b) => ((int)$a['prefix_order'] <=> (int)$b['prefix_order']) ?: strcasecmp($a['filename'],$b['filename']));
        return $this->hydrateRemoteRows($complaintId, $referenceNo, $rows, $localAttachments, 'closure', $isStaff);
    }

    /** Recover verified files already cached even if their index entries are missing. */
    private function mergeCachedCandidates(int $complaintId, string $referenceNo, string $kind, array $rows): array
    {
        if (empty($this->config['cache_enabled'])) return $rows;
        $root = realpath($this->getCacheDir());
        $dir = realpath($this->getCacheDir() . DIRECTORY_SEPARATOR . $complaintId);
        if (!$root || !$dir || !str_starts_with(strtolower($dir), strtolower(rtrim($root,"\\/").DIRECTORY_SEPARATOR))) return $rows;
        foreach (new DirectoryIterator($dir) as $file) {
            if ($file->isDot() || !$file->isFile() || $file->isLink() || $file->getSize() <= 0) continue;
            $p = $this->parseVerifiedFilename($file->getFilename());
            if (!$p || $p['attachment_kind'] !== $kind) continue;
            if ($kind === 'citizen' ? $p['reference_no'] !== $referenceNo : (int)$p['source_complaint_id'] !== $complaintId) continue;
            $p['file_size']=$file->getSize();
            $rows[]=$p;
        }
        return $rows;
    }

    /**
     * Merge local and citizen remote attachments without duplicates.
     */
    public function getCombinedAttachments(array $complaint, array $localAttachments): array
    {
        $remote = $this->getAttachmentsForComplaint($complaint, $localAttachments);
        if (!$remote) {
            return $localAttachments;
        }
        return array_merge($localAttachments, $remote);
    }

    public function getCacheFilePath(int $complaintId, string $filename): string
    {
        $safeName = basename($filename);
        return $this->getCacheDir() . DIRECTORY_SEPARATOR . $complaintId . DIRECTORY_SEPARATOR . $safeName;
    }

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
     * Enforces:
     *   - Citizen files: numeric suffix === complaint.reference_no
     *   - Closure files: numeric suffix === complaint.id (raw_complaints.ComplaintID)
     *   - Public requests cannot retrieve non-image closure documents
     */
    public function resolveForServing(array $complaint, string $requestedFilename, bool $isStaff = false): ?array
    {
        if (!$this->isEnabled() || !$this->isVerifiedOriginalIctsComplaint($complaint)) {
            return null;
        }

        $parsed = $this->parseVerifiedFilename($requestedFilename);
        if ($parsed === null) {
            return null;
        }

        $complaintId = (int)$complaint['id'];
        $referenceNo = trim((string)($complaint['reference_no'] ?? ''));

        if ($parsed['attachment_kind'] === 'closure') {
            if ((int)$parsed['source_complaint_id'] !== $complaintId) {
                return null;
            }
            if (!$isStaff && !str_starts_with($parsed['mime_type'], 'image/')) {
                return null;
            }
        } else {
            if ($parsed['reference_no'] !== $referenceNo) {
                return null;
            }
        }

        $cacheEnabled = !empty($this->config['cache_enabled']);
        $cachePath = $this->getCacheFilePath($complaintId, $parsed['filename']);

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

        if (str_starts_with($parsed['mime_type'], 'image/')) {
            $imgInfo = @getimagesize($remoteFile);
            if ($imgInfo === false) {
                return null;
            }
        }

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
