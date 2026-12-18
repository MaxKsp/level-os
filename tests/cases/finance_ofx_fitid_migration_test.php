<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';

return static function (): void {
    $root = test_repo_root();
    $schema = file_get_contents($root . '/schema.sql');
    $up = file_get_contents($root . '/migrations/2026-12-17-finance-ofx-fitid.sql');
    $down = file_get_contents($root . '/migrations/2026-12-17-finance-ofx-fitid.down.sql');
    $contract = require $root . '/config/schema-contract.php';

    test_assert_true(is_string($schema) && str_contains($schema, 'uq_transactions_user_account_fitid (user_id, account_id, fitid)'), 'Fresh schema must enforce account-scoped FITID uniqueness.');
    test_assert_true(is_string($up) && str_starts_with($up, "-- levelos:migration\n"), 'The additive migration must be managed by the migration runner.');
    test_assert_true(str_contains($up, 'ADD COLUMN fitid') && str_contains($up, 'ADD UNIQUE INDEX uq_transactions_user_account_fitid'), 'The migration must add FITID storage and its unique index.');
    test_assert_true(is_string($down) && str_contains($down, 'DROP INDEX uq_transactions_user_account_fitid') && str_contains($down, 'DROP COLUMN fitid'), 'The down migration must remove the FITID index and column.');
    test_assert_true(isset($contract['transactions']['columns']['fitid']), 'The schema contract must require transactions.fitid.');
    test_assert_true(in_array(
        ['name' => 'uq_transactions_user_account_fitid', 'columns' => ['user_id', 'account_id', 'fitid'], 'unique' => true],
        $contract['transactions']['indexes'],
        true
    ), 'The schema contract must describe the account-scoped unique index.');
};
