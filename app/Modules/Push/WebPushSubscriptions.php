<?php
declare(strict_types=1);

final class WebPushSubscriptions {
    /** @param array<string,mixed> $subscription */
    public static function subscribe(PDO $db, int $userId, array $subscription): void {
        $endpoint = self::endpoint($subscription['endpoint'] ?? null);
        $keys = $subscription['keys'] ?? null;
        if (!is_array($keys)) {
            throw new InvalidArgumentException('Web Push subscription keys are invalid.');
        }
        $p256dh = self::key($keys['p256dh'] ?? null);
        $auth = self::key($keys['auth'] ?? null);
        $endpointHash = hash('sha256', $endpoint);

        $driver = (string)$db->getAttribute(PDO::ATTR_DRIVER_NAME);
        $sql = $driver === 'sqlite'
            ? 'INSERT INTO web_push_subscriptions (user_id, endpoint, endpoint_hash, p256dh, auth, enabled, last_seen_at)
               VALUES (?, ?, ?, ?, ?, 1, CURRENT_TIMESTAMP)
               ON CONFLICT(user_id, endpoint_hash) DO UPDATE SET
                 endpoint = excluded.endpoint,
                 p256dh = excluded.p256dh,
                 auth = excluded.auth,
                 enabled = 1,
                 last_seen_at = CURRENT_TIMESTAMP,
                 updated_at = CURRENT_TIMESTAMP'
            : 'INSERT INTO web_push_subscriptions (user_id, endpoint, endpoint_hash, p256dh, auth, enabled, last_seen_at)
               VALUES (?, ?, ?, ?, ?, 1, CURRENT_TIMESTAMP)
               ON DUPLICATE KEY UPDATE
                 endpoint = VALUES(endpoint),
                 p256dh = VALUES(p256dh),
                 auth = VALUES(auth),
                 enabled = 1,
                 last_seen_at = CURRENT_TIMESTAMP,
                 updated_at = CURRENT_TIMESTAMP';
        if (!in_array($driver, ['mysql', 'sqlite'], true)) {
            throw new RuntimeException('Web Push subscriptions support only MySQL and SQLite.');
        }

        $stmt = $db->prepare($sql);
        $stmt->execute([$userId, $endpoint, $endpointHash, $p256dh, $auth]);
    }

    public static function cancel(PDO $db, int $userId, mixed $endpoint): void {
        $endpoint = self::endpoint($endpoint);
        $stmt = $db->prepare('DELETE FROM web_push_subscriptions WHERE user_id = ? AND endpoint_hash = ?');
        $stmt->execute([$userId, hash('sha256', $endpoint)]);
    }

    private static function endpoint(mixed $value): string {
        if (!is_string($value)) {
            throw new InvalidArgumentException('Web Push endpoint is invalid.');
        }
        $endpoint = trim($value);
        $parts = parse_url($endpoint);
        if (
            strlen($endpoint) > 2048
            || filter_var($endpoint, FILTER_VALIDATE_URL) === false
            || !is_array($parts)
            || strtolower((string)($parts['scheme'] ?? '')) !== 'https'
            || empty($parts['host'])
            || isset($parts['user'])
            || isset($parts['pass'])
            || preg_match('/[\x00-\x20\x7F]/', $endpoint) === 1
        ) {
            throw new InvalidArgumentException('Web Push endpoint must be a valid HTTPS URL.');
        }
        return $endpoint;
    }

    private static function key(mixed $value): string {
        if (!is_string($value) || preg_match('/\A[A-Za-z0-9_-]{16,256}={0,2}\z/', $value) !== 1) {
            throw new InvalidArgumentException('Web Push subscription key is invalid.');
        }
        return $value;
    }
}
