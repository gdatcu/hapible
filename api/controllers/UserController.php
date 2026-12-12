<?php
class UserController {
    public static function handle() {
        $me = Auth::require();
        if ($_SERVER['REQUEST_METHOD'] === 'GET') {
            $id = isset($_GET['id']) && is_scalar($_GET['id']) ? (int)$_GET['id'] : (int)$me['id'];
            if ($id !== (int)$me['id']) {
                if ($me['role'] === 'candidate') Http::error("Forbidden.", 403);
                // Employers may only look up people who applied to one of their jobs.
                if ($me['role'] === 'employer' && !row("SELECT a.id FROM applications a JOIN jobs j ON j.id = a.job_id WHERE a.user_id = ? AND j.employer_id = ? LIMIT 1",
                        "ii", [$id, $me['id']])) {
                    Http::error("Forbidden.", 403);
                }
            }
            $u = row("SELECT id, username, name, email, role, company_name FROM users WHERE id = ?", "i", [$id]);
            if (!$u) Http::error("User not found", 404);
            Http::json($u);
        }
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $in = Http::input();
            $id = isset($in['id']) && is_scalar($in['id']) ? (int)$in['id'] : (int)$me['id'];
            if ($id !== (int)$me['id'] && $me['role'] !== 'admin') Http::error("Forbidden.", 403);
            $u = row("SELECT * FROM users WHERE id = ?", "i", [$id]);
            if (!$u) Http::error("User not found", 404);

            $m = array_merge($u, array_intersect_key($in, array_flip(['name', 'username', 'email', 'company_name'])));
            $name = V::str($m, 'name', 'Name', 100);
            $email = V::str($m, 'email', 'Email', 255);
            $username = V::str($m, 'username', 'Username', 100);
            $company = V::str($m, 'company_name', 'Company name', 150);
            if ($username === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) Http::error("Valid username and email are required.");
            if ($username !== $u['username']) V::username($username);
            $password = is_scalar($in['password'] ?? null) ? (string)$in['password'] : '';
            if ($password !== '') V::password($password);

            if (row("SELECT id FROM users WHERE (username = ? OR email = ?) AND id <> ?", "ssi", [$username, $email, $id])) {
                Http::error("Username or email already in use.", 409);
            }
            q("UPDATE users SET name=?, username=?, email=?, company_name=? WHERE id=?", "ssssi", [$name, $username, $email, $company, $id]);

            $out = ["success" => "User updated"];
            if ($password !== '') {
                // New password: bump token_version so every existing session of this user is signed out.
                q("UPDATE users SET password = ?, token_version = token_version + 1 WHERE id = ?", "si", [password_hash($password, PASSWORD_DEFAULT), $id]);
                if ($id === (int)$me['id']) {
                    $v = (int)row("SELECT token_version FROM users WHERE id = ?", "i", [$id])['token_version'];
                    $out['token'] = Auth::issueToken($id, $v);
                }
            }
            Http::json($out);
        }
        Http::error("Method not allowed.", 405);
    }
}
