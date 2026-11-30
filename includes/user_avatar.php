<?php
/**
 * Photo de profil des comptes du Dashboard.
 *
 *   Envoi      : Paramètres → Mon profil (assets/js/avatar-editor.js : recadrage dans le navigateur, JPEG carré 512 px)
 *   Réception  : dashboard/avatar.php (POST) — image vérifiée puis réencodée : rien du fichier d'origine n'est conservé
 *   Affichage  : user_avatar() ; fichier servi par dashboard/avatar.php aux comptes connectés uniquement
 *   Stockage   : « gtc-uploads/users » à côté du site (includes/uploads.php : survit aux mises à jour, inclus dans la
 *                sauvegarde S-Drive), à défaut data/avatars. Jamais servi par image.php (public).
 * Sans photo, les initiales du nom sont affichées.
 */
require_once __DIR__ . '/uploads.php';
require_once __DIR__ . '/icons.php';   // initials()

const USER_AVATAR_SIZE      = 512;                // côté de l'image enregistrée (px)
const USER_AVATAR_MAX_BYTES = 2 * 1024 * 1024;    // image déjà recadrée par le navigateur (≈ 100 Ko en pratique)

/** Dossier des photos (créé au besoin), ou null s'il n'est pas utilisable. */
function user_avatar_dir(): ?string
{
    $root = uploads_root();
    $dir  = $root !== null ? $root . DIRECTORY_SEPARATOR . 'users' : dirname(__DIR__) . '/data/avatars';
    return (is_dir($dir) || @mkdir($dir, 0755, true)) && is_writable($dir) ? $dir : null;
}

/** Chemin d'une photo existante, ou null (nom vérifié : aucun chemin accepté). */
function user_avatar_path(?string $file): ?string
{
    if ($file === null || !preg_match('/^u\d+-[0-9a-f]{16}\.jpg$/D', $file)) {
        return null;
    }
    $dir = user_avatar_dir();
    return $dir !== null && is_file($dir . '/' . $file) ? $dir . '/' . $file : null;
}

/** Adresse de la photo (relative à dashboard/, versionnée), ou null. $user : id, avatar. */
function user_avatar_url(array $user): ?string
{
    return user_avatar_path($user['avatar'] ?? null) === null ? null
        : 'avatar.php?u=' . (int) $user['id'] . '&v=' . substr((string) $user['avatar'], -20, 16);
}

/**
 * Avatar : photo, sinon initiales. $user : id, name, avatar. $class : classes CSS (taille : avatar--sm | --lg).
 * data-avatar-user : mis à jour en direct sur la page après un changement de photo.
 */
function user_avatar(array $user, string $class = ''): string
{
    $url = user_avatar_url($user);
    return '<span class="avatar ' . e($class) . '" data-avatar-user="' . (int) ($user['id'] ?? 0) . '" aria-hidden="true">'
        . '<span class="avatar__initials">' . e(initials((string) ($user['name'] ?? '?'))) . '</span>'
        . ($url !== null ? '<img class="avatar__img" src="' . e($url) . '" alt="" width="96" height="96" decoding="async">' : '')
        . '</span>';
}

/** Supprime le fichier d'une photo. */
function user_avatar_unlink(?string $file): void
{
    if ($path = user_avatar_path($file)) {
        @unlink($path);
    }
}

/**
 * Enregistre la photo envoyée pour le compte $userId. Retourne le nom du fichier.
 * @throws RuntimeException message destiné à l'utilisateur
 */
function user_avatar_store(int $userId, array $upload): string
{
    $error = $upload['error'] ?? UPLOAD_ERR_NO_FILE;
    if (in_array($error, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) || (int) ($upload['size'] ?? 0) > USER_AVATAR_MAX_BYTES) {
        throw new RuntimeException('La photo est trop lourde.');
    }
    if ($error !== UPLOAD_ERR_OK || !is_uploaded_file((string) ($upload['tmp_name'] ?? ''))) {
        throw new RuntimeException("L'envoi de la photo a échoué. Réessayez.");
    }
    $tmp  = $upload['tmp_name'];
    $info = @getimagesize($tmp);
    $mime = class_exists('finfo') ? (new finfo(FILEINFO_MIME_TYPE))->file($tmp) : 'image/jpeg';
    // Le navigateur envoie toujours un JPEG carré : toute autre forme est refusée AVANT décodage (image piégée)
    if (!$info || $info[2] !== IMAGETYPE_JPEG || $mime !== 'image/jpeg') {
        throw new RuntimeException('Format de photo non accepté.');
    }
    if ($info[0] !== $info[1] || $info[0] < 64 || $info[0] > 1024) {
        throw new RuntimeException('Dimensions de la photo invalides.');
    }
    $dir = user_avatar_dir();
    if ($dir === null) {
        throw new RuntimeException("Le dossier des photos n'est pas accessible en écriture.");
    }
    $name = 'u' . $userId . '-' . bin2hex(random_bytes(8)) . '.jpg';
    $dest = $dir . '/' . $name;

    if (function_exists('imagecreatefromjpeg')) {
        // Réencodage : métadonnées (position GPS…) et contenu caché éliminés
        $src = @imagecreatefromjpeg($tmp);
        if (!$src) {
            throw new RuntimeException('Photo illisible ou endommagée.');
        }
        $out = imagecreatetruecolor(USER_AVATAR_SIZE, USER_AVATAR_SIZE);
        imagecopyresampled($out, $src, 0, 0, 0, 0, USER_AVATAR_SIZE, USER_AVATAR_SIZE, $info[0], $info[1]);
        imageinterlace($out, true);
        $saved = imagejpeg($out, $dest, 86);
    } else {
        $saved = move_uploaded_file($tmp, $dest);   // extension GD absente : image déjà redessinée par le navigateur
    }
    if (!$saved) {
        @unlink($dest);
        throw new RuntimeException("La photo n'a pas pu être enregistrée.");
    }
    @chmod($dest, 0644);
    return $name;
}

/** Remplace (ou retire, $file = null) la photo d'un compte et supprime l'ancien fichier. */
function user_avatar_set(int $userId, ?string $file): void
{
    $old = db_value('SELECT avatar FROM users WHERE id = ?', [$userId]);
    db_query('UPDATE users SET avatar = ? WHERE id = ?', [$file, $userId]);
    if ($old !== $file) {
        user_avatar_unlink($old === null ? null : (string) $old);
    }
}
