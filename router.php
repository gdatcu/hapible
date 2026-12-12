<?php
// Dev server router:  php -S 0.0.0.0:8080 router.php   (serves /api/* and /frontend/*)
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path === '/' || $path === '') { header('Location: /frontend/index.html'); return; }
if (strpos($path, '/api/') === 0) { require __DIR__ . '/api/index.php'; return; }
if (strpos($path, '/uploads/') === 0 || strpos($path, '/config/') === 0) { http_response_code(403); return; }
return false;
