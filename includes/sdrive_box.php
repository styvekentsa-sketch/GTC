<?php
/**
 * Boîte à documents (GTC-Vault) → S-Drive : chaque fichier rangé est copié automatiquement dans le cloud.
 *
 *   Emplacement : « Boîte à documents/<dossiers de la boîte>/<nom du fichier>.pdf|jpg|png » — la même arborescence que
 *   dans la boîte. Deux fichiers du même nom dans un dossier : le plus récent reçoit sa référence (« Reçu (a1b2c3d4).pdf »).
 *   Contenu : le fichier tel qu'il est rangé (version compressée si elle a remplacé l'original), sans filigrane.
 *
 * Déclenchement (dashboard/vault/boite-api.php → sdrive_on_box()) :
 *   dépôt, compression, renommage, déplacement, rangement d'un dossier « sur documents » → envoi (ou nouvel emplacement :
 *   la copie est déposée au bon endroit puis l'ancienne est mise à la corbeille de S-Drive) ;
 *   renommage / déplacement d'un dossier → tous ses fichiers suivent ; suppression → retrait de S-Drive (corbeille, 30 jours).
 * Envoi juste après la réponse au navigateur, file d'attente et nouveaux essais : includes/sdrive.php (entité « box_file »).
 * Activé par défaut dès que S-Drive est connecté ; réglage « sdrive_box » dans Dashboard → S-Drive.
 * Les fichiers déjà rangés avant l'activation partent une fois, automatiquement (sdrive_box_seed()).
 */
require_once __DIR__ . '/sdrive.php';

const SDRIVE_BOX_FOLDER = 'Boîte à documents';
const SDRIVE_BOX_EXT = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png'];

function sdrive_box_enabled(): bool
{
    return sdrive_setting('sdrive_box', '1') === '1';
}

/** Copie active : option cochée et S-Drive connecté, envois non suspendus. */
function sdrive_box_active(): bool
{
    return sdrive_box_enabled() && sdrive_active();
}

/** Nom utilisable dans un chemin S-Drive (ni « / », ni caractères interdits sous Windows, ni points en bout). */
function sdrive_box_segment(string $name, int $max = 120): string
{
    $name = (string) preg_replace('/[\x00-\x1F\x7F\/\\\\:*?"<>|]+/u', '-', $name);
    $name = trim((string) preg_replace('/\s+/u', ' ', $name), " .-\t");
    return mb_substr($name, 0, $max) ?: 'Sans nom';
}

/** Fichier de la boîte à déposer : ['pdf' => octets, 'label', 'path'], ou null s'il n'existe plus. @throws RuntimeException */
function sdrive_box_file(int $id): ?array
{
    require_once __DIR__ . '/vault_box.php';
    $f = db_one('SELECT id, uuid, folder_id, nom, mime_type, chemin_fichier FROM box_files WHERE id = ?', [$id]);
    if (!$f) {
        return null;
    }
    $base = realpath(KYC_STORAGE_DIR);
    $abs  = realpath(KYC_STORAGE_DIR . '/' . $f['chemin_fichier']);
    if ($base === false || $abs === false || !str_starts_with($abs, $base . DIRECTORY_SEPARATOR) || !is_file($abs)) {
        throw new RuntimeException('fichier introuvable sur le serveur');
    }
    $bytes = file_get_contents($abs);
    if ($bytes === false) {
        throw new RuntimeException('fichier illisible');
    }
    return ['pdf' => $bytes, 'label' => 'Boîte : ' . $f['nom'], 'path' => sdrive_box_path($f)];
}

/** Emplacement du fichier dans S-Drive (arborescence de la boîte). */
function sdrive_box_path(array $f): string
{
    $folderId = $f['folder_id'] === null ? null : (int) $f['folder_id'];
    $dirs = array_map(fn ($d) => sdrive_box_segment((string) $d['nom']), box_trail($folderId));
    $ext  = SDRIVE_BOX_EXT[$f['mime_type']] ?? 'bin';
    $name = sdrive_box_segment((string) preg_replace('/\.(pdf|jpe?g|png)$/i', '', (string) $f['nom']), 150);
    // Même nom qu'un fichier plus ancien du même dossier : référence ajoutée (sinon l'un écraserait l'autre dans S-Drive)
    $twin = db_value('SELECT 1 FROM box_files WHERE nom = ? AND id < ? AND ' . ($folderId === null ? 'folder_id IS NULL' : 'folder_id = ?') . ' LIMIT 1',
        $folderId === null ? [$f['nom'], (int) $f['id']] : [$f['nom'], (int) $f['id'], $folderId]);
    if ($twin) {
        $name .= ' (' . substr((string) $f['uuid'], 0, 8) . ')';
    }
    return implode('/', array_merge([SDRIVE_BOX_FOLDER], $dirs, [$name . '.' . $ext]));
}

/** Met en file les fichiers absents de S-Drive. Retourne leur nombre. */
function sdrive_box_queue_all(): int
{
    if (!sdrive_box_enabled()) {
        return 0;
    }
    $n = 0;
    foreach (db_all("SELECT f.id FROM box_files f LEFT JOIN sdrive_documents d ON d.entity = 'box_file' AND d.entity_id = f.id AND d.status = 'synced'
                     WHERE d.id IS NULL ORDER BY f.id") as $r) {
        $n += (int) sdrive_queue_document('box_file', (int) $r['id']);
    }
    return $n;
}

/** Première activation : les fichiers déjà rangés partent une fois, sans action de l'administrateur. */
function sdrive_box_seed(): int
{
    if (!sdrive_box_active() || sdrive_setting('sdrive_box_seeded', '0') === '1') {
        return 0;
    }
    settings_save(['sdrive_box_seeded' => '1']);
    return sdrive_box_queue_all();
}

/** Demande le retrait de S-Drive de tous les fichiers de la boîte déposés. */
function sdrive_box_remove_all(): int
{
    $ids = array_column(db_all("SELECT entity_id FROM sdrive_documents WHERE entity = 'box_file'"), 'entity_id');
    foreach ($ids as $id) {
        sdrive_queue_delete('box_file', (int) $id);
    }
    db_query("DELETE FROM sdrive_outbox WHERE kind = 'document' AND type = 'document.upload' AND entity = 'box_file' AND status IN ('pending', 'failed')");
    return count($ids);
}

/**
 * Appelée par la Boîte après chaque changement. Ne lève jamais d'exception (la boîte fonctionne sans S-Drive).
 *   $event : 'upload' (fichiers $files), 'delete' (fichiers $files, déjà effacés de la base), 'folders' (dossiers $folders :
 *   tous les fichiers qu'ils contiennent, sous-dossiers compris).
 */
function sdrive_on_box(string $event, array $files = [], array $folders = []): void
{
    try {
        if (!sdrive_connected()) {
            return;
        }
        $queued = false;
        if ($event === 'delete') {
            // Même si l'option est désactivée ou les envois suspendus : un fichier effacé de la boîte ne reste pas dans le cloud
            foreach ($files as $id) {
                $queued = sdrive_queue_delete('box_file', (int) $id) || $queued;
            }
        } elseif (sdrive_box_active()) {
            sdrive_box_seed();
            if ($folders) {
                require_once __DIR__ . '/vault_box.php';
                box_folders_map(true);
                $ids = [];
                foreach ($folders as $fid) {
                    $ids = array_merge($ids, box_subtree((int) $fid));
                }
                $ids = array_values(array_unique($ids));
                $in = implode(',', array_fill(0, count($ids), '?'));
                $files = array_merge($files, array_column(db_all("SELECT id FROM box_files WHERE folder_id IN ({$in})", $ids), 'id'));
            }
            foreach (array_unique(array_map('intval', $files)) as $id) {
                $queued = sdrive_queue_document('box_file', $id) || $queued;
            }
            $queued = $queued || (bool) db_value("SELECT 1 FROM sdrive_outbox WHERE entity = 'box_file' AND status = 'pending' LIMIT 1");
        }
        if ($queued) {
            sdrive_flush_after_response();
        }
    } catch (Throwable $e) {
        error_log('[GTC S-Drive] Boîte à documents : ' . $e->getMessage());
    }
}

/** Chiffres de la page S-Drive : fichiers de la boîte, copiés dans S-Drive, en attente. */
function sdrive_box_numbers(): array
{
    return [
        'total'   => (int) db_value('SELECT COUNT(*) FROM box_files'),
        'synced'  => (int) db_value("SELECT COUNT(*) FROM sdrive_documents d JOIN box_files f ON f.id = d.entity_id WHERE d.entity = 'box_file' AND d.status = 'synced'"),
        'pending' => (int) db_value("SELECT COUNT(DISTINCT entity_id) FROM sdrive_outbox WHERE entity = 'box_file' AND type = 'document.upload' AND status IN ('pending', 'sending')"),
    ];
}
