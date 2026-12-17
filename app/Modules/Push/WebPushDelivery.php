<?php
declare(strict_types=1);

require_once __DIR__ . '/WebPushSender.php';

final class WebPushDelivery {
    public function __construct(
        private readonly PDO $db,
        private readonly WebPushSender $sender,
    ) {}

    /** @param array<string,mixed> $payload */
    public function sendToUser(int $userId, array $payload): int {
        $stmt = $this->db->prepare(
            'SELECT endpoint, p256dh, auth FROM web_push_subscriptions
             WHERE user_id = ? AND enabled = 1 ORDER BY id'
        );
        $stmt->execute([$userId]);
        $sent = 0;
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $subscription) {
            $this->sender->send($subscription, $payload);
            $sent++;
        }
        return $sent;
    }
}
