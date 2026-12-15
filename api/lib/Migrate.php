<?php
/**
 * Applies database/migrations/*.sql in order, once each, tracked in schema_migrations.
 * Used by the CLI runner (database/migrate.php) and the POST /api/migrate endpoint.
 */
class Migrate {
    /** Absolute path to the migrations directory. */
    const DIR = __DIR__ . '/../../database/migrations';

    /** Create the ledger table if it does not exist yet. */
    private static function ensureLedger(mysqli $conn): void {
        $conn->query("CREATE TABLE IF NOT EXISTS schema_migrations (
            filename   VARCHAR(255) NOT NULL PRIMARY KEY,
            applied_at DATETIME     NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }

    /** Filenames already recorded as applied. */
    public static function applied(mysqli $conn): array {
        self::ensureLedger($conn);
        $out = [];
        if ($r = $conn->query("SELECT filename FROM schema_migrations ORDER BY filename")) {
            while ($row = $r->fetch_assoc()) $out[] = $row['filename'];
        }
        return $out;
    }

    /** Every migration file on disk, ordered by name. */
    public static function files(): array {
        $files = glob(self::DIR . '/*.sql') ?: [];
        sort($files, SORT_STRING);
        return array_map('basename', $files);
    }

    /** Migration files not yet applied. */
    public static function pending(mysqli $conn): array {
        $applied = array_flip(self::applied($conn));
        $out = [];
        foreach (self::files() as $f) if (!isset($applied[$f])) $out[] = $f;
        return $out;
    }

    /**
     * Apply pending migrations (or a single $only file). Returns the filenames applied now.
     * Stops at the first failing statement and throws RuntimeException; already-applied files
     * are never re-run, so calling this again is a safe no-op.
     */
    public static function run(mysqli $conn, ?string $only = null): array {
        self::ensureLedger($conn);
        $applied = array_flip(self::applied($conn));
        $done = [];
        foreach (self::files() as $f) {
            if (isset($applied[$f])) continue;
            if ($only !== null && $f !== $only) continue;
            $sql = (string)file_get_contents(self::DIR . '/' . $f);
            foreach (self::statements($sql) as $st) {
                if (!$conn->query($st)) throw new RuntimeException("Migration $f failed: " . $conn->error);
            }
            $st = $conn->prepare("INSERT INTO schema_migrations (filename, applied_at) VALUES (?, NOW())");
            $st->bind_param('s', $f);
            $st->execute();
            $done[] = $f;
        }
        return $done;
    }

    /** Record a migration as applied without running it (reconcile a hand-applied file). */
    public static function markApplied(mysqli $conn, string $filename): void {
        self::ensureLedger($conn);
        if (!in_array($filename, self::files(), true)) throw new RuntimeException("Unknown migration: $filename");
        $st = $conn->prepare("INSERT IGNORE INTO schema_migrations (filename, applied_at) VALUES (?, NOW())");
        $st->bind_param('s', $filename);
        $st->execute();
    }

    /** Split a SQL file into individual statements, dropping line and block comments. */
    private static function statements(string $sql): array {
        $sql = preg_replace('#/\*.*?\*/#s', '', $sql);
        $sql = preg_replace('/^[ \t]*--.*$/m', '', $sql);
        $out = [];
        foreach (explode(';', $sql) as $chunk) {
            $chunk = trim($chunk);
            if ($chunk !== '') $out[] = $chunk;
        }
        return $out;
    }
}
