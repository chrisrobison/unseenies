<?php
/**
 * Unseenies API — one endpoint, JSON in / JSON out.
 *   POST api/index.php?action=ACTION   X-Token: PLAYER_TOKEN   [X-Unseenies-Env: sim]
 * See api/lib/router.php for the action list and README.md for documentation.
 */
declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');

[$status, $body] = api_handle(
    $_SERVER['REQUEST_METHOD'] ?? 'GET',
    (string)($_GET['action'] ?? ''),
    (string)file_get_contents('php://input'),
    [
        'token' => (string)($_SERVER['HTTP_X_TOKEN'] ?? ''),
        'env'   => (string)($_SERVER['HTTP_X_UNSEENIES_ENV'] ?? 'live'),
        'admin' => (string)($_SERVER['HTTP_X_ADMIN_TOKEN'] ?? ''),
        'ip'    => (string)($_SERVER['REMOTE_ADDR'] ?? ''),
    ]
);
http_response_code($status);
echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
