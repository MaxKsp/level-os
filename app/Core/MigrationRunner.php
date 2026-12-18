<?php
declare(strict_types=1);

final class MigrationRunner {
    private const MYSQL_LOCK_NAME = 'levelos_migrations';
    private const MANAGED_MARKER = '-- levelos:migration';

    public function __construct(
        private readonly PDO $db,
        private readonly string $directory,
    ) {}

    /** @return list<string> */
    public function run(bool $dryRun = false): array {
        $driver = (string)$this->db->getAttribute(PDO::ATTR_DRIVER_NAME);
        if (!in_array($driver, ['mysql', 'sqlite'], true)) {
            throw new RuntimeException('Migration runner supports only MySQL and SQLite.');
        }

        $migrations = $this->discoverMigrations();
        $locked = false;
        $transaction = false;

        try {
            if (!$dryRun && $driver === 'mysql') {
                $this->acquireMysqlLock();
                $locked = true;
            } elseif (!$dryRun) {
                if ($this->db->inTransaction()) {
                    throw new RuntimeException('Migration runner cannot use an existing transaction.');
                }
                $this->db->exec('BEGIN IMMEDIATE');
                $transaction = true;
            }

            $hasLedger = $this->ledgerExists($driver);
            if ($hasLedger) {
                $this->assertLedgerMatches($migrations);
            } elseif (!$dryRun) {
                $this->createLedger($driver);
            }

            $pending = array_values(array_filter(
                $migrations,
                fn(array $migration): bool => !$this->isApplied($migration['name'], $hasLedger),
            ));

            if ($dryRun) {
                return array_column($pending, 'name');
            }

            $applied = [];
            foreach ($pending as $migration) {
                $this->applyMigration($migration);
                $applied[] = $migration['name'];
            }

            if ($transaction) {
                $this->db->exec('COMMIT');
                $transaction = false;
            }
            return $applied;
        } catch (Throwable $e) {
            if ($transaction && $this->db->inTransaction()) {
                $this->db->exec('ROLLBACK');
            }
            throw $e;
        } finally {
            if ($locked) {
                $this->db->query("SELECT RELEASE_LOCK('" . self::MYSQL_LOCK_NAME . "')");
            }
        }
    }

    /** @return list<array{name:string, checksum:string, sql:string}> */
    private function discoverMigrations(): array {
        if (!is_dir($this->directory)) {
            throw new RuntimeException('Migration directory does not exist.');
        }

        $paths = glob(rtrim($this->directory, '/\\') . '/*.sql') ?: [];
        sort($paths, SORT_STRING);
        $migrations = [];
        foreach ($paths as $path) {
            $sql = file_get_contents($path);
            if (!is_string($sql)) {
                throw new RuntimeException('Could not read migration: ' . basename($path));
            }
            $firstLine = strtok($sql, "\r\n");
            if (trim((string)$firstLine) !== self::MANAGED_MARKER) {
                continue;
            }

            $name = basename($path);
            if (strlen($name) > 191 || trim($sql) === '') {
                throw new RuntimeException('Invalid migration file: ' . $name);
            }
            $migrations[] = ['name' => $name, 'checksum' => hash('sha256', $sql), 'sql' => $sql];
        }
        return $migrations;
    }

    private function ledgerExists(string $driver): bool {
        if ($driver === 'sqlite') {
            $stmt = $this->db->prepare("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'schema_migrations'");
            $stmt->execute();
            return $stmt->fetchColumn() !== false;
        }

        $stmt = $this->db->prepare('SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?');
        $stmt->execute(['schema_migrations']);
        return $stmt->fetchColumn() !== false;
    }

    /** @param list<array{name:string, checksum:string, sql:string}> $migrations */
    private function assertLedgerMatches(array $migrations): void {
        $stmt = $this->db->query('SELECT migration, checksum, status FROM schema_migrations');
        $recorded = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $recorded[(string)$row['migration']] = $row;
        }

        foreach ($migrations as $migration) {
            $row = $recorded[$migration['name']] ?? null;
            if ($row === null) {
                continue;
            }
            if (!hash_equals((string)$row['checksum'], $migration['checksum'])) {
                throw new RuntimeException('Migration checksum mismatch: ' . $migration['name']);
            }
            if ((string)$row['status'] !== 'applied') {
                throw new RuntimeException('Migration is not complete; inspect the ledger: ' . $migration['name']);
            }
        }
    }

    private function isApplied(string $name, bool $hasLedger): bool {
        if (!$hasLedger) {
            return false;
        }
        $stmt = $this->db->prepare("SELECT 1 FROM schema_migrations WHERE migration = ? AND status = 'applied'");
        $stmt->execute([$name]);
        return $stmt->fetchColumn() !== false;
    }

    private function createLedger(string $driver): void {
        if ($driver === 'sqlite') {
            $this->db->exec('CREATE TABLE IF NOT EXISTS schema_migrations (
                migration VARCHAR(191) NOT NULL PRIMARY KEY,
                checksum CHAR(64) NOT NULL,
                status VARCHAR(16) NOT NULL,
                started_at DATETIME NOT NULL,
                applied_at DATETIME NULL,
                execution_ms INTEGER NULL,
                error_class VARCHAR(64) NULL
            )');
            return;
        }

        $this->db->exec('CREATE TABLE IF NOT EXISTS schema_migrations (
            migration VARCHAR(191) NOT NULL PRIMARY KEY,
            checksum CHAR(64) NOT NULL,
            status VARCHAR(16) NOT NULL,
            started_at DATETIME NOT NULL,
            applied_at DATETIME NULL,
            execution_ms INT UNSIGNED NULL,
            error_class VARCHAR(64) NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    }

    /** @param array{name:string, checksum:string, sql:string} $migration */
    private function applyMigration(array $migration): void {
        $startedAt = gmdate('Y-m-d H:i:s');
        $insert = $this->db->prepare("INSERT INTO schema_migrations (migration, checksum, status, started_at) VALUES (?, ?, 'running', ?)");
        $insert->execute([$migration['name'], $migration['checksum'], $startedAt]);
        $started = hrtime(true);

        try {
            $this->db->exec($migration['sql']);
            $update = $this->db->prepare("UPDATE schema_migrations SET status = 'applied', applied_at = ?, execution_ms = ?, error_class = NULL WHERE migration = ?");
            $update->execute([gmdate('Y-m-d H:i:s'), (int)((hrtime(true) - $started) / 1_000_000), $migration['name']]);
        } catch (Throwable $e) {
            $update = $this->db->prepare("UPDATE schema_migrations SET status = 'failed', error_class = ? WHERE migration = ?");
            $update->execute([substr(get_class($e), 0, 64), $migration['name']]);
            throw new RuntimeException('Migration failed: ' . $migration['name'] . ' (' . get_class($e) . ')', 0, $e);
        }
    }

    private function acquireMysqlLock(): void {
        $stmt = $this->db->query("SELECT GET_LOCK('" . self::MYSQL_LOCK_NAME . "', 30)");
        if ((int)$stmt->fetchColumn() !== 1) {
            throw new RuntimeException('Could not acquire the migration lock.');
        }
    }
}
