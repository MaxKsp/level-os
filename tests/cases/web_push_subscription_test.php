<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/Modules/Push/WebPushSubscriptions.php';

return static function (): void {
    $root = test_repo_root();
    $subscribeEndpoint = (string)file_get_contents($root . '/api/web-push-subscribe.php');
    $unsubscribeEndpoint = (string)file_get_contents($root . '/api/web-push-unsubscribe.php');

    foreach ([$subscribeEndpoint, $unsubscribeEndpoint] as $endpoint) {
        test_assert_true(str_contains($endpoint, 'require_login()'), 'Both Web Push endpoints must require an authenticated user.');
        test_assert_true(str_contains($endpoint, 'require_csrf()'), 'Both Web Push endpoints must require CSRF protection.');
        test_assert_true(str_contains($endpoint, 'require_rate_limit('), 'Both Web Push endpoints must be rate limited.');
        test_assert_true(str_contains($endpoint, "file_get_contents('php://input', false, null, 0, 8193)"), 'Both endpoints must bound request bodies before decoding.');
    }
    test_assert_true(str_contains($subscribeEndpoint, 'WebPushSubscriptions::subscribe('), 'Subscribe endpoint must delegate validated persistence.');
    test_assert_true(str_contains($unsubscribeEndpoint, 'WebPushSubscriptions::cancel('), 'Unsubscribe endpoint must delegate owner-scoped cancellation.');

    $db = new PDO('sqlite::memory:');
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->exec('CREATE TABLE web_push_subscriptions (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id INTEGER NOT NULL,
        endpoint TEXT NOT NULL,
        endpoint_hash TEXT NOT NULL,
        p256dh TEXT NOT NULL,
        auth TEXT NOT NULL,
        enabled INTEGER NOT NULL DEFAULT 1,
        last_seen_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE(user_id, endpoint_hash)
    )');

    $endpoint = 'https://push.example.test/subscription/abc123';
    $first = ['endpoint' => $endpoint, 'keys' => ['p256dh' => str_repeat('a', 32), 'auth' => str_repeat('b', 24)]];
    WebPushSubscriptions::subscribe($db, 10, $first);
    WebPushSubscriptions::subscribe($db, 10, ['endpoint' => $endpoint, 'keys' => ['p256dh' => str_repeat('c', 32), 'auth' => str_repeat('d', 24)]]);
    WebPushSubscriptions::subscribe($db, 11, $first);
    test_assert_same(2, (int)$db->query('SELECT COUNT(*) FROM web_push_subscriptions')->fetchColumn(), 'A repeated subscription must upsert for that user while allowing another user to have their own endpoint record.');
    $stmt = $db->prepare('SELECT p256dh FROM web_push_subscriptions WHERE user_id = ?');
    $stmt->execute([10]);
    test_assert_same(str_repeat('c', 32), $stmt->fetchColumn(), 'Resubscribing must refresh the device keys.');

    WebPushSubscriptions::cancel($db, 10, $endpoint);
    test_assert_same(1, (int)$db->query('SELECT COUNT(*) FROM web_push_subscriptions')->fetchColumn(), 'Cancellation must not remove another user\'s subscription.');
    $remaining = $db->query('SELECT user_id FROM web_push_subscriptions')->fetchColumn();
    test_assert_same(11, (int)$remaining, 'Owner-scoped cancellation must preserve the other user record.');

    foreach ([
        ['endpoint' => 'http://push.example.test/subscription', 'keys' => ['p256dh' => str_repeat('a', 32), 'auth' => str_repeat('b', 24)]],
        ['endpoint' => $endpoint, 'keys' => ['p256dh' => 'not a key', 'auth' => str_repeat('b', 24)]],
    ] as $invalid) {
        $rejected = false;
        try {
            WebPushSubscriptions::subscribe($db, 10, $invalid);
        } catch (InvalidArgumentException) {
            $rejected = true;
        }
        test_assert_true($rejected, 'Invalid or insecure subscriptions must be rejected before persistence.');
    }
    test_assert_same(1, (int)$db->query('SELECT COUNT(*) FROM web_push_subscriptions')->fetchColumn(), 'Rejected subscription data must not be persisted.');
};
