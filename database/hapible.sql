-- Hapible schema (MySQL 5.7+ / MariaDB 10.3+)
-- Usage: mysql -u root -p < database/hapible.sql
--        then apply every file in database/migrations/ in order (see README).
CREATE DATABASE IF NOT EXISTS hapible CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE hapible;

CREATE TABLE IF NOT EXISTS users (
    id           INT AUTO_INCREMENT PRIMARY KEY,
    name         VARCHAR(255) NOT NULL DEFAULT '',
    username     VARCHAR(255) NOT NULL UNIQUE,
    password     VARCHAR(255) NOT NULL,
    email        VARCHAR(255) NOT NULL,
    role         ENUM('admin','employer','candidate') NOT NULL DEFAULT 'candidate',
    company_name VARCHAR(255) NOT NULL DEFAULT '',
    api_key      VARCHAR(255) NULL,
    created_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_users_email (email)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS jobs (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    title       VARCHAR(255) NOT NULL,
    description TEXT NOT NULL,
    employer_id INT NOT NULL,
    status      ENUM('active','inactive') NOT NULL DEFAULT 'active',
    expires_at  DATE NULL,
    created_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (employer_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS applications (
    id         INT AUTO_INCREMENT PRIMARY KEY,
    job_id     INT NOT NULL,
    user_id    INT NOT NULL,
    message    TEXT NULL,
    resume     VARCHAR(255) NULL,
    status     ENUM('pending','reviewed','shortlisted','accepted','rejected') NOT NULL DEFAULT 'pending',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_job_user (job_id, user_id),
    FOREIGN KEY (job_id)  REFERENCES jobs(id)  ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- Default admin. Password: ChangeMe!123  -> CHANGE IT after first login.
INSERT IGNORE INTO users (name, username, password, email, role)
VALUES ('Administrator', 'admin', '$2y$10$oh1ij.BUDwHnY8AbLgAkG.uQbmJu1eT5xznz8AA4ECvfDx1RTvQ.m', 'admin@example.com', 'admin');
