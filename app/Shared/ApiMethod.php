<?php
declare(strict_types=1);

function api_require_method(array $allowedMethods): void {
    $method = (string)($_SERVER['REQUEST_METHOD'] ?? '');
    if (in_array($method, $allowedMethods, true)) return;

    http_response_code(405);
    header('Allow: ' . implode(', ', $allowedMethods));
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => 'method_not_allowed']);
    exit;
}
