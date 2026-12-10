<?php
/**
 * GTC-Vault — Boîte à documents : actions de l'explorateur (vault/boite.php). Réponses JSON, sauf le téléchargement.
 *
 *   POST (jeton CSRF : champ csrf_token) — op=
 *     upload        un fichier (champ « file ») dans un dossier (folder = uuid, vide = racine) ; nature et date devinées
 *                   d'après le nom ; même contenu déjà dans la boîte : signalé (duplicate), sauf force=1 ;
 *                   compressed=1 (+ original_size, original_sha256) : fichier allégé dans le navigateur avant l'envoi
 *     replace       compression d'un fichier rangé (id, file, expected_sha256 = empreinte de l'original lu) : la version
 *                   allégée remplace l'original si elle est plus légère (droit « box_compress »)
 *     compress_done fin d'une compression de plusieurs fichiers : une seule ligne de journal
 *     upload_done   fin d'un lot : une seule ligne de journal (et un seul e-mail d'activité) pour tout le lot
 *     mkdir         nouveau dossier (parent, name) ; reuse=1 : le dossier du même nom est repris (dépôt d'un dossier entier)
 *     folder_save   renommer un dossier / modifier sa note (id, name, note)
 *     folder_delete supprimer un dossier VIDE (id)
 *     file_save     nom, nature, date, tiers, note d'un fichier (id, …)
 *     move          déplacer des fichiers (files[]) et des dossiers (folders[]) vers « to » (uuid, vide = racine)
 *     set_kind      même nature pour plusieurs fichiers (files[], nature)
 *     delete        supprimer des fichiers (files[]) : administrateurs, ou l'auteur dans les 24 h
 *     import        ranger dans la boîte des dossiers « sur documents » (clients[] = uuid)
 *   GET — op=
 *     view          lien signé de l'aperçu filigrané (viewer.php, 10 minutes)
 *     download      original (administration, conformité), journalisé
 *     folders       arborescence (choix de la destination d'un déplacement)
 *     source        original lu pour être compressé dans le navigateur (droit « box_compress »), journalisé
 *     compress_list fichiers d'un dossier et de ses sous-dossiers (folder = uuid), pour les compresser
 */
declare(strict_types=1);

ini_set('display_errors', '0');   // réponse JSON ou fichier : aucun message PHP ne doit s'y glisser

require_once __DIR__ . '/../../includes/vault_box.php';
require_once __DIR__ . '/../../includes/sdrive_box.php';   // copie automatique dans S-Drive (sdrive_on_box)

$op = (string) ($_REQUEST['op'] ?? '');
$user = vault_guard($op === 'download' ? 'plain' : 'json', 'box');   // droit « Consulter la Boîte à documents » (vault/acces.php)
$pdo = vault_db();

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

/** Réponse JSON puis fin. */
function box_json(array $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function box_error(string $message, int $status = 400): never
{
    box_json(['ok' => false, 'message' => $message], $status);
}

/** Chemin absolu du fichier rangé, toujours à l'intérieur du stockage ; null s'il est absent. */
function box_file_path(array $file): ?string
{
    $base = realpath(KYC_STORAGE_DIR);
    $path = realpath(KYC_STORAGE_DIR . '/' . $file['chemin_fichier']);
    return $base !== false && $path !== false && str_starts_with($path, $base . DIRECTORY_SEPARATOR) && is_file($path) ? $path : null;
}

/** Empreinte SHA-256 envoyée par le navigateur (champ $key), ou null. */
function box_posted_sha(string $key): ?string
{
    $v = strtolower(trim((string) ($_POST[$key] ?? '')));
    return preg_match('/^[0-9a-f]{64}$/', $v) ? $v : null;
}

/** Dossier désigné par un uuid ('' = racine → null) ; uuid inconnu : erreur. */
function box_target(string $uuid): ?array
{
    if ($uuid === '') {
        return null;
    }
    return box_folder_by_uuid($uuid) ?? box_error('Ce dossier n\'existe plus. Rechargez la page.', 404);
}

/** Liste d'uuid envoyée (files[] / folders[]), au plus 500. */
function box_uuids(string $key): array
{
    $list = $_POST[$key] ?? [];
    return array_slice(array_values(array_unique(array_filter(is_array($list) ? $list : [],
        fn ($v) => is_string($v) && preg_match('/^[0-9a-f-]{36}$/', $v)))), 0, 500);
}

// ---------- Lecture (GET) ----------
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    if ($op !== 'view') {
        session_write_close();   // lecture seule : les autres requêtes de l'agent ne sont pas bloquées
    }
    switch ($op) {
        case 'view':
            // Lien signé avec la clé de la session (écrite si besoin), puis session libérée
            $file = box_file_by_uuid((string) ($_GET['id'] ?? '')) ?? box_error('Ce fichier n\'existe plus.', 404);
            $pdf = $file['mime_type'] === 'application/pdf';
            $url = vault_viewer_url((int) $file['id'], $pdf ? 'box-pdf' : 'box');
            session_write_close();
            box_json(['ok' => true, 'url' => $url, 'kind' => $pdf ? 'pdf' : 'image', 'label' => $file['nom']]);

        case 'download':
            $file = box_file_by_uuid((string) ($_GET['id'] ?? ''));
            if (!$file) {
                vault_fail('plain', 404, 'not_found', 'Ce fichier n\'existe plus.');
            }
            if (!box_can_download($user)) {
                vault_audit('access_denied', null, null, 'Téléchargement refusé (rôle « ' . ($user['role'] ?? '?') . ' ») : « ' . $file['nom'] . ' » (Boîte à documents)');
                vault_fail('plain', 403, 'forbidden', 'Le téléchargement de l\'original est réservé à l\'administration et à la conformité.');
            }
            $base = realpath(KYC_STORAGE_DIR);
            $path = realpath(KYC_STORAGE_DIR . '/' . $file['chemin_fichier']);
            if ($base === false || $path === false || !str_starts_with($path, $base . DIRECTORY_SEPARATOR) || !is_file($path)) {
                error_log('[GTC-Vault boîte] fichier absent : #' . $file['id']);
                vault_fail('plain', 404, 'not_found', 'Fichier introuvable sur le serveur.');
            }
            vault_audit('box_download', null, null, $user['name'] . ' a téléchargé l\'original de « ' . $file['nom'] . ' » (Boîte à documents'
                . ($file['folder_id'] ? ', ' . box_path_label((int) $file['folder_id']) : '') . ')');
            $ext = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png'][$file['mime_type']] ?? 'bin';
            $name = trim((string) preg_replace('/[^\p{L}\p{N} ._()\-]/u', '_', $file['nom'])) ?: 'document';
            $ascii = trim((string) preg_replace('/[^A-Za-z0-9 ._()\-]/', '_', iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $name) ?: 'document'));
            header('Content-Type: ' . $file['mime_type']);
            header('Content-Disposition: attachment; filename="' . $ascii . '.' . $ext . '"; filename*=UTF-8\'\'' . rawurlencode($name . '.' . $ext));
            header('Content-Length: ' . filesize($path));
            header('Content-Security-Policy: default-src \'none\'; sandbox');
            readfile($path);
            exit;

        case 'source':
            // Original lu par le navigateur pour le compresser (droit « Compresser les documents rangés »)
            $file = box_file_by_uuid((string) ($_GET['id'] ?? ''));
            if (!$file) {
                vault_fail('plain', 404, 'not_found', 'Ce fichier n\'existe plus.');
            }
            if (!box_can_compress($user)) {
                vault_audit('access_denied', null, null, 'Compression refusée (rôle « ' . ($user['role'] ?? '?') . ' ») : « ' . $file['nom'] . ' » (Boîte à documents)');
                vault_fail('plain', 403, 'forbidden', 'La compression des documents rangés n\'est pas autorisée pour votre rôle.');
            }
            $path = box_file_path($file) ?? vault_fail('plain', 404, 'not_found', 'Fichier introuvable sur le serveur.');
            vault_audit('box_compress_read', null, null, $user['name'] . ' a ouvert l\'original de « ' . $file['nom'] . ' » pour le compresser (Boîte à documents, fichier #' . $file['id'] . ')');
            header('Content-Type: ' . $file['mime_type']);
            header('Content-Disposition: attachment; filename="document"');
            header('Content-Length: ' . filesize($path));
            header('Content-Security-Policy: default-src \'none\'; sandbox');
            readfile($path);
            exit;

        case 'compress_list':
            // Fichiers d'un dossier et de ses sous-dossiers (compression d'un dossier entier)
            if (!box_can_compress($user)) {
                box_error('La compression des documents rangés n\'est pas autorisée pour votre rôle.', 403);
            }
            $folder = box_target((string) ($_GET['folder'] ?? '')) ?? box_error('Choisissez un dossier.', 422);
            $list = array_map(fn ($r) => ['uuid' => $r['uuid'], 'nom' => $r['nom'], 'size' => (int) $r['taille_fichier'], 'mime' => $r['mime_type']],
                box_subtree_files((int) $folder['id']));
            box_json(['ok' => true, 'files' => $list]);

        case 'folders':
            $tree = [];
            foreach (box_folders_map() as $f) {
                $tree[] = ['uuid' => $f['uuid'], 'nom' => $f['nom'], 'parent' => $f['parent_id'] !== null ? (box_folders_map()[$f['parent_id']]['uuid'] ?? null) : null];
            }
            box_json(['ok' => true, 'folders' => $tree]);
    }
    box_error('Action inconnue.');
}

// ---------- Modifications (POST, jeton CSRF) ----------
if (empty($_SESSION['csrf_token']) || !hash_equals((string) $_SESSION['csrf_token'], (string) ($_POST['csrf_token'] ?? ''))) {
    // L'utilisateur est bien connecté (vault_guard) : on renvoie le jeton en cours, la page le reprend et
    // relance l'envoi d'elle-même. Sans risque : un site tiers ne peut ni lire cette réponse, ni envoyer
    // le cookie de session (SameSite=Strict).
    box_json(['ok' => false, 'expired' => true, 'csrf' => csrf_token(),
        'message' => 'La page a expiré. Rechargez-la puis recommencez.'], 419);
}
session_write_close();
// Toute modification (dépôt, classement, déplacement, suppression, rangement de dossiers) : droit « Déposer et classer »
if (!vault_can('box_edit', $user)) {
    vault_audit('access_denied', null, null, 'Boîte à documents : modification refusée (' . $op . ', rôle « ' . ($user['role'] ?? '?') . ' »)');
    box_error('Vous pouvez consulter la Boîte, mais pas la modifier. Demandez ce droit à un administrateur.', 403);
}
$now = date('Y-m-d H:i:s');
$uid = (int) $user['id'];

switch ($op) {
    // ---------- Dépôt d'un fichier ----------
    case 'upload':
        $folder = box_target((string) ($_POST['folder'] ?? ''));
        $f = $_FILES['file'] ?? null;
        if (!$f || $f['error'] === UPLOAD_ERR_NO_FILE) {
            box_error('Aucun fichier reçu.');
        }
        $check = kyc_check_file($f, BOX_FILE_CAP);
        if (is_string($check)) {
            box_error($check, 422);
        }
        $hash = hash_file('sha256', $f['tmp_name']) ?: null;
        // Fichier compressé dans le navigateur avant l'envoi : taille et empreinte de l'original (place gagnée, doublons)
        $origine = null;
        if (($_POST['compressed'] ?? '') === '1') {
            $sizeOrig = (int) ($_POST['original_size'] ?? 0);
            if ($sizeOrig > (int) $f['size'] && $sizeOrig <= 1024 * 1048576) {
                $origine = [$sizeOrig, box_posted_sha('original_sha256')];
            }
        }
        if ($hash && ($_POST['force'] ?? '') !== '1') {
            $dup = box_find_duplicate([$hash, $origine[1] ?? null]);
            if ($dup) {
                box_json(['ok' => false, 'duplicate' => true, 'message' => 'Déjà dans la boîte : « ' . $dup['nom'] . ' »'
                    . ($dup['folder_id'] ? ' (dossier ' . box_path_label((int) $dup['folder_id']) . ')' : ' (racine)') . '.']);
            }
        }
        // Nom affiché : nom d'origine envoyé à part (le nom du fichier lui-même a été nettoyé pour le pare-feu de l'hébergeur)
        $display = trim(mb_substr((string) ($_POST['display'] ?? ''), 0, 255));
        $base = pathinfo(basename(str_replace('\\', '/', $display !== '' ? $display : (string) $f['name'])), PATHINFO_FILENAME);
        $meta = [
            'nom'           => box_clean_name(str_replace('_', ' ', $base), BOX_FILE_NAME_MAX) ?: 'Document du ' . date('d/m/Y'),
            'nature'        => isset(BOX_KINDS[$_POST['nature'] ?? '']) ? (string) $_POST['nature'] : box_guess_kind($base),
            'date_document' => box_guess_date($base),
            'tiers'         => null,
            'note'          => null,
            'origine'       => $origine,
            'nom_original'  => $origine ? basename(str_replace('\\', '/', $display !== '' ? $display : (string) $f['name'])) : null,
        ];
        try {
            [$row] = box_store_file($pdo, $f + ['ext' => $check[0], 'mime' => $check[1]], $folder ? (int) $folder['id'] : null, $meta, $uid, (string) $hash);
        } catch (Throwable $e) {
            error_log('[GTC-Vault boîte] dépôt : ' . $e->getMessage());
            box_error('Le fichier n\'a pas pu être enregistré. Réessayez.', 500);
        }
        vault_audit('box_file_add', null, null, $user['name'] . ' a rangé « ' . $row['nom'] . ' » dans la Boîte à documents'
            . ($folder ? ' (' . box_path_label((int) $folder['id']) . ')' : '') . ' — fichier #' . $row['id']
            . ($origine ? ', compressé : ' . vault_size($origine[0]) . ' → ' . vault_size((int) $f['size']) : ''));
        sdrive_on_box('upload', [(int) $row['id']]);
        box_json(['ok' => true, 'file' => ['uuid' => $row['uuid'], 'nom' => $row['nom'], 'nature' => $row['nature']]]);

    // ---------- Compression d'un fichier déjà rangé : la version allégée remplace l'original ----------
    case 'replace':
        if (!box_can_compress($user)) {
            vault_audit('access_denied', null, null, 'Compression refusée dans la Boîte à documents (rôle « ' . ($user['role'] ?? '?') . ' »)');
            box_error('La compression des documents rangés n\'est pas autorisée pour votre rôle. Demandez ce droit à un administrateur.', 403);
        }
        $file = box_file_by_uuid((string) ($_POST['id'] ?? '')) ?? box_error('Ce fichier n\'existe plus.', 404);
        $f = $_FILES['file'] ?? null;
        if (!$f || $f['error'] === UPLOAD_ERR_NO_FILE) {
            box_error('Aucun fichier reçu.');
        }
        $check = kyc_check_file($f, BOX_FILE_CAP);
        if (is_string($check)) {
            box_error($check, 422);
        }
        if (($check[1] === 'application/pdf') !== ($file['mime_type'] === 'application/pdf')) {
            box_error('La version compressée doit garder le même type de document (PDF ou image).', 422);
        }
        $oldPath = box_file_path($file) ?? box_error('Fichier introuvable sur le serveur.', 404);
        $oldSize = (int) filesize($oldPath);
        $oldHash = (string) hash_file('sha256', $oldPath);
        // Le fichier a-t-il changé depuis sa lecture (autre poste, autre compression) ?
        $expected = box_posted_sha('expected_sha256');
        if ($expected === null || !hash_equals($oldHash, $expected)) {
            box_error('Ce fichier a été modifié entre-temps : rien n\'a été remplacé. Réessayez.', 409);
        }
        if ((int) $f['size'] >= $oldSize) {
            box_error('La version compressée n\'est pas plus légère : l\'original est conservé.', 422);
        }
        $newHash = hash_file('sha256', $f['tmp_name']) ?: null;
        try {
            $rel = box_put_file($f + ['ext' => $check[0]]);
        } catch (Throwable $e) {
            error_log('[GTC-Vault boîte] compression : ' . $e->getMessage());
            box_error('La version compressée n\'a pas pu être enregistrée. L\'original est intact.', 500);
        }
        $st = $pdo->prepare('UPDATE box_files SET chemin_fichier = ?, taille_fichier = ?, mime_type = ?, sha256 = ?,
                                    taille_origine = COALESCE(taille_origine, ?), sha256_origine = COALESCE(sha256_origine, ?), updated_at = ?
                             WHERE id = ? AND chemin_fichier = ?');
        $st->execute([$rel, (int) $f['size'], $check[1], $newHash, $oldSize, $oldHash, $now, (int) $file['id'], $file['chemin_fichier']]);
        if ($st->rowCount() !== 1) {
            box_unlink($rel);
            box_error('Ce fichier a été modifié entre-temps : rien n\'a été remplacé. Réessayez.', 409);
        }
        box_unlink((string) $file['chemin_fichier']);
        vault_audit('box_compress_file', null, null, $user['name'] . ' a compressé « ' . $file['nom'] . ' » : ' . vault_size($oldSize) . ' → ' . vault_size((int) $f['size'])
            . ' (Boîte à documents, fichier #' . $file['id'] . ', original remplacé)');
        sdrive_on_box('upload', [(int) $file['id']]);   // copie S-Drive remplacée par la version allégée
        box_json(['ok' => true, 'before' => $oldSize, 'after' => (int) $f['size']]);

    case 'compress_done':
        // Fin d'une compression de plusieurs fichiers : une seule ligne de journal (et un seul e-mail d'activité)
        if (!box_can_compress($user)) {
            box_error('Action non autorisée.', 403);
        }
        $n = max(0, min(100000, (int) ($_POST['count'] ?? 0)));
        $saved = max(0, (int) ($_POST['saved'] ?? 0));
        if ($n > 0) {
            vault_audit('box_compress', null, null, $user['name'] . ' a compressé ' . $n . ' document' . ($n > 1 ? 's' : '') . ' de la Boîte à documents ('
                . vault_size($saved) . ' gagnés, originaux remplacés)');
        }
        box_json(['ok' => true]);

    case 'upload_done':
        $folder = box_target((string) ($_POST['folder'] ?? ''));
        $n = max(0, min(10000, (int) ($_POST['count'] ?? 0)));
        if ($n > 0) {
            $size = vault_size(max(0, (int) ($_POST['bytes'] ?? 0)));
            vault_audit('box_upload', null, null, $user['name'] . ' a rangé ' . $n . ' document' . ($n > 1 ? 's' : '') . ' (' . $size . ') dans la Boîte à documents'
                . ($folder ? ', dossier « ' . box_path_label((int) $folder['id']) . ' »' : ''));
        }
        box_json(['ok' => true]);

    // ---------- Dossiers ----------
    case 'mkdir':
        $parent = box_target((string) ($_POST['parent'] ?? ''));
        $name = box_clean_name((string) ($_POST['name'] ?? ''));
        if ($name === '') {
            box_error('Donnez un nom au dossier.', 422);
        }
        $parentId = $parent ? (int) $parent['id'] : null;
        if (count(box_trail($parentId)) >= BOX_DEPTH_MAX) {
            box_error('Trop de dossiers imbriqués (' . BOX_DEPTH_MAX . ' niveaux au maximum).', 422);
        }
        if (($_POST['reuse'] ?? '') === '1' && ($same = box_find_child($parentId, $name))) {
            box_json(['ok' => true, 'folder' => ['uuid' => $same['uuid'], 'nom' => $same['nom']], 'reused' => true]);
        }
        $row = box_create_folder($pdo, $parentId, $name, $uid);
        vault_audit('box_folder', null, null, $user['name'] . ' a créé le dossier « ' . box_path_label((int) $row['id']) . ' » (Boîte à documents)');
        box_json(['ok' => true, 'folder' => ['uuid' => $row['uuid'], 'nom' => $row['nom']]]);

    case 'folder_save':
        $folder = box_target((string) ($_POST['id'] ?? '')) ?? box_error('Dossier introuvable.', 404);
        $name = box_clean_name((string) ($_POST['name'] ?? ''));
        if ($name === '') {
            box_error('Donnez un nom au dossier.', 422);
        }
        $parentId = $folder['parent_id'] === null ? null : (int) $folder['parent_id'];
        $final = box_unique_folder_name($parentId, $name, (int) $folder['id']);
        $pdo->prepare('UPDATE box_folders SET nom = ?, note = ?, updated_at = ? WHERE id = ?')
            ->execute([$final, box_opt((string) ($_POST['note'] ?? ''), 500), $now, (int) $folder['id']]);
        if ($final !== $folder['nom']) {
            vault_audit('box_edit', null, null, $user['name'] . ' a renommé le dossier « ' . $folder['nom'] . ' » en « ' . $final . ' » (Boîte à documents)');
            sdrive_on_box('folders', [], [(int) $folder['id']]);   // ses fichiers suivent dans S-Drive
        }
        box_json(['ok' => true, 'nom' => $final]);

    case 'folder_delete':
        $folder = box_target((string) ($_POST['id'] ?? '')) ?? box_error('Dossier introuvable.', 404);
        $files = (int) db_value('SELECT COUNT(*) FROM box_files WHERE folder_id = ?', [(int) $folder['id']]);
        $subs = (int) db_value('SELECT COUNT(*) FROM box_folders WHERE parent_id = ?', [(int) $folder['id']]);
        if ($files || $subs) {
            box_error('Le dossier « ' . $folder['nom'] . ' » n\'est pas vide : déplacez ou supprimez d\'abord son contenu.', 409);
        }
        $label = box_path_label((int) $folder['id']);
        $pdo->prepare('DELETE FROM box_folders WHERE id = ?')->execute([(int) $folder['id']]);
        vault_audit('box_folder', null, null, $user['name'] . ' a supprimé le dossier vide « ' . $label . ' » (Boîte à documents)');
        box_json(['ok' => true]);

    // ---------- Fichiers ----------
    case 'file_save':
        $file = box_file_by_uuid((string) ($_POST['id'] ?? '')) ?? box_error('Ce fichier n\'existe plus.', 404);
        $name = box_clean_name((string) ($_POST['name'] ?? ''), BOX_FILE_NAME_MAX);
        if ($name === '') {
            box_error('Donnez un nom au fichier.', 422);
        }
        $nature = isset(BOX_KINDS[$_POST['nature'] ?? '']) ? (string) $_POST['nature'] : null;
        $rawDate = trim((string) ($_POST['date_document'] ?? ''));
        $date = box_date($rawDate);
        if ($rawDate !== '' && $date === null) {
            box_error('Date du document invalide.', 422);
        }
        $pdo->prepare('UPDATE box_files SET nom = ?, nature = ?, date_document = ?, tiers = ?, note = ?, updated_at = ? WHERE id = ?')
            ->execute([$name, $nature, $date, box_opt((string) ($_POST['tiers'] ?? ''), 150), box_opt((string) ($_POST['note'] ?? ''), 500), $now, (int) $file['id']]);
        vault_audit('box_edit', null, null, $user['name'] . ' a modifié « ' . $name . ' » (Boîte à documents, fichier #' . $file['id'] . ')');
        if ($name !== $file['nom']) {
            sdrive_on_box('upload', [(int) $file['id']]);   // nom changé : nouvel emplacement dans S-Drive
        }
        box_json(['ok' => true]);

    case 'set_kind':
        $uuids = box_uuids('files');
        $nature = isset(BOX_KINDS[$_POST['nature'] ?? '']) ? (string) $_POST['nature'] : null;
        if (!$uuids) {
            box_error('Aucun fichier sélectionné.');
        }
        $in = implode(',', array_fill(0, count($uuids), '?'));
        $st = $pdo->prepare("UPDATE box_files SET nature = ?, updated_at = ? WHERE uuid IN ({$in})");
        $st->execute(array_merge([$nature, $now], $uuids));
        vault_audit('box_edit', null, null, $user['name'] . ' a classé ' . $st->rowCount() . ' fichier(s) en « ' . ($nature ? BOX_KINDS[$nature] : 'sans nature') . ' » (Boîte à documents)');
        box_json(['ok' => true, 'count' => $st->rowCount()]);

    case 'move':
        $to = box_target((string) ($_POST['to'] ?? ''));
        $toId = $to ? (int) $to['id'] : null;
        $files = box_uuids('files');
        $folders = box_uuids('folders');
        if (!$files && !$folders) {
            box_error('Aucun élément sélectionné.');
        }
        $movedFolders = 0;
        $movedFolderIds = [];
        $pdo->beginTransaction();
        try {
            foreach ($folders as $fu) {
                $f = box_folder_by_uuid($fu);
                if (!$f || ($f['parent_id'] === null ? null : (int) $f['parent_id']) === $toId) {
                    continue;   // dossier disparu, ou déjà à cet endroit
                }
                if ($toId !== null && in_array($toId, box_subtree((int) $f['id']), true)) {
                    throw new DomainException('Impossible de placer le dossier « ' . $f['nom'] . ' » dans lui-même ou dans un de ses sous-dossiers.');
                }
                if (count(box_trail($toId)) + 1 + box_subtree_depth((int) $f['id']) > BOX_DEPTH_MAX) {
                    throw new DomainException('Trop de dossiers imbriqués (' . BOX_DEPTH_MAX . ' niveaux au maximum).');
                }
                $pdo->prepare('UPDATE box_folders SET parent_id = ?, nom = ?, updated_at = ? WHERE id = ?')
                    ->execute([$toId, box_unique_folder_name($toId, $f['nom'], (int) $f['id']), $now, (int) $f['id']]);
                box_folders_map(true);
                $movedFolders++;
                $movedFolderIds[] = (int) $f['id'];
            }
            $movedFiles = 0;
            if ($files) {
                $in = implode(',', array_fill(0, count($files), '?'));
                $st = $pdo->prepare("UPDATE box_files SET folder_id = ?, updated_at = ? WHERE uuid IN ({$in})");
                $st->execute(array_merge([$toId, $now], $files));
                $movedFiles = $st->rowCount();
            }
            $pdo->commit();
        } catch (DomainException $e) {
            $pdo->rollBack();
            box_error($e->getMessage(), 422);
        } catch (Throwable $e) {
            $pdo->rollBack();
            error_log('[GTC-Vault boîte] déplacement : ' . $e->getMessage());
            box_error('Le déplacement a échoué : rien n\'a été modifié.', 500);
        }
        $parts = array_filter([$movedFiles ? $movedFiles . ' fichier' . ($movedFiles > 1 ? 's' : '') : '', $movedFolders ? $movedFolders . ' dossier' . ($movedFolders > 1 ? 's' : '') : '']);
        if ($parts) {
            $fileIds = $files ? array_column(db_all('SELECT id FROM box_files WHERE uuid IN (' . implode(',', array_fill(0, count($files), '?')) . ')', $files), 'id') : [];
            sdrive_on_box('upload', $fileIds, $movedFolderIds);   // nouvel emplacement dans S-Drive
            vault_audit('box_move', null, null, $user['name'] . ' a déplacé ' . implode(' et ', $parts) . ' vers « ' . ($toId ? box_path_label($toId) : 'Boîte à documents (racine)') . ' »');
        }
        box_json(['ok' => true, 'files' => $movedFiles, 'folders' => $movedFolders]);

    case 'delete':
        $uuids = box_uuids('files');
        if (!$uuids) {
            box_error('Aucun fichier sélectionné.');
        }
        $in = implode(',', array_fill(0, count($uuids), '?'));
        $rows = db_all("SELECT id, uuid, nom, chemin_fichier, uploaded_by, created_at FROM box_files WHERE uuid IN ({$in})", $uuids);
        $denied = array_filter($rows, fn ($r) => !box_can_delete_file($r, $user));
        if ($denied) {
            vault_audit('access_denied', null, null, 'Suppression refusée dans la Boîte à documents (' . count($denied) . ' fichier(s), rôle « ' . ($user['role'] ?? '?') . ' »)');
            box_error(count($denied) === 1
                ? 'Vous ne pouvez pas supprimer « ' . reset($denied)['nom'] . ' » : seul un administrateur supprime un document (ou son auteur, dans les 24 h qui suivent le dépôt).'
                : count($denied) . ' fichiers ne peuvent pas être supprimés par vous : seul un administrateur supprime un document (ou son auteur, dans les 24 h qui suivent le dépôt).', 403);
        }
        $pdo->prepare("DELETE FROM box_files WHERE uuid IN ({$in})")->execute($uuids);
        $removed = 0;
        foreach ($rows as $r) {
            $removed += box_unlink((string) $r['chemin_fichier']) ? 1 : 0;
        }
        sdrive_on_box('delete', array_map('intval', array_column($rows, 'id')));   // retirés de S-Drive aussi (corbeille, 30 jours)
        $names = array_slice(array_column($rows, 'nom'), 0, 5);
        vault_audit('box_delete', null, null, $user['name'] . ' a supprimé ' . count($rows) . ' fichier' . (count($rows) > 1 ? 's' : '') . ' de la Boîte à documents : '
            . implode(', ', array_map(fn ($n) => '« ' . $n . ' »', $names)) . (count($rows) > 5 ? '…' : ''));
        box_json(['ok' => true, 'count' => count($rows)]);

    // ---------- Dossiers « sur documents » rangés dans la boîte ----------
    case 'import':
        $uuids = box_uuids('clients');
        if (!$uuids) {
            box_error('Aucun dossier sélectionné.');
        }
        $parent = box_target((string) ($_POST['to'] ?? ''));
        $done = [];
        $skipped = [];
        foreach ($uuids as $cu) {
            $client = db_one('SELECT id, uuid, nom_complet, review_status, review_source FROM clients WHERE uuid = ?', [$cu]);
            if (!$client) {
                continue;
            }
            if ($why = box_import_refusal($client)) {
                $skipped[] = $client['nom_complet'] . ' : ' . $why;
                continue;
            }
            $pdo->beginTransaction();
            try {
                $res = box_import_client($pdo, $client, $uid, $parent ? (int) $parent['id'] : null);
                $pdo->commit();
            } catch (Throwable $e) {
                $pdo->rollBack();
                error_log('[GTC-Vault boîte] import ' . $client['uuid'] . ' : ' . $e->getMessage());
                $skipped[] = $client['nom_complet'] . ' : échec, le dossier est intact.';
                continue;
            }
            avatar_delete_file($res['avatar']);
            vault_audit('client_to_box', $client, null, $user['name'] . ' a rangé le dossier « ' . $client['nom_complet'] . ' » dans la Boîte à documents ('
                . $res['files'] . ' document' . ($res['files'] > 1 ? 's' : '') . ', fiche client retirée du répertoire)');
            // Copie chiffrée éventuelle du dossier dans S-Drive : retirée avec la fiche
            try {
                require_once __DIR__ . '/../../includes/sdrive_vault.php';
                sdrive_on_vault('client_delete', $client);
            } catch (Throwable $e) {
                error_log('[GTC-Vault boîte] S-Drive : ' . $e->getMessage());
            }
            sdrive_on_box('folders', [], [(int) $res['folder']['id']]);   // documents du dossier copiés dans S-Drive
            $done[] = ['nom' => $res['folder']['nom'], 'uuid' => $res['folder']['uuid'], 'files' => $res['files']];
        }
        box_json(['ok' => (bool) $done || !$skipped, 'done' => $done, 'skipped' => $skipped,
                  'message' => $skipped && !$done ? implode("\n", $skipped) : null]);
}
box_error('Action inconnue.');
