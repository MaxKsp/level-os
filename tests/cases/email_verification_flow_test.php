<?php
declare(strict_types=1);

if (!function_exists('test_assert_true')) {
    function test_assert_true(bool $condition, string $message): void {
        if (!$condition) {
            throw new RuntimeException($message);
        }
    }
}

return static function (): void {
    $root = dirname(__DIR__, 2);
    $authSource = (string)file_get_contents($root . '/auth.php');
    $registerSource = (string)file_get_contents($root . '/register.php');
    $resendSource = (string)file_get_contents($root . '/resend-verification.php');
    $loginSource = (string)file_get_contents($root . '/login.php');
    $registerCommit = strpos($registerSource, '$db->commit();');
    $resendCommit = strpos($resendSource, '$db->commit();');
    $resetFlow = substr($authSource, (int)strpos($authSource, 'function issue_password_reset_if_account_exists'));
    $resetCommit = strpos($resetFlow, '$db->commit();');

    test_assert_true(
        str_contains($authSource, 'strtolower(trim($email))')
            && str_contains($authSource, "hash('sha256', \$normalized)"),
        'Verification resend rate keys must normalize and hash e-mail addresses.'
    );
    test_assert_true(
        str_contains($authSource, 'function email_verification_ip_rate_subject'),
        'Verification resend must have an opaque IP rate-limit subject.'
    );
    test_assert_true(
        !str_contains($resendSource, 'is_register_locked_out()')
            && !str_contains($resendSource, 'record_register_attempt()'),
        'Verification resend must not share the registration lockout.'
    );
    test_assert_true(
        str_contains($resendSource, "'verify_resend_ip'")
            && str_contains($resendSource, "'verify_resend_email'"),
        'Verification resend must apply independent IP and account limits.'
    );
    test_assert_true(
        str_contains($registerSource, '$outbox->enqueue(')
            && str_contains($registerSource, '$outbox->deliverPending(')
            && str_contains($resendSource, '$outbox->enqueue(')
            && str_contains($resendSource, '$outbox->deliverPending(')
            && str_contains($authSource, "'password_reset'")
            && $registerCommit !== false
            && strpos($registerSource, '$outbox->enqueue(') < $registerCommit
            && strpos($registerSource, '$outbox->deliverPending(') > $registerCommit
            && $resendCommit !== false
            && strpos($resendSource, '$outbox->enqueue(') < $resendCommit
            && strpos($resendSource, '$outbox->deliverPending(') > $resendCommit
            && $resetCommit !== false
            && strpos($resetFlow, '$outbox->enqueue(') < $resetCommit
            && strpos($resetFlow, '$outbox->deliverPending(') > $resetCommit
            && str_contains($registerSource, 'verification_delivery_failed'),
        'Verification and reset links must be durably queued before delivery is attempted.'
    );
    test_assert_true(
        str_contains($loginSource, "'verification_delivery_failed'"),
        'Login must explain how to recover when confirmation delivery fails.'
    );
};
