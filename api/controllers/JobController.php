<?php
class JobController {
    public static function handle() {
        switch ($_SERVER['REQUEST_METHOD']) {
            case 'GET':    self::listJobs(); break;
            case 'POST':
                $in = Http::input();
                switch ($in['action'] ?? 'create') {
                    case 'update':       self::update($in); break;
                    case 'updateStatus': self::updateStatus($in); break;
                    case 'renew':        self::renew($in); break;
                    case 'delete':       self::delete($in); break;
                    default:             self::create($in);
                }
                break;
            case 'DELETE': self::delete(Http::input()); break;
            default: Http::error("Method not allowed.", 405);
        }
    }

    /** Fetch a job and ensure the caller may manage it. */
    private static function owned(array $me, $id): array {
        $job = row("SELECT * FROM jobs WHERE id = ?", "i", [(int)$id]);
        if (!$job) Http::error("Job not found.", 404);
        if ($me['role'] !== 'admin' && (int)$job['employer_id'] !== (int)$me['id']) Http::error("You can only manage your own jobs.", 403);
        return $job;
    }

    private static function date($v): ?string {
        if (!$v) return null;
        $t = strtotime((string)$v);
        return $t ? date('Y-m-d', $t) : null;
    }

    public static function listJobs() {
        Http::json(rows("SELECT j.*, u.company_name, u.name AS employer_name,
                (SELECT COUNT(*) FROM applications a WHERE a.job_id = j.id) AS applicants
            FROM jobs j JOIN users u ON u.id = j.employer_id ORDER BY j.created_at DESC, j.id DESC"));
    }

    public static function create(array $in) {
        $me = Auth::require(['employer', 'admin']);
        $title = trim((string)($in['title'] ?? ''));
        $desc = trim((string)($in['description'] ?? ''));
        if ($title === '' || $desc === '') Http::error("Title and description are required.");
        $employer = $me['role'] === 'admin' && !empty($in['employer_id']) ? (int)$in['employer_id'] : (int)$me['id'];
        $exp = self::date($in['expires_at'] ?? null) ?? date('Y-m-d', strtotime('+21 days'));
        $st = q("INSERT INTO jobs (title, description, employer_id, expires_at) VALUES (?,?,?,?)", "ssis", [$title, $desc, $employer, $exp]);
        Http::json(["success" => "Job created", "id" => $st->insert_id], 201);
    }

    public static function update(array $in) {
        $me = Auth::require(['employer', 'admin']);
        $job = self::owned($me, $in['id'] ?? 0);
        $title = trim((string)($in['title'] ?? $job['title']));
        $desc = trim((string)($in['description'] ?? $job['description']));
        if ($title === '' || $desc === '') Http::error("Title and description are required.");
        $exp = array_key_exists('expires_at', $in) ? self::date($in['expires_at']) : $job['expires_at'];
        q("UPDATE jobs SET title=?, description=?, expires_at=? WHERE id=?", "sssi", [$title, $desc, $exp, $job['id']]);
        Http::json(["success" => "Job updated"]);
    }

    public static function updateStatus(array $in) {
        $me = Auth::require(['employer', 'admin']);
        $job = self::owned($me, $in['id'] ?? 0);
        $status = $in['status'] ?? '';
        if (!in_array($status, ['active', 'inactive'], true)) Http::error("Invalid status.");
        q("UPDATE jobs SET status=? WHERE id=?", "si", [$status, $job['id']]);
        Http::json(["success" => "Job status updated to $status"]);
    }

    public static function renew(array $in) {
        $me = Auth::require(['employer', 'admin']);
        $job = self::owned($me, $in['id'] ?? 0);
        q("UPDATE jobs SET status='active', expires_at=? WHERE id=?", "si", [date('Y-m-d', strtotime('+21 days')), $job['id']]);
        Http::json(["success" => "Job renewed"]);
    }

    public static function delete(array $in) {
        $me = Auth::require(['employer', 'admin']);
        $job = self::owned($me, $in['id'] ?? $_GET['id'] ?? 0);
        $n = row("SELECT COUNT(*) c FROM applications WHERE job_id = ?", "i", [$job['id']])['c'];
        if ($n > 0) Http::error("Cannot delete this job because applications exist. Deactivate it instead.", 409);
        q("DELETE FROM jobs WHERE id = ?", "i", [$job['id']]);
        Http::json(["success" => "Job deleted"]);
    }
}
