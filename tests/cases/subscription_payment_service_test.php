<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/Modules/Subscription/SubscriptionPaymentService.php';

return function (): void {
    test_assert_same(
        '2027-02-28 12:30:00',
        subscription_add_calendar_month_clamped((int)strtotime('2027-01-31 12:30:00 UTC')),
        'Monthly fallback must clamp January 31 to February month-end.'
    );
    test_assert_same(
        '2028-02-29 12:30:00',
        subscription_add_calendar_month_clamped((int)strtotime('2028-01-31 12:30:00 UTC')),
        'Monthly fallback must honor leap-year February.'
    );
    $db = new PDO('sqlite::memory:');
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $db->exec("CREATE TABLE subscriptions (user_id INTEGER PRIMARY KEY, plan TEXT NOT NULL, status TEXT NOT NULL, current_period_end TEXT NULL, trial_ends_at TEXT NULL)");
    $db->exec("CREATE TABLE subscription_payments (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id INTEGER NOT NULL,
        provider TEXT NOT NULL,
        method TEXT NOT NULL,
        resource_type TEXT NOT NULL,
        external_id TEXT NOT NULL,
        external_reference TEXT NOT NULL UNIQUE,
        plan TEXT NOT NULL,
        amount_cents INTEGER NOT NULL,
        status TEXT NOT NULL,
        provider_status TEXT NULL,
        paid_at TEXT NULL,
        updated_at TEXT NULL,
        UNIQUE(provider, resource_type, external_id)
    )");
    $db->exec("CREATE TABLE subscription_events (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id INTEGER NOT NULL,
        provider_event_id TEXT NULL UNIQUE,
        provider_payment_id TEXT NULL UNIQUE,
        event TEXT NOT NULL,
        detail TEXT NULL,
        created_at TEXT DEFAULT CURRENT_TIMESTAMP
    )");
    $db->exec("CREATE TABLE audit_events (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NULL, event_type TEXT NOT NULL, outcome TEXT NOT NULL, request_id TEXT NOT NULL, ip_address TEXT NULL, user_agent TEXT NULL, metadata_json TEXT NULL, created_at TEXT DEFAULT CURRENT_TIMESTAMP)");

    $insertPayment = $db->prepare("INSERT INTO subscription_payments
        (user_id, provider, method, resource_type, external_id, external_reference, plan, amount_cents, status)
        VALUES (?, 'mercadopago', ?, 'preapproval', ?, ?, ?, ?, 'pending')");
    $insertPayment->execute([7, 'card', 'preapproval-first', 'levelos-first', 'individual', 1990]);
    $now = 1_800_000_000;

    $first = subscription_apply_paid_event(
        $db,
        'mp:payment:pay_first:approved',
        'pay_first',
        'preapproval-first',
        'levelos-first',
        1990,
        'card',
        $now
    );
    test_assert_same('processed', $first['status'], 'First authoritative approved payment must be processed.');
    test_assert_same('individual', $first['plan'], 'The only paid plan must be individual.');
    test_assert_same('paid', $db->query("SELECT status FROM subscription_payments WHERE external_id = 'preapproval-first'")->fetchColumn(), 'Payment mapping must be marked paid.');
    test_assert_same('individual', $db->query('SELECT plan FROM subscriptions WHERE user_id = 7')->fetchColumn(), 'Only the service/webhook promotes the subscription.');
    test_assert_same(1, (int)$db->query('SELECT COUNT(*) FROM subscription_events')->fetchColumn(), 'Provider payment must be recorded once.');
    test_assert_same(1, (int)$db->query("SELECT COUNT(*) FROM audit_events WHERE event_type = 'subscription.plan_changed'")->fetchColumn(), 'The plan change must leave an audit record.');

    $duplicate = subscription_apply_paid_event(
        $db,
        'mp:payment:pay_first:approved',
        'pay_first',
        'preapproval-first',
        'levelos-first',
        1990,
        'card',
        $now
    );
    test_assert_same('duplicate', $duplicate['status'], 'A retry with the same canonical payment must be idempotent.');

    $crossTopicDuplicate = subscription_apply_paid_event(
        $db,
        'mp:notification:another-topic',
        'pay_first',
        'preapproval-first',
        'levelos-first',
        1990,
        'card',
        $now
    );
    test_assert_same('duplicate', $crossTopicDuplicate['status'], 'The same provider payment from another topic must not renew twice.');
    test_assert_same(1, (int)$db->query('SELECT COUNT(*) FROM subscription_events')->fetchColumn(), 'Cross-topic retry must not duplicate events.');

    $insertPayment->execute([10, 'card', 'preapproval-provider-period', 'levelos-provider-period', 'individual', 1990]);
    $providerPeriod = '2027-01-23 10:00:00';
    $providerResult = subscription_apply_paid_event(
        $db,
        'mp:payment:provider_period:approved',
        'pay_provider_period',
        'preapproval-provider-period',
        'levelos-provider-period',
        1990,
        'card',
        $now,
        $providerPeriod,
        $now - 3600
    );
    test_assert_same($providerPeriod, $providerResult['current_period_end'], 'Authoritative next_payment_date must define the paid period end.');

    $insertPayment->execute([8, 'pix', 'preapproval-other', 'levelos-other', 'individual', 1990]);
    $mismatchReference = subscription_apply_paid_event(
        $db,
        'mp:payment:forged:approved',
        'pay_forged',
        'preapproval-other',
        'levelos-forged',
        1990,
        'pix',
        $now
    );
    test_assert_same('not_found', $mismatchReference['status'], 'A mismatched merchant reference must not authorize another user.');
    test_assert_same(0, (int)$db->query('SELECT COUNT(*) FROM subscriptions WHERE user_id = 8')->fetchColumn(), 'Forged mapping must not modify a subscription.');

    $mismatchAmount = subscription_apply_paid_event(
        $db,
        'mp:payment:wrong_amount:approved',
        'pay_wrong_amount',
        'preapproval-other',
        'levelos-other',
        2990,
        'pix',
        $now
    );
    test_assert_same('mismatch', $mismatchAmount['status'], 'The approved amount must exactly match the server-side cents.');

    $insertPayment->execute([7, 'pix', 'preapproval-second', 'levelos-second', 'individual', 1990]);
    $second = subscription_apply_paid_event(
        $db,
        'mp:payment:pay_second:approved',
        'pay_second',
        'preapproval-second',
        'levelos-second',
        1990,
        'pix',
        $now
    );
    test_assert_same('processed', $second['status'], 'A new approved payment must renew the plan.');
    test_assert_true(strtotime((string)$second['current_period_end']) > strtotime((string)$first['current_period_end']), 'Renewal must extend the existing paid period.');

    $insertPayment->execute([9, 'card', 'preapproval-cancelled', 'levelos-cancelled', 'individual', 1990]);
    test_assert_true(subscription_record_provider_status($db, 'preapproval-cancelled', 'cancelled'), 'Provider status should update the matching mandate.');
    test_assert_same('cancelled', $db->query("SELECT status FROM subscription_payments WHERE external_id = 'preapproval-cancelled'")->fetchColumn(), 'A cancelled pending mandate should become terminal without granting access.');
    test_assert_same(0, (int)$db->query('SELECT COUNT(*) FROM subscriptions WHERE user_id = 9')->fetchColumn(), 'Provider mandate status alone must never promote a plan.');

    $db->exec("INSERT INTO subscriptions (user_id, plan, status, current_period_end) VALUES
        (20, 'individual', 'active', '2030-01-01 00:00:00'),
        (21, 'individual', 'active', '2030-01-01 00:00:00'),
        (22, 'individual', 'active', '2030-01-01 00:00:00'),
        (23, 'individual', 'active', '2030-01-01 00:00:00'),
        (24, 'individual', 'active', '2030-01-01 00:00:00'),
        (25, 'individual', 'active', '2030-01-01 00:00:00'),
        (26, 'individual', 'active', '2030-01-01 00:00:00')");
    $insertPayment->execute([20, 'card', 'preapproval-entitlement-cancel', 'levelos-entitlement-cancel', 'individual', 1990]);
    $insertPayment->execute([21, 'card', 'preapproval-entitlement-delinquent', 'levelos-entitlement-delinquent', 'individual', 1990]);
    $insertPayment->execute([22, 'pix', 'payment-entitlement-refund', 'levelos-entitlement-refund', 'individual', 1990]);
    $insertPayment->execute([23, 'card', 'preapproval-entitlement-chargeback', 'levelos-entitlement-chargeback', 'individual', 1990]);
    $insertPayment->execute([24, 'card', 'preapproval-entitlement-isolated', 'levelos-entitlement-isolated', 'individual', 1990]);
    foreach ([20, 21, 22, 23, 24] as $userId) {
        $db->prepare("UPDATE subscription_payments SET status = 'paid', paid_at = CURRENT_TIMESTAMP WHERE user_id = ?")->execute([$userId]);
    }
    $insertPayment->execute([25, 'card', 'preapproval-pending-rejected', 'levelos-pending-rejected', 'individual', 1990]);
    $insertPayment->execute([26, 'pix', 'payment-partial-refund', 'levelos-partial-refund', 'individual', 1990]);
    $db->exec("UPDATE subscription_payments SET status = 'paid', paid_at = CURRENT_TIMESTAMP WHERE user_id = 26");

    $revocations = [
        [20, 'mp:preapproval:cancel-20:cancelled', 'preapproval-entitlement-cancel', null, 'levelos-entitlement-cancel', 'cancelled', 'canceled'],
        [21, 'mp:payment:charge-21:rejected', 'preapproval-entitlement-delinquent', 'charge-21', 'levelos-entitlement-delinquent', 'rejected', 'past_due'],
        [22, 'mp:payment:pix-22:refunded', null, 'payment-entitlement-refund', 'levelos-entitlement-refund', 'refunded', 'canceled'],
        [23, 'mp:payment:charge-23:charged_back', 'preapproval-entitlement-chargeback', 'charge-23', 'levelos-entitlement-chargeback', 'charged_back', 'canceled'],
    ];
    foreach ($revocations as [$userId, $eventId, $preapprovalId, $paymentId, $externalReference, $providerStatus, $expectedStatus]) {
        $result = subscription_reconcile_provider_event($db, $eventId, $preapprovalId, $paymentId, $externalReference, $providerStatus);
        test_assert_same('processed', $result['status'], 'Recognized provider revocation should be processed: ' . $providerStatus);
        test_assert_same(true, $result['entitlement_changed'], 'Paid access must be revoked/reduced for ' . $providerStatus);
        test_assert_same($expectedStatus, $db->query('SELECT status FROM subscriptions WHERE user_id = ' . $userId)->fetchColumn(), 'The matching user entitlement should be downgraded for ' . $providerStatus);
        $auditCount = (int)$db->query("SELECT COUNT(*) FROM audit_events WHERE event_type = 'subscription.entitlement_reconciled'")->fetchColumn();
        $duplicate = subscription_reconcile_provider_event($db, $eventId, $preapprovalId, $paymentId, $externalReference, $providerStatus);
        test_assert_same('duplicate', $duplicate['status'], 'The same provider revocation event must be idempotent: ' . $providerStatus);
        test_assert_same($auditCount, (int)$db->query("SELECT COUNT(*) FROM audit_events WHERE event_type = 'subscription.entitlement_reconciled'")->fetchColumn(), 'Retry must not duplicate audit for ' . $providerStatus);
    }
    test_assert_same(4, (int)$db->query("SELECT COUNT(*) FROM subscription_events WHERE event LIKE 'entitlement_%'")->fetchColumn(), 'Each distinct revocation should have one subscription event.');
    test_assert_same(4, (int)$db->query("SELECT COUNT(*) FROM audit_events WHERE event_type = 'subscription.entitlement_reconciled'")->fetchColumn(), 'Each first-time reconciliation should have an audit record.');
    test_assert_same('active', $db->query('SELECT status FROM subscriptions WHERE user_id = 24')->fetchColumn(), 'An event for another user must not revoke this user.');

    $pendingFailure = subscription_reconcile_provider_event(
        $db,
        'mp:payment:pending-25:rejected',
        'preapproval-pending-rejected',
        'pending-25',
        'levelos-pending-rejected',
        'rejected'
    );
    test_assert_same(false, $pendingFailure['entitlement_changed'], 'A failed unpaid checkout must not revoke another active entitlement.');
    test_assert_same('active', $db->query('SELECT status FROM subscriptions WHERE user_id = 25')->fetchColumn(), 'A pending checkout failure must not downgrade the active plan.');

    $partialRefund = subscription_reconcile_provider_event(
        $db,
        'mp:payment:partial-26:partially_refunded',
        null,
        'payment-partial-refund',
        'levelos-partial-refund',
        'partially_refunded'
    );
    test_assert_same('recorded', $partialRefund['status'], 'A partial refund is only recorded.');
    test_assert_same(false, $partialRefund['entitlement_changed'], 'A partial refund must not change the entitlement.');
    test_assert_same('active', $db->query('SELECT status FROM subscriptions WHERE user_id = 26')->fetchColumn(), 'Partial refunds must keep paid access.');

    $mediation = subscription_reconcile_provider_event(
        $db,
        'mp:payment:partial-26:in_mediation',
        null,
        'payment-partial-refund',
        'levelos-partial-refund',
        'in_mediation'
    );
    test_assert_same('recorded', $mediation['status'], 'An open dispute is only recorded.');
    test_assert_same('active', $db->query('SELECT status FROM subscriptions WHERE user_id = 26')->fetchColumn(), 'An open dispute must keep paid access until it is lost (charged_back).');

    $mismatchedOwner = subscription_reconcile_provider_event(
        $db,
        'mp:payment:cross-owner:refunded',
        'preapproval-entitlement-isolated',
        'cross-owner-payment',
        'levelos-entitlement-refund',
        'refunded'
    );
    test_assert_same('not_found', $mismatchedOwner['status'], 'Conflicting provider identifiers must not resolve to another user.');
    test_assert_same('active', $db->query('SELECT status FROM subscriptions WHERE user_id = 24')->fetchColumn(), 'A mismatched cross-user event must not change its mapped user.');
    test_assert_same('canceled', $db->query('SELECT status FROM subscriptions WHERE user_id = 22')->fetchColumn(), 'A conflicting event must not affect the referenced user either.');
};
