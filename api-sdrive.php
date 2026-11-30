<?php
/**
 * Réception des webhooks de S-Drive (cloud privé de l'entreprise) — voir includes/sdrive.php.
 *
 *   POST, corps JSON : { id, type, createdAt, integrationId, data }
 *   X-SDrive-Signature: t=<secondes>,v1=<HMAC-SHA256 de "t.corps">
 *
 * Réponses : 200 traité (ou déjà reçu), 401 signature invalide ou expirée, 404 connexion inactive, 400 / 413 message invalide.
 * Aucune session, aucun cookie : seul le secret partagé authentifie l'appel.
 */
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/sdrive.php';

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex, nofollow');

const SDRIVE_WEBHOOK_MAX = 256 * 1024;

$reply = static function (int $status, array $data): never {
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
};

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    $reply(405, ['error' => 'method']);
}
$body = (string) file_get_contents('php://input', false, null, 0, SDRIVE_WEBHOOK_MAX + 1);
if (strlen($body) > SDRIVE_WEBHOOK_MAX) {
    $reply(413, ['error' => 'too_large']);
}

try {
    if (!sdrive_connected()) {
        $reply(404, ['error' => 'not_connected']);
    }
    if (!sdrive_verify_signature(sdrive_secret('sdrive_secret'), $body, (string) ($_SERVER['HTTP_X_SDRIVE_SIGNATURE'] ?? ''))) {
        $reply(401, ['error' => 'signature']);
    }
    $msg = json_decode($body, true);
    if (!is_array($msg) || !is_string($msg['id'] ?? null) || !preg_match('/^[0-9a-f-]{36}$/D', $msg['id'])
        || !is_string($msg['type'] ?? null) || !preg_match('/^[a-z_.]{1,60}$/D', $msg['type'])) {
        $reply(400, ['error' => 'invalid']);
    }
    $msg['data'] = is_array($msg['data'] ?? null) ? $msg['data'] : [];
    $reply(200, ['ok' => true, 'duplicate' => !sdrive_receive($msg)]);
} catch (Throwable $e) {
    error_log('[GTC S-Drive] webhook : ' . $e->getMessage());
    $reply(500, ['error' => 'server']);   // S-Drive réessaiera
}
