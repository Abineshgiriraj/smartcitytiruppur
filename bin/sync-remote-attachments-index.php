<?php
declare(strict_types=1);

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/remote-attachments.php';

$service = new RemoteAttachmentService(db());
$t0 = microtime(true);
$res = $service->syncIndex();
$elapsed = round(microtime(true) - $t0, 3);

echo json_encode($res + ['elapsed_seconds' => $elapsed, 'share_path' => $service->getSharePath()], JSON_PRETTY_PRINT) . PHP_EOL;
