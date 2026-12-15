-- Hapible migration 002 (2026-12-15): repair users.role so 'candidate' can be stored.
-- Older schemas used ENUM('admin','employer','jobseeker'); MySQL silently truncates an unknown
-- ENUM value, so 'candidate' was stored as '' and candidates were locked out of POST /apply.
-- Round-trip through VARCHAR so the conversion cannot fail on existing (empty) values.

ALTER TABLE users MODIFY role VARCHAR(20) NOT NULL DEFAULT 'candidate';

UPDATE users SET role = 'candidate' WHERE role IN ('', 'jobseeker');

ALTER TABLE users MODIFY role ENUM('admin','employer','candidate') NOT NULL DEFAULT 'candidate';
