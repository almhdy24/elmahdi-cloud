-- Rollback of 2026-12-23-event-insights.mysql.sql. Deletes every event insight; event counts in usage_daily are not touched.
DROP TABLE IF EXISTS ev_firsts;
DROP TABLE IF EXISTS ev_uniques;
DROP TABLE IF EXISTS ev_active;
DROP TABLE IF EXISTS ev_installs;
DROP TABLE IF EXISTS ev_versions;
DROP TABLE IF EXISTS ev_props
