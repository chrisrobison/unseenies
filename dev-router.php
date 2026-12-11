<?php
// Router for PHP's built-in dev server (which ignores .htaccess):
//   php -S 0.0.0.0:8000 dev-router.php
// Blocks private directories; serves everything else normally.
if (PHP_SAPI !== 'cli-server') { http_response_code(404); exit; }
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
if (preg_match('#^/(data|tests|bin|docs|api/lib|api/actions)(/|$)#', $path) || preg_match('#^/api/(config|db|bootstrap)\.php#', $path)) {
    http_response_code(403);
    exit('Forbidden');
}
return false;
