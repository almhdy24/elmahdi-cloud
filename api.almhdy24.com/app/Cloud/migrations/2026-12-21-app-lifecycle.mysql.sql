-- Migration: app lifecycle (archive, delete after 7 days, erase). MySQL 8.0.16+ / MariaDB 10.4+.
-- Additive only: one CREATE TABLE IF NOT EXISTS. It drops, deletes and changes nothing, and is safe to import more than once.
-- Import in phpMyAdmin (Plesk > Databases > phpMyAdmin > the console database > Import) instead of re-importing control-mysql.sql.
-- Rollback: migrations/2026-12-21-app-lifecycle.rollback.mysql.sql (read its warning first).
CREATE TABLE IF NOT EXISTS app_lifecycle (
 pid VARCHAR(64) NOT NULL, slug VARCHAR(40) NOT NULL, state VARCHAR(16) NOT NULL, changed BIGINT NOT NULL,
 purge_after BIGINT NULL, revoked_keys TEXT NOT NULL, was_enabled BIGINT NOT NULL,
 PRIMARY KEY (pid, slug), CHECK (state IN ('archived','pending_delete'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
