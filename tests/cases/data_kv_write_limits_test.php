<?php
declare(strict_types=1);
require_once __DIR__ . '/../bootstrap.php';

$limitsModule = test_repo_root() . '/app/Modules/Data/DataKvLimits.php';
if (is_file($limitsModule)) require_once $limitsModule;

return static function (): void {
    test_assert_true(function_exists('data_kv_write_status'), 'The shared KV write-limit helper must exist.');

    $db = new PDO('sqlite::memory:');
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->exec('CREATE TABLE kv_store (user_id INTEGER NOT NULL, data_key TEXT NOT NULL, data_value TEXT NOT NULL, PRIMARY KEY (user_id, data_key))');
    $insert = $db->prepare('INSERT INTO kv_store (user_id, data_key, data_value) VALUES (?, ?, ?)');
    $countRows = static fn(): int => (int)$db->query('SELECT COUNT(*) FROM kv_store')->fetchColumn();

    for ($i = 0; $i < DATA_KV_MAX_KEYS - 1; $i++) {
        $insert->execute([7, 'key-' . $i, '"x"']);
    }
    $newValue = '"x"';
    test_assert_same(200, data_kv_write_status($db, 7, 'at-key-limit', $newValue), 'The 500th public key must be allowed.');
    $insert->execute([7, 'at-key-limit', $newValue]);
    test_assert_same(DATA_KV_MAX_KEYS, $countRows(), 'The test fixture must reach the exact key limit.');
    test_assert_same(200, data_kv_write_status($db, 7, 'key-0', '"y"'), 'Updating an existing key must not count as a new key.');

    test_assert_same(413, data_kv_write_status($db, 7, 'over-key-limit', $newValue), 'The 501st public key must be rejected with 413.');
    test_assert_same(DATA_KV_MAX_KEYS, $countRows(), 'A rejected key-limit write must not persist a row.');

    $db->exec('DELETE FROM kv_store');
    $existingBytes = DATA_KV_MAX_BYTES - strlen($newValue);
    $existingJson = json_encode(str_repeat('a', $existingBytes - 2));
    $insert->execute([7, 'large-existing-value', $existingJson]);
    test_assert_same(DATA_KV_MAX_BYTES, strlen($existingJson) + strlen($newValue), 'The test fixture must reach the exact byte limit.');
    test_assert_same(200, data_kv_write_status($db, 7, 'at-byte-limit', $newValue), 'A write reaching exactly 2 MiB must be allowed.');
    $insert->execute([7, 'at-byte-limit', $newValue]);
    $beforeRejectedWrite = $countRows();

    test_assert_same(413, data_kv_write_status($db, 7, 'over-byte-limit', $newValue), 'A write exceeding 2 MiB must be rejected with 413.');
    test_assert_same($beforeRejectedWrite, $countRows(), 'A rejected byte-limit write must not persist a row.');

    test_assert_true(function_exists('data_kv_payload_status'), 'Backup validation must reuse the shared KV aggregate limits.');
    test_assert_same(200, data_kv_payload_status([str_repeat('x', DATA_KV_MAX_BYTES)]), 'A restored KV payload at exactly 2 MiB must be allowed.');
    test_assert_same(413, data_kv_payload_status([str_repeat('x', DATA_KV_MAX_BYTES), 'x']), 'A restored KV payload above 2 MiB must be rejected.');
    test_assert_same(413, data_kv_payload_status(array_fill(0, DATA_KV_MAX_KEYS + 1, 'x')), 'A restored payload above 500 KV keys must be rejected.');

    $import = (string)file_get_contents(test_repo_root() . '/api/import.php');
    $aggregateCheck = strpos($import, 'data_kv_payload_status(');
    $transaction = strpos($import, '$db->beginTransaction();');
    $deleteExisting = strpos($import, '$deleteKv->execute([$uid]);');
    test_assert_true(
        $aggregateCheck !== false && $transaction !== false && $deleteExisting !== false
            && $aggregateCheck < $transaction && $transaction < $deleteExisting
            && str_contains($import, '!isset(FINANCE_SETS[$key])')
            && str_contains($import, "['error' => 'backup_data_too_large']"),
        'Import must reject an oversized public KV aggregate before the restore transaction deletes existing data.'
    );

    $endpoint = (string)file_get_contents(test_repo_root() . '/api/data.php');
    $limitCheck = strpos($endpoint, 'data_kv_write_status(');
    $rejectResponse = strpos($endpoint, "http_response_code(413)", $limitCheck === false ? 0 : $limitCheck);
    $rejectExit = strpos($endpoint, 'exit;', $rejectResponse === false ? 0 : $rejectResponse);
    $auxSave = strpos($endpoint, 'finance_auxiliary_kv_save(', $limitCheck === false ? 0 : $limitCheck);
    $genericSave = strpos($endpoint, 'INSERT INTO kv_store', $limitCheck === false ? 0 : $limitCheck);
    $savePositions = array_filter([$auxSave, $genericSave], static fn($position) => $position !== false);
    $firstSave = $savePositions === [] ? false : min($savePositions);
    test_assert_true(
        $limitCheck !== false && $rejectResponse !== false && $rejectExit !== false && $firstSave !== false
            && $limitCheck < $rejectResponse && $rejectResponse < $rejectExit && $rejectExit < $firstSave
            && str_contains($endpoint, "['error' => 'data_too_large']")
            && str_contains($endpoint, 'DATA_KV_MAX_KEYS')
            && str_contains($endpoint, 'DATA_KV_MAX_BYTES'),
        'api/data.php must return JSON 413 before either KV persistence path.'
    );
};
