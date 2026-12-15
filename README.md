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
- **Database migrations:** the API applies every file in `database/migrations/` **once**, tracked in a
  `schema_migrations` ledger. Run them with `php database/migrate.php`, or `POST /api/migrate` (see below); the
  automated deploy does this for you right after uploading the code. Don't hand-run a file twice — `ALTER TABLE` is
  not idempotent. A database upgraded by hand can be reconciled with `php database/migrate.php --mark-applied=<file>`.
- **Credentials:** `config/config.local.php`, or the `HAPIBLE_DB_HOST/USER/PASS/NAME`, `HAPIBLE_SECRET` and
  `HAPIBLE_MIGRATE_TOKEN` environment variables.

### Automated deploy (GitHub Actions)

Pushing to `master` (or running *Deploy to production* manually) executes `.github/workflows/deploy.yml`: it lints the
PHP, generates `config/config.local.php` from repository secrets, uploads the repo over FTPS, **applies pending
migrations** via `POST /api/migrate`, then fails the run unless the configured health-check URL returns `200`.

Required repository **secrets** (`Settings → Secrets and variables → Actions → Secrets`): `FTP_SERVER`,
`FTP_USERNAME`, `FTP_PASSWORD`, `HAPIBLE_DB_HOST`, `HAPIBLE_DB_USER`, `HAPIBLE_DB_PASS`, `HAPIBLE_DB_NAME`,
`HAPIBLE_SECRET`, `HAPIBLE_MIGRATE_TOKEN` (a long random string; it also enables `POST /api/migrate`). Required
**variables** (same page → Variables): `REMOTE_DIR` (the FTP root of the app, `./`) and `HEALTHCHECK_URL`.

### Troubleshooting the 500

#### "Database connection failed. Check config/config.local.php or HAPIBLE_DB_* variables."

That exact JSON (HTTP 500) means the API could not connect to MySQL while loading `config/config.php`. It fires during bootstrap, **before** routing, so **every** endpoint returns it — the request path or payload is irrelevant. The cause is always the environment configuration, not the endpoint.

The API deliberately never exposes DB details in the response. The real cause is written to the PHP error log by `config/config.php`:

```
Hapible DB connection failed (<cause>): host=<host> db=<db> user=<user> err=<mysqli error>
```

`<cause>` reads `configured credentials rejected/unreachable` when a `config.local.php` or `HAPIBLE_DB_*` setting was found, or `no configuration found, defaults in use` when the defaults were used. Check the PHP-FPM / Apache error log for that line.

Fix it via a config file (`cp config/config.local.php.example config/config.local.php`, then the DB setup in [Run locally](#run-locally)) or the `HAPIBLE_DB_*` environment variables.

**PHP-FPM env caveat:** `getenv()` only sees variables passed into the pool (`env[HAPIBLE_DB_HOST] = ...` in the pool config) or pools configured with `clear_env = no`. Under Apache, the variables must be visible to PHP (e.g. via `SetEnv`/`PassEnv` or the FPM proxy). If they are set in a shell only, PHP will not see them and the defaults will be used.

**`localhost` vs `127.0.0.1`:** `localhost` resolves to a Unix socket, which may differ from the socket MySQL listens on. Use `127.0.0.1` to force a TCP connection when the socket is missing or MySQL listens only on TCP.

#### `{"error":"Database schema is out of date: ..."}` (HTTP 500)

Any request sent with a valid token runs `SELECT ... token_version FROM users`, so the API returns this 500 for
**every** authenticated request when the schema is behind the code (public endpoints like `GET /api/jobs` keep
working, because they use `SELECT *`). Apply the pending migrations:

```
php database/migrate.php                                             # on the host
curl -fsS -X POST -H "X-Migrate-Token: <token>" https://…/api/migrate   # or remotely
```

Never re-run an already-applied `ALTER TABLE` file (it fails with "Duplicate column name"); the ledger prevents that.

#### `{"error":"Server configuration error."}` (HTTP 500)

The API could not obtain a token-signing secret. `config/` must be writable so `config/secret.key` can be generated on first run, or `HAPIBLE_SECRET` must be set. If neither is possible, the API **fails closed** deliberately: it will not sign tokens with an empty key. The error log contains a `Hapible secret setup failed: ...` line. Recover by making `config/` writable or by setting `HAPIBLE_SECRET`.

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
| `GET/POST /api/migrate` | applies pending `database/migrations/*.sql` (idempotent; `GET` reports status). Requires `HAPIBLE_MIGRATE_TOKEN` in the `X-Migrate-Token` header; disabled otherwise |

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
- The migration endpoint (`POST /api/migrate`) is disabled unless `HAPIBLE_MIGRATE_TOKEN` is set, and requires it in
  the `X-Migrate-Token` header (compared with `hash_equals`).
- The old DB password was committed to git history — **rotate it**.

Full API reference: open `/api-docs/` (Swagger UI, spec in `api-docs/Hapible_API_OpenAPI3.yaml`).
