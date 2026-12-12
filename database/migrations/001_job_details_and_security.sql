-- Hapible migration 001 (2026-12-12): richer job fields, login throttling, session revocation.
-- Fresh install:     mysql -u root -p < database/hapible.sql, then every file in database/migrations/ in order.
-- Existing database: run this file once:  mysql -u root -p hapible < database/migrations/001_job_details_and_security.sql

-- Bumped when the password changes; tokens carry it, so older tokens stop working.
ALTER TABLE users
    ADD COLUMN token_version INT UNSIGNED NOT NULL DEFAULT 0;

ALTER TABLE jobs
    ADD COLUMN location        VARCHAR(120) NULL AFTER description,
    ADD COLUMN work_mode       ENUM('onsite','hybrid','remote') NOT NULL DEFAULT 'onsite' AFTER location,
    ADD COLUMN employment_type ENUM('full_time','part_time','contract','internship','temporary') NOT NULL DEFAULT 'full_time' AFTER work_mode,
    ADD COLUMN salary_min      INT UNSIGNED NULL AFTER employment_type,
    ADD COLUMN salary_max      INT UNSIGNED NULL AFTER salary_min,
    ADD COLUMN salary_currency CHAR(3) NOT NULL DEFAULT 'EUR' AFTER salary_max,
    ADD COLUMN salary_period   ENUM('year','month','hour') NOT NULL DEFAULT 'year' AFTER salary_currency,
    ADD INDEX idx_jobs_status_expires (status, expires_at),
    ADD INDEX idx_jobs_created (created_at);

-- Failed sign-ins (identifier is stored as a SHA-256 hash). Rows older than a day are purged by the API.
CREATE TABLE IF NOT EXISTS login_attempts (
    id           BIGINT AUTO_INCREMENT PRIMARY KEY,
    ident_hash   CHAR(64)    NOT NULL,
    ip           VARCHAR(45) NOT NULL,
    attempted_at DATETIME    NOT NULL,
    INDEX idx_login_attempts_ip_time (ip, attempted_at)
) ENGINE=InnoDB;
