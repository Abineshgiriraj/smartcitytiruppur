<?php
declare(strict_types=1);

/**
 * Remote Historical Attachment Configuration.
 *
 * Authentication to remote Windows/SMB shares (e.g., \\192.168.0.7\proofs) must be
 * configured at the OS level using a dedicated read-only Windows account in Windows
 * Credential Manager or the Apache service logon identity.
 * NEVER hardcode Administrator or user passwords in this file.
 *
 * Environment overrides (optional):
 *   REMOTE_ATTACHMENTS_ENABLED       ("1"/"true" or "0"/"false")
 *   REMOTE_ATTACHMENTS_PATH          (e.g. "\\\\192.168.0.7\\proofs" or local path for live server)
 *   REMOTE_ATTACHMENTS_CACHE_ENABLED ("1"/"true" or "0"/"false")
 */

$localOverride = [];
$localOverridePath = __DIR__ . '/remote_attachments.local.php';
if (is_file($localOverridePath)) {
    $loaded = require $localOverridePath;
    if (is_array($loaded)) {
        $localOverride = $loaded;
    }
}

$envBool = static function (string $name, bool $default): bool {
    $val = getenv($name);
    if ($val === false || $val === '') {
        return $default;
    }
    return in_array(strtolower(trim($val)), ['1', 'true', 'yes', 'on'], true);
};

$envStr = static function (string $name, string $default): string {
    $val = getenv($name);
    return ($val !== false && trim($val) !== '') ? trim($val) : $default;
};

return array_replace([
    'enabled' => $envBool('REMOTE_ATTACHMENTS_ENABLED', true),
    // Default local SMB share on ICCCSERVER2 (192.168.0.7); override in production or remote_attachments.local.php
    'share_path' => $envStr('REMOTE_ATTACHMENTS_PATH', '\\\\192.168.0.7\\proofs'),
    'cache_enabled' => $envBool('REMOTE_ATTACHMENTS_CACHE_ENABLED', true),
    'cache_dir' => dirname(__DIR__) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR . 'remote_attachments',
    'connect_timeout' => 0.5,
    'unavailable_cooldown' => 60,
    'index_ttl' => 3600,
    // Verified historical ICTS prefixes corresponding to ComplaintReferenceNo
    'prefixes' => ['one', 'two', 'third', 'Fouth', 'fourth'],
    // Verified historical ICTS closure prefixes corresponding strictly to raw_complaints.ComplaintID
    'closure_prefixes' => ['one_closed_', 'two_closed_'],
    'allowed_extensions' => [
        'jpg'  => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png'  => 'image/png',
        'gif'  => 'image/gif',
        'webp' => 'image/webp',
        'pdf'  => 'application/pdf',
        'doc'  => 'application/msword',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xls'  => 'application/vnd.ms-excel',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    ],
], $localOverride);
