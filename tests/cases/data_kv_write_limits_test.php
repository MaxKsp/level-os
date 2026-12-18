<?php
declare(strict_types=1);
require_once __DIR__ . '/../bootstrap.php';

$limitsModule = test_repo_root() . '/app/Modules/Data/DataKvLimits.php';
if (is_file($limitsModule)) require_once $limitsModule;

return static function (): void {
    test_assert_true(function_exists('data_kv_write_status'), 'The shared KV write-limit helper must exist.');
    test_assert_true(function_exists('data_kv_guarded_write'), 'The shared guarded KV write helper must exist.');
    test_assert_true(function_exists('data_kv_lock_user'), 'The per-user KV lock helper must exist.');

    $db = new PDO('sqlite::memory:');
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY)');
    $db->exec('INSERT INTO users (id) VALUES (7)');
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

    $db->exec('DELETE FROM kv_store');
    $guardedValue = '"guarded"';
    $callbackRan = false;
    $guardedSave = static function () use ($db, $guardedValue): void {
        $db->prepare('INSERT INTO kv_store (user_id, data_key, data_value) VALUES (?, ?, ?)')
            ->execute([7, 'guarded', $guardedValue]);
    };
    data_kv_guarded_write($db, 7, 'guarded', $guardedValue, static function () use (&$callbackRan, $guardedSave): void { $callbackRan = true; $guardedSave(); });
    test_assert_same(true, $callbackRan, 'A within-limit write must run under the per-user transaction.');
    test_assert_same($guardedValue, $db->query("SELECT data_value FROM kv_store WHERE data_key = 'guarded'")->fetchColumn(), 'The guarded callback must persist its value.');

    $db->exec('DELETE FROM kv_store');
    for ($i = 0; $i < DATA_KV_MAX_KEYS; $i++) $insert->execute([7, 'full-' . $i, '"x"']);
    $callbackRan = false;
    $guardedRejected = false;
    try {
        data_kv_guarded_write($db, 7, 'over-limit', $newValue, static function () use (&$callbackRan): void { $callbackRan = true; });
    } catch (DataKvLimitExceeded) {
        $guardedRejected = true;
    }
    test_assert_same(true, $guardedRejected, 'The guarded write must reject an over-limit key.');
    test_assert_same(false, $callbackRan, 'A rejected write must not invoke its persistence callback.');
    test_assert_same(DATA_KV_MAX_KEYS, $countRows(), 'A rejected guarded write must not change stored rows.');

    $mysqlLockDb = new KvLockSpyPdo();
    $mysqlLockDb->exec('CREATE TABLE users (id INTEGER PRIMARY KEY)');
    $mysqlLockDb->exec('INSERT INTO users (id) VALUES (7)');
    $mysqlLockDb->exec('CREATE TABLE kv_store (user_id INTEGER NOT NULL, data_key TEXT NOT NULL, data_value TEXT NOT NULL, PRIMARY KEY(user_id,data_key))');
    data_kv_guarded_write($mysqlLockDb, 7, 'locked', '"x"', static function () use ($mysqlLockDb): void {
        $mysqlLockDb->prepare('INSERT INTO kv_store (user_id,data_key,data_value) VALUES (?,?,?)')->execute([7,'locked','"x"']);
    });
    test_assert_true(
        count(array_filter($mysqlLockDb->queries, static fn(string $query): bool => str_contains($query, 'FROM users WHERE id = ? FOR UPDATE'))) === 1
            && count(array_filter($mysqlLockDb->queries, static fn(string $query): bool => str_contains($query, 'FROM kv_store') && str_contains($query, 'FOR UPDATE'))) === 1,
        'MySQL must lock the owning user and read aggregate limits from the current committed KV state.'
    );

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
    $guardedWrite = strpos($endpoint, 'data_kv_guarded_write(');
    $rejectResponse = strpos($endpoint, 'catch (DataKvLimitExceeded)');
    $rejectExit = strpos($endpoint, 'exit;', $rejectResponse === false ? 0 : $rejectResponse);
    test_assert_true(
        $guardedWrite !== false && $rejectResponse !== false && $rejectExit !== false
            && $guardedWrite < $rejectResponse && $rejectResponse < $rejectExit
            && str_contains($endpoint, "['error' => 'data_too_large']")
            && str_contains($endpoint, 'DATA_KV_MAX_KEYS')
            && str_contains($endpoint, 'DATA_KV_MAX_BYTES'),
        'api/data.php must return JSON 413 when the guarded KV write exceeds its aggregate limits.'
    );

    foreach ([
        'api/profile.php',
        'app/Modules/Finance/FinanceAuxiliaryKv.php',
        'app/Modules/Routine/RoutineService.php',
        'app/Modules/Nutrition/NutritionPlanService.php',
        'app/Modules/Nutrition/NutritionWorkspaceService.php',
        'app/Modules/Assistant/AssistantActionExecutor.php',
        'app/Modules/Assistant/AssistantService.php',
    ] as $path) {
        $source = (string)file_get_contents(test_repo_root() . '/' . $path);
        test_assert_true(
            str_contains($source, 'data_kv_guarded_write(') || str_contains($source, 'data_kv_lock_user('),
            $path . ' must serialize public KV writes with the per-user lock.'
        );
    }
    foreach (['api/profile.php', 'api/nutrition.php', 'api/nutrition-workspace.php', 'api/assistant.php'] as $path) {
        $source = (string)file_get_contents(test_repo_root() . '/' . $path);
        test_assert_true(str_contains($source, 'catch (DataKvLimitExceeded'), $path . ' must preserve HTTP 413 for KV limit failures.');
    }
    $assistantService = (string)file_get_contents(test_repo_root() . '/app/Modules/Assistant/AssistantService.php');
    foreach (['$this->executor->execute(', '$this->executor->undo('] as $operation) {
        $offset = 0;
        while (($position = strpos($assistantService, $operation, $offset)) !== false) {
            test_assert_true(
                strrpos(substr($assistantService, 0, $position), 'data_kv_lock_user(') !== false,
                'Assistant mutations must acquire the user KV lock before touching finance or nutrition records.'
            );
            $offset = $position + strlen($operation);
        }
    }

    $importLock = strpos($import, 'data_kv_lock_user(');
    test_assert_true(
        $transaction !== false && $importLock !== false && $deleteExisting !== false
            && $transaction < $importLock && $importLock < $deleteExisting,
        'Import must hold the per-user lock before deleting or restoring KV rows.'
    );
};

final class KvLockSpyPdo extends PDO {
    public string $lastQuery = '';
    /** @var list<string> */
    public array $queries = [];

    public function __construct() {
        parent::__construct('sqlite::memory:');
        $this->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    }

    public function getAttribute(int $attribute): mixed {
        return $attribute === PDO::ATTR_DRIVER_NAME ? 'mysql' : parent::getAttribute($attribute);
    }

    public function prepare(string $query, array $options = []): PDOStatement|false {
        $this->lastQuery = $query;
        $this->queries[] = $query;
        $query = str_replace(' FOR UPDATE', '', $query);
        $query = str_replace('OCTET_LENGTH(data_value)', 'LENGTH(CAST(data_value AS BLOB))', $query);
        return parent::prepare($query, $options);
    }
}
