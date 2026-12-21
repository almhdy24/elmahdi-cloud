-- ROLLBACK for 2026-12-22-storage-budget.mysql.sql. NOT part of any normal import: run it by hand, on purpose.
-- WARNING: app_local_limit holds every Local limit above 20 MiB. Dropping it makes those apps fall back to the 20 MiB stored in app_storage
-- (their files stay; uploads are refused once an app has more than 20 MiB). Check first:  SELECT * FROM app_local_limit;
-- The code copes with missing tables: it behaves exactly as before the budget existed.
DROP TABLE IF EXISTS app_local_limit;
DROP TABLE IF EXISTS storage_budget;
