-- Migration: API key labels and last use (D10). MySQL 8.0.13+ / MariaDB 10.4+.
-- Additive only: one CREATE TABLE IF NOT EXISTS. It drops, deletes and changes nothing, and is safe to import more than once.
-- Import in phpMyAdmin (Plesk > Databases > phpMyAdmin > the console database > Import) instead of re-importing control-mysql.sql.
-- Until it is imported keys show no label and no last use, and saving a label answers 409 schema_outdated. Apps are not affected.
-- Rollback: migrations/2026-12-23-key-meta.rollback.mysql.sql (it deletes the labels).
CREATE TABLE IF NOT EXISTS key_meta (
 kid VARCHAR(64) NOT NULL, label VARCHAR(255) NOT NULL DEFAULT '', last_used BIGINT NULL,
 PRIMARY KEY (kid)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
