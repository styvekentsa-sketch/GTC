<?php
/**
 * GTC-Vault — Boîte à documents : gestionnaire de fichiers pour ranger d'anciens documents (reçus, factures,
 * paiements, contrats…) SANS dossier client et sans aucune information obligatoire.
 *
 *   Pages : dashboard/vault/boite.php (explorateur : dossiers, glisser-déposer, aperçu, recherche),
 *           dashboard/vault/boite-api.php (actions JSON), dashboard/vault/viewer.php (aperçu filigrané, modes box / box-pdf).
 *   Tables : box_folders (dossiers imbriqués, parent_id NULL = racine de la boîte), box_files (fichiers ;
 *            folder_id NULL = racine). Installées par db_install_box() (includes/db.php).
 *   Fichiers : KYC_STORAGE_DIR/boite/AAAA/MM/<aléatoire>.ext — hors web, comme les pièces KYC ; un dossier « sur documents »
 *            rangé dans la boîte (box_import_client) garde ses fichiers à leur place (seule la base change).
 *   Droits (réglés par rôle dans vault/acces.php, includes/vault_access.php) : « box » consulter ; « box_edit » déposer,
 *            classer, renommer, déplacer ; « box_download » télécharger l'original ; suppression : droit « delete », ou
 *            l'auteur d'un dépôt dans les 24 h (erreur de dépôt) ; « box_compress » compresser un fichier déjà rangé.
 *            Chaque action est inscrite au journal de sécurité (audit_logs).
 *   Compression : faite dans le navigateur (dashboard/vault/assets/box-compress.js), au dépôt (option) ou sur un fichier
 *            déjà rangé (la version allégée remplace l'original). taille_origine / sha256_origine gardent la taille et
 *            l'empreinte du fichier d'origine : place gagnée affichée, et un original déjà rangé puis compressé reste
 *            reconnu comme doublon.
 */
declare(strict_types=1);

require_once __DIR__ . '/vault.php';

const BOX_FILE_CAP      = 20 * 1024 * 1024;   // scan de plusieurs pages
const BOX_NAME_MAX      = 120;                // nom d'un dossier
const BOX_FILE_NAME_MAX = 200;                // nom affiché d'un fichier
const BOX_DEPTH_MAX     = 10;                 // dossiers imbriqués
const BOX_DELETE_GRACE  = 86400;              // l'auteur d'un dépôt peut le supprimer pendant 24 h
const BOX_PER_PAGE      = 120;                // fichiers par page dans l'explorateur
/** Nature d'un document (mêmes libellés que le « Dossier sur documents », vault/entreprise-pieces.php). */
const BOX_KINDS = [
    'facture'    => 'Facture',
    'recu'       => 'Reçu',
    'note_debit' => 'Note de débit',
    'paiement'   => 'Preuve de paiement / virement',
    'rib'        => 'RIB (relevé d\'identité bancaire)',
    'contrat'    => 'Contrat / MOU',
    'devis'      => 'Devis / bon de commande',
    'lot'        => 'Lot de documents (factures, paiements…)',
    'autre'      => 'Autre document',
];
/** Libellés courts (pastilles de filtre, badges). */
const BOX_KINDS_SHORT = [
    'facture' => 'Factures', 'recu' => 'Reçus', 'note_debit' => 'Notes de débit', 'paiement' => 'Paiements',
    'rib' => 'RIB', 'contrat' => 'Contrats', 'devis' => 'Devis', 'lot' => 'Lots', 'autre' => 'Autres',
];

// ---------- Textes ----------

/** Nom saisi nettoyé : espaces resserrés, caractères de contrôle et séparateurs de chemin retirés. */
function box_clean_name(string $name, int $max = BOX_NAME_MAX): string
{
    $name = (string) preg_replace('/[\x00-\x1F\x7F\/\\\\]+/u', ' ', $name);
    $name = trim((string) preg_replace('/\s+/u', ' ', $name), " .\t");
    return mb_substr($name, 0, $max);
}

/** Texte facultatif (tiers, note) : '' → null. */
function box_opt(string $value, int $max): ?string
{
    $value = trim((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/u', '', $value));
    return $value === '' ? null : mb_substr($value, 0, $max);
}

/** Date saisie (AAAA-MM-JJ) valide, ou null. */
function box_date(string $value): ?string
{
    $value = trim($value);
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
        return null;
    }
    return (int) $m[1] >= 1950 && $value <= date('Y-m-d', strtotime('+1 year')) ? $value : null;
}

/** Nature devinée d'après le nom du fichier (« Facture 2023-05.pdf » → facture). */
function box_guess_kind(string $name): ?string
{
    $rules = [
        'rib'        => '/relev[ée].{0,3}d.identit[ée] bancaire|\bR\.?I\.?B\b|\biban\b/iu',
        'note_debit' => '/debit.?note|note.{0,3}de.{0,3}d[ée]bit/iu',
        'contrat'    => '/memorandum|\bMOU\b|contrat|agreement|convention/iu',
        'paiement'   => '/virement|transfer|payment|paiement|versement|ordre de paiement|swift/iu',
        'devis'      => '/devis|pro.?forma|bon.{0,3}de.{0,3}commande|quotation|purchase.?order|\bBC\b/iu',
        'recu'       => '/re[çc]u|receipt|quittance/iu',
        'facture'    => '/factur|invoice|rechnung|\bFA?C?T?\d{3,}/iu',
    ];
    foreach ($rules as $kind => $re) {
        if (preg_match($re, $name)) {
            return $kind;
        }
    }
    return null;
}

/** Date devinée d'après le nom du fichier (« 2023-05-12 », « 12-05-2023 », « 20230512 »), ou null. */
function box_guess_date(string $name): ?string
{
    if (preg_match('/(?<!\d)((?:19|20)\d{2})[-_. ]?(0[1-9]|1[0-2])[-_. ]?(0[1-9]|[12]\d|3[01])(?!\d)/', $name, $m)) {
        return box_date("{$m[1]}-{$m[2]}-{$m[3]}");
    }
    if (preg_match('/(?<!\d)(0[1-9]|[12]\d|3[01])[-_. ](0[1-9]|1[0-2])[-_. ]((?:19|20)\d{2})(?!\d)/', $name, $m)) {
        return box_date("{$m[3]}-{$m[2]}-{$m[1]}");
    }
    return null;
}

// ---------- Dossiers ----------

/** Tous les dossiers, par id : ['id', 'uuid', 'parent_id', 'nom']. Peu nombreux : lus en une fois par requête. */
function box_folders_map(bool $refresh = false): array
{
    static $map = null;
    if ($map === null || $refresh) {
        $map = [];
        foreach (db_all('SELECT id, uuid, parent_id, nom, note FROM box_folders ORDER BY nom') as $f) {
            $f['id'] = (int) $f['id'];
            $f['parent_id'] = $f['parent_id'] === null ? null : (int) $f['parent_id'];
            $map[$f['id']] = $f;
        }
    }
    return $map;
}

/** Dossier d'après son uuid (null : racine ou inconnu). */
function box_folder_by_uuid(string $uuid): ?array
{
    if (!preg_match('/^[0-9a-f-]{36}$/', $uuid)) {
        return null;
    }
    $f = db_one('SELECT * FROM box_folders WHERE uuid = ?', [$uuid]);
    return $f ?: null;
}

/** Chemin d'un dossier, de la racine au dossier lui-même : [['id', 'uuid', 'nom'], …]. */
function box_trail(?int $folderId): array
{
    $map = box_folders_map();
    $trail = [];
    for ($i = 0; $folderId !== null && isset($map[$folderId]) && $i < 50; $i++) {
        array_unshift($trail, $map[$folderId]);
        $folderId = $map[$folderId]['parent_id'];
    }
    return $trail;
}

/** Chemin lisible : « Factures 2023 › Fournisseurs » ('' pour la racine). */
function box_path_label(?int $folderId): string
{
    return implode(' › ', array_column(box_trail($folderId), 'nom'));
}

/** Ids du dossier et de tous ses sous-dossiers. */
function box_subtree(int $folderId): array
{
    $map = box_folders_map();
    $ids = [$folderId];
    for ($i = 0; $i < count($ids); $i++) {
        foreach ($map as $f) {
            if ($f['parent_id'] === $ids[$i] && !in_array($f['id'], $ids, true)) {
                $ids[] = $f['id'];
            }
        }
    }
    return $ids;
}

/** Profondeur maximale sous un dossier (0 : aucun sous-dossier). */
function box_subtree_depth(int $folderId): int
{
    $depth = 0;
    foreach (box_subtree($folderId) as $id) {
        $depth = max($depth, count(box_trail($id)) - count(box_trail($folderId)));
    }
    return $depth;
}

/** Nom libre dans le dossier parent : « Factures », sinon « Factures (2) », « Factures (3) »… */
function box_unique_folder_name(?int $parentId, string $name, ?int $exceptId = null): string
{
    $taken = array_map('mb_strtolower', array_column(array_filter(box_folders_map(),
        fn ($f) => $f['parent_id'] === $parentId && $f['id'] !== $exceptId), 'nom'));
    $candidate = $name;
    for ($n = 2; in_array(mb_strtolower($candidate), $taken, true); $n++) {
        $suffix = ' (' . $n . ')';
        $candidate = mb_substr($name, 0, BOX_NAME_MAX - mb_strlen($suffix)) . $suffix;
    }
    return $candidate;
}

/** Dossier du même nom dans le parent (ignore la casse), ou null. */
function box_find_child(?int $parentId, string $name): ?array
{
    foreach (box_folders_map() as $f) {
        if ($f['parent_id'] === $parentId && mb_strtolower($f['nom']) === mb_strtolower($name)) {
            return $f;
        }
    }
    return null;
}

/** Crée un dossier ; renvoie sa ligne. $note : informations conservées (dossier client rangé dans la boîte). */
function box_create_folder(PDO $pdo, ?int $parentId, string $name, int $userId, ?string $note = null): array
{
    $uuid = uuid_v4();
    $now = date('Y-m-d H:i:s');
    $pdo->prepare('INSERT INTO box_folders (uuid, parent_id, nom, note, created_at, updated_at, created_by) VALUES (?, ?, ?, ?, ?, ?, ?)')
        ->execute([$uuid, $parentId, box_unique_folder_name($parentId, $name), $note, $now, $now, $userId]);
    box_folders_map(true);
    return db_one('SELECT * FROM box_folders WHERE uuid = ?', [$uuid]);
}

// ---------- Fichiers ----------

/** Fichier d'après son uuid, avec le nom de son auteur. */
function box_file_by_uuid(string $uuid): ?array
{
    if (!preg_match('/^[0-9a-f-]{36}$/', $uuid)) {
        return null;
    }
    return db_one('SELECT f.*, u.name AS uploaded_by_name FROM box_files f LEFT JOIN users u ON u.id = f.uploaded_by WHERE f.uuid = ?', [$uuid]) ?: null;
}

/** Range un fichier envoyé (contrôlé par kyc_check_file : 'ext' connu) dans le stockage hors web. Retourne son chemin relatif. */
function box_put_file(array $f): string
{
    $dir = KYC_STORAGE_DIR . '/boite/' . date('Y/m');
    if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
        throw new RuntimeException('Dossier de stockage inaccessible.');
    }
    $rel = 'boite/' . date('Y/m') . '/' . bin2hex(random_bytes(16)) . '.' . $f['ext'];
    if (!move_uploaded_file($f['tmp_name'], KYC_STORAGE_DIR . '/' . $rel)) {
        throw new RuntimeException('Copie du fichier impossible.');
    }
    @chmod(KYC_STORAGE_DIR . '/' . $rel, 0640);
    return $rel;
}

/**
 * Fichier contrôlé (kyc_check_file) rangé hors web et inscrit dans box_files. Retourne [ligne, chemin absolu].
 * $meta['origine'] = [taille, sha256] : fichier compressé avant l'envoi (taille et empreinte de l'original) ;
 * $meta['nom_original'] : nom du fichier tel qu'il était sur l'ordinateur (sinon celui reçu).
 */
function box_store_file(PDO $pdo, array $f, ?int $folderId, array $meta, int $userId, string $hash): array
{
    $rel  = box_put_file($f);
    $dest = KYC_STORAGE_DIR . '/' . $rel;
    $original = mb_substr((string) preg_replace('/[^\p{L}\p{N} ._()\-]/u', '_', basename((string) ($meta['nom_original'] ?? $f['name']))), 0, 255);
    [$sizeOrig, $shaOrig] = $meta['origine'] ?? [null, null];
    $uuid = uuid_v4();
    try {
        $pdo->prepare('INSERT INTO box_files (uuid, folder_id, nom, nom_original, nature, date_document, tiers, note, chemin_fichier, taille_fichier, mime_type, sha256,
                                              taille_origine, sha256_origine, created_at, updated_at, uploaded_by)
                       VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$uuid, $folderId, $meta['nom'], $original, $meta['nature'], $meta['date_document'], $meta['tiers'], $meta['note'],
                       $rel, (int) $f['size'], $f['mime'], $hash, $sizeOrig, $shaOrig, date('Y-m-d H:i:s'), date('Y-m-d H:i:s'), $userId]);
    } catch (Throwable $e) {
        @unlink($dest);
        throw $e;
    }
    return [box_file_by_uuid($uuid), $dest];
}

/** Document déjà dans la boîte avec ce contenu (empreinte du fichier rangé, ou de son original s'il a été compressé). */
function box_find_duplicate(array $hashes): ?array
{
    $hashes = array_values(array_unique(array_filter($hashes, fn ($h) => is_string($h) && preg_match('/^[0-9a-f]{64}$/', $h))));
    if (!$hashes) {
        return null;
    }
    $in = implode(',', array_fill(0, count($hashes), '?'));
    return db_one("SELECT uuid, nom, folder_id FROM box_files WHERE sha256 IN ({$in}) OR sha256_origine IN ({$in}) LIMIT 1", array_merge($hashes, $hashes)) ?: null;
}

/** Compresser un fichier déjà rangé ? (droit « Compresser les documents rangés », vault/acces.php) */
function box_can_compress(array $user): bool
{
    return vault_can('box_compress', $user);
}

/** Fichiers d'un dossier et de tous ses sous-dossiers (compression d'un dossier entier). */
function box_subtree_files(int $folderId): array
{
    $ids = box_subtree($folderId);
    $in = implode(',', array_fill(0, count($ids), '?'));
    return db_all("SELECT uuid, nom, taille_fichier, mime_type FROM box_files WHERE folder_id IN ({$in}) ORDER BY folder_id, nom", $ids);
}

/** Original téléchargeable ? (droit « Télécharger les originaux », vault/acces.php) */
function box_can_download(array $user): bool
{
    return vault_can('box_download', $user);
}

/** Suppression permise : droit « Supprimer définitivement », ou auteur du dépôt dans les 24 h (avec « Déposer et classer »). */
function box_can_delete_file(array $file, array $user): bool
{
    if (vault_can('delete', $user)) {
        return true;
    }
    if (!vault_can('box_edit', $user)) {
        return false;
    }
    $age = time() - (int) strtotime((string) $file['created_at']);
    return (int) $file['uploaded_by'] === (int) $user['id'] && $age >= 0 && $age < BOX_DELETE_GRACE;
}

/** Efface un fichier de la boîte du disque (chemin contrôlé : toujours à l'intérieur du stockage). */
function box_unlink(string $rel): bool
{
    $base = realpath(KYC_STORAGE_DIR);
    $path = realpath(KYC_STORAGE_DIR . '/' . $rel);
    return $base !== false && $path !== false && str_starts_with($path, $base . DIRECTORY_SEPARATOR) && is_file($path) && @unlink($path);
}

/** Libellé du type de fichier : « PDF », « Image JPG »… */
function box_type_label(string $mime): string
{
    return ['application/pdf' => 'PDF', 'image/jpeg' => 'Image JPG', 'image/png' => 'Image PNG'][$mime] ?? 'Fichier';
}

// ---------- Dossiers « sur documents » rangés dans la boîte ----------

/**
 * Un dossier client peut-il être rangé dans la boîte ? Seulement un dossier PROVISOIRE créé « sur documents »
 * (vault/entreprise-pieces.php), qui ne contient que des documents commerciaux (aucune pièce d'identité ajoutée depuis)
 * et auquel aucun reçu ni facture n'est rattaché (preuve d'identification à conserver). Renvoie la raison du refus, ou null.
 */
function box_import_refusal(array $client): ?string
{
    if (($client['review_source'] ?? '') !== 'pieces_commerciales' || ($client['review_status'] ?? '') !== 'pending') {
        return 'Seul un dossier provisoire créé « sur documents » peut être rangé dans la boîte.';
    }
    $id = (int) $client['id'];
    if ((int) db_value("SELECT COUNT(*) FROM client_documents WHERE client_id = ? AND type_document <> 'autre'", [$id]) > 0) {
        return 'Ce dossier contient des pièces d\'identité : il doit rester dans le répertoire KYC.';
    }
    $linked = (int) db_value('SELECT COUNT(*) FROM invoices WHERE vault_client_id = ?', [$id])
            + (int) db_value('SELECT COUNT(*) FROM commercial_invoices WHERE vault_client_id = ?', [$id]);
    if ($linked > 0) {
        return 'Des reçus ou factures sont rattachés à ce dossier : il doit rester dans le répertoire KYC.';
    }
    return null;
}

/**
 * Range un dossier « sur documents » dans la boîte : un dossier de la boîte à son nom (téléphone, adresse, N° conservés
 * dans sa note), ses documents y passent tels quels (mêmes fichiers sur le disque), puis la fiche client est retirée.
 * À appeler dans une transaction. Retourne ['folder' => ligne du dossier, 'files' => nombre].
 */
function box_import_client(PDO $pdo, array $client, int $userId, ?int $parentId = null): array
{
    $id = (int) $client['id'];
    $c = db_one('SELECT * FROM clients WHERE id = ?', [$id]);
    $infos = array_filter([
        $c['type_client'] === 'entreprise' ? 'Entreprise' : 'Particulier',
        $c['telephone'] !== '' ? 'Tél. ' . vault_phone((string) $c['telephone']) : null,
        $c['email'] ? 'E-mail ' . $c['email'] : null,
        $c['numero_identifiant'] ? 'N° ' . $c['numero_identifiant'] : null,
        $c['adresse'] ? 'Adresse : ' . preg_replace('/\s+/u', ' ', (string) $c['adresse']) : null,
    ]);
    $folder = box_create_folder($pdo, $parentId, box_clean_name((string) $c['nom_complet']) ?: 'Sans nom', $userId, mb_substr(implode(' · ', $infos), 0, 500) ?: null);
    $docs = db_all('SELECT * FROM client_documents WHERE client_id = ? ORDER BY created_at, id', [$id]);
    $ins = $pdo->prepare('INSERT INTO box_files (uuid, folder_id, nom, nom_original, nature, date_document, tiers, note, chemin_fichier, taille_fichier, mime_type, sha256, created_at, updated_at, uploaded_by)
                          VALUES (?, ?, ?, ?, ?, NULL, ?, NULL, ?, ?, ?, ?, ?, ?, ?)');
    foreach ($docs as $d) {
        $kind = array_search((string) $d['libelle'], BOX_KINDS, true) ?: (box_guess_kind((string) $d['nom_original']) ?? 'autre');
        $path = KYC_STORAGE_DIR . '/' . $d['chemin_fichier'];
        $nom = box_clean_name(pathinfo((string) $d['nom_original'], PATHINFO_FILENAME), BOX_FILE_NAME_MAX) ?: BOX_KINDS[$kind];
        $ins->execute([uuid_v4(), (int) $folder['id'], $nom, $d['nom_original'], $kind, mb_substr((string) $c['nom_complet'], 0, 150),
                       $d['chemin_fichier'], (int) $d['taille_fichier'], $d['mime_type'], is_file($path) ? hash_file('sha256', $path) : null,
                       $d['created_at'], date('Y-m-d H:i:s'), (int) $d['uploaded_by']]);
    }
    $pdo->prepare('DELETE FROM client_documents WHERE client_id = ?')->execute([$id]);
    $pdo->prepare('DELETE FROM clients WHERE id = ?')->execute([$id]);
    return ['folder' => $folder, 'files' => count($docs), 'avatar' => $c['avatar_path']];
}
