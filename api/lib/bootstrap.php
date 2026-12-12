<?php
require_once __DIR__ . '/../../config/config.php';

/** Shared helpers: JSON I/O, signed tokens, authentication. */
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
}

class Auth {
    private static $user = false;

    private static function b64u(string $s): string { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }
    private static function unb64u(string $s) { return base64_decode(strtr($s, '-_', '+/'), true); }

    public static function issueToken(int $uid, int $ttl = 7 * 86400): string {
        global $app_secret;
        $payload = self::b64u(json_encode(['uid' => $uid, 'exp' => time() + $ttl]));
        return $payload . '.' . self::b64u(hash_hmac('sha256', $payload, $app_secret, true));
    }

    private static function bearer(): ?string {
        $h = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? null;
        if (!$h && function_exists('apache_request_headers')) {
            foreach (apache_request_headers() as $k => $v) if (strcasecmp($k, 'Authorization') === 0) $h = $v;
        }
        if ($h && preg_match('/Bearer\s+(\S+)/i', $h, $m)) return $m[1];
        // Fallback for <img>/<iframe> downloads that cannot set headers.
        return $_GET['access_token'] ?? null;
    }

    public static function userIdFromToken(?string $t): ?int {
        global $app_secret;
        if (!$t || substr_count($t, '.') !== 1) return null;
        [$payload, $sig] = explode('.', $t);
        $good = self::b64u(hash_hmac('sha256', $payload, $app_secret, true));
        if (!hash_equals($good, $sig)) return null;
        $data = json_decode((string)self::unb64u($payload), true);
        if (!is_array($data) || ($data['exp'] ?? 0) < time()) return null;
        return (int)$data['uid'];
    }

    /** Currently authenticated user row (fresh from DB), or null. */
    public static function user(): ?array {
        global $conn;
        if (self::$user !== false) return self::$user;
        self::$user = null;
        $uid = self::userIdFromToken(self::bearer());
        if ($uid) {
            $st = $conn->prepare("SELECT id, name, username, email, role, company_name FROM users WHERE id = ?");
            $st->bind_param("i", $uid);
            $st->execute();
            self::$user = $st->get_result()->fetch_assoc() ?: null;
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

/** Run a prepared statement and return the mysqli_stmt. */
function q(string $sql, string $types = '', array $params = []): mysqli_stmt {
    global $conn;
    $st = $conn->prepare($sql);
    if (!$st) Http::error("Server error.", 500);
    if ($types !== '') $st->bind_param($types, ...$params);
    if (!$st->execute()) Http::error("Server error.", 500);
    return $st;
}
function rows(string $sql, string $types = '', array $params = []): array {
    return q($sql, $types, $params)->get_result()->fetch_all(MYSQLI_ASSOC);
}
function row(string $sql, string $types = '', array $params = []): ?array {
    return q($sql, $types, $params)->get_result()->fetch_assoc() ?: null;
}
