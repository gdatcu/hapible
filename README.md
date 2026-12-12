# Hapible

[![CI](https://github.com/gdatcu/hapible/actions/workflows/ci.yml/badge.svg?branch=master)](https://github.com/gdatcu/hapible/actions/workflows/ci.yml)

A job board: employers post jobs, candidates apply with a resume, admins manage users.
PHP 8 + MySQL/MariaDB API (`api/`) and a static Bootstrap frontend (`frontend/`).

## Run locally

```bash
# 1. Database: base schema, then every migration in order
sudo mysql < database/hapible.sql
for f in database/migrations/*.sql; do sudo mysql hapible < "$f"; done
sudo mysql -e "CREATE USER 'hapible'@'localhost' IDENTIFIED BY 'hapible'; GRANT ALL ON hapible.* TO 'hapible'@'localhost';"

# 2. Config (git-ignored)
cp config/config.local.php.example config/config.local.php   # edit credentials

# 3. Serve
php -S localhost:8080 router.php
# open http://localhost:8080
```

Default admin: `admin` / `ChangeMe!123` — **change it immediately** (Profile → New password).

## Deploy / upgrade

- **Apache:** deploy the repo folder anywhere (it is tested at `/hapible/`). The `.htaccess` files route `/api/*`, add
  security headers to `frontend/` and block everything that is not part of the website (`config/`, `database/`,
  `postman/`, `jmeter/`, `uploads/`, dotfiles, `*.md`, `*.sql`, `*.py`, ...). Needs `mod_rewrite`, `mod_headers` and
  `AllowOverride All`.
- **Upgrading an existing database:** run each new file in `database/migrations/` once, e.g.
  `mysql -u root -p hapible < database/migrations/001_job_details_and_security.sql`. Run it **before** deploying the
  new code: the API needs the new columns.
- **Credentials:** `config/config.local.php`, or the `HAPIBLE_DB_HOST/USER/PASS/NAME` and `HAPIBLE_SECRET` environment variables.

## API (JSON, `Authorization: Bearer <token>`)

| Endpoint | Notes |
|---|---|
| `POST /api/register` | `name, username, email, password, role (candidate\|employer), company_name` |
| `POST /api/auth` | `username` or `email` + `password` → `{token, user}` (7-day signed token). 429 after 5 failed attempts in 15 min |
| `GET /api/jobs` | public. `?id=N` one job. Search: `q, state (active\|expired\|inactive\|all), location, work_mode, employment_type, mine=1, sort (new\|old\|az)`. With `page`/`per_page` → `{items, total, page, per_page, pages}` |
| `POST /api/jobs` | create/update/updateStatus/renew (employer/admin, owner only). Fields: `title, description, expires_at, location, work_mode (onsite\|hybrid\|remote), employment_type, salary_min, salary_max, salary_currency, salary_period (year\|month\|hour)`. `DELETE id` |
| `GET /api/apply` | candidate's applications. `?view=applicants` and `?days=N` (employer/admin). `POST` multipart `job_id, message, resume`. `POST ?updateStatus=1` JSON `{application_id,status}`. `DELETE id`. `GET ?resume=ID` downloads a resume |
| `GET/POST /api/users` | own profile (admin may edit anyone; employers may read their applicants). A new `password` signs out all other sessions and returns a fresh `token` |
| `GET/POST/DELETE /api/admin` | admin only: list users, change role, delete (also removes their resume files) |

## Tests

- **CI** (`.github/workflows/ci.yml`, every push and pull request): PHP lint, MySQL 8 + schema + migrations, the
  Postman collection with Newman (`postman/`), and an Apache container that checks private files are blocked and
  the security headers are present.
- **Performance:** JMeter plan in `jmeter/` (see its README).

## Security notes
- All SQL uses prepared statements; passwords are hashed (legacy plaintext passwords are upgraded on login).
- Tokens are HMAC-signed, accepted only in the `Authorization` header, and revoked when the password changes.
  Roles are re-checked from the DB on every request.
- Failed sign-ins are throttled per username and IP.
- Resumes are stored outside public access, checked by file signature, and served only to the applicant, the job
  owner, or an admin.
- Deactivated jobs and applicant counts are visible only to the job's employer and admins.
- The old DB password was committed to git history — **rotate it**.

Full API reference: open `/api-docs/` (Swagger UI, spec in `api-docs/Hapible_API_OpenAPI3.yaml`).
