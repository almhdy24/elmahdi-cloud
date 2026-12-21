-- ROLLBACK for 2026-12-21-app-lifecycle.mysql.sql. NOT part of any normal import: run it by hand, on purpose.
-- WARNING: this deletes the archive/pending-deletion records. While a row exists the app is hidden from the console and its keys
-- stay revoked. Before running it, restore every archived app in the console (Apps > Restore) so that no row is left.
-- Check first (must return 0):  SELECT COUNT(*) FROM app_lifecycle;
-- The code copes with a missing table (archive actions then answer 409 schema_outdated; everything else works).
DROP TABLE IF EXISTS app_lifecycle;
