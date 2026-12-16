<?php
declare(strict_types=1);
require_once __DIR__ . '/../app/Shared/ApiMethod.php';
api_require_method(['POST']);

require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../totp.php';

header('Content-Type: application/json; charset=utf-8');
$uid = require_login();
require_verified_email($uid);
require_rate_limit('totp', 20, 60);
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Método não permitido.']);
    exit;
}
require_csrf();

$raw = file_get_contents('php://input', false, null, 0, 4097);
if (!is_string($raw) || strlen($raw) > 4096) {
    http_response_code(413);
    echo json_encode(['error' => 'Payload muito grande.']);
    exit;
}
$body = json_decode($raw, true);
$code = is_array($body) ? (string)($body['code'] ?? '') : '';

$db = get_db();
$stmt = $db->prepare('SELECT totp_secret, totp_enabled FROM users WHERE id = ?');
$stmt->execute([$uid]);
$user = $stmt->fetch();
if ($user && (int)$user['totp_enabled'] === 1) {
    http_response_code(409);
    echo json_encode(['error' => 'O 2FA já está ativo.']);
    exit;
}

try {
    $secret = $user && $user['totp_secret']
        ? totp_secret_decrypt((string)$user['totp_secret'], $uid)
        : '';
} catch (TokenCryptoException) {
    $secret = '';
}

if ($secret === '' || !totp_verify_code($secret, $code)) {
    http_response_code(400);
    echo json_encode(['error' => 'código inválido']);
    exit;
}

$storedSecret = (string)$user['totp_secret'];
$db->beginTransaction();
// Confirma exatamente o segredo validado. Um QR substituído concorrentemente não pode ser ativado.
$stmt = $db->prepare('UPDATE users SET totp_enabled = 1, session_version = session_version + 1
    WHERE id = ? AND totp_enabled = 0 AND totp_secret = ?');
$stmt->execute([$uid, $storedSecret]);
if ($stmt->rowCount() !== 1) {
    $db->rollBack();
    http_response_code(409);
    echo json_encode(['error' => 'O 2FA foi alterado durante a confirmação. Reinicie a configuração.']);
    exit;
}
$versionStmt = $db->prepare('SELECT session_version FROM users WHERE id = ?');
$versionStmt->execute([$uid]);
$newSessionVersion = (int)$versionStmt->fetchColumn();
$db->prepare('DELETE FROM totp_backup_codes WHERE user_id = ?')->execute([$uid]);

$codes = totp_generate_backup_codes();
$insert = $db->prepare('INSERT INTO totp_backup_codes (user_id, code_hash) VALUES (?, ?)');
foreach ($codes as $backupCode) {
    $insert->execute([$uid, password_hash($backupCode, PASSWORD_DEFAULT)]);
}
$db->commit();
if (!str_starts_with($storedSecret, 'v1:')) {
    try { totp_secret_migrate_after_verification($db, $uid, $storedSecret, $secret); }
    catch (Throwable) { error_log('Legacy TOTP migration failed after confirmation.'); }
}
// Preserva só esta sessão autenticada; dispositivos e sessões anteriores são revogados.
if (session_status() === PHP_SESSION_ACTIVE && ($_SESSION['user_id'] ?? null) === $uid) {
    session_regenerate_id(true);
    $_SESSION['session_version'] = $newSessionVersion;
    $_SESSION['last_activity'] = time();
}

echo json_encode(['ok' => true, 'backup_codes' => $codes]);
