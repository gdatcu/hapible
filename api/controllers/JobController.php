<?php
class JobController {
    const WORK_MODES = ['onsite', 'hybrid', 'remote'];
    const TYPES = ['full_time', 'part_time', 'contract', 'internship', 'temporary'];
    const PERIODS = ['year', 'month', 'hour'];
    const EDITABLE = ['title', 'description', 'location', 'work_mode', 'employment_type',
                      'salary_min', 'salary_max', 'salary_currency', 'salary_period'];
    const MAX_PER_PAGE = 50;

    const SELECT = "SELECT j.*, u.company_name, u.name AS employer_name,
            (SELECT COUNT(*) FROM applications a WHERE a.job_id = j.id) AS applicants
        FROM jobs j JOIN users u ON u.id = j.employer_id";

    public static function handle() {
        switch ($_SERVER['REQUEST_METHOD']) {
            case 'GET':
                isset($_GET['id']) ? self::show((int)Http::query('id')) : self::listJobs();
                break;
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

    /** Deactivated jobs are visible only to their employer and to admins. */
    private static function visibility(?array $me, array &$w, string &$t, array &$p): void {
        if ($me && $me['role'] === 'admin') return;
        if ($me && $me['role'] === 'employer') {
            $w[] = "(j.status = 'active' OR j.employer_id = ?)"; $t .= 'i'; $p[] = (int)$me['id'];
            return;
        }
        $w[] = "j.status = 'active'";
    }

    /** Applicant counts are shown only to the job's employer and admins. */
    private static function present(array $j, ?array $me): array {
        $own = $me && ($me['role'] === 'admin' || (int)$j['employer_id'] === (int)$me['id']);
        if ($own) $j['applicants'] = (int)$j['applicants']; else unset($j['applicants']);
        foreach (['id', 'employer_id'] as $k) $j[$k] = (int)$j[$k];
        foreach (['salary_min', 'salary_max'] as $k) if (array_key_exists($k, $j)) $j[$k] = $j[$k] === null ? null : (int)$j[$k];
        return $j;
    }

    private static function like(string $s): string { return '%' . addcslashes($s, '%_\\') . '%'; }

    /**
     * GET /jobs
     *   Without page/per_page: plain array (backwards compatible).
     *   With page and/or per_page: {items, total, page, per_page, pages}.
     * Filters: q, state (active|expired|inactive|all), location, work_mode, employment_type, mine=1, sort (new|old|az).
     */
    public static function listJobs() {
        $me = Auth::user();
        $w = []; $t = ''; $p = [];
        self::visibility($me, $w, $t, $p);

        if (Http::query('mine') !== '' && $me && $me['role'] !== 'candidate') { $w[] = "j.employer_id = ?"; $t .= 'i'; $p[] = (int)$me['id']; }
        switch (Http::query('state', 'all')) {
            case 'active':   $w[] = "j.status = 'active' AND (j.expires_at IS NULL OR j.expires_at >= CURDATE())"; break;
            case 'expired':  $w[] = "j.status = 'active' AND j.expires_at < CURDATE()"; break;
            case 'inactive': $w[] = "j.status = 'inactive'"; break;
            case 'all':      break;
            default: Http::error("state must be active, expired, inactive or all.");
        }
        $q = Http::query('q');
        if ($q !== '') {
            if (V::len($q) > 100) Http::error("Search text must be at most 100 characters.");
            $w[] = "(j.title LIKE ? OR j.description LIKE ? OR u.company_name LIKE ? OR j.location LIKE ?)";
            $t .= 'ssss'; $l = self::like($q); array_push($p, $l, $l, $l, $l);
        }
        if (($loc = Http::query('location')) !== '') { $w[] = "j.location LIKE ?"; $t .= 's'; $p[] = self::like($loc); }
        if (($mode = Http::query('work_mode')) !== '') {
            if (!in_array($mode, self::WORK_MODES, true)) Http::error("work_mode must be one of: " . implode(', ', self::WORK_MODES) . ".");
            $w[] = "j.work_mode = ?"; $t .= 's'; $p[] = $mode;
        }
        if (($type = Http::query('employment_type')) !== '') {
            if (!in_array($type, self::TYPES, true)) Http::error("employment_type must be one of: " . implode(', ', self::TYPES) . ".");
            $w[] = "j.employment_type = ?"; $t .= 's'; $p[] = $type;
        }
        $orders = ['new' => 'j.created_at DESC, j.id DESC', 'old' => 'j.created_at ASC, j.id ASC', 'az' => 'j.title ASC, j.id DESC'];
        $order = $orders[Http::query('sort', 'new')] ?? null;
        if (!$order) Http::error("sort must be new, old or az.");

        $where = $w ? ' WHERE ' . implode(' AND ', $w) : '';
        $show = fn($j) => self::present($j, $me);
        if (!isset($_GET['page']) && !isset($_GET['per_page'])) {
            Http::json(array_map($show, rows(self::SELECT . $where . " ORDER BY $order", $t, $p)));
        }

        $per = max(1, min(self::MAX_PER_PAGE, (int)Http::query('per_page', '10')));
        $total = (int)row("SELECT COUNT(*) c FROM jobs j JOIN users u ON u.id = j.employer_id" . $where, $t, $p)['c'];
        $pages = max(1, (int)ceil($total / $per));
        $page = max(1, min($pages, (int)Http::query('page', '1')));
        $items = rows(self::SELECT . $where . " ORDER BY $order LIMIT ? OFFSET ?", $t . 'ii', array_merge($p, [$per, ($page - 1) * $per]));
        Http::json(['items' => array_map($show, $items), 'total' => $total, 'page' => $page, 'per_page' => $per, 'pages' => $pages]);
    }

    /** GET /jobs?id=N: one job. Candidates also get `my_application` (null or {id, status}). */
    private static function show(int $id) {
        $me = Auth::user();
        $w = ['j.id = ?']; $t = 'i'; $p = [$id];
        self::visibility($me, $w, $t, $p);
        $job = row(self::SELECT . ' WHERE ' . implode(' AND ', $w), $t, $p);
        if (!$job) Http::error("Job not found.", 404);
        $out = self::present($job, $me);
        if ($me && $me['role'] === 'candidate') {
            $out['my_application'] = row("SELECT id, status, created_at FROM applications WHERE job_id = ? AND user_id = ?", "ii", [$id, $me['id']]);
        }
        Http::json($out);
    }

    /** Validate the editable fields. On update, $cur is the stored row and missing fields keep their value. */
    private static function fields(array $in, ?array $cur): array {
        $m = $cur ? array_merge($cur, array_intersect_key($in, array_flip(self::EDITABLE))) : $in;
        $f = [
            'title'           => V::str($m, 'title', 'Title', 255, true),
            'description'     => V::str($m, 'description', 'Description', 20000, true),
            'location'        => V::str($m, 'location', 'Location', 120),
            'work_mode'       => V::oneOf($m, 'work_mode', 'Work mode', self::WORK_MODES, 'onsite'),
            'employment_type' => V::oneOf($m, 'employment_type', 'Employment type', self::TYPES, 'full_time'),
            'salary_min'      => V::int($m, 'salary_min', 'Minimum salary', 0, 100000000),
            'salary_max'      => V::int($m, 'salary_max', 'Maximum salary', 0, 100000000),
            'salary_currency' => strtoupper(V::str($m, 'salary_currency', 'Currency', 3)) ?: 'EUR',
            'salary_period'   => V::oneOf($m, 'salary_period', 'Salary period', self::PERIODS, 'year'),
        ];
        if (!preg_match('/^[A-Z]{3}$/', $f['salary_currency'])) Http::error("Currency must be a 3-letter code such as EUR.");
        if ($f['salary_min'] !== null && $f['salary_max'] !== null && $f['salary_min'] > $f['salary_max']) {
            Http::error("Minimum salary cannot be greater than maximum salary.");
        }
        if ($f['location'] === '') $f['location'] = null;
        return $f;
    }

    /** Parse an expiry date: today .. +1 year. $keep is a stored value that is accepted as is. */
    private static function expiry($v, ?string $keep = null): ?string {
        if ($v === null || $v === '') return null;
        if (!is_scalar($v) || !($ts = strtotime((string)$v))) Http::error("Expiry date is not a valid date.");
        $d = date('Y-m-d', $ts);
        if ($keep !== null && $d === $keep) return $d;
        if ($d < date('Y-m-d')) Http::error("Expiry date cannot be in the past.");
        if ($d > date('Y-m-d', strtotime('+1 year'))) Http::error("Expiry date must be within one year.");
        return $d;
    }

    public static function create(array $in) {
        $me = Auth::require(['employer', 'admin']);
        $f = self::fields($in, null);
        $employer = (int)$me['id'];
        if ($me['role'] === 'admin' && !empty($in['employer_id'])) {
            $employer = (int)$in['employer_id'];
            if (!row("SELECT id FROM users WHERE id = ? AND role IN ('employer', 'admin')", "i", [$employer])) Http::error("employer_id is not an employer.");
        }
        $exp = self::expiry($in['expires_at'] ?? null) ?? date('Y-m-d', strtotime('+21 days'));
        $st = q("INSERT INTO jobs (title, description, employer_id, expires_at, location, work_mode, employment_type,
                    salary_min, salary_max, salary_currency, salary_period) VALUES (?,?,?,?,?,?,?,?,?,?,?)",
                "ssissssiiss", [$f['title'], $f['description'], $employer, $exp, $f['location'], $f['work_mode'], $f['employment_type'],
                    $f['salary_min'], $f['salary_max'], $f['salary_currency'], $f['salary_period']]);
        Http::json(["success" => "Job created", "id" => $st->insert_id], 201);
    }

    public static function update(array $in) {
        $me = Auth::require(['employer', 'admin']);
        $job = self::owned($me, $in['id'] ?? 0);
        $f = self::fields($in, $job);
        $exp = array_key_exists('expires_at', $in) ? self::expiry($in['expires_at'], $job['expires_at']) : $job['expires_at'];
        q("UPDATE jobs SET title=?, description=?, expires_at=?, location=?, work_mode=?, employment_type=?,
                salary_min=?, salary_max=?, salary_currency=?, salary_period=? WHERE id=?",
          "ssssssiissi", [$f['title'], $f['description'], $exp, $f['location'], $f['work_mode'], $f['employment_type'],
                $f['salary_min'], $f['salary_max'], $f['salary_currency'], $f['salary_period'], $job['id']]);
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
