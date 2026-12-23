-- Elmahdi Cloud: console (control) database for MySQL 8.0.13+ / MariaDB 10.4+.
-- Safe to import more than once: it only creates what is missing and never drops or empties anything.
-- Import in phpMyAdmin (Plesk > Databases > phpMyAdmin > Import) into the empty database named in .env.
-- Trash (added later): on a database imported before it, run the ALTER in docs/DEPLOY-PLESK.md once; CREATE TABLE IF NOT EXISTS cannot add columns. Until then the console answers `schema_outdated` for Trash actions and everything else keeps working.
-- Per-environment data (documents, users, files) stays in SQLite files under writable/cloud/. This file holds only console state.
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS projects (
 id VARCHAR(64) NOT NULL, project VARCHAR(40) NOT NULL, env VARCHAR(40) NOT NULL, name VARCHAR(255) NOT NULL,
 description VARCHAR(1024) NOT NULL DEFAULT '', enabled BIGINT NOT NULL DEFAULT 1,
 services VARCHAR(512) NOT NULL DEFAULT '["config"]', quota BIGINT NOT NULL DEFAULT 5,
 version BIGINT NOT NULL DEFAULT 1, revision BIGINT NOT NULL DEFAULT 0,
 draft MEDIUMTEXT NOT NULL DEFAULT ('[]'),
 trashed_at BIGINT NULL, purge_after BIGINT NULL, purge_started BIGINT NULL,
 PRIMARY KEY (id), UNIQUE KEY project_env (project, env)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `keys` (
 id VARCHAR(64) NOT NULL, pid VARCHAR(64) NOT NULL, digest VARCHAR(64) NOT NULL,
 scopes VARCHAR(2048) NOT NULL, kind VARCHAR(16) NOT NULL, created BIGINT NOT NULL, revoked BIGINT NULL,
 PRIMARY KEY (id), UNIQUE KEY key_digest (digest), KEY project_keys (pid, created),
 FOREIGN KEY (pid) REFERENCES projects (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS releases (
 pid VARCHAR(64) NOT NULL, revision BIGINT NOT NULL, body MEDIUMTEXT NOT NULL, reason VARCHAR(255) NOT NULL, created BIGINT NOT NULL,
 PRIMARY KEY (pid, revision), FOREIGN KEY (pid) REFERENCES projects (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS sessions (
 digest VARCHAR(64) NOT NULL, created BIGINT NULL, seen BIGINT NULL, expires BIGINT NULL, idle BIGINT NULL, PRIMARY KEY (digest)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS owner (
 id BIGINT NOT NULL, step BIGINT NULL DEFAULT -1, PRIMARY KEY (id), CHECK (id = 1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
INSERT IGNORE INTO owner (id) VALUES (1);

CREATE TABLE IF NOT EXISTS audit (
 id BIGINT NOT NULL AUTO_INCREMENT, pid VARCHAR(64) NULL, action VARCHAR(64) NULL, created BIGINT NULL,
 PRIMARY KEY (id), KEY project_events (pid, id), FOREIGN KEY (pid) REFERENCES projects (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS apps (
 pid VARCHAR(64) NOT NULL, slug VARCHAR(40) NOT NULL, name VARCHAR(255) NOT NULL, platform VARCHAR(16) NOT NULL,
 client VARCHAR(190) NOT NULL, origin VARCHAR(255) NOT NULL, enabled BIGINT NOT NULL, scopes VARCHAR(2048) NOT NULL,
 daily BIGINT NOT NULL, storage_mb BIGINT NOT NULL, ai_daily BIGINT NOT NULL, ai_budget BIGINT NOT NULL, mail_daily BIGINT NOT NULL,
 share_auth BIGINT NOT NULL, share_data BIGINT NOT NULL,
 PRIMARY KEY (pid, slug), UNIQUE KEY app_identity (pid, platform, client), FOREIGN KEY (pid) REFERENCES projects (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS app_keys (
 kid VARCHAR(64) NOT NULL, pid VARCHAR(64) NOT NULL, app VARCHAR(40) NOT NULL,
 PRIMARY KEY (kid), FOREIGN KEY (kid) REFERENCES `keys` (id), FOREIGN KEY (pid, app) REFERENCES apps (pid, slug)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS connectors (
 pid VARCHAR(64) NOT NULL, service VARCHAR(32) NOT NULL, settings TEXT NOT NULL, ciphertext TEXT NOT NULL, enabled BIGINT NOT NULL, updated BIGINT NOT NULL,
 PRIMARY KEY (pid, service), FOREIGN KEY (pid) REFERENCES projects (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS ai_routes (
 pid VARCHAR(64) NOT NULL, app VARCHAR(40) NOT NULL, alias VARCHAR(64) NOT NULL, provider VARCHAR(32) NOT NULL, model VARCHAR(128) NOT NULL,
 price_in BIGINT NOT NULL, price_out BIGINT NOT NULL, max_output BIGINT NOT NULL, enabled BIGINT NOT NULL,
 PRIMARY KEY (pid, app, alias), FOREIGN KEY (pid, app) REFERENCES apps (pid, slug)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS usage_daily (
 pid VARCHAR(64) NOT NULL, app VARCHAR(40) NOT NULL, day VARCHAR(10) NOT NULL, metric VARCHAR(80) NOT NULL,
 count BIGINT NOT NULL DEFAULT 0, units_in BIGINT NOT NULL DEFAULT 0, units_out BIGINT NOT NULL DEFAULT 0, cost BIGINT NOT NULL DEFAULT 0, failures BIGINT NOT NULL DEFAULT 0,
 PRIMARY KEY (pid, app, day, metric), KEY usage_age (day), KEY usage_range (pid, day, app)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS notices (
 id BIGINT NOT NULL AUTO_INCREMENT, pid VARCHAR(64) NOT NULL, app VARCHAR(40) NOT NULL, title VARCHAR(255) NOT NULL, body TEXT NOT NULL,
 created BIGINT NOT NULL, expires BIGINT NOT NULL, active BIGINT NOT NULL,
 PRIMARY KEY (id), KEY notice_feed (pid, app, id), FOREIGN KEY (pid, app) REFERENCES apps (pid, slug)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS remote_files (
 id VARCHAR(64) NOT NULL, pid VARCHAR(64) NOT NULL, app VARCHAR(40) NOT NULL, subject VARCHAR(64) NOT NULL, name VARCHAR(255) NOT NULL,
 mime VARCHAR(128) NOT NULL, bytes BIGINT NOT NULL, checksum VARCHAR(128) NOT NULL, state VARCHAR(16) NOT NULL, created BIGINT NOT NULL,
 PRIMARY KEY (id), KEY remote_inventory (pid, app, subject, id), FOREIGN KEY (pid, app) REFERENCES apps (pid, slug)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS remote_cleanup (
 id VARCHAR(64) NOT NULL, tries BIGINT NOT NULL DEFAULT 0, next_at BIGINT NOT NULL DEFAULT 0, PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS platform_version (
 id BIGINT NOT NULL, PRIMARY KEY (id), CHECK (id = 1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
INSERT IGNORE INTO platform_version (id) VALUES (1);

CREATE TABLE IF NOT EXISTS app_storage (
 pid VARCHAR(64) NOT NULL, app VARCHAR(40) NOT NULL, allowed_backends VARCHAR(255) NOT NULL,
 default_storage VARCHAR(8) NULL, local_mb BIGINT NOT NULL,
 PRIMARY KEY (pid, app), FOREIGN KEY (pid, app) REFERENCES apps (pid, slug),
 CHECK (default_storage IN ('local','r2')), CHECK (local_mb BETWEEN 0 AND 20)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS email_settings (
 pid VARCHAR(64) NOT NULL, app VARCHAR(40) NOT NULL, provider VARCHAR(8) NOT NULL, sender VARCHAR(255) NOT NULL,
 per_minute BIGINT NOT NULL, retries BIGINT NOT NULL, templates MEDIUMTEXT NOT NULL,
 PRIMARY KEY (pid, app), FOREIGN KEY (pid, app) REFERENCES apps (pid, slug), CHECK (provider IN ('resend','smtp','off'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS email_log (
 pid VARCHAR(64) NOT NULL, app VARCHAR(40) NOT NULL, request VARCHAR(64) NOT NULL, recipient VARCHAR(320) NOT NULL,
 purpose VARCHAR(32) NOT NULL, provider VARCHAR(16) NOT NULL, message VARCHAR(190) NULL, status VARCHAR(32) NOT NULL,
 attempts BIGINT NOT NULL DEFAULT 0, created BIGINT NOT NULL, updated BIGINT NOT NULL,
 PRIMARY KEY (pid, app, request), UNIQUE KEY provider_message (pid, provider, message),
 KEY mail_rate (pid, app, created), KEY mail_recent (pid, created), KEY mail_age (created),
 FOREIGN KEY (pid) REFERENCES projects (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS email_suppression (
 pid VARCHAR(64) NOT NULL, recipient VARCHAR(320) NOT NULL, reason VARCHAR(32) NOT NULL, created BIGINT NOT NULL,
 PRIMARY KEY (pid, recipient), FOREIGN KEY (pid) REFERENCES projects (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS email_events (
 pid VARCHAR(64) NOT NULL, event VARCHAR(190) NOT NULL, created BIGINT NOT NULL,
 PRIMARY KEY (pid, event), KEY mail_event_age (created), FOREIGN KEY (pid) REFERENCES projects (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS licenses (
 id VARCHAR(64) NOT NULL, pid VARCHAR(64) NOT NULL, label VARCHAR(255) NOT NULL, mode VARCHAR(16) NOT NULL,
 subject VARCHAR(64) NULL, features VARCHAR(2048) NOT NULL, seats BIGINT NOT NULL, hardware VARCHAR(16) NOT NULL, pin VARCHAR(190) NULL,
 created BIGINT NOT NULL, expires BIGINT NULL, revoked BIGINT NULL, code_hash VARCHAR(64) NULL, code_until BIGINT NULL,
 PRIMARY KEY (id), UNIQUE KEY license_code (code_hash), KEY license_project (pid, created), KEY license_owner (pid, subject),
 FOREIGN KEY (pid) REFERENCES projects (id),
 CHECK (mode IN ('account','device','combined')), CHECK (seats BETWEEN 0 AND 25), CHECK (hardware IN ('off','required','pinned')),
 CHECK ((mode='account' AND seats=0 AND hardware='off') OR (mode<>'account' AND seats>0)),
 CHECK (mode<>'device' OR subject IS NULL),
 CHECK (hardware<>'pinned' OR (pin IS NOT NULL AND seats=1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS installations (
 id VARCHAR(64) NOT NULL, license VARCHAR(64) NOT NULL, credential VARCHAR(64) NOT NULL, fingerprint VARCHAR(64) NULL,
 name VARCHAR(255) NOT NULL, created BIGINT NOT NULL,
 PRIMARY KEY (id), UNIQUE KEY license_credential (license, credential), UNIQUE KEY one_hardware_seat (license, fingerprint),
 KEY installation_access (credential), FOREIGN KEY (license) REFERENCES licenses (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS license_events (
 id BIGINT NOT NULL AUTO_INCREMENT, license VARCHAR(64) NOT NULL, action VARCHAR(32) NOT NULL, seat VARCHAR(64) NULL, created BIGINT NOT NULL,
 PRIMARY KEY (id), KEY license_timeline (license, id), FOREIGN KEY (license) REFERENCES licenses (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS disk_settings (
 id BIGINT NOT NULL, budget_mb BIGINT NOT NULL, external_mb BIGINT NOT NULL, warn_pct BIGINT NOT NULL, crit_pct BIGINT NOT NULL, version BIGINT NOT NULL,
 PRIMARY KEY (id), CHECK (id = 1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS disk_history (
 day VARCHAR(10) NOT NULL, bytes BIGINT NOT NULL, PRIMARY KEY (day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS disk_cache (
 id BIGINT NOT NULL, measured_at BIGINT NOT NULL, snapshot MEDIUMTEXT NOT NULL, PRIMARY KEY (id), CHECK (id = 1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS crashes (
 pid VARCHAR(64) NOT NULL, app VARCHAR(40) NOT NULL, fingerprint VARCHAR(190) NOT NULL, message TEXT NOT NULL, stack MEDIUMTEXT NOT NULL,
 version VARCHAR(64) NOT NULL, platform VARCHAR(32) NOT NULL, total BIGINT NOT NULL, `first` BIGINT NOT NULL, `last` BIGINT NOT NULL,
 PRIMARY KEY (pid, app, fingerprint)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS crash_days (
 pid VARCHAR(64) NOT NULL, app VARCHAR(40) NOT NULL, day VARCHAR(10) NOT NULL, total BIGINT NOT NULL, PRIMARY KEY (pid, app, day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS idempotency (
 scope VARCHAR(190) NOT NULL, `key` VARCHAR(64) NOT NULL, hash VARCHAR(64) NOT NULL, state VARCHAR(16) NOT NULL, response MEDIUMTEXT NULL, created BIGINT NOT NULL,
 PRIMARY KEY (scope, `key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- Free trials (added after the first release). Same column order as the SQLite tables Trials.php creates on first use.
CREATE TABLE IF NOT EXISTS trial_settings (
 pid VARCHAR(64) NOT NULL, app VARCHAR(40) NOT NULL, enabled BIGINT NOT NULL, days BIGINT NOT NULL, features VARCHAR(2048) NOT NULL, updated BIGINT NOT NULL,
 PRIMARY KEY (pid, app)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS trials (
 id VARCHAR(64) NOT NULL, pid VARCHAR(64) NOT NULL, app VARCHAR(40) NOT NULL, installation VARCHAR(64) NOT NULL, fingerprint VARCHAR(64) NULL,
 subject VARCHAR(64) NULL, features VARCHAR(2048) NOT NULL, started BIGINT NOT NULL, expires BIGINT NOT NULL, cleared BIGINT NULL,
 PRIMARY KEY (id), KEY trial_list (pid, app, started)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS trial_claims (
 pid VARCHAR(64) NOT NULL, app VARCHAR(40) NOT NULL, kind VARCHAR(16) NOT NULL, digest VARCHAR(64) NOT NULL, trial VARCHAR(64) NOT NULL,
 PRIMARY KEY (pid, app, kind, digest), KEY trial_claim_owner (trial)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- Push notifications (FCM). Same column order as the SQLite tables Push.php creates on first use.
-- token is TEXT (a token may be up to 4096 bytes); lookups use token_hash. Index key lengths stay far below the 3072 byte limit.
CREATE TABLE IF NOT EXISTS push_devices (
 id BIGINT NOT NULL AUTO_INCREMENT, pid VARCHAR(64) NOT NULL, app VARCHAR(40) NOT NULL, installation VARCHAR(64) NOT NULL, token_hash VARCHAR(64) NOT NULL,
 token TEXT NOT NULL, platform VARCHAR(16) NOT NULL, app_version VARCHAR(32) NOT NULL, vkey VARCHAR(32) NOT NULL, locale VARCHAR(16) NOT NULL, subject VARCHAR(64) NULL,
 enabled BIGINT NOT NULL, created BIGINT NOT NULL, seen BIGINT NOT NULL,
 PRIMARY KEY (id), UNIQUE KEY push_token (pid, app, token_hash), KEY push_by_installation (pid, app, installation), KEY push_by_account (pid, app, subject)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS push_topics (
 pid VARCHAR(64) NOT NULL, app VARCHAR(40) NOT NULL, topic VARCHAR(40) NOT NULL, installation VARCHAR(64) NOT NULL, created BIGINT NOT NULL,
 PRIMARY KEY (pid, app, topic, installation), KEY push_topics_by_installation (pid, app, installation)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS push_messages (
 id VARCHAR(32) NOT NULL, pid VARCHAR(64) NOT NULL, app VARCHAR(40) NOT NULL, created BIGINT NOT NULL, audience TEXT NOT NULL, title VARCHAR(255) NOT NULL, body TEXT NOT NULL,
 data TEXT NOT NULL, link VARCHAR(512) NOT NULL, ttl BIGINT NOT NULL, priority VARCHAR(8) NOT NULL, state VARCHAR(16) NOT NULL, upto BIGINT NOT NULL, resume_id BIGINT NOT NULL,
 total BIGINT NOT NULL, targeted BIGINT NOT NULL, accepted BIGINT NOT NULL, failed BIGINT NOT NULL, removed BIGINT NOT NULL, lease BIGINT NOT NULL, finished BIGINT NULL, error VARCHAR(64) NULL,
 PRIMARY KEY (id), KEY push_message_list (pid, app, created)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS push_tokens_cache (
 pid VARCHAR(64) NOT NULL, credential VARCHAR(64) NOT NULL, token TEXT NOT NULL, expires BIGINT NOT NULL,
 PRIMARY KEY (pid)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- Feedback inbox and App data backups (added later): additive CREATE TABLE IF NOT EXISTS only, nothing existing is altered.
CREATE TABLE IF NOT EXISTS feedback_tickets (
 id VARCHAR(32) NOT NULL, pid VARCHAR(64) NOT NULL, app VARCHAR(40) NOT NULL, created BIGINT NOT NULL, updated BIGINT NOT NULL, kind VARCHAR(16) NOT NULL, status VARCHAR(16) NOT NULL,
 message TEXT NOT NULL, contact VARCHAR(254) NOT NULL, app_version VARCHAR(32) NOT NULL, platform VARCHAR(16) NOT NULL, locale VARCHAR(16) NOT NULL, extra TEXT NOT NULL,
 installation VARCHAR(64) NOT NULL, subject VARCHAR(64) NULL, digest VARCHAR(64) NOT NULL, labels VARCHAR(512) NOT NULL, note TEXT NOT NULL,
 unread BIGINT NOT NULL, replies BIGINT NOT NULL, files BIGINT NOT NULL,
 PRIMARY KEY (id), KEY feedback_list (pid, created), KEY feedback_by_installation (pid, app, installation), KEY feedback_by_account (pid, app, subject)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS feedback_replies (
 ticket VARCHAR(32) NOT NULL, n BIGINT NOT NULL, pid VARCHAR(64) NOT NULL, created BIGINT NOT NULL, body TEXT NOT NULL, mailed BIGINT NOT NULL,
 PRIMARY KEY (ticket, n)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS feedback_files (
 id VARCHAR(32) NOT NULL, ticket VARCHAR(32) NOT NULL, pid VARCHAR(64) NOT NULL, app VARCHAR(40) NOT NULL, name VARCHAR(140) NOT NULL, mime VARCHAR(32) NOT NULL,
 bytes BIGINT NOT NULL, created BIGINT NOT NULL,
 PRIMARY KEY (id), KEY feedback_files_by_ticket (ticket)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS app_backup_settings (
 pid VARCHAR(64) NOT NULL, app VARCHAR(40) NOT NULL, enabled BIGINT NOT NULL, max_bytes BIGINT NOT NULL, versions BIGINT NOT NULL, user_quota BIGINT NOT NULL, app_quota BIGINT NOT NULL,
 updated BIGINT NOT NULL,
 PRIMARY KEY (pid, app)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS app_backups (
 id VARCHAR(32) NOT NULL, pid VARCHAR(64) NOT NULL, app VARCHAR(40) NOT NULL, subject VARCHAR(64) NOT NULL, name VARCHAR(64) NOT NULL, version BIGINT NOT NULL,
 label VARCHAR(64) NOT NULL, checksum VARCHAR(64) NOT NULL, bytes BIGINT NOT NULL, created BIGINT NOT NULL,
 PRIMARY KEY (id), UNIQUE KEY app_backup_version (pid, app, subject, name, version), KEY app_backups_by_user (pid, app, subject)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS app_lifecycle (
 pid VARCHAR(64) NOT NULL, slug VARCHAR(40) NOT NULL, state VARCHAR(16) NOT NULL, changed BIGINT NOT NULL,
 purge_after BIGINT NULL, revoked_keys TEXT NOT NULL, was_enabled BIGINT NOT NULL,
 PRIMARY KEY (pid, slug), CHECK (state IN ('archived','pending_delete'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS storage_budget (
 id BIGINT NOT NULL, enabled BIGINT NOT NULL, quota_mb BIGINT NULL, reserve_mb BIGINT NULL, share_pct BIGINT NOT NULL,
 margin_mb BIGINT NOT NULL, version BIGINT NOT NULL, updated BIGINT NOT NULL,
 PRIMARY KEY (id), CHECK (id = 1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS app_local_limit (
 pid VARCHAR(64) NOT NULL, app VARCHAR(40) NOT NULL, mb BIGINT NOT NULL,
 PRIMARY KEY (pid, app), CHECK (mb >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- API key labels and last use (added 23 Dec 2026, migrations/2026-12-23-key-meta.mysql.sql).
CREATE TABLE IF NOT EXISTS key_meta (
 kid VARCHAR(64) NOT NULL, label VARCHAR(255) NOT NULL DEFAULT '', last_used BIGINT NULL,
 PRIMARY KEY (kid)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- Event insights (added 23 Dec 2026, migrations/2026-12-23-event-insights.mysql.sql).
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

-- Owner alerts (added 23 Dec 2026, migrations/2026-12-23-owner-alerts.mysql.sql).
CREATE TABLE IF NOT EXISTS owner_alerts (
 name VARCHAR(160) NOT NULL, value VARCHAR(255) NOT NULL, created BIGINT NOT NULL,
 PRIMARY KEY (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
