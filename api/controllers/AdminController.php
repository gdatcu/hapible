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
            $role = is_scalar($in['role'] ?? null) ? (string)$in['role'] : '';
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
            if (!row("SELECT id FROM users WHERE id = ?", "i", [$id])) Http::error("User not found.", 404);
            // Resumes of the user's own applications and of applications to their jobs are removed by the cascade: delete the files too.
            $files = array_column(rows("SELECT a.resume FROM applications a JOIN jobs j ON j.id = a.job_id
                WHERE (a.user_id = ? OR j.employer_id = ?) AND a.resume IS NOT NULL AND a.resume <> ''", "ii", [$id, $id]), 'resume');
            q("DELETE FROM users WHERE id = ?", "i", [$id]);
            foreach ($files as $f) @unlink(__DIR__ . '/../../uploads/' . basename($f));
            Http::json(["success" => "User deleted", "files_removed" => count($files)]);
        }
        Http::error("Method not allowed.", 405);
    }
}
