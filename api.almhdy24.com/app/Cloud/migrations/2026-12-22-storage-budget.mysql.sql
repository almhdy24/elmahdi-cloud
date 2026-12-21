-- Migration: storage budget (owner-set hosting quota, reserve, share, safety margin; Local limits above 20 MiB). MySQL 8.0.16+ / MariaDB 10.4+.
-- Additive only: two CREATE TABLE IF NOT EXISTS statements. They drop, delete and change nothing, and are safe to import more than once.
-- Import in phpMyAdmin (Plesk > Databases > phpMyAdmin > the console database > Import) instead of re-importing control-mysql.sql.
-- Until it is imported the console keeps the old 20 MiB ceiling and answers 409 schema_outdated when you save the budget.
-- Rollback: migrations/2026-12-22-storage-budget.rollback.mysql.sql (read its warning first).
CREATE TABLE IF NOT EXISTS storage_budget (
 id BIGINT NOT NULL, enabled BIGINT NOT NULL, quota_mb BIGINT NULL, reserve_mb BIGINT NULL, share_pct BIGINT NOT NULL,
 margin_mb BIGINT NOT NULL, version BIGINT NOT NULL, updated BIGINT NOT NULL,
 PRIMARY KEY (id), CHECK (id = 1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS app_local_limit (
 pid VARCHAR(64) NOT NULL, app VARCHAR(40) NOT NULL, mb BIGINT NOT NULL,
 PRIMARY KEY (pid, app), CHECK (mb >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
