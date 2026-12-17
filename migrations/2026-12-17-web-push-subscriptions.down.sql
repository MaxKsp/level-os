-- Rollback manual da migration 2026-12-17-web-push-subscriptions.sql.
DROP TABLE IF EXISTS web_push_subscriptions;
DELETE FROM schema_migrations WHERE migration = '2026-12-17-web-push-subscriptions.sql';
