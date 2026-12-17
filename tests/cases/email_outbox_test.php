<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/Core/TokenCrypto.php';
require_once dirname(__DIR__, 2) . '/app/Modules/Email/EmailBootstrap.php';

return static function (): void {
    $previousKey = getenv('LEVELOS_EMAIL_OUTBOX_KEY');
    $configuredKey = base64_encode(random_bytes(32));
    putenv('LEVELOS_EMAIL_OUTBOX_KEY=' . $configuredKey);
    try {
        $configuredCrypto = email_outbox_crypto();
        $keyProbe = bin2hex(random_bytes(32));
        test_assert_same(
            $keyProbe,
            $configuredCrypto->decrypt($configuredCrypto->encrypt($keyProbe, 7, 'email_outbox', 'verification'), 7, 'email_outbox', 'verification'),
            'The configured email outbox key must encrypt and recover tokens.'
        );
    } finally {
        if ($previousKey === false) {
            putenv('LEVELOS_EMAIL_OUTBOX_KEY');
        } else {
            putenv('LEVELOS_EMAIL_OUTBOX_KEY=' . $previousKey);
        }
    }

    $db = new PDO('sqlite::memory:');
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->exec('CREATE TABLE users (
        id INTEGER PRIMARY KEY,
        email TEXT NOT NULL,
        email_verified_at TEXT NULL,
        email_verify_token TEXT NULL
    )');
    $db->exec('CREATE TABLE kv_store (
        user_id INTEGER NOT NULL,
        data_key TEXT NOT NULL,
        data_value TEXT NOT NULL,
        PRIMARY KEY (user_id, data_key)
    )');
    $db->exec('CREATE TABLE password_reset_tokens (
        id INTEGER PRIMARY KEY,
        user_id INTEGER NOT NULL,
        token_hash TEXT NOT NULL,
        expires_at TEXT NOT NULL,
        used_at TEXT NULL
    )');
    $db->exec("CREATE TABLE email_delivery_outbox (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id INTEGER NOT NULL,
        event_type TEXT NOT NULL,
        recipient_email TEXT NOT NULL,
        token_hash TEXT NOT NULL,
        token_ciphertext TEXT NOT NULL,
        expires_at INTEGER NOT NULL,
        status TEXT NOT NULL DEFAULT 'pending',
        claim_token TEXT NULL,
        claim_expires_at INTEGER NULL,
        created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE (user_id, event_type)
    )");

    $userId = 7;
    $token = bin2hex(random_bytes(32));
    $tokenHash = hash('sha256', $token);
    $expiresAt = time() + 3600;
    $db->prepare('INSERT INTO users (id, email, email_verify_token) VALUES (?, ?, ?)')
        ->execute([$userId, 'max@example.com', $tokenHash]);
    $db->prepare('INSERT INTO kv_store (user_id, data_key, data_value) VALUES (?, ?, ?)')
        ->execute([$userId, '_email_verify_expires_at', json_encode($expiresAt)]);

    $crypto = new TokenCrypto(base64_encode(random_bytes(32)));
    $requests = [];
    $outbox = new EmailOutbox(
        $db,
        $crypto,
        static function (string $to, array $message, string $idempotencyKey) use (&$requests, $token): bool {
            $requests[] = compact('to', 'message', 'idempotencyKey');
            throw new RuntimeException('Provider error containing sensitive marker: ' . $token);
        },
    );
    $outbox->enqueue($userId, 'verification', 'max@example.com', $token, $expiresAt);

    $stored = $db->query('SELECT token_hash, token_ciphertext FROM email_delivery_outbox')->fetch(PDO::FETCH_ASSOC);
    test_assert_same($tokenHash, $stored['token_hash'], 'The outbox must retain only the token digest in searchable form.');
    test_assert_true(!str_contains($stored['token_ciphertext'], $token), 'The recoverable token must be encrypted at rest.');

    $errorLog = tempnam(sys_get_temp_dir(), 'levelos-email-outbox-');
    test_assert_true(is_string($errorLog), 'The test must create a temporary error log.');
    $previousErrorLog = ini_get('error_log');
    ini_set('error_log', $errorLog);
    try {
        $failed = $outbox->deliverPending();
        $logged = (string)file_get_contents($errorLog);
    } finally {
        ini_set('error_log', is_string($previousErrorLog) ? $previousErrorLog : '');
        unlink($errorLog);
    }
    test_assert_same(['attempted' => 1, 'sent' => 0, 'discarded' => 0, 'failed' => 1], $failed, 'A failed send must remain retryable.');
    test_assert_true(!str_contains($logged, $token), 'A provider exception must not put the bearer token into PHP logs.');
    test_assert_true(!str_contains(json_encode($failed), $token), 'Failure results must not expose the token to CLI output.');
    test_assert_same(1, (int)$db->query('SELECT COUNT(*) FROM email_delivery_outbox')->fetchColumn(), 'A failed send must not clear the durable pending row.');
    test_assert_same('pending', $db->query('SELECT status FROM email_delivery_outbox')->fetchColumn(), 'A failed send must release its claim for an immediate retry.');
    test_assert_true(str_contains($requests[0]['message']['text'], 'token=' . $token), 'The retry must use the original current token.');

    $nestedToken = bin2hex(random_bytes(32));
    $nestedHash = hash('sha256', $nestedToken);
    $db->prepare('INSERT INTO users (id, email, email_verify_token) VALUES (?, ?, ?)')
        ->execute([8, 'nested@example.com', $nestedHash]);
    $db->prepare('INSERT INTO kv_store (user_id, data_key, data_value) VALUES (?, ?, ?)')
        ->execute([8, '_email_verify_expires_at', json_encode($expiresAt)]);
    $nestedOutboxResult = null;
    $nestedSendAttempts = 0;
    $reentrantOutbox = null;
    $reentrantOutbox = new EmailOutbox($db, $crypto, static function () use (&$reentrantOutbox, &$nestedOutboxResult, &$nestedSendAttempts): bool {
        $nestedSendAttempts++;
        if ($nestedSendAttempts === 1) $nestedOutboxResult = $reentrantOutbox->deliverPending(1, 8, 'verification');
        return true;
    });
    $reentrantOutbox->enqueue(8, 'verification', 'nested@example.com', $nestedToken, $expiresAt);
    $reentrantResult = $reentrantOutbox->deliverPending(1, 8, 'verification');
    test_assert_same(1, $nestedSendAttempts, 'A pending row already claimed by another worker must not be sent twice.');
    test_assert_same(['attempted' => 0, 'sent' => 0, 'discarded' => 0, 'failed' => 0], $nestedOutboxResult,
        'A concurrent delivery must skip the row while its durable claim is live.');
    test_assert_same(1, $reentrantResult['sent'], 'The worker holding the claim must complete the delivery.');
    test_assert_same(0, (int)$db->query('SELECT COUNT(*) FROM email_delivery_outbox WHERE user_id = 8')->fetchColumn(),
        'A successfully claimed delivery must clear only its own pending row.');

    $leaseToken = bin2hex(random_bytes(32));
    $leaseHash = hash('sha256', $leaseToken);
    $db->prepare('UPDATE users SET email_verify_token = ? WHERE id = 8')->execute([$leaseHash]);
    $db->prepare('UPDATE kv_store SET data_value = ? WHERE user_id = 8 AND data_key = ?')
        ->execute([json_encode($expiresAt), '_email_verify_expires_at']);
    $reentrantOutbox->enqueue(8, 'verification', 'nested@example.com', $leaseToken, $expiresAt);
    $db->prepare("UPDATE email_delivery_outbox SET status = 'claimed', claim_token = ?, claim_expires_at = ? WHERE user_id = 8")
        ->execute([str_repeat('a', 32), time() - 1]);
    $expiredLeaseOutbox = new EmailOutbox($db, $crypto, static fn(): bool => true);
    $expiredLease = $expiredLeaseOutbox->deliverPending(1, 8, 'verification');
    test_assert_same(1, $expiredLease['sent'], 'An expired durable claim must be recoverable by another worker.');

    $sentRequests = [];
    $successfulOutbox = new EmailOutbox(
        $db,
        $crypto,
        static function (string $to, array $message, string $idempotencyKey) use (&$sentRequests): bool {
            $sentRequests[] = compact('to', 'message', 'idempotencyKey');
            return true;
        },
    );
    $retried = $successfulOutbox->deliverPending();
    test_assert_same(1, $retried['sent'], 'A successful retry must be counted as sent.');
    test_assert_same(0, (int)$db->query('SELECT COUNT(*) FROM email_delivery_outbox')->fetchColumn(), 'A successful retry must clear its pending row.');
    test_assert_true(str_contains($sentRequests[0]['message']['text'], 'token=' . $token), 'The successful retry must render the original token into the verification link.');

    $rotatedToken = bin2hex(random_bytes(32));
    $rotatedHash = hash('sha256', $rotatedToken);
    $rotatedExpiresAt = time() + 7200;
    $db->prepare('UPDATE users SET email_verify_token = ? WHERE id = ?')->execute([$rotatedHash, $userId]);
    $db->prepare('UPDATE kv_store SET data_value = ? WHERE user_id = ? AND data_key = ?')
        ->execute([json_encode($rotatedExpiresAt), $userId, '_email_verify_expires_at']);
    $outbox->enqueue($userId, 'verification', 'max@example.com', $rotatedToken, $rotatedExpiresAt);
    $rotatedFailure = $outbox->deliverPending(1, $userId, 'verification');
    test_assert_same(1, $rotatedFailure['failed'], 'The post-rotation send failure must stay retryable.');
    $rotatedStoredHash = (string)$db->query('SELECT token_hash FROM email_delivery_outbox')->fetchColumn();
    test_assert_same($rotatedHash, $rotatedStoredHash, 'Rotation must replace the pending token atomically with the current digest.');
    $wrongKey = new EmailOutbox($db, new TokenCrypto(base64_encode(random_bytes(32))));
    $unreadable = $wrongKey->deliverPending(1, $userId, 'verification');
    test_assert_same(1, $unreadable['failed'], 'A temporarily unavailable key must not turn a pending email into a discard.');
    test_assert_same(1, (int)$db->query('SELECT COUNT(*) FROM email_delivery_outbox')->fetchColumn(), 'Unreadable ciphertext must remain available for recovery with the correct key.');
    $rotatedRetry = $successfulOutbox->deliverPending(1, $userId, 'verification');
    test_assert_same(1, $rotatedRetry['sent'], 'The current rotated token must be resendable.');
    test_assert_true(str_contains($sentRequests[1]['message']['text'], 'token=' . $rotatedToken), 'A retry after rotation must send the new token, not the invalidated one.');

    $outbox->enqueue($userId, 'verification', 'max@example.com', $token, $expiresAt);
    $stale = $outbox->deliverPending(1, $userId, 'verification');
    test_assert_same(1, $stale['discarded'], 'A pending token invalidated by rotation must be discarded, not delivered.');
    test_assert_same(0, (int)$db->query('SELECT COUNT(*) FROM email_delivery_outbox')->fetchColumn(), 'Stale token rows must be removed.');

    $resetToken = bin2hex(random_bytes(32));
    $db->prepare('INSERT INTO password_reset_tokens (id, user_id, token_hash, expires_at) VALUES (?, ?, ?, ?)')
        ->execute([1, $userId, hash('sha256', $resetToken), gmdate('Y-m-d H:i:s', $expiresAt)]);
    $outbox->enqueue($userId, 'password_reset', 'max@example.com', $resetToken, $expiresAt);
    $resetCiphertext = (string)$db->query("SELECT token_ciphertext FROM email_delivery_outbox WHERE event_type = 'password_reset'")->fetchColumn();
    test_assert_true(!str_contains($resetCiphertext, $resetToken), 'Password-reset tokens must also be encrypted at rest.');
    $resetRetry = $successfulOutbox->deliverPending(1, $userId, 'password_reset');
    test_assert_same(1, $resetRetry['sent'], 'A failed password-reset delivery must be resendable.');
    test_assert_true(str_contains($sentRequests[2]['message']['text'], 'token=' . $resetToken), 'The password-reset retry must preserve its active token.');
    test_assert_same(0, (int)$db->query('SELECT COUNT(*) FROM email_delivery_outbox')->fetchColumn(), 'A successful password-reset retry must clear its pending row.');

    $root = test_repo_root();
    $schemaContract = require $root . '/config/schema-contract.php';
    $backupContract = require $root . '/config/backup-contract.php';
    $migration = (string)file_get_contents($root . '/migrations/2026-12-16-email-delivery-outbox.sql');
    $claimMigration = (string)file_get_contents($root . '/migrations/2026-12-17-email-delivery-outbox-claim.sql');
    $claimRollback = (string)file_get_contents($root . '/migrations/2026-12-17-email-delivery-outbox-claim.down.sql');
    $script = (string)file_get_contents($root . '/scripts/resend-pending-emails.php');
    test_assert_true(isset($schemaContract['email_delivery_outbox']), 'The outbox must be included in the schema audit contract.');
    test_assert_same('ephemeral', $backupContract['tables']['email_delivery_outbox']['kind'] ?? null, 'Encrypted bearer tokens must not enter portable backups.');
    test_assert_true(str_contains($migration, 'token_ciphertext') && str_contains($migration, 'ON DELETE CASCADE'), 'The additive migration must persist encrypted tokens and clean up with the user.');
    test_assert_true(!str_contains($script, '$e->getMessage()') && !str_contains($script, 'var_dump('), 'The CLI retry must not print exception details or token payloads.');
    test_assert_true(str_contains($claimMigration, "DEFAULT ''pending''") && str_contains($claimMigration, 'claim_expires_at'),
        'The durable claim migration must add a retryable pending status and expiring claim.');
    test_assert_true(str_contains($claimRollback, 'DROP COLUMN') && str_contains($claimRollback, "DELETE FROM schema_migrations"),
        'The claim migration must provide a manual rollback that removes its schema and ledger entry.');
    test_assert_true(!str_starts_with(trim($claimRollback), '-- levelos:migration'),
        'The rollback script must not be discovered as a forward migration.');
};
