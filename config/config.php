<?php
/**
 * Database configuration.
 *
 * Priority: environment variables > config/config.local.php (git-ignored) > defaults.
 *   HAPIBLE_DB_HOST, HAPIBLE_DB_USER, HAPIBLE_DB_PASS, HAPIBLE_DB_NAME, HAPIBLE_SECRET
 */
$local = [];
if (is_file(__DIR__ . '/config.local.php')) {
    $local = require __DIR__ . '/config.local.php';
}

$servername = getenv('HAPIBLE_DB_HOST') ?: ($local['host'] ?? 'localhost');
$username   = getenv('HAPIBLE_DB_USER') ?: ($local['user'] ?? 'hapible');
$password   = getenv('HAPIBLE_DB_PASS') ?: ($local['pass'] ?? '');
$dbname     = getenv('HAPIBLE_DB_NAME') ?: ($local['name'] ?? 'hapible');
$app_secret = getenv('HAPIBLE_SECRET')  ?: ($local['secret'] ?? null);

$configured = is_file(__DIR__ . '/config.local.php')
    || getenv('HAPIBLE_DB_HOST') || getenv('HAPIBLE_DB_USER') || getenv('HAPIBLE_DB_NAME');

if (!$app_secret) {
    // Auto-generate a persistent signing secret on first run.
    $secretFile = __DIR__ . '/secret.key';
    if (!is_file($secretFile)) {
        if (@file_put_contents($secretFile, bin2hex(random_bytes(32))) === false) {
            error_log(sprintf(
                'Hapible secret setup failed: cannot write %s (config directory not writable). Set HAPIBLE_SECRET or make the directory writable.',
                $secretFile
            ));
            http_response_code(500);
            header('Content-Type: application/json');
            echo json_encode(["error" => "Server configuration error."]);
            exit();
        }
        @chmod($secretFile, 0600);
    }
    $app_secret = trim((string)@file_get_contents($secretFile));
    if ($app_secret === '') {
        error_log(sprintf(
            'Hapible secret setup failed: %s is empty or unreadable. Set HAPIBLE_SECRET or make the config directory writable.',
            $secretFile
        ));
        http_response_code(500);
        header('Content-Type: application/json');
        echo json_encode(["error" => "Server configuration error."]);
        exit();
    }
}

mysqli_report(MYSQLI_REPORT_OFF);
$conn = @new mysqli($servername, $username, $password, $dbname);
if ($conn->connect_error) {
    error_log(sprintf(
        'Hapible DB connection failed (%s): host=%s db=%s user=%s err=%s',
        $configured ? 'configured credentials rejected/unreachable' : 'no configuration found, defaults in use',
        $servername, $dbname, $username, $conn->connect_error
    ));
    http_response_code(500);
    header('Content-Type: application/json');
    echo json_encode(["error" => "Database connection failed. Check config/config.local.php or HAPIBLE_DB_* variables."]);
    exit();
}
$conn->set_charset('utf8mb4');
// Use PHP's time zone for NOW()/CURDATE()/DATE() so day boundaries match the PHP side.
$conn->query("SET time_zone = '" . date('P') . "'");
