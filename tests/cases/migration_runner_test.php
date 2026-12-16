<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/Core/MigrationRunner.php';

return static function (): void {
    $directory = sys_get_temp_dir() . '/levelos-migrations-' . bin2hex(random_bytes(8));
    if (!mkdir($directory, 0700)) {
        throw new RuntimeException('Could not create temporary migration directory.');
    }

    try {
        $migration = $directory . '/2026-12-16-first.sql';
        file_put_contents($migration, "-- levelos:migration\nCREATE TABLE migration_probe (id INTEGER PRIMARY KEY, value TEXT NOT NULL);\n");
        file_put_contents($directory . '/2026-12-17-second.sql', "-- levelos:migration\nCREATE TABLE second_migration_probe (id INTEGER PRIMARY KEY);\n");
        file_put_contents($directory . '/2026-12-15-legacy.sql', "CREATE TABLE legacy_migration_probe (id INTEGER PRIMARY KEY);\n");

        $db = new PDO('sqlite::memory:');
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $runner = new MigrationRunner($db, $directory);

        test_assert_same(['2026-12-16-first.sql', '2026-12-17-second.sql'], $runner->run(), 'The runner must apply pending migrations in filename order.');
        test_assert_same(1, (int)$db->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'migration_probe'")->fetchColumn(), 'The migration SQL must execute.');
        test_assert_same(0, (int)$db->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'legacy_migration_probe'")->fetchColumn(), 'Unmarked legacy migrations must not be replayed.');
        $checksumQuery = $db->prepare('SELECT checksum FROM schema_migrations WHERE migration = ?');
        $checksumQuery->execute(['2026-12-16-first.sql']);
        test_assert_same(hash_file('sha256', $migration), $checksumQuery->fetchColumn(), 'Applied migrations must store their checksum.');
        test_assert_same([], $runner->run(), 'A second run must not reapply recorded migrations.');

        file_put_contents($migration, "-- levelos:migration\nCREATE TABLE changed_probe (id INTEGER PRIMARY KEY);\n");
        file_put_contents($directory . '/2026-12-17-pending.sql', "-- levelos:migration\nCREATE TABLE should_not_apply (id INTEGER PRIMARY KEY);\n");
        $checksumMismatch = false;
        try {
            $runner->run();
        } catch (RuntimeException $e) {
            $checksumMismatch = str_contains($e->getMessage(), 'checksum');
        }
        test_assert_true($checksumMismatch, 'A changed applied migration must be rejected.');
        test_assert_same(0, (int)$db->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'should_not_apply'")->fetchColumn(), 'A checksum mismatch must stop before applying later migrations.');

        $dryRunDb = new PDO('sqlite::memory:');
        $dryRunDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $dryRun = (new MigrationRunner($dryRunDb, $directory))->run(true);
        test_assert_same(['2026-12-16-first.sql', '2026-12-17-pending.sql', '2026-12-17-second.sql'], $dryRun, 'Dry-run must list pending managed migrations in filename order.');
        test_assert_same(0, (int)$dryRunDb->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'schema_migrations'")->fetchColumn(), 'Dry-run must not create or write the ledger.');
        test_assert_same(0, (int)$dryRunDb->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'migration_probe'")->fetchColumn(), 'Dry-run must not execute migration SQL.');

        $lockDbPath = $directory . '/lock.sqlite';
        $lockHolder = new PDO('sqlite:' . $lockDbPath);
        $contender = new PDO('sqlite:' . $lockDbPath);
        $contender->exec('PRAGMA busy_timeout = 1');
        $lockHolder->exec('BEGIN IMMEDIATE');
        $lockBlocked = false;
        try {
            (new MigrationRunner($contender, $directory))->run();
        } catch (PDOException) {
            $lockBlocked = true;
        } finally {
            $lockHolder->exec('ROLLBACK');
        }
        test_assert_true($lockBlocked, 'A concurrent SQLite writer must be blocked by the migration lock.');
        unset($lockHolder, $contender);
    } finally {
        foreach (glob($directory . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($directory);
    }
};
