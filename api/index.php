<?php
ini_set('display_errors', '0');
error_reporting(E_ALL);

header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization");
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }
header("Content-Type: application/json; charset=utf-8");
header("X-Content-Type-Options: nosniff");
header("X-Frame-Options: DENY");
header("Referrer-Policy: no-referrer");
header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");
header("Cache-Control: no-store");

require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/Migrate.php';
foreach (['Auth', 'User', 'Job', 'Application', 'Admin', 'Register', 'Migrate'] as $c) {
    require __DIR__ . "/controllers/{$c}Controller.php";
}

set_exception_handler(function ($e) {
    error_log($e);
    Http::error("Unexpected server error.", 500);
});

$uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$endpoint = basename(rtrim($uri, '/'));

switch ($endpoint) {
    case 'auth':     AuthController::handle(); break;
    case 'users':    UserController::handle(); break;
    case 'jobs':     JobController::handle(); break;
    case 'apply':    ApplicationController::handle(); break;
    case 'admin':    AdminController::handle(); break;
    case 'register': RegisterController::handle(); break;
    case 'migrate':  MigrateController::handle(); break;
    default:
        Http::error("Invalid API endpoint. Try /auth, /register, /jobs, /users, /apply, /admin or /migrate.", 404);
}
