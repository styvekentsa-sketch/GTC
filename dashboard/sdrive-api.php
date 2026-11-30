<?php
/**
 * Actualisation de la page S-Drive (assets/js/sdrive-live.js, toutes les 4 secondes). Administrateurs, lecture seule.
 *   GET → { health: {tone, label, text}, numbers: {…}, feed: "<li>…" }
 * Après la réponse, la file d'envoi est vidée : pratique si la tâche planifiée n'est pas encore programmée.
 * Session vérifiée sans être prolongée (GTC_PASSIVE_REQUEST, voir includes/auth.php).
 */
const GTC_PASSIVE_REQUEST = true;

require_once __DIR__ . '/../includes/dashboard.php';
require_once __DIR__ . '/../includes/sdrive.php';

auth_session_start();
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

$reply = static function (int $status, array $data): void {
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
};
if (!current_user()) {
    $reply(401, ['error' => 'Session expirée : reconnectez-vous.']);
    exit;
}
if (!is_admin()) {
    $reply(403, ['error' => 'Accès refusé.']);
    exit;
}
session_write_close();

[$tone, $label, $text] = sdrive_health();
$n = sdrive_numbers();
$reply(200, [
    'health'  => ['tone' => $tone, 'label' => $label, 'text' => $text],
    'numbers' => [
        'synced' => (string) $n['synced'], 'missing' => $n['missing'], 'pending' => (string) $n['pending'], 'failed' => $n['failed'],
        'used'   => $n['used'] === null ? '—' : sdrive_size($n['used']),
    ],
    'feed'    => sdrive_feed_html(),
]);

if ($n['pending'] > 0 || (sdrive_state()['usage_at'] ?? 0) < time() - 60) {
    if (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request();
    } elseif (function_exists('litespeed_finish_request')) {
        litespeed_finish_request();
    }
    ignore_user_abort(true);
    try {
        sdrive_flush(10);
        sdrive_refresh_usage();
    } catch (Throwable $e) {
        error_log('[GTC S-Drive] ' . $e->getMessage());
    }
}
