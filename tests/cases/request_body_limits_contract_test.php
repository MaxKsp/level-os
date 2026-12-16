<?php
declare(strict_types=1);
require_once __DIR__ . '/../bootstrap.php';

return static function (): void {
    $root = test_repo_root();
    $mobileSession = (string)file_get_contents($root . '/api/mobile-session.php');
    $marketingEvent = (string)file_get_contents($root . '/api/marketing-event.php');

    test_assert_true(
        str_contains($mobileSession, "file_get_contents('php://input', false, null, 0, 65537)")
            && str_contains($mobileSession, 'strlen($raw) > 65536')
            && str_contains($mobileSession, 'http_response_code(413)')
            && strpos($mobileSession, 'http_response_code(413)') < strpos($mobileSession, 'json_decode($raw, true)'),
        'Mobile-session JSON must be bounded to 64 KiB before decoding.'
    );
    test_assert_true(
        str_contains($marketingEvent, "file_get_contents('php://input', false, null, 0, 4097)")
            && str_contains($marketingEvent, 'strlen($raw) > 4096')
            && str_contains($marketingEvent, 'http_response_code(413)')
            && strpos($marketingEvent, 'http_response_code(413)') < strpos($marketingEvent, 'json_decode($raw, true)'),
        'Marketing-event JSON must be bounded to 4 KiB before decoding.'
    );
};
