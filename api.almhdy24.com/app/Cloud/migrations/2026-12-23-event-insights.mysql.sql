-- Migration: event insights (D5 to D8: properties, versions, daily actives, unique installations, retention, funnels).
-- MySQL 8.0.13+ / MariaDB 10.4+. Additive only: six CREATE TABLE IF NOT EXISTS. Drops, deletes and changes nothing; safe to import twice.
-- Import in phpMyAdmin (Plesk > Databases > phpMyAdmin > the console database > Import) instead of re-importing control-mysql.sql.
-- Until it is imported, /events keeps counting as before and Analytics shows no insights. Apps are not affected.
-- Rollback: migrations/2026-12-23-event-insights.rollback.mysql.sql (it deletes the insights).
CREATE TABLE IF NOT EXISTS ev_props (
 pid VARCHAR(64) NOT NULL, app VARCHAR(40) NOT NULL, day CHAR(10) NOT NULL, name VARCHAR(40) NOT NULL, prop VARCHAR(24) NOT NULL,
 value VARCHAR(64) NOT NULL, count BIGINT NOT NULL,
 PRIMARY KEY (pid, app, day, name, prop, value)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS ev_versions (
 pid VARCHAR(64) NOT NULL, app VARCHAR(40) NOT NULL, day CHAR(10) NOT NULL, name VARCHAR(40) NOT NULL, version VARCHAR(40) NOT NULL,
 count BIGINT NOT NULL,
 PRIMARY KEY (pid, app, day, name, version)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS ev_installs (
 pid VARCHAR(64) NOT NULL, app VARCHAR(40) NOT NULL, inst CHAR(64) NOT NULL, first_day CHAR(10) NOT NULL, last_day CHAR(10) NOT NULL,
 bits BIGINT NOT NULL,
 PRIMARY KEY (pid, app, inst), KEY ev_installs_first (pid, app, first_day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS ev_active (
 pid VARCHAR(64) NOT NULL, app VARCHAR(40) NOT NULL, day CHAR(10) NOT NULL, active BIGINT NOT NULL, new BIGINT NOT NULL,
 PRIMARY KEY (pid, app, day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS ev_uniques (
 pid VARCHAR(64) NOT NULL, app VARCHAR(40) NOT NULL, day CHAR(10) NOT NULL, name VARCHAR(40) NOT NULL, regs TEXT NOT NULL,
 PRIMARY KEY (pid, app, day, name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS ev_firsts (
 pid VARCHAR(64) NOT NULL, app VARCHAR(40) NOT NULL, inst CHAR(64) NOT NULL, name VARCHAR(40) NOT NULL, day CHAR(10) NOT NULL,
 PRIMARY KEY (pid, app, inst, name), KEY ev_firsts_day (pid, app, name, day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
