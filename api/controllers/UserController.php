<?php
class UserController {
    public static function handle() {
        $me = Auth::require();
        if ($_SERVER['REQUEST_METHOD'] === 'GET') {
            $id = isset($_GET['id']) ? (int)$_GET['id'] : (int)$me['id'];
            if ($id !== (int)$me['id'] && $me['role'] === 'candidate') Http::error("Forbidden.", 403);
            $u = row("SELECT id, username, name, email, role, company_name FROM users WHERE id = ?", "i", [$id]);
            if (!$u) Http::error("User not found", 404);
            Http::json($u);
        }
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $in = Http::input();
            $id = (int)($in['id'] ?? $me['id']);
            if ($id !== (int)$me['id'] && $me['role'] !== 'admin') Http::error("Forbidden.", 403);
            $u = row("SELECT * FROM users WHERE id = ?", "i", [$id]);
            if (!$u) Http::error("User not found", 404);

            $name = trim((string)($in['name'] ?? $u['name']));
            $email = trim((string)($in['email'] ?? $u['email']));
            $username = trim((string)($in['username'] ?? $u['username']));
            $company = trim((string)($in['company_name'] ?? $u['company_name']));
            if ($username === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) Http::error("Valid username and email are required.");
            if (row("SELECT id FROM users WHERE (username = ? OR email = ?) AND id <> ?", "ssi", [$username, $email, $id])) {
                Http::error("Username or email already in use.", 409);
            }
            q("UPDATE users SET name=?, username=?, email=?, company_name=? WHERE id=?", "ssssi", [$name, $username, $email, $company, $id]);
            if (!empty($in['password'])) {
                if (strlen($in['password']) < 8) Http::error("Password must be at least 8 characters.");
                q("UPDATE users SET password=? WHERE id=?", "si", [password_hash($in['password'], PASSWORD_DEFAULT), $id]);
            }
            Http::json(["success" => "User updated"]);
        }
        Http::error("Method not allowed.", 405);
    }
}
