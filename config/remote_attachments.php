<?php
declare(strict_types=1);

/**
 * Remote Historical Attachment Configuration.
 *
 * Windows authentication must be configured at the OS level.
 * Never store server usernames or passwords in this file.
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

    return in_array(
        strtolower(trim($val)),
        ['1', 'true', 'yes', 'on'],
        true
    );
};

$envStr = static function (string $name, string $default): string {
    $val = getenv($name);

    return ($val !== false && trim($val) !== '')
        ? trim($val)
        : $default;
};

return array_replace([

    // Enable historical attachment retrieval
    'enabled' => $envBool(
        'REMOTE_ATTACHMENTS_ENABLED',
        true
    ),

    // Use the previously verified hostname and forward-slash path
    'share_path' => $envStr(
        'REMOTE_ATTACHMENTS_PATH',
        '//ICCCSERVER2/proofs'
    ),

    // Enable local attachment caching
    'cache_enabled' => $envBool(
        'REMOTE_ATTACHMENTS_CACHE_ENABLED',
        true
    ),

    'cache_dir' => dirname(__DIR__)
        . DIRECTORY_SEPARATOR . 'storage'
        . DIRECTORY_SEPARATOR . 'cache'
        . DIRECTORY_SEPARATOR . 'remote_attachments',

    // Connection settings
    'connect_timeout' => 0.5,
    'unavailable_cooldown' => 60,
    'index_ttl' => 3600,

    // Citizen attachment filename prefixes
    'prefixes' => [
        'one',
        'two',
        'third',
        'Fouth',
        'fourth',
    ],

    // Officer closure attachment filename prefixes
    'closure_prefixes' => [
        'one_closed_',
        'two_closed_',
    ],

    // Supported attachment formats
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
