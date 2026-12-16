<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$dryRun = in_array('--dry-run', array_slice($argv, 1), true);
$arguments = array_values(array_filter(array_slice($argv, 1), static fn(string $argument): bool => $argument !== '--dry-run'));
if (count($arguments) > 0) {
    fwrite(STDERR, "Uso: php scripts/migrate.php [--dry-run]\n");
    exit(2);
}

$root = dirname(__DIR__);
require_once $root . '/db.php';
require_once $root . '/app/Core/MigrationRunner.php';

try {
    $migrations = (new MigrationRunner(get_db(), $root . '/migrations'))->run($dryRun);
    if ($migrations === []) {
        fwrite(STDOUT, "Nenhuma migration pendente.\n");
    } else {
        foreach ($migrations as $migration) {
            fwrite(STDOUT, ($dryRun ? 'Aplicaria: ' : 'Aplicada: ') . $migration . "\n");
        }
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'Falha no runner de migrations (' . get_class($e) . '): ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
