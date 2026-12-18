<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';

return static function (): void {
    $root = test_repo_root();
    $migration = file_get_contents($root . '/migrations/2026-12-17-web-push-subscriptions.sql');
    $rollback = file_get_contents($root . '/migrations/2026-12-17-web-push-subscriptions.down.sql');
    $schema = file_get_contents($root . '/schema.sql');
    $backup = require $root . '/config/backup-contract.php';

    test_assert_true(is_string($migration) && str_starts_with($migration, "-- levelos:migration\n"), 'Web Push migration must be managed by the migration runner.');
    test_assert_true(str_contains($migration, 'CREATE TABLE IF NOT EXISTS web_push_subscriptions'), 'Migration must create the subscription table.');
    test_assert_true(str_contains($migration, 'UNIQUE INDEX uq_web_push_user_endpoint (user_id, endpoint_hash)'), 'Subscriptions must be unique per user and endpoint.');
    test_assert_true(str_contains($migration, 'FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE'), 'Deleting a user must remove their subscriptions.');
    test_assert_true(is_string($rollback) && str_contains($rollback, 'DROP TABLE IF EXISTS web_push_subscriptions'), 'Rollback must remove the subscription table.');
    test_assert_true(is_string($rollback) && str_contains($rollback, "DELETE FROM schema_migrations WHERE migration = '2026-12-17-web-push-subscriptions.sql'"), 'Rollback must remove its migration ledger entry.');
    test_assert_true(is_string($schema) && str_contains($schema, 'CREATE TABLE IF NOT EXISTS web_push_subscriptions'), 'Fresh schema must include Web Push subscriptions.');
    test_assert_same('ephemeral', $backup['tables']['web_push_subscriptions']['kind'] ?? null, 'Push subscriptions must be excluded from portable backups.');
    test_assert_true(!in_array('web_push_subscriptions', $backup['table_order'] ?? [], true), 'Push subscriptions must not appear in backup table order.');
};
