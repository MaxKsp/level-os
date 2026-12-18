<?php
declare(strict_types=1);

const DATA_KV_MAX_KEYS = 500;
const DATA_KV_MAX_BYTES = 2 * 1024 * 1024;

final class DataKvLimitExceeded extends OverflowException {}

/** @param list<string> $encodedValues Returns 413 when a restored public KV payload exceeds GET-all limits. */
function data_kv_payload_status(array $encodedValues): int {
    if (count($encodedValues) > DATA_KV_MAX_KEYS) return 413;

    $payloadBytes = 0;
    foreach ($encodedValues as $encodedValue) {
        if (!is_string($encodedValue)) return 413;
        $payloadBytes += strlen($encodedValue);
        if ($payloadBytes > DATA_KV_MAX_BYTES) return 413;
    }

    return 200;
}

/** Returns 413 when a public KV upsert would exceed the GET-all limits. */
function data_kv_write_status(PDO $db, int $uid, string $key, string $encodedValue): int {
    if (str_starts_with($key, '_')) return 200;

    $byteLength = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
        ? 'LENGTH(CAST(data_value AS BLOB))'
        : 'OCTET_LENGTH(data_value)';
    $lockingRead = (string)$db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' && $db->inTransaction()
        ? ' FOR UPDATE'
        : '';
    $stmt = $db->prepare("SELECT COUNT(*) AS row_count, COALESCE(SUM($byteLength), 0) AS payload_bytes
        FROM kv_store
        WHERE user_id = ? AND substr(data_key, 1, 1) <> '_' AND data_key <> ?$lockingRead");
    $stmt->execute([$uid, $key]);
    $current = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$current) return 413;
    return (int)$current['row_count'] + 1 > DATA_KV_MAX_KEYS
        || (int)$current['payload_bytes'] + strlen($encodedValue) > DATA_KV_MAX_BYTES
        ? 413
        : 200;
}

/** Must be called inside a transaction before checking limits or mutating a user's public KV. */
function data_kv_lock_user(PDO $db, int $uid): void {
    if (!$db->inTransaction()) throw new LogicException('KV user lock requires an active transaction.');
    if ((string)$db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') return;

    $stmt = $db->prepare('SELECT id FROM users WHERE id = ? FOR UPDATE');
    $stmt->execute([$uid]);
    if ($stmt->fetchColumn() === false) throw new RuntimeException('KV owner not found.');
}

/** Serializes an aggregate-limit check and its persistence callback for one user. */
function data_kv_guarded_write(PDO $db, int $uid, string $key, string $encodedValue, callable $persist): void {
    $ownsTransaction = !$db->inTransaction();
    if ($ownsTransaction) $db->beginTransaction();

    try {
        data_kv_lock_user($db, $uid);
        if (data_kv_write_status($db, $uid, $key, $encodedValue) === 413) {
            throw new DataKvLimitExceeded('User data key or payload limit exceeded.');
        }
        $persist();
        if ($ownsTransaction) $db->commit();
    } catch (Throwable $error) {
        if ($ownsTransaction && $db->inTransaction()) $db->rollBack();
        throw $error;
    }
}
