<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/commissioner-bridge.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');

try {
    $cfg = scbridge_config();
    $providedToken = $_SERVER['HTTP_X_BRIDGE_TOKEN'] ?? null;

    if (!scbridge_verify_token($cfg, is_string($providedToken) ? $providedToken : null)) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'Unauthorized bridge request.']);
        exit;
    }

    $action = trim((string) ($_GET['action'] ?? ''));
    $pdo = db();

    if ($action === 'options') {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
            http_response_code(405);
            echo json_encode(['ok' => false, 'error' => 'Method not allowed.']);
            exit;
        }
        echo json_encode(['ok' => true] + scbridge_fetch_options($pdo), JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'resolve-location') {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
            http_response_code(405);
            echo json_encode(['ok' => false, 'error' => 'Method not allowed.']);
            exit;
        }
        $lat = $_GET['lat'] ?? ($_GET['latitude'] ?? null);
        $lng = $_GET['lng'] ?? ($_GET['longitude'] ?? null);
        echo json_encode(scbridge_resolve_location($pdo, $lat, $lng), JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'book') {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            http_response_code(405);
            echo json_encode(['ok' => false, 'error' => 'Method not allowed.']);
            exit;
        }
        $result = scbridge_book_inspection($pdo, $cfg, $_POST, $_FILES['photo'] ?? null);
        echo json_encode($result, JSON_UNESCAPED_UNICODE);
        exit;
    }

    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Unknown bridge action.']);
} catch (InvalidArgumentException $e) {
    http_response_code(422);
    echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    log_message('Commissioner bridge error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Unable to process bridge request.'], JSON_UNESCAPED_UNICODE);
}
