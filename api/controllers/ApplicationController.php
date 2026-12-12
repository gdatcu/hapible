<?php
class ApplicationController {
    const STATUSES = ['pending', 'reviewed', 'shortlisted', 'accepted', 'rejected'];
    const MAX_BYTES = 5 * 1024 * 1024;
    const EXT = ['pdf' => 'application/pdf', 'doc' => 'application/msword',
                 'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'];

    public static function handle() {
        $m = $_SERVER['REQUEST_METHOD'];
        if ($m === 'GET') {
            if (isset($_GET['resume']))        return self::downloadResume((int)$_GET['resume']);
            if (isset($_GET['days']))          return self::stats();
            if (($_GET['view'] ?? '') === 'applicants') return self::applicants();
            return self::mine();
        }
        if ($m === 'POST') {
            if (isset($_GET['updateStatus'])) return self::updateStatus();
            return self::apply();
        }
        if ($m === 'DELETE') return self::delete();
        Http::error("Invalid request method.", 405);
    }

    /** Applications of the logged-in candidate (also used by the mobile app). */
    private static function mine() {
        $me = Auth::require();
        $list = rows("SELECT a.id, a.status, a.created_at, a.created_at AS applied_on, a.resume,
                j.id AS job_id, j.title, u.company_name, u.company_name AS company
            FROM applications a JOIN jobs j ON j.id = a.job_id LEFT JOIN users u ON u.id = j.employer_id
            WHERE a.user_id = ? ORDER BY a.created_at DESC, a.id DESC", "i", [$me['id']]);
        foreach ($list as &$r) {
            $r['company_name'] = $r['company_name'] ?: 'N/A';
            $r['company'] = $r['company'] ?: 'N/A';
        }
        Http::json($list);
    }

    private static function applicantQuery(array $me, bool $withDetails) {
        $where = []; $types = ''; $p = [];
        if ($me['role'] !== 'admin') { $where[] = "j.employer_id = ?"; $types .= 'i'; $p[] = $me['id']; }
        if (in_array(Http::query('status'), self::STATUSES, true)) { $where[] = "a.status = ?"; $types .= 's'; $p[] = Http::query('status'); }
        if (($job = Http::query('job')) !== '') {
            if (ctype_digit($job)) { $where[] = "j.id = ?"; $types .= 'i'; $p[] = (int)$job; }
            else { $where[] = "j.title LIKE ?"; $types .= 's'; $p[] = '%' . addcslashes($job, '%_\\') . '%'; }
        }
        if (($user = Http::query('user')) !== '') {
            $where[] = "(c.name LIKE ? OR c.username LIKE ? OR c.email LIKE ?)"; $types .= 'sss';
            $l = '%' . addcslashes($user, '%_\\') . '%'; array_push($p, $l, $l, $l);
        }
        return [$where ? 'WHERE ' . implode(' AND ', $where) : '', $types, $p];
    }

    private static function applicants() {
        $me = Auth::require(['employer', 'admin']);
        [$w, $t, $p] = self::applicantQuery($me, true);
        Http::json(rows("SELECT a.id, a.job_id, a.user_id, a.message, a.resume, a.status, a.created_at,
                j.title AS job_title, c.name AS user_name, c.email AS user_email
            FROM applications a JOIN jobs j ON j.id = a.job_id JOIN users c ON c.id = a.user_id
            $w ORDER BY a.created_at DESC, a.id DESC", $t, $p));
    }

    private static function stats() {
        $me = Auth::require(['employer', 'admin']);
        $days = max(1, min(365, (int)Http::query('days')));
        [$w, $t, $p] = self::applicantQuery($me, false);
        // The day boundaries are computed in PHP; config.php sets the MySQL session to the same time zone.
        $from = date('Y-m-d', strtotime('-' . ($days - 1) . ' days'));
        $found = rows("SELECT DATE(a.created_at) d, COUNT(*) n
            FROM applications a JOIN jobs j ON j.id = a.job_id JOIN users c ON c.id = a.user_id
            $w " . ($w ? 'AND' : 'WHERE') . " a.created_at >= ?
            GROUP BY DATE(a.created_at)", $t . 's', array_merge($p, [$from . ' 00:00:00']));
        $by = array_column($found, 'n', 'd');
        $out = [];
        for ($i = $days - 1; $i >= 0; $i--) {
            $d = date('Y-m-d', strtotime("-$i days"));
            $out[] = ['date' => $d, 'total' => (int)($by[$d] ?? 0)];
        }
        Http::json($out);
    }

    /** First bytes every accepted resume type must start with. */
    const MAGIC = ['pdf' => ["%PDF-"], 'doc' => ["\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1"], 'docx' => ["PK\x03\x04"]];

    private static function apply() {
        $me = Auth::require(['candidate']);
        $job_id = (int)($_POST['job_id'] ?? 0);
        $message = V::str($_POST, 'message', 'Cover note', 5000);
        $job = row("SELECT * FROM jobs WHERE id = ?", "i", [$job_id]);
        if (!$job) Http::error("Job not found.", 404);
        if ($job['status'] !== 'active' || ($job['expires_at'] && $job['expires_at'] < date('Y-m-d'))) Http::error("This job is no longer accepting applications.", 409);
        if (row("SELECT id FROM applications WHERE job_id = ? AND user_id = ?", "ii", [$job_id, $me['id']])) Http::error("You have already applied to this job.", 409);

        $f = $_FILES['resume'] ?? null;
        if (!$f) Http::error("Please attach your resume.");
        if ($f['error'] !== UPLOAD_ERR_OK) Http::error($f['error'] === UPLOAD_ERR_INI_SIZE || $f['error'] === UPLOAD_ERR_FORM_SIZE ? "Resume is too large (max 5 MB)." : "Upload failed (code {$f['error']}).");
        if ($f['size'] > self::MAX_BYTES) Http::error("Resume is too large (max 5 MB).");
        $ext = strtolower(pathinfo($f['name'], PATHINFO_EXTENSION));
        if (!isset(self::EXT[$ext])) Http::error("Resume must be a PDF, DOC or DOCX file.");
        $head = (string)@file_get_contents($f['tmp_name'], false, null, 0, 8);
        $okMagic = false;
        foreach (self::MAGIC[$ext] as $sig) if (strncmp($head, $sig, strlen($sig)) === 0) $okMagic = true;
        if (!$okMagic) Http::error("The file content does not match its extension. Upload a real PDF, DOC or DOCX file.");

        $dir = __DIR__ . '/../../uploads/';
        if (!is_dir($dir)) mkdir($dir, 0755, true);
        $name = 'resume_' . bin2hex(random_bytes(12)) . '.' . $ext;
        if (!move_uploaded_file($f['tmp_name'], $dir . $name)) Http::error("Failed to save the uploaded file.", 500);

        $st = q("INSERT INTO applications (job_id, user_id, message, resume) VALUES (?,?,?,?)", "iiss", [$job_id, $me['id'], $message, $name]);
        Http::json(["success" => "Application submitted", "id" => $st->insert_id], 201);
    }

    /** Load an application and make sure $me may act on it. */
    private static function accessible(array $me, int $id, bool $allowOwner): array {
        $a = row("SELECT a.*, j.employer_id FROM applications a JOIN jobs j ON j.id = a.job_id WHERE a.id = ?", "i", [$id]);
        if (!$a) Http::error("Application not found.", 404);
        $ok = $me['role'] === 'admin'
            || (int)$a['employer_id'] === (int)$me['id']
            || ($allowOwner && (int)$a['user_id'] === (int)$me['id']);
        if (!$ok) Http::error("Forbidden.", 403);
        return $a;
    }

    private static function updateStatus() {
        $me = Auth::require(['employer', 'admin']);
        $in = Http::input();
        $a = self::accessible($me, (int)($in['application_id'] ?? 0), false);
        $status = $in['status'] ?? '';
        if (!in_array($status, self::STATUSES, true)) Http::error("Invalid status.");
        q("UPDATE applications SET status=? WHERE id=?", "si", [$status, $a['id']]);
        Http::json(["success" => "Status updated"]);
    }

    private static function delete() {
        $me = Auth::require();
        $a = self::accessible($me, (int)(Http::input()['id'] ?? $_GET['id'] ?? 0), true);
        q("DELETE FROM applications WHERE id = ?", "i", [$a['id']]);
        if ($a['resume']) @unlink(__DIR__ . '/../../uploads/' . basename($a['resume']));
        Http::json(["success" => "Application deleted"]);
    }

    private static function downloadResume(int $id) {
        $me = Auth::require();
        $a = self::accessible($me, $id, true);
        $file = __DIR__ . '/../../uploads/' . basename((string)$a['resume']);
        if (!$a['resume'] || !is_file($file)) Http::error("Resume not found.", 404);
        $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
        header_remove('Content-Type');
        header('Content-Type: ' . (self::EXT[$ext] ?? 'application/octet-stream'));
        header('Content-Disposition: ' . (isset($_GET['download']) ? 'attachment' : 'inline') . '; filename="resume-' . $a['id'] . '.' . $ext . '"');
        header('Content-Length: ' . filesize($file));
        readfile($file);
        exit;
    }
}
