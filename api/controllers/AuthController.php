<?php
class AuthController {
    public static function handle() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') Http::error("Only POST is accepted.", 405);
        $in = Http::input();
        $pass = (string)($in['password'] ?? '');
        $ident = trim((string)($in['username'] ?? $in['email'] ?? ''));
        if ($ident === '' || $pass === '') Http::error("Username/email and password are required.");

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
        }
        if (!$ok) Http::error("Invalid credentials", 401);

        unset($user['password']);
        if (empty($user['role']) || $user['role'] === 'jobseeker') $user['role'] = 'candidate';
        Http::json([
            "message" => "Successful login.",
            "token"   => Auth::issueToken((int)$user['id']),
            "user"    => $user,
            "api_key" => $user['api_key'] ?? null,
        ]);
    }
}
