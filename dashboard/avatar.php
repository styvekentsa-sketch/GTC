<?php
/**
 * Photo de profil des comptes (includes/user_avatar.php).
 *
 *   GET  avatar.php?u=ID&v=version                  la photo (JPEG) — tout compte connecté
 *   POST avatar.php  action=save   (csrf_token, photo)   sa propre photo
 *   POST avatar.php  action=delete (csrf_token)          retire sa propre photo
 *
 * Chacun ne modifie que SA photo : l'identifiant vient de la session, jamais de la requête. Un administrateur peut
 * retirer celle d'un autre compte depuis Utilisateurs (dashboard/users.php).
 */
ini_set('display_errors', '0');   // réponse image ou JSON : aucun message PHP ne doit s'y glisser
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    define('GTC_PASSIVE_REQUEST', true);   // affichage : la session n'est ni prolongée ni renouvelée
}
require_once __DIR__ . '/../includes/dashboard.php';

auth_session_start();
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex, nofollow');

$json = static function (int $status, array $data): never {
    http_response_code($status);
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
};

$user = current_user();
if (!$user) {
    $json(401, ['error' => 'Session expirée : reconnectez-vous.']);
}

/* ---------- Affichage ---------- */
if (!is_post()) {
    session_write_close();
    $row  = db_one('SELECT id, avatar FROM users WHERE id = ?', [(int) ($_GET['u'] ?? 0)]);
    $path = user_avatar_path($row['avatar'] ?? null);
    if ($path === null) {
        $json(404, ['error' => 'Aucune photo.']);
    }
    // L'adresse change à chaque nouvelle photo (v) : le navigateur peut la garder
    $current = user_avatar_url($row) === 'avatar.php?u=' . (int) $row['id'] . '&v=' . (string) ($_GET['v'] ?? '');
    header('Content-Type: image/jpeg');
    header('Content-Length: ' . filesize($path));
    header('Cache-Control: private, ' . ($current ? 'max-age=31536000, immutable' : 'no-cache'));
    header('Pragma:');
    header('Expires:');
    header("Content-Security-Policy: default-src 'none'; sandbox");
    header('Cross-Origin-Resource-Policy: same-origin');
    readfile($path);
    exit;
}

/* ---------- Enregistrement / retrait ---------- */
// Envoi plus gros que post_max_size : PHP a vidé $_POST (et donc le jeton)
if (!$_POST && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
    $json(413, ['error' => 'La photo est trop lourde.']);
}
if (!hash_equals(csrf_token(), (string) ($_POST['csrf_token'] ?? ''))) {
    $json(403, ['error' => 'Session expirée : rechargez la page.']);
}
$id = (int) $user['id'];
try {
    switch ((string) ($_POST['action'] ?? '')) {
        case 'save':
            $file = user_avatar_store($id, is_array($_FILES['photo'] ?? null) ? $_FILES['photo'] : []);
            user_avatar_set($id, $file);
            activity_log('update', 'user', $id, $user['name'], ['action' => 'Photo de profil modifiée']);
            $json(200, ['url' => user_avatar_url(['id' => $id, 'avatar' => $file])]);
            // no break (réponse envoyée)
        case 'delete':
            user_avatar_set($id, null);
            activity_log('update', 'user', $id, $user['name'], ['action' => 'Photo de profil retirée']);
            $json(200, ['url' => null]);
            // no break (réponse envoyée)
        default:
            $json(400, ['error' => 'Action inconnue.']);
    }
} catch (PDOException $e) {
    error_log('[GTC] Photo de profil : ' . $e->getMessage());
    $json(500, ['error' => "La photo n'a pas pu être enregistrée."]);
} catch (RuntimeException $e) {
    $json(422, ['error' => $e->getMessage()]);
}
