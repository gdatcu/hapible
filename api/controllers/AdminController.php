<?php
class AdminController {
    public static function handle() {
        $me = Auth::require(['admin']);
        $m = $_SERVER['REQUEST_METHOD'];

        if ($m === 'GET') {
            Http::json(rows("SELECT id, name, username, email, role, company_name, created_at FROM users ORDER BY id"));
        }
        if ($m === 'POST') {
            $in = Http::input();
            $id = (int)($in['id'] ?? 0);
            $role = (string)($in['role'] ?? '');
            if ($role === 'jobseeker') $role = 'candidate';
            if (!in_array($role, ['admin', 'employer', 'candidate'], true)) Http::error("Invalid role.");
            if ($id === (int)$me['id'] && $role !== 'admin') Http::error("You cannot remove your own admin role.");
            if (!row("SELECT id FROM users WHERE id = ?", "i", [$id])) Http::error("User not found.", 404);
            q("UPDATE users SET role = ? WHERE id = ?", "si", [$role, $id]);
            Http::json(["success" => "User role updated"]);
        }
        if ($m === 'DELETE') {
            $id = (int)(Http::input()['id'] ?? $_GET['id'] ?? 0);
            if ($id === (int)$me['id']) Http::error("You cannot delete yourself.");
            q("DELETE FROM users WHERE id = ?", "i", [$id]);
            Http::json(["success" => "User deleted"]);
        }
        Http::error("Method not allowed.", 405);
    }
}
