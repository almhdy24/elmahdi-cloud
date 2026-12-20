CREATE TABLE projects (
 id TEXT PRIMARY KEY, project TEXT NOT NULL, env TEXT NOT NULL, name TEXT NOT NULL,
 description TEXT NOT NULL DEFAULT '', enabled INTEGER NOT NULL DEFAULT 1,
 services TEXT NOT NULL DEFAULT '["config"]', quota INTEGER NOT NULL DEFAULT 5,
 version INTEGER NOT NULL DEFAULT 1, revision INTEGER NOT NULL DEFAULT 0,
 draft TEXT NOT NULL DEFAULT '[]', trashed_at INTEGER, purge_after INTEGER, purge_started INTEGER, UNIQUE(project,env)
);
CREATE TABLE keys (
 id TEXT PRIMARY KEY, pid TEXT NOT NULL REFERENCES projects, digest TEXT UNIQUE NOT NULL,
 scopes TEXT NOT NULL, kind TEXT NOT NULL, created INTEGER NOT NULL, revoked INTEGER
);
CREATE INDEX project_keys ON keys(pid,created);
CREATE TABLE releases (
 pid TEXT NOT NULL REFERENCES projects, revision INTEGER NOT NULL,
 body TEXT NOT NULL, reason TEXT NOT NULL, created INTEGER NOT NULL, PRIMARY KEY(pid,revision)
);
CREATE TABLE sessions (digest TEXT PRIMARY KEY, created INTEGER, seen INTEGER, expires INTEGER, idle INTEGER);
CREATE TABLE owner (id INTEGER PRIMARY KEY CHECK(id=1), step INTEGER DEFAULT -1);
INSERT INTO owner(id) VALUES(1);
CREATE TABLE audit (id INTEGER PRIMARY KEY, pid TEXT REFERENCES projects, action TEXT, created INTEGER);
CREATE INDEX project_events ON audit(pid,id);
PRAGMA user_version=1;
