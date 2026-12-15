<?php
/**
 * Applies pending database migrations. Guarded by a shared secret so it can be called
 * by the deploy pipeline over HTTPS (the host has no SSH), and is disabled unless the
 * secret is configured.
 */
class MigrateController {
    /** The shared secret: env HAPIBLE_MIGRATE_TOKEN, or config.local.php 'migrate_token'. */
    private static function token(): string {
        $t = getenv('HAPIBLE_MIGRATE_TOKEN');
        if (is_string($t) && $t !== '') return $t;
        $localFile = __DIR__ . '/../../config/config.local.php';
        if (is_file($localFile)) {
            $local = require $localFile;
            if (is_array($local) && !empty($local['migrate_token'])) return (string)$local['migrate_token'];
        }
        return '';
    }

    private static function authorize(): void {
        $expected = self::token();
        if ($expected === '') {
            Http::error("Migration endpoint is disabled. Set HAPIBLE_MIGRATE_TOKEN to enable it.", 503);
        }
        $got = $_SERVER['HTTP_X_MIGRATE_TOKEN'] ?? '';
        if (!is_string($got) || $got === '' || !hash_equals($expected, $got)) {
            Http::error("Forbidden.", 403);
        }
    }

    public static function handle() {
        global $conn;
        self::authorize();

        if ($_SERVER['REQUEST_METHOD'] === 'GET') {
            Http::json(["applied" => Migrate::applied($conn), "pending" => Migrate::pending($conn)]);
        }
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') Http::error("Only GET or POST is accepted.", 405);

        $only = Http::query('only');
        try {
            $done = Migrate::run($conn, $only !== '' ? $only : null);
        } catch (RuntimeException $e) {
            error_log('Hapible migration failed: ' . $e->getMessage());
            Http::error("Migration failed. See the server error log.", 500);
        }
        Http::json(["applied" => $done, "pending" => Migrate::pending($conn)]);
    }
}
