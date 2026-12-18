<?php
declare(strict_types=1);
require_once __DIR__ . '/../app/Shared/ApiMethod.php';
api_require_method(['GET', 'POST', 'DELETE']);

require_once __DIR__ . '/../auth.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

/**
 * A URL e a publishable key do Supabase são dados públicos presentes no APK.
 * Em produção, a configuração privada do PHP continua sendo preferida. Este
 * fallback permite que a ponte nativa seja ativada sem armazenar service-role
 * key ou qualquer segredo no aplicativo.
 */
function mobile_supabase_auth_client(): SupabaseAuthClient {
    if (supabase_auth_enabled()) return supabase_auth_client();

    $projectUrl = trim((string)($_SERVER['HTTP_X_LEVEL_SUPABASE_URL'] ?? ''));
    $publishableKey = trim((string)($_SERVER['HTTP_X_LEVEL_SUPABASE_KEY'] ?? ''));
    $expectedProjectUrl = 'https://vohkymrffrasgzkfpjng.supabase.co';

    if (!hash_equals($expectedProjectUrl, rtrim($projectUrl, '/'))) {
        throw new SupabaseAuthException('Unexpected authentication project.');
    }
    return new SupabaseAuthClient($projectUrl, $publishableKey);
}

function mobile_session_token_for_user(int $userId, int $sessionVersion): string
{
    $requestToken = level_os_mobile_session_request_token();
    if ($requestToken !== '') {
        $existing = level_os_mobile_session_resolve(get_db(), $requestToken);
        if (
            $existing !== null
            && $existing['user_id'] === $userId
            && $existing['session_version'] === $sessionVersion
        ) {
            return $requestToken;
        }
    }

    return level_os_mobile_session_issue(get_db(), $userId, $sessionVersion);
}

$method = $_SERVER['REQUEST_METHOD'];
if (!in_array($method, ['GET', 'POST', 'DELETE'], true)) {
    http_response_code(405);
    echo json_encode(['error' => 'method_not_allowed']);
    exit;
}

$rateSubject = 'i:' . substr(hash('sha256', client_ip()), 0, 62);
if (!rate_ok_for_subject('mobile_session', $rateSubject, 30, 60)) {
    http_response_code(429);
    header('Retry-After: 60');
    echo json_encode(['error' => 'too_many_requests']);
    exit;
}

if ($method === 'GET') {
    echo json_encode([
        'csrf' => csrf_token(),
        'authenticated' => current_user_id() !== null,
    ]);
    exit;
}

if ($method === 'DELETE') {
    $uid = current_user_id();
    if ($uid === null) {
        require_csrf();
    } else {
        level_os_mobile_session_revoke(
            get_db(),
            level_os_mobile_session_request_token(),
            $uid
        );
    }
    if ($uid !== null) {
        try {
            audit_record(get_db(), $uid, 'auth.logout', 'success', ['client' => 'native']);
        } catch (Throwable) {
        }
    }
    destroy_browser_session();
    echo json_encode(['status' => 'signed_out']);
    exit;
}

$raw = file_get_contents('php://input', false, null, 0, 65537);
if (!is_string($raw) || strlen($raw) > 65536) {
    http_response_code(413);
    echo json_encode(['error' => 'payload_too_large']);
    exit;
}
$requestPayload = json_decode($raw, true);
$localPassword = is_array($requestPayload)
    ? (string)($requestPayload['local_password'] ?? '')
    : '';
$mode = is_array($requestPayload) ? (string)($requestPayload['mode'] ?? '') : '';
$isNativeClient = hash_equals(
    'level-os-mobile-v1',
    (string)($_SERVER['HTTP_X_LEVEL_NATIVE_CLIENT'] ?? '')
);

// O bootstrap nativo apresenta uma credencial explicitamente no corpo ou no
// Authorization. Para qualquer outro cliente, preserva a proteção CSRF web.
if (!$isNativeClient) {
    require_csrf();
}

// Contas anteriores à adoção do Supabase continuam podendo entrar com a
// credencial existente. Usa exatamente o mesmo attempt_login() do site:
// password_hash, lockout, verificação de e-mail, auditoria e isolamento.
if ($mode === 'password') {
    $email = is_array($requestPayload)
        ? trim((string)($requestPayload['email'] ?? ''))
        : '';
    $password = is_array($requestPayload)
        ? (string)($requestPayload['password'] ?? '')
        : '';

    if (
        $email === ''
        || strlen($email) > 254
        || !filter_var($email, FILTER_VALIDATE_EMAIL)
        || $password === ''
        || strlen($password) > 1024
    ) {
        http_response_code(401);
        echo json_encode(['error' => 'invalid_credentials']);
        exit;
    }

    $result = attempt_login($email, $password);
    if ($result === 'ok') {
        $csrf = csrf_token();
        $userId = current_user_id();
        $sessionVersion = (int)($_SESSION['session_version'] ?? 0);
        if ($userId === null || $sessionVersion < 1) {
            http_response_code(503);
            echo json_encode(['error' => 'authentication_unavailable']);
            exit;
        }
        $mobileToken = mobile_session_token_for_user($userId, $sessionVersion);
        header('X-CSRF-Token: ' . $csrf);
        echo json_encode([
            'status' => 'authenticated',
            'provider' => 'password',
            'csrf' => $csrf,
            'mobile_token' => $mobileToken,
        ]);
        exit;
    }
    if ($result === '2fa_required') {
        http_response_code(403);
        echo json_encode(['error' => 'mfa_required']);
        exit;
    }
    if ($result === 'email_unverified') {
        http_response_code(403);
        echo json_encode(['error' => 'email_unverified']);
        exit;
    }
    if ($result === 'locked') {
        http_response_code(429);
        header('Retry-After: ' . (LOCKOUT_MINUTES * 60));
        echo json_encode(['error' => 'too_many_requests']);
        exit;
    }

    http_response_code(401);
    echo json_encode(['error' => 'invalid_credentials']);
    exit;
}

try {
    $identity = mobile_supabase_auth_client()->verifyAccessToken(supabase_bearer_token());
    if ($identity->hasVerifiedTotp && $identity->assuranceLevel !== 'aal2') {
        http_response_code(403);
        echo json_encode(['status' => 'supabase_mfa_required']);
        exit;
    }

    $identityService = new SupabaseIdentityService(get_db());
    $resolved = $identityService->resolve($identity);
    if ($resolved['totp_enabled'] && $identity->assuranceLevel !== 'aal2') {
        http_response_code(403);
        echo json_encode(['status' => 'mfa_required']);
        exit;
    }
    if ($resolved['totp_enabled'] && $identity->hasVerifiedTotp) {
        $identityService->retireLegacyTotp($resolved['user_id']);
    }

    complete_login($resolved['user_id'], $resolved['session_version']);
    mark_supabase_session($identity);
    $csrf = csrf_token();
    $mobileToken = mobile_session_token_for_user(
        $resolved['user_id'],
        $resolved['session_version']
    );
    header('X-CSRF-Token: ' . $csrf);
    echo json_encode([
        'status' => 'authenticated',
        'created' => $resolved['created'],
        'csrf' => $csrf,
        'mobile_token' => $mobileToken,
    ]);
} catch (SupabaseAccountLinkRequiredException) {
    // O e-mail já existia antes da migração para Supabase. No login nativo por
    // senha, a mesma credencial local pode confirmar a posse e concluir a
    // vinculação sem abrir uma WebView. A senha só existe durante esta request.
    if (
        isset($identity)
        && $identity instanceof SupabaseIdentity
        && $localPassword !== ''
        && strlen($localPassword) <= 1024
    ) {
        if (!rate_ok_for_subject('mobile_account_link', $rateSubject, 6, 900)) {
            http_response_code(429);
            header('Retry-After: 900');
            echo json_encode(['error' => 'too_many_requests']);
            exit;
        }
        $lookup = get_db()->prepare(
            'SELECT id, password_hash, session_version, totp_enabled
             FROM users
             WHERE LOWER(email) = LOWER(?)
             LIMIT 1'
        );
        $lookup->execute([$identity->email]);
        $existing = $lookup->fetch();
        $hash = is_array($existing) ? (string)($existing['password_hash'] ?? '') : '';

        if ($hash !== '' && password_verify($localPassword, $hash)) {
            if ((int)($existing['totp_enabled'] ?? 0) === 1) {
                stage_pending_supabase_link($identity);
                http_response_code(403);
                echo json_encode(['error' => 'mfa_required']);
                exit;
            }

            $userId = (int)$existing['id'];
            (new SupabaseIdentityService(get_db()))->linkExisting($userId, $identity);
            complete_login($userId, max(1, (int)$existing['session_version']));
            mark_supabase_session($identity);
            $csrf = csrf_token();
            $mobileToken = mobile_session_token_for_user(
                $userId,
                max(1, (int)$existing['session_version'])
            );
            header('X-CSRF-Token: ' . $csrf);
            echo json_encode([
                'status' => 'authenticated',
                'created' => false,
                'linked' => true,
                'csrf' => $csrf,
                'mobile_token' => $mobileToken,
            ]);
            exit;
        }
    }

    http_response_code(409);
    echo json_encode(['error' => 'link_required']);
} catch (SupabaseAuthException $e) {
    error_log('Native session validation failed: ' . $e->getMessage());
    http_response_code(401);
    echo json_encode(['error' => 'invalid_authentication']);
} catch (Throwable $e) {
    error_log('Native session exchange failed (' . get_class($e) . ').');
    http_response_code(503);
    echo json_encode(['error' => 'authentication_unavailable']);
}
