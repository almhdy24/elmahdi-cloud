CREATE TABLE IF NOT EXISTS apps (
 pid TEXT NOT NULL REFERENCES projects, slug TEXT NOT NULL, name TEXT NOT NULL,
 platform TEXT NOT NULL, client TEXT NOT NULL, origin TEXT NOT NULL, enabled INTEGER NOT NULL,
 scopes TEXT NOT NULL, daily INTEGER NOT NULL, storage_mb INTEGER NOT NULL,
 ai_daily INTEGER NOT NULL, ai_budget INTEGER NOT NULL, mail_daily INTEGER NOT NULL,
 share_auth INTEGER NOT NULL, share_data INTEGER NOT NULL,
 UNIQUE(pid,platform,client), PRIMARY KEY(pid,slug)
);
CREATE TABLE IF NOT EXISTS app_keys (
 kid TEXT PRIMARY KEY REFERENCES keys, pid TEXT NOT NULL, app TEXT NOT NULL,
 FOREIGN KEY(pid,app) REFERENCES apps(pid,slug)
);
CREATE TABLE IF NOT EXISTS connectors (
 pid TEXT NOT NULL REFERENCES projects, service TEXT NOT NULL, settings TEXT NOT NULL,
 ciphertext TEXT NOT NULL, enabled INTEGER NOT NULL, updated INTEGER NOT NULL, PRIMARY KEY(pid,service)
);
CREATE TABLE IF NOT EXISTS ai_routes (
 pid TEXT NOT NULL, app TEXT NOT NULL, alias TEXT NOT NULL, provider TEXT NOT NULL, model TEXT NOT NULL,
 price_in INTEGER NOT NULL, price_out INTEGER NOT NULL, max_output INTEGER NOT NULL, enabled INTEGER NOT NULL,
 PRIMARY KEY(pid,app,alias), FOREIGN KEY(pid,app) REFERENCES apps(pid,slug)
);
CREATE TABLE IF NOT EXISTS usage_daily (
 pid TEXT NOT NULL, app TEXT NOT NULL, day TEXT NOT NULL, metric TEXT NOT NULL,
 count INTEGER NOT NULL DEFAULT 0, units_in INTEGER NOT NULL DEFAULT 0,
 units_out INTEGER NOT NULL DEFAULT 0, cost INTEGER NOT NULL DEFAULT 0, failures INTEGER NOT NULL DEFAULT 0,
 PRIMARY KEY(pid,app,day,metric)
);
CREATE INDEX IF NOT EXISTS usage_age ON usage_daily(day);
CREATE TABLE IF NOT EXISTS notices (
 id INTEGER PRIMARY KEY, pid TEXT NOT NULL, app TEXT NOT NULL, title TEXT NOT NULL,
 body TEXT NOT NULL, created INTEGER NOT NULL, expires INTEGER NOT NULL, active INTEGER NOT NULL,
 FOREIGN KEY(pid,app) REFERENCES apps(pid,slug)
);
CREATE INDEX IF NOT EXISTS notice_feed ON notices(pid,app,id);
CREATE TABLE IF NOT EXISTS remote_files (
 id TEXT PRIMARY KEY, pid TEXT NOT NULL, app TEXT NOT NULL, subject TEXT NOT NULL, name TEXT NOT NULL,
 mime TEXT NOT NULL, bytes INTEGER NOT NULL, checksum TEXT NOT NULL, state TEXT NOT NULL, created INTEGER NOT NULL,
 FOREIGN KEY(pid,app) REFERENCES apps(pid,slug)
);
CREATE INDEX IF NOT EXISTS remote_inventory ON remote_files(pid,app,subject,id);
CREATE TABLE IF NOT EXISTS remote_cleanup (id TEXT PRIMARY KEY, tries INTEGER NOT NULL DEFAULT 0, next_at INTEGER NOT NULL DEFAULT 0);
CREATE TABLE IF NOT EXISTS platform_version (id INTEGER PRIMARY KEY CHECK(id=1));
INSERT OR IGNORE INTO platform_version VALUES (1);
CREATE TABLE IF NOT EXISTS app_storage (
 pid TEXT NOT NULL, app TEXT NOT NULL, allowed_backends TEXT NOT NULL,
 default_storage TEXT CHECK(default_storage IN ('local','r2')), local_mb INTEGER NOT NULL CHECK(local_mb BETWEEN 0 AND 20),
 PRIMARY KEY(pid,app), FOREIGN KEY(pid,app) REFERENCES apps(pid,slug)
);
CREATE TABLE IF NOT EXISTS email_settings (
 pid TEXT NOT NULL, app TEXT NOT NULL, provider TEXT NOT NULL CHECK(provider IN ('resend','smtp','off')),
 sender TEXT NOT NULL, per_minute INTEGER NOT NULL, retries INTEGER NOT NULL, templates TEXT NOT NULL,
 PRIMARY KEY(pid,app), FOREIGN KEY(pid,app) REFERENCES apps(pid,slug)
);
CREATE TABLE IF NOT EXISTS email_log (
 pid TEXT NOT NULL REFERENCES projects, app TEXT NOT NULL, request TEXT NOT NULL, recipient TEXT NOT NULL,
 purpose TEXT NOT NULL, provider TEXT NOT NULL, message TEXT, status TEXT NOT NULL, attempts INTEGER NOT NULL DEFAULT 0,
 created INTEGER NOT NULL, updated INTEGER NOT NULL, PRIMARY KEY(pid,app,request), UNIQUE(pid,provider,message)
);
CREATE INDEX IF NOT EXISTS mail_rate ON email_log(pid,app,created);
CREATE INDEX IF NOT EXISTS mail_recent ON email_log(pid,created);
CREATE INDEX IF NOT EXISTS mail_age ON email_log(created);
CREATE TABLE IF NOT EXISTS email_suppression (
 pid TEXT NOT NULL REFERENCES projects, recipient TEXT NOT NULL, reason TEXT NOT NULL, created INTEGER NOT NULL,
 PRIMARY KEY(pid,recipient)
);
CREATE TABLE IF NOT EXISTS email_events (
 pid TEXT NOT NULL REFERENCES projects, event TEXT NOT NULL, created INTEGER NOT NULL, PRIMARY KEY(pid,event)
);
CREATE INDEX IF NOT EXISTS mail_event_age ON email_events(created);
CREATE INDEX IF NOT EXISTS usage_range ON usage_daily(pid,day,app);
CREATE TABLE IF NOT EXISTS app_lifecycle (
 pid TEXT NOT NULL, slug TEXT NOT NULL, state TEXT NOT NULL CHECK(state IN ('archived','pending_delete')), changed INTEGER NOT NULL,
 purge_after INTEGER, revoked_keys TEXT NOT NULL, was_enabled INTEGER NOT NULL, PRIMARY KEY(pid,slug)
);
