# Hapible

A job board: employers post jobs, candidates apply with a resume, admins manage users.
PHP 8 + MySQL/MariaDB API (`api/`) and a static Bootstrap frontend (`frontend/`).

## Run locally

```bash
# 1. Database
sudo mysql < database/hapible.sql
sudo mysql -e "CREATE USER 'hapible'@'localhost' IDENTIFIED BY 'hapible'; GRANT ALL ON hapible.* TO 'hapible'@'localhost';"

# 2. Config (git-ignored)
cp config/config.local.php.example config/config.local.php   # edit credentials

# 3. Serve
php -S localhost:8080 router.php
# open http://localhost:8080
```

Default admin: `admin` / `ChangeMe!123` — **change it immediately** (Profile → New password).

On Apache, deploy the repo folder anywhere; `.htaccess` files route `/api/*` and block `uploads/`.
Credentials can also come from `HAPIBLE_DB_HOST/USER/PASS/NAME` environment variables.

## API (JSON, `Authorization: Bearer <token>`)

| Endpoint | Notes |
|---|---|
| `POST /api/register` | `name, username, email, password, role (candidate\|employer), company_name` |
| `POST /api/auth` | `username` or `email` + `password` → `{token, user}` (7-day signed token) |
| `GET /api/jobs` | public list. `POST` create/update/updateStatus/renew (employer/admin, owner only), `DELETE id` |
| `GET /api/apply` | candidate's applications. `?view=applicants` and `?days=N` (employer/admin). `POST` multipart `job_id, message, resume`. `POST ?updateStatus=1` JSON `{application_id,status}`. `DELETE id`. `GET ?resume=ID` downloads a resume |
| `GET/POST /api/users` | own profile (admin may edit anyone) |
| `GET/POST/DELETE /api/admin` | admin only: list users, change role, delete |

## Security notes
- All SQL uses prepared statements; passwords are hashed (legacy plaintext passwords are upgraded on login).
- Tokens are HMAC-signed and roles are re-checked from the DB on every request.
- Resumes are stored outside public access and served only to the applicant, the job owner, or an admin.
- The old DB password was committed to git history — **rotate it**.

Full API reference: open `/api-docs/` (Swagger UI, spec in `api-docs/Hapible_API_OpenAPI3.yaml`).
