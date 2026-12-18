<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/Core/TokenCrypto.php';

final class EmailOutbox {
    private const CLAIM_TTL_SECONDS = 300;
    private readonly Closure $sender;

    /** @param callable(string,array,string):bool|null $sender */
    public function __construct(
        private readonly PDO $db,
        private readonly TokenCrypto $crypto,
        ?callable $sender = null,
    ) {
        $this->sender = $sender === null
            ? static fn(string $to, array $message, string $key): bool => send_transactional_email($to, $message, $key)
            : Closure::fromCallable($sender);
    }

    public function enqueue(int $userId, string $eventType, string $recipient, string $token, int $expiresAt): void {
        if (
            $userId < 1
            || !in_array($eventType, ['verification', 'password_reset'], true)
            || !filter_var($recipient, FILTER_VALIDATE_EMAIL)
            || strlen($recipient) > 254
            || preg_match('/\A[a-f0-9]{64}\z/D', $token) !== 1
            || $expiresAt <= time()
        ) {
            throw new InvalidArgumentException('Pending e-mail data is invalid.');
        }

        $tokenHash = hash('sha256', $token);
        $ciphertext = $this->crypto->encrypt($token, $userId, 'email_outbox', $eventType);
        $find = $this->db->prepare('SELECT id FROM email_delivery_outbox WHERE user_id = ? AND event_type = ? LIMIT 1');
        $find->execute([$userId, $eventType]);
        $id = $find->fetchColumn();

        if ($id !== false) {
            $save = $this->db->prepare('UPDATE email_delivery_outbox
                SET recipient_email = ?, token_hash = ?, token_ciphertext = ?, expires_at = ?,
                    status = \'pending\', claim_token = NULL, claim_expires_at = NULL, created_at = CURRENT_TIMESTAMP
                WHERE id = ?');
            $save->execute([$recipient, $tokenHash, $ciphertext, $expiresAt, (int)$id]);
            return;
        }

        $save = $this->db->prepare('INSERT INTO email_delivery_outbox
            (user_id, event_type, recipient_email, token_hash, token_ciphertext, expires_at)
            VALUES (?, ?, ?, ?, ?, ?)');
        $save->execute([$userId, $eventType, $recipient, $tokenHash, $ciphertext, $expiresAt]);
    }

    /** @return array{attempted:int,sent:int,discarded:int,failed:int} */
    public function deliverPending(int $limit = 100, ?int $userId = null, ?string $eventType = null): array {
        $limit = max(1, min(500, $limit));
        $where = [];
        $params = [];
        if ($userId !== null) {
            $where[] = 'user_id = ?';
            $params[] = $userId;
        }
        if ($eventType !== null) {
            $where[] = 'event_type = ?';
            $params[] = $eventType;
        }
        $now = time();
        $sql = 'SELECT id FROM email_delivery_outbox
            WHERE (status = \'pending\' OR (status = \'claimed\' AND claim_expires_at <= ?))'
            . ($where === [] ? '' : ' AND ' . implode(' AND ', $where))
            . ' ORDER BY id ASC LIMIT ' . $limit;
        $query = $this->db->prepare($sql);
        $query->execute([$now, ...$params]);

        $result = ['attempted' => 0, 'sent' => 0, 'discarded' => 0, 'failed' => 0];
        $claim = $this->db->prepare('UPDATE email_delivery_outbox
            SET status = \'claimed\', claim_token = ?, claim_expires_at = ?
            WHERE id = ? AND (status = \'pending\' OR (status = \'claimed\' AND claim_expires_at <= ?))');
        $fetch = $this->db->prepare('SELECT id, user_id, event_type, recipient_email, token_hash, token_ciphertext, expires_at
            FROM email_delivery_outbox WHERE id = ? AND claim_token = ?');

        foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $candidate) {
            $id = (int)$candidate['id'];
            $claimToken = bin2hex(random_bytes(32));
            $claim->execute([$claimToken, $now + self::CLAIM_TTL_SECONDS, $id, $now]);
            if ($claim->rowCount() !== 1) continue;

            $fetch->execute([$id, $claimToken]);
            $pending = $fetch->fetch(PDO::FETCH_ASSOC);
            if (!is_array($pending)) continue;

            $result['attempted']++;
            $uid = (int)$pending['user_id'];
            $type = (string)$pending['event_type'];
            $tokenHash = (string)$pending['token_hash'];
            $expiresAt = (int)$pending['expires_at'];

            if ($expiresAt <= time() || !in_array($type, ['verification', 'password_reset'], true)) {
                $this->delete($id, $claimToken);
                $result['discarded']++;
                continue;
            }

            if (!$this->isCurrent($pending, $tokenHash, $expiresAt)) {
                $this->delete($id, $claimToken);
                $result['discarded']++;
                continue;
            }

            try {
                $token = $this->crypto->decrypt((string)$pending['token_ciphertext'], $uid, 'email_outbox', $type);
            } catch (Throwable) {
                $this->releaseClaim($id, $claimToken);
                $result['failed']++;
                continue;
            }
            if (!hash_equals($tokenHash, hash('sha256', $token))) {
                $this->releaseClaim($id, $claimToken);
                $result['failed']++;
                continue;
            }

            $baseUrl = email_app_base_url();
            if ($baseUrl === null) {
                $this->releaseClaim($id, $claimToken);
                $result['failed']++;
                continue;
            }

            if ($type === 'verification') {
                $message = email_template_verification($baseUrl . '/verify-email.php?token=' . rawurlencode($token));
                $idempotencyKey = email_idempotency_key('email-verification', $uid . ':' . $tokenHash);
            } else {
                $ttlMinutes = max(1, (int)ceil(($expiresAt - time()) / 60));
                $message = email_template_password_reset($baseUrl . '/reset-password.php?token=' . rawurlencode($token), $ttlMinutes);
                $idempotencyKey = email_idempotency_key('password-reset', $uid . ':' . $tokenHash);
            }

            try {
                $sent = ($this->sender)((string)$pending['recipient_email'], $message, $idempotencyKey);
            } catch (Throwable) {
                $sent = false;
            }
            if (!$sent) {
                $this->releaseClaim($id, $claimToken);
                $result['failed']++;
                continue;
            }

            $this->delete($id, $claimToken);
            $result['sent']++;
        }

        return $result;
    }

    private function isCurrent(array $pending, string $tokenHash, int $expiresAt): bool {
        $uid = (int)$pending['user_id'];
        $recipient = strtolower(trim((string)$pending['recipient_email']));

        if ($pending['event_type'] === 'verification') {
            $user = $this->db->prepare('SELECT email, email_verified_at, email_verify_token FROM users WHERE id = ? LIMIT 1');
            $user->execute([$uid]);
            $row = $user->fetch(PDO::FETCH_ASSOC);
            if (!$row || $row['email_verified_at'] !== null || !hash_equals((string)$row['email_verify_token'], $tokenHash)) return false;
            if (strtolower(trim((string)$row['email'])) !== $recipient) return false;

            $expiry = $this->db->prepare('SELECT data_value FROM kv_store WHERE user_id = ? AND data_key = ? LIMIT 1');
            $expiry->execute([$uid, '_email_verify_expires_at']);
            return (int)json_decode((string)$expiry->fetchColumn(), true) === $expiresAt && $expiresAt > time();
        }

        $reset = $this->db->prepare('SELECT u.email, prt.token_hash, prt.expires_at, prt.used_at
            FROM password_reset_tokens prt INNER JOIN users u ON u.id = prt.user_id
            WHERE prt.user_id = ? LIMIT 1');
        $reset->execute([$uid]);
        $row = $reset->fetch(PDO::FETCH_ASSOC);
        if (!$row || $row['used_at'] !== null || !hash_equals((string)$row['token_hash'], $tokenHash)) return false;
        if (strtolower(trim((string)$row['email'])) !== $recipient) return false;
        $resetExpiresAt = strtotime((string)$row['expires_at'] . ' UTC');
        return is_int($resetExpiresAt) && $resetExpiresAt === $expiresAt && $expiresAt > time();
    }

    private function releaseClaim(int $id, string $claimToken): void {
        $release = $this->db->prepare("UPDATE email_delivery_outbox
            SET status = 'pending', claim_token = NULL, claim_expires_at = NULL
            WHERE id = ? AND claim_token = ?");
        $release->execute([$id, $claimToken]);
    }

    private function delete(int $id, string $claimToken): void {
        $delete = $this->db->prepare('DELETE FROM email_delivery_outbox WHERE id = ? AND claim_token = ?');
        $delete->execute([$id, $claimToken]);
    }
}
