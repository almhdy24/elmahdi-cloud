CREATE TABLE IF NOT EXISTS licenses (
 id TEXT PRIMARY KEY, pid TEXT NOT NULL REFERENCES projects,
 label TEXT NOT NULL, mode TEXT NOT NULL CHECK(mode IN ('account','device','combined')),
 subject TEXT, features TEXT NOT NULL,
 seats INTEGER NOT NULL CHECK(seats BETWEEN 0 AND 25),
 hardware TEXT NOT NULL CHECK(hardware IN ('off','required','pinned')), pin TEXT,
 created INTEGER NOT NULL, expires INTEGER, revoked INTEGER,
 code_hash TEXT UNIQUE, code_until INTEGER,
 CHECK((mode='account' AND seats=0 AND hardware='off') OR (mode!='account' AND seats>0)),
 CHECK(mode!='device' OR subject IS NULL),
 CHECK(hardware!='pinned' OR (pin IS NOT NULL AND seats=1))
);
CREATE INDEX IF NOT EXISTS license_project ON licenses(pid,created);
CREATE INDEX IF NOT EXISTS license_owner ON licenses(pid,subject);
CREATE TABLE IF NOT EXISTS installations (
 id TEXT PRIMARY KEY, license TEXT NOT NULL REFERENCES licenses, credential TEXT NOT NULL,
 fingerprint TEXT, name TEXT NOT NULL, created INTEGER NOT NULL, UNIQUE(license,credential)
);
CREATE INDEX IF NOT EXISTS installation_access ON installations(credential);
CREATE UNIQUE INDEX IF NOT EXISTS one_hardware_seat ON installations(license,fingerprint);
CREATE TABLE IF NOT EXISTS license_events (
 id INTEGER PRIMARY KEY, license TEXT NOT NULL REFERENCES licenses, action TEXT NOT NULL,
 seat TEXT, created INTEGER NOT NULL
);
CREATE INDEX IF NOT EXISTS license_timeline ON license_events(license,id);

