<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/Modules/Push/WebPushSender.php';
require_once dirname(__DIR__, 2) . '/app/Modules/Push/WebPushDelivery.php';

final class FakeWebPushSender implements WebPushSender {
    /** @var list<array{subscription:array<string,mixed>,payload:array<string,mixed>}> */
    public array $sent = [];

    public function send(array $subscription, array $payload): void {
        $this->sent[] = ['subscription' => $subscription, 'payload' => $payload];
    }
}

return static function (): void {
    $db = new PDO('sqlite::memory:');
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->exec('CREATE TABLE web_push_subscriptions (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id INTEGER NOT NULL,
        endpoint TEXT NOT NULL,
        p256dh TEXT NOT NULL,
        auth TEXT NOT NULL,
        enabled INTEGER NOT NULL DEFAULT 1
    )');
    $insert = $db->prepare('INSERT INTO web_push_subscriptions (user_id, endpoint, p256dh, auth, enabled) VALUES (?, ?, ?, ?, ?)');
    $insert->execute([21, 'https://push.example.test/u21', 'p256dh-21', 'auth-21', 1]);
    $insert->execute([21, 'https://push.example.test/disabled', 'p256dh-off', 'auth-off', 0]);
    $insert->execute([22, 'https://push.example.test/u22', 'p256dh-22', 'auth-22', 1]);

    $sender = new FakeWebPushSender();
    $delivery = new WebPushDelivery($db, $sender);
    $payload = ['title' => 'Lembrete', 'body' => 'Hora de revisar o dia.'];
    test_assert_same(1, $delivery->sendToUser(21, $payload), 'Delivery must target only enabled subscriptions for the requested user.');
    test_assert_same(1, count($sender->sent), 'The injected sender must receive one delivery.');
    test_assert_same('https://push.example.test/u21', $sender->sent[0]['subscription']['endpoint'], 'Delivery must pass the saved subscription to the sender.');
    test_assert_same($payload, $sender->sent[0]['payload'], 'Delivery must pass the requested payload unchanged.');
    test_assert_same(0, $delivery->sendToUser(23, $payload), 'A user without subscriptions must send nothing.');
    test_assert_same(1, count($sender->sent), 'No subscription must not call the sender.');
};
