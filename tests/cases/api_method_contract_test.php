<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../helpers/http_smoke_client.php';

return static function (): void {
    $repoRoot = test_repo_root();
    $endpointCount = 0;
    $apiFiles = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($repoRoot . '/api', FilesystemIterator::SKIP_DOTS));
    foreach ($apiFiles as $apiFile) {
        if (!$apiFile->isFile() || strtolower($apiFile->getExtension()) !== 'php') continue;
        $endpointCount++;
        $source = (string)file_get_contents($apiFile->getPathname());
        $guardPosition = strpos($source, 'api_require_method(');
        $accessPositions = array_filter([
            strpos($source, "file_get_contents('php://input'"),
            strpos($source, 'get_db('),
        ], static fn($position) => $position !== false);
        test_assert_true(
            str_contains($source, 'ApiMethod.php') && $guardPosition !== false
                && ($accessPositions === [] || $guardPosition < min($accessPositions)),
            basename($apiFile->getPathname()) . ' must guard methods before body reads or database access.'
        );
    }
    test_assert_true($endpointCount > 0, 'The method contract must cover PHP endpoints in api/.');

    $cases = [
        ['/api/data.php', 'GET', 'PUT', 'GET, POST'],
        ['/api/assistant.php', 'POST', 'GET', 'POST'],
        ['/api/me.php', 'GET', 'POST', 'GET'],
    ];

    foreach ($cases as [$path, $allowedMethod, $rejectedMethod, $allowHeader]) {
        $accepted = fapi_run_isolated_request($repoRoot, $path, $allowedMethod, '', []);
        test_assert_same(401, $accepted['status'], "$path must pass its method gate before the unauthenticated request is rejected.");

        $rejected = fapi_run_isolated_request($repoRoot, $path, $rejectedMethod, '', []);
        test_assert_same(405, $rejected['status'], "$path must reject $rejectedMethod with 405.");
        test_assert_same($allowHeader, $rejected['allow'] ?? '', "$path must advertise its supported methods.");
        test_assert_same('application/json; charset=utf-8', $rejected['contentType'], "$path must return JSON for a rejected method.");
        test_assert_same('method_not_allowed', json_decode($rejected['body'], true)['error'] ?? null, "$path must return the shared JSON method error.");
    }
};
