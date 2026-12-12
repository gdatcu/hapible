<?php
class AuthController {
    /** Used to spend the same time when the user does not exist (no user enumeration by timing). */
    const DUMMY_HASH = '$2y$10$oh1ij.BUDwHnY8AbLgAkG.uQbmJu1eT5xznz8AA4ECvfDx1RTvQ.m';

    public static function handle() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') Http::error("Only POST is accepted.", 405);
        $in = Http::input();
        $pass = is_scalar($in['password'] ?? null) ? (string)$in['password'] : '';
        $ident = $in['username'] ?? $in['email'] ?? '';
        $ident = is_scalar($ident) ? trim((string)$ident) : '';
        if ($ident === '' || $pass === '') Http::error("Username/email and password are required.");
        if (strlen($ident) > 255 || strlen($pass) > 1024) Http::error("Invalid credentials", 401);

        if (Throttle::blocked($ident)) {
            header('Retry-After: ' . Throttle::WINDOW);
            Http::error("Too many failed sign-in attempts. Please try again in 15 minutes.", 429);
        }

        $user = row("SELECT * FROM users WHERE username = ? OR email = ? ORDER BY (username = ?) DESC LIMIT 1", "sss", [$ident, $ident, $ident]);
        $ok = false;
        if ($user) {
            $hash = $user['password'];
            if (preg_match('/^\$2y\$|^\$argon/', $hash)) {
                $ok = password_verify($pass, $hash);
            } elseif (hash_equals($hash, $pass)) {
                // Legacy plaintext password: accept once, then upgrade to a hash.
                $ok = true;
                q("UPDATE users SET password = ? WHERE id = ?", "si", [password_hash($pass, PASSWORD_DEFAULT), $user['id']]);
            }
        } else {
            password_verify($pass, self::DUMMY_HASH);
        }
        if (!$ok) {
            Throttle::fail($ident);
            Http::error("Invalid credentials", 401);
        }
        Throttle::clear($ident);

        $version = (int)($user['token_version'] ?? 0);
        unset($user['password'], $user['api_key'], $user['token_version']);
        if (empty($user['role']) || $user['role'] === 'jobseeker') $user['role'] = 'candidate';
        Http::json([
            "message" => "Successful login.",
            "token"   => Auth::issueToken((int)$user['id'], $version),
            "user"    => $user,
        ]);
    }
}
