<?php
declare(strict_types=1);

interface WebPushSender {
    /** @param array<string,mixed> $subscription @param array<string,mixed> $payload */
    public function send(array $subscription, array $payload): void;
}
