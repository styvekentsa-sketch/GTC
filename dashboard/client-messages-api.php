<?php
/**
 * API de la page « Messages aux clients » (assets/js/client-messages.js).
 *
 *   GET  ?q=jean                  clients du répertoire (20 au plus)      droit « Répertoire des clients »
 *   GET  ?all=1                   tous les clients joignables             droit « Répertoire des clients »
 *   POST op=sent  id, channel     note un message comme envoyé (conversation ouverte)
 *   POST op=status occasion, texte  note un statut WhatsApp publié (texte complet, 700 caractères au plus)
 * Seuls le nom, le téléphone et l'e-mail sont renvoyés, jamais les pièces ni les numéros d'identité.
 */
require_once __DIR__ . '/../includes/dashboard.php';
require_once __DIR__ . '/../includes/client_messages.php';

auth_session_start();
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex, nofollow');

$reply = function (int $code, array $data): never {
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
};

$user = current_user();
if (!$user) {
    $reply(401, ['error' => 'Session expirée : reconnectez-vous.']);
}
if (!annonces_can('messages', $user)) {
    $reply(403, ['error' => 'Accès refusé.']);
}

if (!is_post()) {
    if (!annonces_can('repertoire', $user)) {
        $reply(403, ['error' => 'Vous n\'avez pas accès au répertoire des clients.']);
    }
    $q = mb_substr(trim(mb_scrub(query('q'), 'UTF-8')), 0, 80);
    if (query('all') === '1') {
        $reply(200, ['results' => cm_directory()]);
    }
    $reply(200, ['results' => mb_strlen($q) < 2 ? [] : cm_directory($q)]);
}

if (empty($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], (string) ($_POST['csrf_token'] ?? ''))) {
    $reply(419, ['error' => 'La page a expiré : rechargez-la.']);
}
if (post('op') === 'status') {
    $text = cm_text((string) ($_POST['texte'] ?? ''), CM_STATUS_MAX + 1, true);
    if ($text === '' || mb_strlen($text) > CM_STATUS_MAX || !isset(CM_TEMPLATES[post('occasion')])) {
        $reply(400, ['error' => 'Statut vide ou trop long.']);
    }
    cm_status_log(post('occasion'), $text, $user);
    $reply(200, ['updated' => true]);
}
if (post('op') !== 'sent' || post('channel') === 'statut' || !isset(CM_CHANNELS[post('channel')])) {
    $reply(400, ['error' => 'Demande non reconnue.']);
}
$st = db_query("UPDATE client_messages SET status = 'sent', channel = ?, sent_at = ? WHERE id = ? AND created_by = ? AND status = 'prepared'",
    [post('channel'), db_now(), (int) post('id'), (int) $user['id']]);
$reply(200, ['updated' => $st->rowCount() === 1]);
