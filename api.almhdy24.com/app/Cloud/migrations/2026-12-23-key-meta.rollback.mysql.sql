-- Rollback of 2026-12-23-key-meta.mysql.sql. Deletes every key label and last-use date; the keys themselves are not touched.
DROP TABLE IF EXISTS key_meta
