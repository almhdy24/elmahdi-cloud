CREATE TABLE users (
 id TEXT PRIMARY KEY, email TEXT NOT NULL UNIQUE, name TEXT, password TEXT NOT NULL, active INTEGER DEFAULT 1,
 created INTEGER, verified INTEGER DEFAULT 0
);
CREATE TABLE tokens (access TEXT PRIMARY KEY, refresh TEXT UNIQUE, subject TEXT REFERENCES users ON DELETE CASCADE,
 expires INTEGER, until_at INTEGER, device TEXT, id TEXT UNIQUE);
CREATE INDEX user_tokens ON tokens(subject);
CREATE TABLE challenges (digest TEXT PRIMARY KEY, subject TEXT REFERENCES users, purpose TEXT, expires INTEGER, UNIQUE(subject,purpose));
CREATE TABLE collections (name TEXT PRIMARY KEY, schema_json TEXT);
CREATE TABLE documents (
 id TEXT PRIMARY KEY, collection TEXT REFERENCES collections, subject TEXT NOT NULL, data TEXT NOT NULL,
 revision INTEGER DEFAULT 1, updated INTEGER
);
CREATE INDEX collection_page ON documents(collection,id);
CREATE INDEX user_page ON documents(collection,subject,id);
CREATE TABLE files (
 id TEXT PRIMARY KEY, subject TEXT NOT NULL, name TEXT NOT NULL, folder TEXT, mime TEXT, bytes INTEGER,
 public INTEGER DEFAULT 0, body BLOB NOT NULL, created INTEGER
);
CREATE INDEX user_files ON files(subject,id);
PRAGMA user_version=1;
