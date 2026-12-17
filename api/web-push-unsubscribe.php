<?php
declare(strict_types=1);
require_once __DIR__ . '/../app/Shared/ApiMethod.php';
api_require_method(['POST']);

require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../app/Modules/Push/WebPushSubscriptions.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');
$uid = require_login();
require_rate_limit('web_push_unsubscribe', 30, 60);
require_csrf();

$raw = file_get_contents('php://input', false, null, 0, 8193);
if (!is_string($raw) || strlen($raw) > 8192) {
    http_response_code(413);
    echo json_encode(['error' => 'payload_too_large']);
    exit;
}
$body = json_decode($raw, true);
if (!is_array($body)) {
    http_response_code(400);
    echo json_encode(['error' => 'invalid_payload']);
    exit;
}

try {
    WebPushSubscriptions::cancel(get_db(), $uid, $body['endpoint'] ?? null);
    session_write_close();
    echo json_encode(['ok' => true]);
} catch (InvalidArgumentException) {
    http_response_code(422);
    echo json_encode(['error' => 'invalid_subscription']);
} catch (Throwable $e) {
    error_log('web-push-unsubscribe.php: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'web_push_subscription_cancel_failed']);
}
