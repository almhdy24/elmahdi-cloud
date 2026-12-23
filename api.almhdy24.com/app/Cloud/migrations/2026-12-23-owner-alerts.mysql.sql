-- Migration: owner alerts (email when an app starts refusing requests). MySQL 8.0.13+ / MariaDB 10.4+.
-- Additive only: one CREATE TABLE IF NOT EXISTS. Drops, deletes and changes nothing; safe to import twice.
-- Import in phpMyAdmin (Plesk > Databases > phpMyAdmin > the console database > Import) instead of re-importing control-mysql.sql.
-- Until it is imported no alert is sent and saving the alert address answers 409 schema_outdated. Apps are not affected.
-- Rollback: migrations/2026-12-23-owner-alerts.rollback.mysql.sql (it deletes the alert address).
CREATE TABLE IF NOT EXISTS owner_alerts (
 name VARCHAR(160) NOT NULL, value VARCHAR(255) NOT NULL, created BIGINT NOT NULL,
 PRIMARY KEY (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
