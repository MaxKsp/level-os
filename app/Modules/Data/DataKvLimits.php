<?php
declare(strict_types=1);

const DATA_KV_MAX_KEYS = 500;
const DATA_KV_MAX_BYTES = 2 * 1024 * 1024;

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
    $stmt = $db->prepare("SELECT COUNT(*) AS row_count, COALESCE(SUM($byteLength), 0) AS payload_bytes
        FROM kv_store
        WHERE user_id = ? AND substr(data_key, 1, 1) <> '_' AND data_key <> ?");
    $stmt->execute([$uid, $key]);
    $current = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$current) return 413;
    return (int)$current['row_count'] + 1 > DATA_KV_MAX_KEYS
        || (int)$current['payload_bytes'] + strlen($encodedValue) > DATA_KV_MAX_BYTES
        ? 413
        : 200;
}
