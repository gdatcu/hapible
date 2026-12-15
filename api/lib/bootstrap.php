<?php
require_once __DIR__ . '/../../config/config.php';

/** Shared helpers: JSON I/O, validation, signed tokens, authentication, login throttling. */
class Http {
    public static function json($data, int $code = 200): void {
        http_response_code($code);
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
    public static function error(string $msg, int $code = 400): void {
        self::json(["error" => $msg], $code);
    }
    /** Merge form fields and JSON body into a single array. */
    public static function input(): array {
        static $in = null;
        if ($in !== null) return $in;
        $in = $_POST;
        $raw = file_get_contents('php://input');
        if ($raw !== '' && empty($_POST)) {
            $ct = $_SERVER['CONTENT_TYPE'] ?? '';
            if (stripos($ct, 'json') !== false) {
                $d = json_decode($raw, true);
                if (is_array($d)) $in = $d;
            } elseif (in_array($_SERVER['REQUEST_METHOD'], ['PUT', 'DELETE', 'PATCH'], true)) {
                parse_str($raw, $d);
                $in = $d;
            }
        }
        return $in;
    }
    /** A scalar query-string value as a trimmed string ('' when missing or not a scalar). */
    public static function query(string $key, string $default = ''): string {
        $v = $_GET[$key] ?? $default;
        return is_scalar($v) ? trim((string)$v) : $default;
    }
}

/** Input validation. Every helper stops the request with a 400 and a readable message. */
class V {
    public static function len(string $s): int {
        return function_exists('mb_strlen') ? mb_strlen($s, 'UTF-8') : strlen($s);
    }
    /** Trimmed string, at most $max characters; '' when missing (error if $required). */
    public static function str(array $in, string $key, string $label, int $max, bool $required = false): string {
        $v = $in[$key] ?? '';
        if ($v !== null && !is_scalar($v)) Http::error("$label must be text.");
        $v = trim((string)$v);
        if ($required && $v === '') Http::error("$label is required.");
        if (self::len($v) > $max) Http::error("$label must be at most $max characters.");
        return $v;
    }
    /** One of $allowed; $default when missing or empty. */
    public static function oneOf(array $in, string $key, string $label, array $allowed, string $default): string {
        $v = $in[$key] ?? '';
        $v = is_scalar($v) ? trim((string)$v) : '';
        if ($v === '') return $default;
        if (!in_array($v, $allowed, true)) Http::error("$label must be one of: " . implode(', ', $allowed) . ".");
        return $v;
    }
    /** Whole number between $min and $max, or null when missing or empty. */
    public static function int(array $in, string $key, string $label, int $min, int $max): ?int {
        $v = $in[$key] ?? null;
        if ($v === null || $v === '') return null;
        if (!is_scalar($v) || !preg_match('/^\d+$/', trim((string)$v))) Http::error("$label must be a whole number.");
        $n = (int)$v;
        if ($n < $min || $n > $max) Http::error("$label must be between $min and $max.");
        return $n;
    }
    public static function username(string $u): void {
        if (self::len($u) < 3 || self::len($u) > 100) Http::error("Username must be 3 to 100 characters.");
        if (!preg_match('/^[A-Za-z0-9._@+-]+$/', $u)) Http::error("Username may contain only letters, digits and . _ @ + -");
    }
    public static function password(string $p): void {
        if (strlen($p) < 8) Http::error("Password must be at least 8 characters.");
        if (strlen($p) > 200) Http::error("Password must be at most 200 characters.");
    }
}

class Auth {
    private static $user = false;

    private static function b64u(string $s): string { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }
    private static function unb64u(string $s) { return base64_decode(strtr($s, '-_', '+/'), true); }

    /** Signed token. $version must match users.token_version; bumping it revokes older tokens. */
    public static function issueToken(int $uid, int $version = 0, int $ttl = 7 * 86400): string {
        global $app_secret;
        $payload = self::b64u(json_encode(['uid' => $uid, 'v' => $version, 'exp' => time() + $ttl]));
        return $payload . '.' . self::b64u(hash_hmac('sha256', $payload, $app_secret, true));
    }

    /** Bearer token from the Authorization header only (tokens in URLs end up in logs). */
    private static function bearer(): ?string {
        $h = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? null;
        if (!$h && function_exists('apache_request_headers')) {
            foreach (apache_request_headers() as $k => $v) if (strcasecmp($k, 'Authorization') === 0) $h = $v;
        }
        if ($h && preg_match('/Bearer\s+(\S+)/i', $h, $m)) return $m[1];
        return null;
    }

    /** Verified token claims ['uid' => int, 'v' => int], or null. */
    public static function claims(?string $t): ?array {
        global $app_secret;
        if (!$t || substr_count($t, '.') !== 1) return null;
        [$payload, $sig] = explode('.', $t);
        $good = self::b64u(hash_hmac('sha256', $payload, $app_secret, true));
        if (!hash_equals($good, $sig)) return null;
        $data = json_decode((string)self::unb64u($payload), true);
        if (!is_array($data) || ($data['exp'] ?? 0) < time() || empty($data['uid'])) return null;
        return ['uid' => (int)$data['uid'], 'v' => (int)($data['v'] ?? 0)];
    }

    public static function userIdFromToken(?string $t): ?int {
        $c = self::claims($t);
        return $c ? $c['uid'] : null;
    }

    /** Currently authenticated user row (fresh from DB), or null. */
    public static function user(): ?array {
        global $conn;
        if (self::$user !== false) return self::$user;
        self::$user = null;
        $c = self::claims(self::bearer());
        if ($c) {
            $st = $conn->prepare("SELECT id, name, username, email, role, company_name, token_version FROM users WHERE id = ?");
            if (!$st) Http::error("Database schema is out of date: run the migrations (php database/migrate.php, or POST /api/migrate).", 500);
            $st->bind_param("i", $c['uid']);
            $st->execute();
            $u = $st->get_result()->fetch_assoc();
            if ($u && (int)$u['token_version'] === $c['v']) {
                unset($u['token_version']);
                self::$user = $u;
            }
        }
        return self::$user;
    }

    /** Require login (and optionally one of $roles). Returns the user. */
    public static function require(array $roles = []): array {
        $u = self::user();
        if (!$u) Http::error("Authentication required.", 401);
        if ($roles && !in_array($u['role'], $roles, true)) Http::error("You do not have permission to do that.", 403);
        return $u;
    }
}

/**
 * Failed-login throttling: 5 failures per username/email per IP, or 100 per IP, within 15 minutes.
 * Fails open (no throttling) if the login_attempts table does not exist yet.
 */
class Throttle {
    const WINDOW = 900;
    const MAX_PER_IDENT = 5;
    const MAX_PER_IP = 100;

    private static function ip(): string { return substr((string)($_SERVER['REMOTE_ADDR'] ?? 'unknown'), 0, 45); }
    private static function key(string $ident): string { return hash('sha256', strtolower(trim($ident))); }

    private static function run(string $sql, string $types, array $params): ?mysqli_stmt {
        global $conn;
        $st = $conn->prepare($sql);
        if (!$st) return null;
        $st->bind_param($types, ...$params);
        return $st->execute() ? $st : null;
    }

    public static function blocked(string $ident): bool {
        $since = date('Y-m-d H:i:s', time() - self::WINDOW);
        $st = self::run("SELECT COALESCE(SUM(ident_hash = ?), 0) AS by_ident, COUNT(*) AS by_ip FROM login_attempts WHERE ip = ? AND attempted_at >= ?",
                        "sss", [self::key($ident), self::ip(), $since]);
        if (!$st) return false;
        $r = $st->get_result()->fetch_assoc();
        return (int)$r['by_ident'] >= self::MAX_PER_IDENT || (int)$r['by_ip'] >= self::MAX_PER_IP;
    }

    public static function fail(string $ident): void {
        self::run("INSERT INTO login_attempts (ident_hash, ip, attempted_at) VALUES (?,?,?)", "sss", [self::key($ident), self::ip(), date('Y-m-d H:i:s')]);
        if (random_int(1, 50) === 1) {
            self::run("DELETE FROM login_attempts WHERE attempted_at < ?", "s", [date('Y-m-d H:i:s', time() - 86400)]);
        }
    }

    public static function clear(string $ident): void {
        self::run("DELETE FROM login_attempts WHERE ident_hash = ? AND ip = ?", "ss", [self::key($ident), self::ip()]);
    }
}

/** Run a prepared statement and return the mysqli_stmt. */
function q(string $sql, string $types = '', array $params = []): mysqli_stmt {
    global $conn;
    $st = $conn->prepare($sql);
    if (!$st) { error_log("Prepare failed: " . $conn->error); Http::error("Server error.", 500); }
    if ($types !== '') $st->bind_param($types, ...$params);
    if (!$st->execute()) { error_log("Execute failed: " . $st->error); Http::error("Server error.", 500); }
    return $st;
}
function rows(string $sql, string $types = '', array $params = []): array {
    return q($sql, $types, $params)->get_result()->fetch_all(MYSQLI_ASSOC);
}
function row(string $sql, string $types = '', array $params = []): ?array {
    return q($sql, $types, $params)->get_result()->fetch_assoc() ?: null;
}
