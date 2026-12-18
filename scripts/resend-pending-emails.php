<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/db.php';
require_once dirname(__DIR__) . '/app/Modules/Email/EmailBootstrap.php';

try {
    $result = email_outbox(get_db())->deliverPending(100);
    printf(
        "Tentativas: %d; enviados: %d; descartados: %d; falhas: %d\n",
        $result['attempted'],
        $result['sent'],
        $result['discarded'],
        $result['failed'],
    );
    exit($result['failed'] === 0 ? 0 : 1);
} catch (Throwable $e) {
    fwrite(STDERR, 'Reenvio de e-mails indisponível (' . get_class($e) . ').' . PHP_EOL);
    exit(1);
}
