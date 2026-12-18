<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

fwrite(STDERR, "Comando substituido: use php scripts/migrate.php [--dry-run].\n");
exit(2);
