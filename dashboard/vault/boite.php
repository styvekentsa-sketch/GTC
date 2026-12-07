<?php
/**
 * GTC-Vault — Boîte à documents : gestionnaire de fichiers pour ranger d'anciens documents (reçus, factures, paiements,
 * contrats…) SANS dossier client et sans aucune information obligatoire (includes/vault_box.php).
 *
 *   boite.php?f=<uuid du dossier>&q=recherche&k=nature&tri=recent|nom|date|taille&p=2
 *   - sans recherche : contenu du dossier (sous-dossiers puis fichiers) ;
 *   - avec recherche : toute la boîte (nom, tiers, note, nom d'origine), emplacement de chaque résultat affiché ;
 *   - k : nature (facture, recu…) ou « sans » (nature non renseignée).
 * Dépôt : glisser-déposer de fichiers OU de dossiers entiers (l'arborescence est recréée), boutons « Fichiers » et
 * « Dossier ». Chaque fichier part seul (barre de progression, reprise en cas d'erreur) vers vault/boite-api.php.
 * Navigation fluide : le script interroge cette même adresse avec « partial=1 » (HTML rendu ici, un seul gabarit).
 */
declare(strict_types=1);

require_once __DIR__ . '/../../includes/vault_box.php';

$partial = ($_GET['partial'] ?? '') === '1';
$user = vault_guard($partial ? 'json' : false, 'box');   // droit « Consulter la Boîte à documents » (vault/acces.php)
// Droits du rôle (vault/acces.php) : sans « Déposer et classer », la boîte est en consultation seule
$canEdit = vault_can('box_edit', $user);
$canCompress = box_can_compress($user);   // compresser un fichier déjà rangé (la version allégée remplace l'original)
header('Cache-Control: no-store, private, max-age=0');
header('X-Frame-Options: DENY');
header("Content-Security-Policy: frame-ancestors 'none'");

const BOX_SORTS = ['recent' => 'Ajoutés récemment', 'nom' => 'Nom (A → Z)', 'date' => 'Date du document', 'taille' => 'Taille'];

// ---------- Paramètres ----------
$folder = box_folder_by_uuid((string) ($_GET['f'] ?? ''));
$folderId = $folder ? (int) $folder['id'] : null;
$q    = trim((string) preg_replace('/\s+/u', ' ', mb_substr((string) ($_GET['q'] ?? ''), 0, 100)));
$kind = (string) ($_GET['k'] ?? '');
$kind = isset(BOX_KINDS[$kind]) || $kind === 'sans' ? $kind : '';
$sort = isset(BOX_SORTS[$_GET['tri'] ?? '']) ? (string) $_GET['tri'] : 'recent';
$page = max(1, (int) ($_GET['p'] ?? 1));
$words = $q === '' ? [] : array_slice(array_unique(explode(' ', $q)), 0, 5);

/** Adresse de l'explorateur avec l'état courant ($change : paramètres à remplacer). */
function box_url(array $change = []): string
{
    global $folder, $q, $kind, $sort, $page;
    $params = array_filter(array_merge(['f' => $folder['uuid'] ?? null, 'q' => $q, 'k' => $kind, 'tri' => $sort === 'recent' ? null : $sort, 'p' => $page > 1 ? $page : null], $change),
        fn ($v) => $v !== null && $v !== '' && $v !== 1);
    return 'vault/boite.php' . ($params ? '?' . http_build_query($params) : '');
}

/** Texte échappé, mots recherchés surlignés. */
function box_mark(string $text, array $words): string
{
    if (!$words) {
        return h($text);
    }
    $parts = preg_split('/(' . implode('|', array_map(fn ($w) => preg_quote($w, '/'), $words)) . ')/iu', $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$text];
    $out = '';
    foreach ($parts as $i => $part) {
        $out .= $i % 2 ? '<mark class="vault-mark">' . h($part) . '</mark>' : h($part);
    }
    return $out;
}

/** Date courte « 12/05/2023 » d'une date AAAA-MM-JJ. */
function box_day(?string $d): string
{
    return $d && preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $d, $m) ? "{$m[3]}/{$m[2]}/{$m[1]}" : '';
}

// ---------- Requêtes ----------
$error = null;
$folders = [];
$files = [];
$total = 0;
$kindCounts = [];
$stats = ['n' => 0, 'size' => 0, 'folders' => 0, 'saved' => 0];
$importable = [];
try {
    $pdo = vault_db();

    // Portée : dossier courant (sans recherche) ou toute la boîte (recherche)
    $where = [];
    $params = [];
    if ($words) {
        foreach ($words as $w) {
            $like = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $w) . '%';
            $where[] = "(f.nom LIKE ? ESCAPE '!' OR f.tiers LIKE ? ESCAPE '!' OR f.note LIKE ? ESCAPE '!' OR f.nom_original LIKE ? ESCAPE '!')";
            array_push($params, $like, $like, $like, $like);
        }
    } else {
        $where[] = $folderId === null ? 'f.folder_id IS NULL' : 'f.folder_id = ?';
        if ($folderId !== null) {
            $params[] = $folderId;
        }
    }
    $scopeSql = 'WHERE ' . implode(' AND ', $where);

    // Pastilles : nombre de fichiers par nature dans la portée
    $st = $pdo->prepare("SELECT COALESCE(f.nature, 'sans') AS k, COUNT(*) AS n FROM box_files f {$scopeSql} GROUP BY COALESCE(f.nature, 'sans')");
    $st->execute($params);
    foreach ($st as $r) {
        $kindCounts[$r['k']] = (int) $r['n'];
    }
    $scopeTotal = array_sum($kindCounts);

    $fWhere = $scopeSql;
    $fParams = $params;
    if ($kind !== '') {
        $fWhere .= $kind === 'sans' ? ' AND f.nature IS NULL' : ' AND f.nature = ?';
        if ($kind !== 'sans') {
            $fParams[] = $kind;
        }
    }
    $st = $pdo->prepare("SELECT COUNT(*) FROM box_files f {$fWhere}");
    $st->execute($fParams);
    $total = (int) $st->fetchColumn();
    $pages = max(1, (int) ceil($total / BOX_PER_PAGE));
    $page = min($page, $pages);
    $order = [
        'recent' => 'f.created_at DESC, f.id DESC',
        'nom'    => 'f.nom ASC, f.id ASC',
        'date'   => 'CASE WHEN f.date_document IS NULL THEN 1 ELSE 0 END, f.date_document DESC, f.id DESC',
        'taille' => 'f.taille_fichier DESC, f.id DESC',
    ][$sort];
    $st = $pdo->prepare("SELECT f.uuid, f.folder_id, f.nom, f.nom_original, f.nature, f.date_document, f.tiers, f.note, f.taille_fichier, f.mime_type,
                                f.taille_origine, f.created_at, f.uploaded_by, u.name AS uploaded_by_name
                         FROM box_files f LEFT JOIN users u ON u.id = f.uploaded_by {$fWhere}
                         ORDER BY {$order} LIMIT " . BOX_PER_PAGE . ' OFFSET ' . (($page - 1) * BOX_PER_PAGE));
    $st->execute($fParams);
    $files = $st->fetchAll();

    // Dossiers : enfants du dossier courant, ou dossiers dont le nom correspond à la recherche (sans filtre de nature)
    if ($kind === '') {
        $counts = [];
        foreach ($pdo->query('SELECT folder_id, COUNT(*) AS n FROM box_files WHERE folder_id IS NOT NULL GROUP BY folder_id') as $r) {
            $counts[(int) $r['folder_id']] = (int) $r['n'];
        }
        $subs = [];
        foreach (box_folders_map() as $f) {
            if ($f['parent_id'] !== null) {
                $subs[$f['parent_id']] = ($subs[$f['parent_id']] ?? 0) + 1;
            }
        }
        foreach (box_folders_map() as $f) {
            $match = $words
                ? !array_filter($words, fn ($w) => mb_stripos($f['nom'], $w) === false)
                : $f['parent_id'] === $folderId;
            if ($match) {
                $folders[] = $f + ['n_files' => $counts[$f['id']] ?? 0, 'n_subs' => $subs[$f['id']] ?? 0];
            }
        }
        usort($folders, fn ($a, $b) => strnatcasecmp($a['nom'], $b['nom']));
    }

    $s = $pdo->query('SELECT COUNT(*) AS n, COALESCE(SUM(taille_fichier), 0) AS size,
                             COALESCE(SUM(CASE WHEN taille_origine > taille_fichier THEN taille_origine - taille_fichier ELSE 0 END), 0) AS saved
                      FROM box_files')->fetch();
    $stats = ['n' => (int) $s['n'], 'size' => (int) $s['size'], 'folders' => count(box_folders_map()), 'saved' => (int) $s['saved']];

    // Dossiers « sur documents » qui peuvent être rangés ici (provisoires, documents commerciaux seulement, sans reçu lié)
    if (!$partial && $canEdit) {
        foreach ($pdo->query("SELECT c.id, c.uuid, c.nom_complet, c.review_status, c.review_source, c.created_at,
                                     (SELECT COUNT(*) FROM client_documents d WHERE d.client_id = c.id) AS nb
                              FROM clients c WHERE c.review_source = 'pieces_commerciales' AND c.review_status = 'pending'
                              ORDER BY c.created_at DESC") as $c) {
            if (!box_import_refusal($c)) {
                $importable[] = $c;
            }
        }
    }
} catch (Throwable $e) {
    error_log('[GTC-Vault boîte] ' . $e->getMessage());
    $error = 'La Boîte à documents est momentanément indisponible. Réessayez dans un instant.';
    $pages = 1;
    $scopeTotal = 0;
}
$trail = box_trail($folderId);
$isEmptyBox = !$error && $stats['n'] === 0 && $stats['folders'] === 0;
$canDownload = box_can_download($user);

/** Chiffres de la boîte : « 1 245 documents · 312 Mo · 18 dossiers ». */
function box_stats_text(array $s): string
{
    return number_format($s['n'], 0, ',', "\u{202F}") . ' document' . ($s['n'] > 1 ? 's' : '') . ' · ' . vault_size($s['size'])
        . ' · ' . $s['folders'] . ' dossier' . ($s['folders'] > 1 ? 's' : '')
        . ($s['saved'] > 0 ? ' · ' . vault_size($s['saved']) . ' gagnés par la compression' : '');
}

/** Icône du type de fichier. */
function box_file_icon(string $mime): string
{
    return $mime === 'application/pdf' ? vault_icon('pdf') : icon('image');
}

/** Fil d'Ariane, pastilles, éléments, pagination : renvoyés tels quels à la navigation fluide. */
function render_box(): string
{
    global $error, $folder, $trail, $words, $q, $kind, $kindCounts, $scopeTotal, $folders, $files, $total, $page, $pages, $user, $isEmptyBox, $canEdit;
    ob_start(); ?>
    <div class="box-bar">
        <nav class="box-crumbs" aria-label="Emplacement">
            <a href="vault/boite.php" data-nav data-drop-folder="" class="box-crumb<?= !$folder && !$words ? ' is-current' : '' ?>"><?= icon('archive') ?><span>Boîte à documents</span></a>
            <?php if ($words): ?>
                <span class="box-crumb-sep" aria-hidden="true">›</span><span class="box-crumb is-current">Recherche « <?= h($q) ?> »</span>
            <?php else: foreach ($trail as $i => $t): $last = $i === count($trail) - 1; ?>
                <span class="box-crumb-sep" aria-hidden="true">›</span>
                <?php if ($last): ?>
                    <span class="box-crumb is-current" aria-current="page"><?= h($t['nom']) ?></span>
                <?php else: ?>
                    <a href="vault/boite.php?f=<?= h($t['uuid']) ?>" data-nav data-drop-folder="<?= h($t['uuid']) ?>" class="box-crumb"><?= h($t['nom']) ?></a>
                <?php endif; ?>
            <?php endforeach; endif; ?>
        </nav>
        <?php if ($folder && !$words && $canEdit): ?>
            <span class="box-bar__tools">
                <button type="button" class="btn btn--ghost btn--sm" data-folder-edit="<?= h($folder['uuid']) ?>" data-name="<?= h($folder['nom']) ?>" data-note="<?= h((string) $folder['note']) ?>"><?= icon('edit') ?> Renommer</button>
            </span>
        <?php endif; ?>
    </div>
    <?php if ($folder && !$words && $folder['note']): ?>
        <p class="box-folder-note"><?= icon('file') ?> <span><?= h($folder['note']) ?></span></p>
    <?php endif; ?>

    <?php if ($scopeTotal > 0): ?>
        <nav class="chips vault-chips box-kinds" aria-label="Filtrer par nature">
            <a href="<?= h(box_url(['k' => null, 'p' => null])) ?>" data-nav class="chip<?= $kind === '' ? ' is-active' : '' ?>">Tout <span class="chip__count"><?= $scopeTotal ?></span></a>
            <?php foreach (BOX_KINDS_SHORT + ['sans' => 'À classer'] as $k => $label): if (empty($kindCounts[$k])) continue; ?>
                <a href="<?= h(box_url(['k' => $kind === $k ? null : $k, 'p' => null])) ?>" data-nav class="chip<?= $kind === $k ? ' is-active' : '' ?>"><?= h($label) ?> <span class="chip__count"><?= $kindCounts[$k] ?></span></a>
            <?php endforeach; ?>
        </nav>
    <?php endif; ?>

    <?php if ($error): ?>
        <div class="alert alert--error" role="alert"><?= icon('alert') ?><p><?= h($error) ?></p></div>

    <?php elseif (!$folders && !$files): ?>
        <div class="box-empty" data-empty>
            <span class="vault-empty__icon"><?= $words || $kind ? icon('search') : vault_icon('upload') ?></span>
            <?php if ($words || $kind): ?>
                <h2>Aucun document ne correspond<?= $q !== '' ? ' à « ' . h($q) . ' »' : '' ?></h2>
                <p>Cherchez une partie du nom, du client ou du fournisseur, ou retirez le filtre.</p>
                <div class="toolbar__actions"><a href="<?= h($folder ? 'vault/boite.php?f=' . $folder['uuid'] : 'vault/boite.php') ?>" data-nav data-reset class="btn btn--ghost">Effacer la recherche</a></div>
            <?php else: ?>
                <h2><?= $isEmptyBox ? 'La boîte est vide' : 'Ce dossier est vide' ?></h2>
                <?php if ($canEdit): ?>
                <p>Glissez ici vos reçus, factures et autres documents — ou un dossier entier depuis l'ordinateur.<br>Aucune information n'est demandée : vous pourrez classer plus tard.</p>
                <div class="toolbar__actions">
                    <button type="button" class="btn btn--primary" data-pick="files"><?= vault_icon('upload') ?> Choisir des fichiers</button>
                    <button type="button" class="btn btn--ghost" data-pick="dir"><?= icon('archive') ?> Choisir un dossier</button>
                </div>
                <?php else: ?>
                <p>Aucun document n'est encore rangé ici.</p>
                <?php endif; ?>
            <?php endif; ?>
        </div>

    <?php else: ?>
        <p class="box-summary">
            <?php $nf = count($folders); ?>
            <?= $nf ? $nf . ' dossier' . ($nf > 1 ? 's' : '') . ($total ? ' · ' : '') : '' ?>
            <?= $total ? number_format($total, 0, ',', "\u{202F}") . ' fichier' . ($total > 1 ? 's' : '') : '' ?>
            <?php if ($total > BOX_PER_PAGE): ?> · <?= ($page - 1) * BOX_PER_PAGE + 1 ?>–<?= min($total, $page * BOX_PER_PAGE) ?><?php endif; ?>
        </p>
        <ul class="box-items" data-items role="list">
            <?php foreach ($folders as $f):
                $n = $f['n_files'] + $f['n_subs'];
                $where = $words ? box_path_label($f['parent_id']) : ''; ?>
                <li class="box-item box-item--folder" data-item data-type="folder" data-uuid="<?= h($f['uuid']) ?>" data-name="<?= h($f['nom']) ?>" data-note="<?= h((string) $f['note']) ?>"<?= $canEdit ? ' draggable="true"' : '' ?>>
                    <?php if ($canEdit): ?><label class="box-item__check" title="Sélectionner"><input type="checkbox" data-select aria-label="Sélectionner le dossier <?= h($f['nom']) ?>"></label><?php endif; ?>
                    <a href="vault/boite.php?f=<?= h($f['uuid']) ?>" data-nav data-open class="box-item__main" draggable="false">
                        <span class="box-item__icon box-item__icon--folder"><?= icon('archive') ?></span>
                        <span class="box-item__text">
                            <span class="box-item__name"><?= box_mark($f['nom'], $words) ?></span>
                            <span class="box-item__meta"><?= $n === 0 ? 'Vide' : implode(' · ', array_filter([
                                $f['n_subs'] ? $f['n_subs'] . ' dossier' . ($f['n_subs'] > 1 ? 's' : '') : '',
                                $f['n_files'] ? $f['n_files'] . ' fichier' . ($f['n_files'] > 1 ? 's' : '') : '',
                            ])) ?><?= $words ? ' · dans ' . h($where ?: 'la racine') : '' ?></span>
                        </span>
                    </a>
                    <button type="button" class="icon-btn box-item__more" data-more aria-label="Actions du dossier <?= h($f['nom']) ?>" title="Actions"><?= icon('more') ?></button>
                </li>
            <?php endforeach; ?>
            <?php foreach ($files as $f):
                [$ad] = vault_date($f['created_at']);
                $where = $words ? box_path_label($f['folder_id'] === null ? null : (int) $f['folder_id']) : '';
                $canDel = box_can_delete_file($f, $user); ?>
                <li class="box-item box-item--file" data-item data-type="file" data-uuid="<?= h($f['uuid']) ?>" data-name="<?= h($f['nom']) ?>"
                    data-nature="<?= h((string) $f['nature']) ?>" data-date="<?= h((string) $f['date_document']) ?>" data-tiers="<?= h((string) $f['tiers']) ?>"
                    data-note="<?= h((string) $f['note']) ?>" data-original="<?= h($f['nom_original']) ?>" data-kind="<?= $f['mime_type'] === 'application/pdf' ? 'pdf' : 'image' ?>"
                    data-info="<?= h(box_type_label($f['mime_type']) . ' · ' . vault_size((int) $f['taille_fichier'])
                        . ($f['taille_origine'] ? ' · compressé (' . vault_size((int) $f['taille_origine']) . ' à l\'origine)' : '')) ?>"
                    data-size="<?= (int) $f['taille_fichier'] ?>"<?= $f['taille_origine'] ? ' data-compressed' : '' ?>
                    data-added="<?= h('Ajouté le ' . $ad . ' par ' . ($f['uploaded_by_name'] ?: '—')) ?>"
                    data-where="<?= h(box_path_label($f['folder_id'] === null ? null : (int) $f['folder_id']) ?: 'Racine de la boîte') ?>"
                    <?= $canDel ? 'data-can-delete' : '' ?><?= $canEdit ? ' draggable="true"' : '' ?>>
                    <?php if ($canEdit): ?><label class="box-item__check" title="Sélectionner"><input type="checkbox" data-select aria-label="Sélectionner <?= h($f['nom']) ?>"></label><?php endif; ?>
                    <button type="button" data-open class="box-item__main" draggable="false">
                        <span class="box-item__icon box-item__icon--<?= $f['mime_type'] === 'application/pdf' ? 'pdf' : 'img' ?>"><?= box_file_icon($f['mime_type']) ?></span>
                        <span class="box-item__text">
                            <span class="box-item__name"><?= box_mark($f['nom'], $words) ?></span>
                            <span class="box-item__meta">
                                <?= $f['nature'] ? '<span class="box-kind box-kind--' . h($f['nature']) . '">' . h(BOX_KINDS_SHORT[$f['nature']] ?? '') . '</span>' : '<span class="box-kind box-kind--sans">À classer</span>' ?>
                                <?= $f['date_document'] ? '<span>' . h(box_day($f['date_document'])) . '</span>' : '' ?>
                                <?= $f['tiers'] ? '<span class="box-item__tiers">' . box_mark($f['tiers'], $words) . '</span>' : '' ?>
                                <?= $words ? '<span class="box-item__where">' . icon('archive') . h($where ?: 'Racine') . '</span>' : '' ?>
                            </span>
                        </span>
                        <span class="box-item__col box-item__col--size"<?= $f['taille_origine'] ? ' title="Compressé : ' . h(vault_size((int) $f['taille_origine'])) . ' à l\'origine"' : '' ?>><?= h(vault_size((int) $f['taille_fichier'])) ?><?= $f['taille_origine'] ? '<span class="box-zip" aria-label="compressé">' . vault_icon('compress') . '</span>' : '' ?></span>
                        <span class="box-item__col box-item__col--added"><?= h($ad) ?></span>
                    </button>
                    <button type="button" class="icon-btn box-item__more" data-more aria-label="Actions de <?= h($f['nom']) ?>" title="Actions"><?= icon('more') ?></button>
                </li>
            <?php endforeach; ?>
        </ul>

        <?php if ($pages > 1): ?>
            <nav class="vault-pager" aria-label="Pagination">
                <?php if ($page > 1): ?>
                    <a href="<?= h(box_url(['p' => $page - 1])) ?>" data-nav data-page class="btn btn--ghost btn--sm" rel="prev"><?= vault_icon('chev-l') ?><span>Précédent</span></a>
                <?php else: ?>
                    <span class="btn btn--ghost btn--sm" aria-disabled="true"><?= vault_icon('chev-l') ?><span>Précédent</span></span>
                <?php endif; ?>
                <span class="box-summary">Page <?= $page ?> sur <?= $pages ?></span>
                <?php if ($page < $pages): ?>
                    <a href="<?= h(box_url(['p' => $page + 1])) ?>" data-nav data-page class="btn btn--ghost btn--sm" rel="next"><span>Suivant</span><?= vault_icon('chev-r') ?></a>
                <?php else: ?>
                    <span class="btn btn--ghost btn--sm" aria-disabled="true"><span>Suivant</span><?= vault_icon('chev-r') ?></span>
                <?php endif; ?>
            </nav>
        <?php endif; ?>
    <?php endif;
    return (string) ob_get_clean();
}

$titleOf = fn () => ($words ? $q . ' · ' : ($folder ? $folder['nom'] . ' · ' : '')) . 'Boîte à documents · GTC-Vault';

// ---------- Navigation fluide : contenu seul, en JSON ----------
if ($partial) {
    session_write_close();
    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    echo json_encode(['html' => render_box(), 'url' => box_url(), 'title' => $titleOf(), 'folder' => $folder['uuid'] ?? '', 'statsText' => box_stats_text($stats),
                      'folderName' => $folder['nom'] ?? 'Boîte à documents', 'q' => $q, 'stats' => $stats],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

// ---------- Document à ouvrir dès l'arrivée (?voir=<uuid> : résultat de la recherche globale du Dashboard) ----------
$voir = null;
if (preg_match('/^[0-9a-f-]{36}$/', (string) ($_GET['voir'] ?? '')) && ($vf = box_file_by_uuid((string) $_GET['voir']))) {
    $voir = [
        'uuid'   => $vf['uuid'],
        'name'   => $vf['nom'],
        'nature' => (string) $vf['nature'],
        'info'   => box_type_label($vf['mime_type']) . ' · ' . vault_size((int) $vf['taille_fichier']),
        'where'  => box_path_label($vf['folder_id'] === null ? null : (int) $vf['folder_id']) ?: 'Racine de la boîte',
    ];
}

$csrf = vault_csrf();
vault_header($titleOf());
?>

<div class="toolbar">
    <a href="vault/clients.php" class="btn btn--ghost"><?= icon('arrow-left') ?> Répertoire KYC</a>
    <p class="page-intro">Rangez ici vos <strong>anciens reçus, factures et documents</strong>, comme dans l'explorateur de l'ordinateur : glissez-les,
        créez des dossiers, classez quand vous voulez. <strong>Aucune information n'est obligatoire</strong> et aucun dossier client n'est créé.</p>
</div>

<?php if ($importable): ?>
    <!-- Dossiers créés « sur documents » (vault/entreprise-pieces.php) : peuvent rejoindre la boîte -->
    <div class="alert alert--info box-import-banner" role="status" data-import-banner>
        <?= icon('inbox') ?>
        <div>
            <p><strong><?= count($importable) ?> dossier<?= count($importable) > 1 ? 's' : '' ?> créé<?= count($importable) > 1 ? 's' : '' ?> « sur documents » attend<?= count($importable) > 1 ? 'ent' : '' ?> une vérification dans le répertoire KYC.</strong></p>
            <p>S'il s'agit seulement d'archives (anciens reçus et factures), rangez-les dans la boîte : un dossier à leur nom, avec leurs documents.</p>
        </div>
        <button type="button" class="btn btn--primary btn--sm" data-import-open><?= icon('inbox') ?> Choisir et ranger</button>
    </div>
<?php endif; ?>

<section class="panel box" id="box" data-folder="<?= h($folder['uuid'] ?? '') ?>" data-folder-name="<?= h($folder['nom'] ?? 'Boîte à documents') ?>"
         data-max-bytes="<?= BOX_FILE_CAP ?>" aria-label="Boîte à documents">
    <header class="box-head">
        <form method="get" action="vault/boite.php" role="search" id="box-search" class="filters box-search">
            <input type="hidden" name="f" value="<?= h($folder['uuid'] ?? '') ?>">
            <div class="search vault-search">
                <?= icon('search') ?>
                <label for="box-q" class="visually-hidden">Rechercher dans la boîte</label>
                <input type="search" id="box-q" name="q" value="<?= h($q) ?>" maxlength="100" autocomplete="off" spellcheck="false" enterkeyhint="search"
                       placeholder="Rechercher : nom, client, fournisseur, note…">
                <button type="button" class="vault-search__clear" data-clear <?= $q === '' ? 'hidden' : '' ?> aria-label="Effacer la recherche"><?= vault_icon('x') ?></button>
            </div>
        </form>
        <div class="box-head__tools">
            <label class="visually-hidden" for="box-sort">Trier</label>
            <select id="box-sort" class="box-sort">
                <?php foreach (BOX_SORTS as $k => $label): ?>
                    <option value="<?= h($k) ?>"<?= $k === $sort ? ' selected' : '' ?>><?= h($label) ?></option>
                <?php endforeach; ?>
            </select>
            <div class="vault-segbtns box-views" role="group" aria-label="Affichage">
                <button type="button" data-view="grid" aria-pressed="true" title="Grandes icônes"><?= icon('grid') ?><span class="visually-hidden">Grandes icônes</span></button>
                <button type="button" data-view="list" aria-pressed="false" title="Liste détaillée"><?= icon('menu') ?><span class="visually-hidden">Liste</span></button>
            </div>
            <?php if ($canEdit): ?>
            <button type="button" class="btn btn--ghost btn--sm" data-mkdir><?= icon('plus') ?> Nouveau dossier</button>
            <details class="amenu box-add" data-amenu>
                <summary class="btn btn--primary btn--sm" aria-haspopup="menu"><?= vault_icon('upload') ?> Ajouter</summary>
                <div class="amenu__panel" role="menu" aria-label="Ajouter">
                    <button type="button" class="amenu__item" role="menuitem" data-pick="files"><?= icon('file') ?><span>Des fichiers<small>Reçus, factures… (PDF, JPG, PNG)</small></span></button>
                    <button type="button" class="amenu__item" role="menuitem" data-pick="dir"><?= icon('archive') ?><span>Un dossier entier<small>Ses sous-dossiers sont recréés</small></span></button>
                    <hr class="amenu__sep">
                    <!-- Option de dépôt : compression dans le navigateur avant l'envoi (mémorisée sur ce poste) -->
                    <div class="box-zipopt" data-zipopt>
                        <label class="box-zipopt__row">
                            <span class="box-zipopt__text"><?= vault_icon('compress') ?><span>Compresser avant l'envoi<small>Fichiers plus légers, toujours lisibles et imprimables</small></span></span>
                            <span class="vswitch"><input type="checkbox" data-zip-on><span class="vswitch__track" aria-hidden="true"><span class="vswitch__thumb"></span></span></span>
                        </label>
                        <div class="vault-segbtns box-zipopt__levels" role="radiogroup" aria-label="Niveau de compression" data-zip-levels>
                            <button type="button" role="radio" aria-checked="true" data-zip-level="balanced" title="Qualité d'impression (≈ 150 ppp)">Équilibrée</button>
                            <button type="button" role="radio" aria-checked="false" data-zip-level="strong" title="Fichiers les plus légers (lecture à l'écran)">Maximale</button>
                        </div>
                        <p class="box-zipopt__hint">Photos et PDF scannés seulement. Les PDF contenant du texte restent intacts.</p>
                    </div>
                </div>
            </details>
            <span class="box-zipflag" data-zip-flag hidden title="Les fichiers déposés seront compressés"><?= vault_icon('compress') ?><span data-zip-flag-text>Compression</span></span>
            <?php else: ?>
            <span class="badge badge--muted box-readonly" title="Votre rôle peut consulter la Boîte, mais pas y déposer ni classer"><?= icon('eye') ?> Consultation seule</span>
            <?php endif; ?>
        </div>
        <input type="file" id="box-pick-files" multiple accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png" hidden>
        <input type="file" id="box-pick-dir" webkitdirectory multiple hidden>
    </header>

    <!-- Sélection : actions groupées -->
    <div class="box-selbar" data-selbar hidden>
        <strong data-selcount></strong>
        <span class="box-selbar__actions">
            <button type="button" class="btn btn--ghost btn--sm" data-bulk="move"><?= icon('swap') ?> Déplacer</button>
            <label class="box-selbar__kind" data-bulk-kind-wrap><span class="visually-hidden">Nature</span>
                <select data-bulk-kind>
                    <option value="">Classer comme…</option>
                    <?php foreach (BOX_KINDS as $k => $label): ?><option value="<?= h($k) ?>"><?= h($label) ?></option><?php endforeach; ?>
                    <option value="-">À classer (aucune nature)</option>
                </select>
            </label>
            <?php if ($canCompress): ?>
            <button type="button" class="btn btn--ghost btn--sm" data-bulk="compress"><?= vault_icon('compress') ?> Compresser</button>
            <?php endif; ?>
            <button type="button" class="btn btn--ghost btn--sm box-danger" data-bulk="delete"><?= icon('trash') ?> Supprimer</button>
            <button type="button" class="btn btn--ghost btn--sm" data-bulk="clear">Annuler la sélection</button>
        </span>
    </div>

    <div id="box-content" class="box-content" data-view="grid" aria-live="polite" aria-busy="false">
        <?= render_box() ?>
    </div>

    <!-- Glisser-déposer depuis l'ordinateur -->
    <div class="box-dropzone" data-dropzone hidden>
        <div>
            <?= vault_icon('upload') ?>
            <p><strong>Déposez pour ranger dans « <span data-drop-target></span> »</strong></p>
            <p>Fichiers PDF, JPG, PNG — ou dossiers entiers</p>
            <p class="box-dropzone__zip" data-drop-zip hidden><?= vault_icon('compress') ?> <span></span></p>
        </div>
    </div>
</section>

<p class="box-footnote">
    <?= icon('shield') ?>
    <span><span data-stats><?= h(box_stats_text($stats)) ?></span>
        — stockés hors du site, aperçus filigranés, chaque consultation et chaque modification est enregistrée.
        <?= $canDownload ? '' : 'Téléchargement des originaux réservé aux rôles autorisés par l\'administration.' ?></span>
</p>

<!-- ==================== DÉPÔTS EN COURS ==================== -->
<aside class="box-tray" data-tray hidden aria-labelledby="box-tray-title">
    <header class="box-tray__head">
        <div>
            <h2 id="box-tray-title" data-tray-title>Dépôt en cours</h2>
            <p data-tray-sub></p>
        </div>
        <button type="button" class="icon-btn" data-tray-toggle aria-expanded="true" aria-label="Réduire"><?= vault_icon('chev-r') ?></button>
        <button type="button" class="icon-btn" data-tray-close aria-label="Fermer" hidden><?= vault_icon('x') ?></button>
    </header>
    <div class="box-tray__bar"><span data-tray-bar></span></div>
    <div class="box-tray__offer" data-tray-offer hidden>
        <p><?= vault_icon('compress') ?><span data-tray-offer-text></span></p>
        <button type="button" class="btn btn--primary btn--sm" data-tray-offer-go><?= vault_icon('compress') ?><span>Compresser et envoyer</span></button>
    </div>
    <ul class="box-tray__list" data-tray-list></ul>
</aside>

<!-- ==================== MENU D'UN ÉLÉMENT ==================== -->
<div class="amenu__panel amenu__panel--floating box-menu" id="box-menu" role="menu" hidden>
    <button type="button" class="amenu__item" role="menuitem" data-act="open"><?= icon('eye') ?><span data-open-label>Ouvrir</span></button>
    <?php if ($canEdit): ?>
    <button type="button" class="amenu__item" role="menuitem" data-act="edit"><?= icon('edit') ?><span data-edit-label>Détails et classement</span></button>
    <button type="button" class="amenu__item" role="menuitem" data-act="move"><?= icon('swap') ?><span>Déplacer vers…</span></button>
    <?php endif; ?>
    <?php if ($canDownload): ?>
        <button type="button" class="amenu__item" role="menuitem" data-act="download" data-only="file"><?= icon('download') ?><span>Télécharger l'original</span></button>
    <?php endif; ?>
    <?php if ($canCompress): ?>
        <button type="button" class="amenu__item" role="menuitem" data-act="compress"><?= vault_icon('compress') ?><span data-compress-label>Compresser</span></button>
    <?php endif; ?>
    <?php if ($canEdit): ?>
    <hr class="amenu__sep">
    <button type="button" class="amenu__item amenu__item--danger" role="menuitem" data-act="delete"><?= icon('trash') ?><span>Supprimer</span></button>
    <?php endif; ?>
</div>

<!-- ==================== DÉTAILS D'UN FICHIER ==================== -->
<dialog id="box-file-dialog" class="vault-dialog vault-dialog--wide" aria-labelledby="box-file-title">
    <form method="dialog" class="box-form" data-file-form novalidate>
        <div class="vault-dialog__head">
            <span class="vault-dialog__icon"><?= icon('file') ?></span>
            <div>
                <h2 id="box-file-title">Détails du document</h2>
                <p data-file-info></p>
            </div>
            <button type="button" class="icon-btn" data-dialog-close aria-label="Fermer"><?= vault_icon('x') ?></button>
        </div>
        <p class="vault-note">Tous les champs sont facultatifs, sauf le nom : complétez seulement ce qui vous est utile pour retrouver le document.</p>
        <div class="box-fields">
            <div class="field box-fields__full">
                <label for="bf-name">Nom</label>
                <input type="text" id="bf-name" name="name" maxlength="<?= BOX_FILE_NAME_MAX ?>" required>
            </div>
            <div class="field">
                <label for="bf-nature">Nature</label>
                <select id="bf-nature" name="nature">
                    <option value="">À classer</option>
                    <?php foreach (BOX_KINDS as $k => $label): ?><option value="<?= h($k) ?>"><?= h($label) ?></option><?php endforeach; ?>
                </select>
            </div>
            <div class="field">
                <label for="bf-date">Date du document</label>
                <input type="date" id="bf-date" name="date_document" min="1950-01-01">
            </div>
            <div class="field box-fields__full">
                <label for="bf-tiers">Client ou fournisseur</label>
                <input type="text" id="bf-tiers" name="tiers" maxlength="150" autocomplete="off" placeholder="Ex. PRINTPAK S.A.">
            </div>
            <div class="field box-fields__full">
                <label for="bf-note">Note</label>
                <textarea id="bf-note" name="note" rows="2" maxlength="500" placeholder="Montant, référence, remarque…"></textarea>
            </div>
        </div>
        <p class="box-file-meta" data-file-meta></p>
        <p class="alert alert--error" role="alert" data-form-error hidden></p>
        <div class="vault-dialog__actions">
            <button type="button" class="btn btn--ghost btn--sm" data-file-view><?= icon('eye') ?> Aperçu</button>
            <?php if ($canDownload): ?>
                <button type="button" class="btn btn--ghost btn--sm" data-file-download><?= icon('download') ?> Télécharger</button>
            <?php endif; ?>
            <span class="vault-dialog__end">
                <button type="button" class="btn btn--ghost btn--sm" data-dialog-close>Annuler</button>
                <button type="submit" class="btn btn--primary btn--sm"><?= icon('save') ?> Enregistrer</button>
            </span>
        </div>
    </form>
</dialog>

<!-- ==================== NOUVEAU DOSSIER / RENOMMER ==================== -->
<dialog id="box-folder-dialog" class="vault-dialog" aria-labelledby="box-folder-title">
    <form method="dialog" class="box-form" data-folder-form novalidate>
        <div class="vault-dialog__head">
            <span class="vault-dialog__icon"><?= icon('archive') ?></span>
            <div>
                <h2 id="box-folder-title" data-folder-title>Nouveau dossier</h2>
                <p data-folder-sub></p>
            </div>
            <button type="button" class="icon-btn" data-dialog-close aria-label="Fermer"><?= vault_icon('x') ?></button>
        </div>
        <div class="box-fields">
            <div class="field box-fields__full">
                <label for="bd-name">Nom du dossier</label>
                <input type="text" id="bd-name" name="name" maxlength="<?= BOX_NAME_MAX ?>" required placeholder="Ex. Factures 2023, PRINTPAK, Banque…">
            </div>
            <div class="field box-fields__full" data-folder-note-field>
                <label for="bd-note">Note <span class="field__hint">(facultatif)</span></label>
                <textarea id="bd-note" name="note" rows="2" maxlength="500"></textarea>
            </div>
        </div>
        <p class="alert alert--error" role="alert" data-form-error hidden></p>
        <div class="vault-dialog__actions">
            <button type="button" class="vault-link-btn vault-link-btn--danger" data-folder-delete hidden>Supprimer ce dossier (vide)</button>
            <span class="vault-dialog__end">
                <button type="button" class="btn btn--ghost btn--sm" data-dialog-close>Annuler</button>
                <button type="submit" class="btn btn--primary btn--sm" data-folder-submit><?= icon('check') ?> Créer</button>
            </span>
        </div>
    </form>
</dialog>

<!-- ==================== DÉPLACER VERS ==================== -->
<dialog id="box-move-dialog" class="vault-dialog" aria-labelledby="box-move-title">
    <div class="vault-dialog__head">
        <span class="vault-dialog__icon"><?= icon('swap') ?></span>
        <div>
            <h2 id="box-move-title">Déplacer vers…</h2>
            <p data-move-sub></p>
        </div>
        <button type="button" class="icon-btn" data-dialog-close aria-label="Fermer"><?= vault_icon('x') ?></button>
    </div>
    <div class="box-tree" data-tree role="radiogroup" aria-label="Dossier de destination"><span class="vault-spin"></span></div>
    <p class="alert alert--error" role="alert" data-form-error hidden></p>
    <div class="vault-dialog__actions">
        <button type="button" class="vault-link-btn" data-move-mkdir><?= icon('plus') ?> Nouveau dossier ici</button>
        <span class="vault-dialog__end">
            <button type="button" class="btn btn--ghost btn--sm" data-dialog-close>Annuler</button>
            <button type="button" class="btn btn--primary btn--sm" data-move-submit disabled><?= icon('check') ?> Déplacer ici</button>
        </span>
    </div>
</dialog>

<?php if ($canCompress): ?>
<!-- ==================== COMPRESSER DES DOCUMENTS DÉJÀ RANGÉS ==================== -->
<dialog id="box-zip-dialog" class="vault-dialog vault-dialog--wide box-zipdlg" aria-labelledby="box-zip-title">
    <div class="vault-dialog__head">
        <span class="vault-dialog__icon"><?= vault_icon('compress') ?></span>
        <div>
            <h2 id="box-zip-title">Compresser pour gagner de la place</h2>
            <p data-zip-sub></p>
        </div>
        <button type="button" class="icon-btn" data-zip-dismiss aria-label="Fermer"><?= vault_icon('x') ?></button>
    </div>
    <div data-zip-setup>
        <fieldset class="box-zipdlg__levels">
            <legend>Niveau de compression</legend>
            <label class="box-zipdlg__choice"><input type="radio" name="zip-level" value="balanced" checked>
                <span><strong>Équilibrée</strong> <span class="badge badge--success">Conseillé</span><small>Qualité d'impression (≈ 150 ppp). En général 2 à 5 fois plus léger.</small></span></label>
            <label class="box-zipdlg__choice"><input type="radio" name="zip-level" value="strong">
                <span><strong>Maximale</strong><small>Lecture à l'écran (≈ 110 ppp). Le plus léger, détails fins un peu moins nets.</small></span></label>
        </fieldset>
        <div class="alert alert--warning box-zipdlg__warn">
            <?= icon('alert') ?>
            <p><strong>L'original est remplacé par la version compressée : c'est irréversible.</strong>
                Seuls les photos et les PDF scannés sont allégés ; un PDF contenant du texte, ou un fichier qui ne gagnerait pas au moins 10 %, reste tel quel.</p>
        </div>
    </div>
    <div class="box-zipdlg__run" data-zip-run hidden>
        <div class="box-tray__bar"><span data-zip-bar></span></div>
        <p class="box-zipdlg__status" data-zip-status aria-live="polite"></p>
        <ul class="box-zipdlg__list" data-zip-list></ul>
    </div>
    <p class="alert alert--error" role="alert" data-form-error hidden></p>
    <div class="vault-dialog__actions">
        <span class="box-summary" data-zip-total></span>
        <span class="vault-dialog__end">
            <button type="button" class="btn btn--ghost btn--sm" data-zip-cancel>Annuler</button>
            <button type="button" class="btn btn--primary btn--sm" data-zip-start><?= vault_icon('compress') ?> Compresser</button>
        </span>
    </div>
</dialog>
<?php endif; ?>

<?php if ($importable): ?>
<!-- ==================== RANGER DES DOSSIERS « SUR DOCUMENTS » ==================== -->
<dialog id="box-import-dialog" class="vault-dialog vault-dialog--wide" aria-labelledby="box-import-title">
    <div class="vault-dialog__head">
        <span class="vault-dialog__icon"><?= icon('inbox') ?></span>
        <div>
            <h2 id="box-import-title">Ranger des dossiers dans la boîte</h2>
            <p>Chaque dossier coché devient un dossier de la boîte à son nom, avec ses documents. Sa fiche client est retirée du répertoire KYC ;
                téléphone, adresse et N° sont conservés dans la note du dossier.</p>
        </div>
        <button type="button" class="icon-btn" data-dialog-close aria-label="Fermer"><?= vault_icon('x') ?></button>
    </div>
    <label class="box-import-all"><input type="checkbox" data-import-all> Tout cocher</label>
    <ul class="box-import-list">
        <?php foreach ($importable as $c): [$cd] = vault_date($c['created_at']); ?>
            <li><label>
                <input type="checkbox" value="<?= h($c['uuid']) ?>" data-import-item>
                <span><strong><?= h($c['nom_complet']) ?></strong><small><?= (int) $c['nb'] ?> document<?= $c['nb'] > 1 ? 's' : '' ?> · créé le <?= h($cd) ?></small></span>
            </label></li>
        <?php endforeach; ?>
    </ul>
    <p class="alert alert--error" role="alert" data-form-error hidden></p>
    <div class="vault-dialog__actions">
        <span class="box-summary" data-import-dest></span>
        <span class="vault-dialog__end">
            <button type="button" class="btn btn--ghost btn--sm" data-dialog-close>Annuler</button>
            <button type="button" class="btn btn--primary btn--sm" data-import-submit disabled><?= icon('inbox') ?> Ranger dans la boîte</button>
        </span>
    </div>
</dialog>
<?php endif; ?>

<!-- ==================== LECTEUR SÉCURISÉ ==================== -->
<dialog id="viewer" class="vault-viewer" aria-labelledby="viewer-title">
    <header class="vault-viewer__head">
        <div>
            <h2 id="viewer-title" class="vault-viewer__title"></h2>
            <p id="viewer-meta" class="vault-viewer__meta"></p>
        </div>
        <button type="button" class="vault-viewer__close" data-close aria-label="Fermer le lecteur"><?= vault_icon('x') ?></button>
    </header>
    <div id="viewer-stage" class="vault-viewer__stage">
        <div id="viewer-loading" class="vault-viewer__state"><span class="vault-spin"></span>Chargement sécurisé…</div>
        <div id="viewer-error" class="vault-viewer__state" hidden><p data-text></p></div>
        <div id="viewer-content" class="vault-viewer__content"></div>
    </div>
    <footer class="vault-viewer__foot">
        <?= icon('shield') ?>
        <span>Document confidentiel — usage interne. Consultation par <strong><?= h($user['name']) ?></strong> enregistrée dans le journal d'audit.</span>
    </footer>
</dialog>

<div class="visually-hidden" role="status" aria-live="polite" data-announce></div>

<script src="vault/assets/pdfjs/pdf.min.js"></script>
<?php if ($canEdit): ?><script src="vault/assets/box-compress.js?v=<?= (int) @filemtime(__DIR__ . '/assets/box-compress.js') ?>"></script><?php endif; ?>
<script>
(function () {
  'use strict';

  var CSRF = <?= json_encode($csrf) ?>;
  var AGENT = <?= json_encode($user['name'], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
  var KINDS = <?= json_encode(BOX_KINDS, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
  var API = 'vault/boite-api.php';
  var VOIR = <?= json_encode($voir, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;   // ?voir=<uuid> : aperçu ouvert à l'arrivée
  var CAN_EDIT = <?= $canEdit ? 'true' : 'false' ?>;   // droit « Déposer et classer » (vault/acces.php)
  var CAN_COMPRESS = <?= $canCompress ? 'true' : 'false' ?>;   // droit « Compresser les documents rangés »
  var UPLOAD_CAP = 150 * 1048576;   // avec la compression : un fichier plus lourd que la limite peut passer une fois allégé
  var box = document.getElementById('box');
  var content = document.getElementById('box-content');
  var searchForm = document.getElementById('box-search');
  var qInput = document.getElementById('box-q');
  var clearBtn = searchForm.querySelector('[data-clear]');
  var sortSel = document.getElementById('box-sort');
  var announcer = document.querySelector('[data-announce]');
  var MAX = +box.getAttribute('data-max-bytes');
  var state = { folder: box.getAttribute('data-folder'), folderName: box.getAttribute('data-folder-name') };
  var homeFolder = state.folder;   // dossier ouvert avant une recherche (la recherche porte sur toute la boîte)
  var controller = null, timer = null;

  function announce(msg) { announcer.textContent = ''; setTimeout(function () { announcer.textContent = msg; }, 30); }
  function esc(s) { return String(s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function size(b) { return b < 1048576 ? Math.max(1, Math.round(b / 1024)) + ' Ko' : (b / 1048576).toFixed(1).replace('.', ',') + ' Mo'; }

  /** Appel de l'API : FormData envoyé en POST (jeton CSRF ajouté), réponse JSON. */
  function api(op, fields, retried) {
    var fd = new FormData();
    fd.append('csrf_token', CSRF); fd.append('op', op);
    Object.keys(fields || {}).forEach(function (k) {
      var v = fields[k];
      if (Array.isArray(v)) v.forEach(function (x) { fd.append(k + '[]', x); }); else fd.append(k, v == null ? '' : v);
    });
    return fetch(API, { method: 'POST', body: fd, credentials: 'same-origin', headers: { Accept: 'application/json' } }).then(readJson)
      .then(function (d) { return !retried && refreshToken(d) ? api(op, fields, true) : d; });
  }
  /** Jeton de sécurité renouvelé par le serveur (session renouvelée entre-temps) : repris, l'action est relancée une fois. */
  function refreshToken(d) {
    if (!d || !d.expired || !d.csrf) return false;
    CSRF = d.csrf;
    return true;
  }
  function readJson(r) {
    if (r.status === 401) { location.href = 'login.php?next=' + encodeURIComponent('vault/boite.php'); throw new Error('401'); }
    return r.json().catch(function () { return { ok: false, message: r.status === 403 ? 'Envoi refusé par le serveur (403). Renommez le fichier puis réessayez.' : 'Erreur du serveur (' + r.status + ').' }; });
  }

  // ---------- Navigation fluide ----------
  function load(url, mode) {
    if (controller) controller.abort();
    controller = new AbortController();
    var u = new URL(url, document.baseURI);
    u.searchParams.set('partial', '1');
    content.setAttribute('aria-busy', 'true'); content.classList.add('is-loading');
    return fetch(u, { headers: { Accept: 'application/json' }, signal: controller.signal, credentials: 'same-origin' })
      .then(function (r) {
        if (r.status === 401) { location.href = 'login.php?next=' + encodeURIComponent('vault/boite.php'); throw new Error('401'); }
        if (!r.ok) throw new Error('HTTP ' + r.status);
        return r.json();
      })
      .then(function (d) {
        content.innerHTML = d.html;
        state.folder = d.folder; state.folderName = d.folderName;
        if (!d.q) homeFolder = d.folder;
        document.querySelector('[data-stats]').textContent = d.statsText;
        box.setAttribute('data-folder', d.folder);
        document.title = d.title + ' | Dashboard GTC';
        if (mode === 'push') history.pushState({}, '', d.url);
        else if (mode === 'replace') history.replaceState({}, '', d.url);
        content.setAttribute('aria-busy', 'false'); content.classList.remove('is-loading');
        clearSelection();
      })
      .catch(function (e) {
        if (e.name === 'AbortError' || e.message === '401') return;
        location.href = url;
      });
  }
  function refresh() { return load(location.href, null); }
  function currentParams() { return new URLSearchParams(location.search); }
  function buildUrl(change) {
    var p = currentParams();
    Object.keys(change).forEach(function (k) { if (change[k]) p.set(k, change[k]); else p.delete(k); });
    p.delete('partial');
    return 'vault/boite.php' + (p.toString() ? '?' + p : '');
  }

  qInput.addEventListener('input', function () {
    clearBtn.hidden = !qInput.value;
    clearTimeout(timer);
    timer = setTimeout(function () { load(buildUrl({ q: qInput.value.trim(), f: qInput.value.trim() ? '' : homeFolder, p: '', k: '' }), 'replace'); }, 280);
  });
  searchForm.addEventListener('submit', function (e) { e.preventDefault(); clearTimeout(timer); load(buildUrl({ q: qInput.value.trim(), p: '' }), 'replace'); });
  clearBtn.addEventListener('click', function () { qInput.value = ''; clearBtn.hidden = true; qInput.focus(); load(buildUrl({ q: '', p: '', k: '', f: homeFolder }), 'replace'); });
  sortSel.addEventListener('change', function () { load(buildUrl({ tri: sortSel.value === 'recent' ? '' : sortSel.value, p: '' }), 'replace'); });
  window.addEventListener('popstate', function () { qInput.value = currentParams().get('q') || ''; clearBtn.hidden = !qInput.value; load(location.href, null); });
  document.addEventListener('keydown', function (e) {
    if (e.key === '/' && !/^(INPUT|TEXTAREA|SELECT)$/.test(document.activeElement.tagName) && !document.querySelector('dialog[open]')) { e.preventDefault(); qInput.focus(); qInput.select(); }
    if (e.key === 'Escape' && selected().length && !document.querySelector('dialog[open]')) clearSelection();
  });

  // ---------- Affichage : grandes icônes / liste (mémorisé sur ce poste) ----------
  var viewBtns = document.querySelectorAll('.box-views [data-view]');
  function setView(v) {
    content.setAttribute('data-view', v);
    viewBtns.forEach(function (b) { b.setAttribute('aria-pressed', String(b.getAttribute('data-view') === v)); });
    try { localStorage.setItem('gtc-box-view', v); } catch (e) { /* stockage indisponible */ }
  }
  viewBtns.forEach(function (b) { b.addEventListener('click', function () { setView(b.getAttribute('data-view')); }); });
  try { if (localStorage.getItem('gtc-box-view') === 'list') setView('list'); } catch (e) { /* stockage indisponible */ }

  // ---------- Sélection ----------
  var selbar = document.querySelector('[data-selbar]');
  function items() { return Array.prototype.slice.call(content.querySelectorAll('[data-item]')); }
  function selected() { return items().filter(function (li) { return li.classList.contains('is-selected'); }); }
  function syncSelection() {
    var sel = selected(), files = sel.filter(function (li) { return li.getAttribute('data-type') === 'file'; });
    selbar.hidden = !sel.length;
    content.classList.toggle('has-selection', !!sel.length);
    if (!sel.length) return;
    selbar.querySelector('[data-selcount]').textContent = sel.length + ' élément' + (sel.length > 1 ? 's' : '') + ' sélectionné' + (sel.length > 1 ? 's' : '');
    selbar.querySelector('[data-bulk-kind-wrap]').hidden = !files.length;
    selbar.querySelector('[data-bulk="delete"]').hidden = !files.length || files.length !== sel.length;
  }
  function setSelected(li, on) { li.classList.toggle('is-selected', on); var c = li.querySelector('[data-select]'); if (c) c.checked = on; }
  function clearSelection() { items().forEach(function (li) { setSelected(li, false); }); syncSelection(); }
  var lastClicked = null;

  content.addEventListener('change', function (e) {
    if (!e.target.matches('[data-select]')) return;
    var li = e.target.closest('[data-item]');
    setSelected(li, e.target.checked); lastClicked = li; syncSelection();
  });

  content.addEventListener('click', function (e) {
    var nav = e.target.closest('a[data-nav]');
    var li = e.target.closest('[data-item]');
    // Ctrl / Maj + clic : sélection (comme dans l'explorateur de fichiers)
    if (CAN_EDIT && li && (e.ctrlKey || e.metaKey || e.shiftKey) && !e.target.closest('[data-more], .box-item__check')) {
      e.preventDefault();
      if (e.shiftKey && lastClicked && lastClicked !== li) {
        var all = items(), a = all.indexOf(lastClicked), b = all.indexOf(li);
        all.slice(Math.min(a, b), Math.max(a, b) + 1).forEach(function (x) { setSelected(x, true); });
      } else setSelected(li, !li.classList.contains('is-selected'));
      lastClicked = li; syncSelection();
      return;
    }
    if (nav && e.button === 0) {
      e.preventDefault();
      if (nav.hasAttribute('data-reset')) { qInput.value = ''; clearBtn.hidden = true; }
      load(nav.getAttribute('href'), 'push').then(function () { if (nav.hasAttribute('data-page')) box.scrollIntoView({ behavior: 'smooth', block: 'start' }); });
      return;
    }
    if (e.target.closest('[data-more]')) { openMenu(li, e.target.closest('[data-more]')); return; }
    if (li && e.target.closest('[data-open]') && li.getAttribute('data-type') === 'file') { view(li); return; }
    var fe = e.target.closest('[data-folder-edit]');
    if (fe) folderDialog({ uuid: fe.getAttribute('data-folder-edit'), name: fe.getAttribute('data-name'), note: fe.getAttribute('data-note') });
    var pk = e.target.closest('[data-pick]');
    if (pk) pick(pk.getAttribute('data-pick'));
  });
  // Clic droit : menu de l'élément
  content.addEventListener('contextmenu', function (e) {
    var li = e.target.closest('[data-item]');
    if (!li) return;
    e.preventDefault();
    openMenu(li, null, e.clientX, e.clientY);
  });
  selbar.addEventListener('click', function (e) {
    var b = e.target.closest('[data-bulk]');
    if (!b) return;
    var sel = selected(), act = b.getAttribute('data-bulk');
    if (act === 'clear') clearSelection();
    else if (act === 'move') moveDialog(sel);
    else if (act === 'delete') removeFiles(sel);
    else if (act === 'compress') zipDialog(sel);
  });
  selbar.querySelector('[data-bulk-kind]').addEventListener('change', function (e) {
    var v = e.target.value; if (!v) return;
    var files = selected().filter(function (li) { return li.getAttribute('data-type') === 'file'; }).map(function (li) { return li.getAttribute('data-uuid'); });
    e.target.value = '';
    api('set_kind', { files: files, nature: v === '-' ? '' : v }).then(function (d) {
      if (!d.ok) return alert(d.message);
      announce(d.count + ' fichier(s) classé(s).'); refresh();
    });
  });

  // ---------- Menu d'un élément (bouton « ⋮ » ou clic droit) ----------
  var menu = document.getElementById('box-menu'), menuItem = null;
  function openMenu(li, btn, x, y) {
    menuItem = li;
    var isFile = li.getAttribute('data-type') === 'file';
    menu.querySelector('[data-open-label]').textContent = isFile ? 'Aperçu' : 'Ouvrir le dossier';
    var editLabel = menu.querySelector('[data-edit-label]');
    if (editLabel) editLabel.textContent = isFile ? 'Détails et classement' : 'Renommer';
    menu.querySelectorAll('[data-only="file"]').forEach(function (el) { el.hidden = !isFile; });
    var zipLabel = menu.querySelector('[data-compress-label]');
    if (zipLabel) zipLabel.textContent = isFile ? (li.hasAttribute('data-compressed') ? 'Compresser davantage' : 'Compresser') : 'Compresser le contenu';
    var del = menu.querySelector('[data-act="delete"]');
    if (del) {
      del.hidden = isFile && !li.hasAttribute('data-can-delete');
      del.querySelector('span').textContent = isFile ? 'Supprimer' : 'Supprimer le dossier (vide)';
    }
    var sep = menu.querySelector('.amenu__sep');
    if (sep) sep.hidden = !del || del.hidden;
    menu.hidden = false;
    menu.classList.add('is-open');
    var r = btn ? btn.getBoundingClientRect() : { left: x, right: x, bottom: y, top: y };
    var mw = menu.offsetWidth, mh = menu.offsetHeight;
    var left = Math.min(Math.max(8, (btn ? r.right - mw : r.left)), window.innerWidth - mw - 8);
    var top = r.bottom + 4 + mh > window.innerHeight ? Math.max(8, r.top - mh - 4) : r.bottom + 4;
    menu.style.left = left + 'px'; menu.style.top = top + 'px';
    var first = menu.querySelector('.amenu__item:not([hidden])'); if (first) first.focus({ preventScroll: true });
  }
  function closeMenu() { menu.hidden = true; menu.classList.remove('is-open'); }
  document.addEventListener('pointerdown', function (e) { if (!menu.hidden && !menu.contains(e.target) && !e.target.closest('[data-more]')) closeMenu(); });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !menu.hidden) { closeMenu(); } });
  window.addEventListener('scroll', closeMenu, true);
  window.addEventListener('resize', closeMenu);
  menu.addEventListener('click', function (e) {
    var b = e.target.closest('[data-act]'); if (!b || !menuItem) return;
    var li = menuItem, isFile = li.getAttribute('data-type') === 'file';
    closeMenu();
    switch (b.getAttribute('data-act')) {
      case 'open': if (isFile) view(li); else load('vault/boite.php?f=' + li.getAttribute('data-uuid'), 'push'); break;
      case 'edit': if (isFile) fileDialog(li); else folderDialog({ uuid: li.getAttribute('data-uuid'), name: li.getAttribute('data-name'), note: li.getAttribute('data-note') }); break;
      case 'move': moveDialog(li.classList.contains('is-selected') ? selected() : [li]); break;
      case 'download': download(li.getAttribute('data-uuid')); break;
      case 'compress': zipDialog(li.classList.contains('is-selected') ? selected() : [li]); break;
      case 'delete': if (isFile) removeFiles(li.classList.contains('is-selected') ? selected() : [li]); else deleteFolder(li.getAttribute('data-uuid'), li.getAttribute('data-name')); break;
    }
  });

  function download(uuid) { location.href = API + '?op=download&id=' + encodeURIComponent(uuid); }

  function removeFiles(list) {
    var files = list.filter(function (li) { return li.getAttribute('data-type') === 'file'; });
    if (!files.length) return;
    var msg = files.length === 1
      ? 'Supprimer définitivement « ' + files[0].getAttribute('data-name') + ' » ?'
      : 'Supprimer définitivement ces ' + files.length + ' fichiers ?';
    if (!confirm(msg + '\n\nCette action est irréversible.')) return;
    api('delete', { files: files.map(function (li) { return li.getAttribute('data-uuid'); }) }).then(function (d) {
      if (!d.ok) return alert(d.message);
      announce(d.count + ' fichier(s) supprimé(s).'); refresh();
    });
  }
  function deleteFolder(uuid, name) {
    if (!confirm('Supprimer le dossier « ' + name + ' » ?\n\nSeul un dossier vide peut être supprimé.')) return Promise.resolve(false);
    return api('folder_delete', { id: uuid }).then(function (d) {
      if (!d.ok) { alert(d.message); return false; }
      announce('Dossier supprimé.');
      if (uuid === state.folder) {
        var crumbs = document.querySelectorAll('.box-crumbs a[data-nav]');
        load(crumbs.length ? crumbs[crumbs.length - 1].getAttribute('href') : 'vault/boite.php', 'push');
      } else refresh();
      return true;
    });
  }

  // ---------- Fenêtres ----------
  document.querySelectorAll('dialog').forEach(function (dlg) {
    dlg.addEventListener('click', function (e) { if (!dlg.hasAttribute('data-busy') && (e.target === dlg || e.target.closest('[data-dialog-close]'))) dlg.close(); });
    dlg.addEventListener('cancel', function (e) { if (dlg.hasAttribute('data-busy')) e.preventDefault(); });   // Échap pendant un traitement
  });
  function formError(dlg, msg) { var p = dlg.querySelector('[data-form-error]'); p.textContent = msg || ''; p.hidden = !msg; }

  // Détails d'un fichier
  var fileDlg = document.getElementById('box-file-dialog'), fileForm = fileDlg.querySelector('form'), fileLi = null;
  function fileDialog(li) {
    fileLi = li;
    formError(fileDlg, '');
    fileForm.elements.name.value = li.getAttribute('data-name');
    fileForm.elements.nature.value = li.getAttribute('data-nature');
    fileForm.elements.date_document.value = li.getAttribute('data-date');
    fileForm.elements.tiers.value = li.getAttribute('data-tiers');
    fileForm.elements.note.value = li.getAttribute('data-note');
    fileDlg.querySelector('[data-file-info]').textContent = li.getAttribute('data-info') + ' · ' + li.getAttribute('data-where');
    fileDlg.querySelector('[data-file-meta]').textContent = li.getAttribute('data-added') + ' · fichier d\'origine : ' + li.getAttribute('data-original');
    fileDlg.showModal();
    fileForm.elements.name.focus();
  }
  fileForm.addEventListener('submit', function (e) {
    e.preventDefault();
    var f = fileForm.elements;
    if (!f.name.value.trim()) { formError(fileDlg, 'Donnez un nom au document.'); f.name.focus(); return; }
    api('file_save', { id: fileLi.getAttribute('data-uuid'), name: f.name.value, nature: f.nature.value, date_document: f.date_document.value, tiers: f.tiers.value, note: f.note.value })
      .then(function (d) { if (!d.ok) return formError(fileDlg, d.message); fileDlg.close(); announce('Document enregistré.'); refresh(); });
  });
  fileDlg.querySelector('[data-file-view]').addEventListener('click', function () { fileDlg.close(); view(fileLi); });
  var dlBtn = fileDlg.querySelector('[data-file-download]');
  if (dlBtn) dlBtn.addEventListener('click', function () { download(fileLi.getAttribute('data-uuid')); });

  // Nouveau dossier / renommer
  var folderDlg = document.getElementById('box-folder-dialog'), folderForm = folderDlg.querySelector('form'), folderCtx = null;
  function folderDialog(ctx) {
    folderCtx = ctx || {};
    var edit = !!folderCtx.uuid;
    formError(folderDlg, '');
    folderDlg.querySelector('[data-folder-title]').textContent = edit ? 'Renommer le dossier' : 'Nouveau dossier';
    folderDlg.querySelector('[data-folder-sub]').textContent = edit ? '' : 'Dans « ' + (folderCtx.parentName || state.folderName) + ' »';
    folderDlg.querySelector('[data-folder-submit]').lastChild.textContent = edit ? ' Enregistrer' : ' Créer';
    folderDlg.querySelector('[data-folder-delete]').hidden = !edit;
    folderForm.elements.name.value = edit ? folderCtx.name : '';
    folderForm.elements.note.value = edit ? (folderCtx.note || '') : '';
    folderDlg.showModal();
    folderForm.elements.name.focus(); folderForm.elements.name.select();
  }
  folderForm.addEventListener('submit', function (e) {
    e.preventDefault();
    var name = folderForm.elements.name.value.trim();
    if (!name) { formError(folderDlg, 'Donnez un nom au dossier.'); return; }
    var req = folderCtx.uuid
      ? api('folder_save', { id: folderCtx.uuid, name: name, note: folderForm.elements.note.value })
      : api('mkdir', { parent: folderCtx.parent != null ? folderCtx.parent : state.folder, name: name });
    req.then(function (d) {
      if (!d.ok) return formError(folderDlg, d.message);
      folderDlg.close();
      if (folderCtx.onDone) folderCtx.onDone(d); else { announce(folderCtx.uuid ? 'Dossier renommé.' : 'Dossier « ' + d.folder.nom + ' » créé.'); refresh(); }
    });
  });
  folderDlg.querySelector('[data-folder-delete]').addEventListener('click', function () {
    deleteFolder(folderCtx.uuid, folderCtx.name).then(function (ok) { if (ok) folderDlg.close(); });
  });
  var mkdirBtn = box.querySelector('[data-mkdir]');
  if (mkdirBtn) mkdirBtn.addEventListener('click', function () { folderDialog(null); });

  // Déplacer vers…
  var moveDlg = document.getElementById('box-move-dialog'), moveList = [], moveTo = null, tree = [];
  function moveDialog(list) {
    moveList = list; moveTo = null;
    formError(moveDlg, '');
    moveDlg.querySelector('[data-move-sub]').textContent = list.length === 1 ? '« ' + list[0].getAttribute('data-name') + ' »' : list.length + ' éléments';
    moveDlg.querySelector('[data-move-submit]').disabled = true;
    moveDlg.showModal();
    loadTree();
  }
  function loadTree(selectUuid) {
    var host = moveDlg.querySelector('[data-tree]');
    fetch(API + '?op=folders', { credentials: 'same-origin', headers: { Accept: 'application/json' } }).then(readJson).then(function (d) {
      if (!d.ok) return formError(moveDlg, d.message);
      tree = d.folders;
      var moving = moveList.filter(function (li) { return li.getAttribute('data-type') === 'folder'; }).map(function (li) { return li.getAttribute('data-uuid'); });
      var blocked = {};   // dossiers déplacés et leurs sous-dossiers : destination impossible
      (function mark(list) { list.forEach(function (u) { blocked[u] = 1; mark(tree.filter(function (t) { return t.parent === u; }).map(function (t) { return t.uuid; })); }); })(moving);
      function branch(parent, depth) {
        return tree.filter(function (t) { return t.parent === parent; }).sort(function (a, b) { return a.nom.localeCompare(b.nom, 'fr', { numeric: true }); }).map(function (t) {
          return row(t.uuid, t.nom, depth, blocked[t.uuid]) + branch(t.uuid, depth + 1);
        }).join('');
      }
      function row(uuid, name, depth, off) {
        var here = uuid === state.folder;
        return '<button type="button" role="radio" aria-checked="false" class="box-tree__row" style="--d:' + depth + '" data-to="' + esc(uuid) + '"' + (off ? ' disabled' : '') + '>'
          + <?= json_encode(icon('archive')) ?> + '<span>' + esc(name) + (here ? ' <small>(dossier actuel)</small>' : '') + '</span></button>';
      }
      host.innerHTML = row('', 'Boîte à documents (racine)', 0, false) + branch(null, 1);
      if (selectUuid != null) { var r = host.querySelector('[data-to="' + selectUuid + '"]'); if (r) r.click(); }
    });
  }
  moveDlg.querySelector('[data-tree]').addEventListener('click', function (e) {
    var r = e.target.closest('[data-to]'); if (!r || r.disabled) return;
    moveDlg.querySelectorAll('[data-to]').forEach(function (x) { x.setAttribute('aria-checked', String(x === r)); });
    moveTo = r.getAttribute('data-to');
    moveDlg.querySelector('[data-move-submit]').disabled = false;
  });
  moveDlg.querySelector('[data-move-submit]').addEventListener('click', function () { if (moveTo !== null) doMove(moveList, moveTo).then(function (ok) { if (ok) moveDlg.close(); }); });
  moveDlg.querySelector('[data-move-mkdir]').addEventListener('click', function () {
    var parent = moveTo || '', parentName = parent ? (tree.filter(function (t) { return t.uuid === parent; })[0] || {}).nom : 'Boîte à documents';
    folderDialog({ parent: parent, parentName: parentName, onDone: function (d) { loadTree(d.folder.uuid); } });
  });
  function doMove(list, to) {
    var files = [], folders = [];
    list.forEach(function (li) { (li.getAttribute('data-type') === 'file' ? files : folders).push(li.getAttribute('data-uuid')); });
    return api('move', { files: files, folders: folders, to: to }).then(function (d) {
      if (!d.ok) { if (moveDlg.open) formError(moveDlg, d.message); else alert(d.message); return false; }
      var n = d.files + d.folders;
      announce(n ? n + ' élément(s) déplacé(s).' : 'Déjà à cet endroit.');
      refresh();
      return true;
    });
  }

  // Glisser un élément sur un dossier (ou sur le fil d'Ariane) : déplacement
  var dragging = null;
  content.addEventListener('dragstart', function (e) {
    var li = e.target.closest && e.target.closest('[data-item]'); if (!li) return;
    dragging = li.classList.contains('is-selected') ? selected() : [li];
    e.dataTransfer.effectAllowed = 'move';
    e.dataTransfer.setData('text/x-gtc-box', '1');
    dragging.forEach(function (x) { x.classList.add('is-dragging'); });
  });
  content.addEventListener('dragend', function () { if (dragging) dragging.forEach(function (x) { x.classList.remove('is-dragging'); }); dragging = null; clearDropMarks(); });
  function internalTarget(e) {
    var t = e.target.closest && (e.target.closest('.box-item--folder') || e.target.closest('[data-drop-folder]'));
    if (!t || !dragging) return null;
    var uuid = t.hasAttribute('data-drop-folder') ? t.getAttribute('data-drop-folder') : t.getAttribute('data-uuid');
    return dragging.some(function (li) { return li.getAttribute('data-uuid') === uuid; }) ? null : { el: t, uuid: uuid };
  }
  function clearDropMarks() { content.querySelectorAll('.is-drop').forEach(function (x) { x.classList.remove('is-drop'); }); }

  // ---------- Dépôt de fichiers ----------
  var pickFiles = document.getElementById('box-pick-files'), pickDir = document.getElementById('box-pick-dir');
  function pick(kind) { (kind === 'dir' ? pickDir : pickFiles).click(); }
  var addMenu = document.querySelector('.box-add');
  if (addMenu) addMenu.querySelectorAll('[data-pick]').forEach(function (b) {
    b.addEventListener('click', function () { addMenu.open = false; pick(b.getAttribute('data-pick')); });
  });
  pickFiles.addEventListener('change', function () {
    enqueue(Array.prototype.map.call(pickFiles.files, function (f) { return { file: f, dirs: [] }; }), state.folder, state.folderName);
    pickFiles.value = '';
  });
  pickDir.addEventListener('change', function () {
    enqueue(Array.prototype.map.call(pickDir.files, function (f) {
      var parts = (f.webkitRelativePath || f.name).split('/'); parts.pop();
      return { file: f, dirs: parts };
    }), state.folder, state.folderName);
    pickDir.value = '';
  });

  // Glisser-déposer depuis l'ordinateur (fichiers ou dossiers entiers), n'importe où sur la page
  var zone = box.querySelector('[data-dropzone]'), dragDepth = 0;
  function isExternal(e) { return CAN_EDIT && e.dataTransfer && Array.prototype.indexOf.call(e.dataTransfer.types || [], 'Files') !== -1 && !dragging; }
  document.addEventListener('dragenter', function (e) {
    if (dragging) return;
    if (!isExternal(e) || document.querySelector('dialog[open]')) return;
    dragDepth++;
    zone.querySelector('[data-drop-target]').textContent = state.folderName;
    zone.hidden = false;
  });
  document.addEventListener('dragleave', function (e) { if (isExternal(e) && --dragDepth <= 0) { dragDepth = 0; zone.hidden = true; } });
  document.addEventListener('dragover', function (e) {
    if (dragging) {
      var t = internalTarget(e);
      clearDropMarks();
      if (t) { e.preventDefault(); e.dataTransfer.dropEffect = 'move'; t.el.classList.add('is-drop'); }
      return;
    }
    if (isExternal(e)) { e.preventDefault(); e.dataTransfer.dropEffect = 'copy'; }
  });
  if (!CAN_EDIT) {
    document.addEventListener('dragover', function (e) { if (e.dataTransfer && Array.prototype.indexOf.call(e.dataTransfer.types || [], 'Files') !== -1) { e.preventDefault(); e.dataTransfer.dropEffect = 'none'; } });
    document.addEventListener('drop', function (e) { if (e.dataTransfer && e.dataTransfer.files && e.dataTransfer.files.length) e.preventDefault(); });
  }
  document.addEventListener('drop', function (e) {
    if (dragging) {
      var t = internalTarget(e); clearDropMarks();
      if (t) { e.preventDefault(); doMove(dragging, t.uuid); }
      return;
    }
    if (!isExternal(e)) return;
    e.preventDefault(); dragDepth = 0; zone.hidden = true;
    var entries = Array.prototype.map.call(e.dataTransfer.items || [], function (it) { return it.webkitGetAsEntry ? it.webkitGetAsEntry() : null; }).filter(Boolean);
    var folder = state.folder, folderName = state.folderName;
    if (!entries.length) {
      enqueue(Array.prototype.map.call(e.dataTransfer.files, function (f) { return { file: f, dirs: [] }; }), folder, folderName);
      return;
    }
    walk(entries).then(function (list) { enqueue(list, folder, folderName); });
  });
  /** Parcourt les fichiers et dossiers déposés : [{ file, dirs: ['Factures 2023', 'Mai'] }]. */
  function walk(entries) {
    var out = [];
    function visit(entry, dirs) {
      if (entry.isFile) return new Promise(function (res) { entry.file(function (f) { out.push({ file: f, dirs: dirs }); res(); }, function () { res(); }); });
      if (!entry.isDirectory) return Promise.resolve();
      var reader = entry.createReader(), sub = dirs.concat(entry.name);
      return new Promise(function (res) {
        var all = [];
        (function next() {   // readEntries renvoie les éléments par paquets de 100
          reader.readEntries(function (batch) {
            if (!batch.length) { Promise.all(all.map(function (x) { return visit(x, sub); })).then(res); return; }
            all = all.concat(Array.prototype.slice.call(batch)); next();
          }, function () { res(); });
        })();
      });
    }
    return Promise.all(entries.map(function (en) { return visit(en, []); })).then(function () { return out; });
  }

  // ---------- File d'envoi ----------
  var tray = document.querySelector('[data-tray]'), trayList = tray.querySelector('[data-tray-list]');
  var queue = [], running = 0, batch = null, dirCache = {};
  var OK_TYPES = /\.(pdf|jpe?g|png)$/i;
  var UNSAFE = /[^\p{L}\p{N} ._()\-]/gu;   // caractères refusés par le pare-feu de l'hébergeur dans un nom de fichier

  function enqueue(list, folder, folderName) {
    list = list.filter(function (x) { return !/^\./.test(x.file.name) && !/^(thumbs\.db|desktop\.ini)$/i.test(x.file.name); });   // fichiers système
    if (!list.length) return;
    if (!batch || batch.done) {
      batch = { total: 0, ok: 0, dup: 0, err: 0, big: 0, bytes: 0, saved: 0, folder: folder, folderName: folderName, done: false };
      trayList.innerHTML = '';
    }
    var zipAt = zipLevel();   // option choisie au moment du dépôt (un changement ensuite ne touche pas ce lot)
    tray.hidden = false; tray.classList.remove('is-collapsed');
    list.forEach(function (x) {
      var row = document.createElement('li');
      row.className = 'box-tray__item';
      row.innerHTML = '<span class="box-tray__name"></span><span class="box-tray__state">En attente</span><span class="box-tray__progress"><span></span></span>';
      row.querySelector('.box-tray__name').textContent = (x.dirs.length ? x.dirs.join(' › ') + ' › ' : '') + x.file.name;
      trayList.appendChild(row);
      var job = { file: x.file, dirs: x.dirs, folder: folder, row: row, force: false, zip: zipAt, prepared: null };
      batch.total++;
      if (!OK_TYPES.test(x.file.name)) { finish(job, 'err', 'Format refusé (PDF, JPG ou PNG)'); return; }
      // Trop lourd : refusé, sauf si la compression peut le ramener sous la limite (vérifié après compression)
      if (x.file.size > (zipAt ? UPLOAD_CAP : MAX)) {
        // Compression désactivée : on propose de compresser d'abord plutôt que de refuser
        if (!zipAt && window.BoxCompress && x.file.size <= UPLOAD_CAP) {
          finish(job, 'big', 'Trop lourd (' + size(x.file.size) + ', ' + size(MAX) + ' au maximum) : une fois compressé, il peut passer.');
          return;
        }
        finish(job, 'err', 'Trop lourd (' + size(x.file.size) + ', ' + size(MAX) + ' au maximum)'); return;
      }
      if (!x.file.size) { finish(job, 'err', 'Fichier vide'); return; }
      queue.push(job);
    });
    trayStatus(); pump();
  }
  function pump() {
    while (running < 3 && queue.length) { running++; run(queue.shift()); }
    if (!running && !queue.length && batch && !batch.done) done();
  }
  /** Dossier de destination d'un fichier déposé avec son arborescence (créé ou repris, une seule fois par chemin). */
  function ensureDir(base, dirs) {
    if (!dirs.length) return Promise.resolve(base);
    var key = base + '/' + dirs.join('/');
    if (dirCache[key]) return dirCache[key];
    var parentKey = dirs.slice(0, -1);
    dirCache[key] = ensureDir(base, parentKey).then(function (parent) {
      return api('mkdir', { parent: parent, name: dirs[dirs.length - 1], reuse: '1' }).then(function (d) {
        if (!d.ok) { delete dirCache[key]; throw new Error(d.message); }
        return d.folder.uuid;
      });
    });
    return dirCache[key];
  }
  /** Fichier à envoyer : compressé dans le navigateur si l'option était active (une seule fois, gardé pour « Réessayer »). */
  function prepare(job) {
    if (job.prepared) return Promise.resolve(job.prepared);
    if (!job.zip || !window.BoxCompress) return Promise.resolve(job.prepared = { file: job.file });
    setState(job, 'Compression…', 'live');
    return BoxCompress.compress(job.file, job.zip).then(function (r) {
      if (r.skipped) return (job.prepared = { file: job.file, note: BoxCompress.REASONS[r.reason] });
      return BoxCompress.sha256(job.file).then(function (sha) {
        return (job.prepared = { file: r.file, before: r.before, after: r.after, sha: sha });
      });
    });
  }
  function run(job, retried) {
    var prep = null;
    ensureDir(job.folder, job.dirs).then(function (folder) {
      return prepare(job).then(function (p) { prep = p; return folder; });
    }).then(function (folder) {
      if (prep.file.size > MAX) {
        var tooBig;
        if (prep.before && job.zip !== 'strong') {
          // Encore trop lourd en qualité équilibrée : on propose la compression maximale
          tooBig = new Error('Encore trop lourd une fois compressé (' + size(prep.file.size) + ', ' + size(MAX) + ' au maximum) : essayez la compression maximale.');
          tooBig.big = 'strong';
        } else if (prep.before) {
          tooBig = new Error('Encore trop lourd une fois compressé au maximum (' + size(prep.file.size) + ', ' + size(MAX) + ' au maximum) : découpez le document en plusieurs fichiers.');
        } else {
          tooBig = new Error('Trop lourd (' + size(prep.file.size) + ', ' + size(MAX) + ' au maximum)' + (prep.note ? ' et impossible à alléger (' + prep.note.replace(/, gardé tel quel$/, '') + ')' : '')
            + ' : découpez le document en plusieurs fichiers.');
        }
        throw tooBig;
      }
      setState(job, 'Envoi…', 'live');
      return new Promise(function (resolve) {
        var fd = new FormData();
        fd.append('csrf_token', CSRF); fd.append('op', 'upload'); fd.append('folder', folder);
        if (job.force) fd.append('force', '1');
        var safe = prep.file.name.replace(UNSAFE, '_');
        fd.append('display', job.file.name.replace(/[;=]+/g, ' '));   // nom affiché : apostrophes gardées (champ texte accepté par le pare-feu)
        if (prep.before) {
          fd.append('compressed', '1'); fd.append('original_size', String(prep.before));
          if (prep.sha) fd.append('original_sha256', prep.sha);
        }
        fd.append('file', prep.file, safe);
        var xhr = new XMLHttpRequest();
        xhr.open('POST', API);
        xhr.setRequestHeader('Accept', 'application/json');
        xhr.upload.onprogress = function (e) { if (e.lengthComputable) job.row.querySelector('.box-tray__progress span').style.width = Math.round(e.loaded / e.total * 100) + '%'; };
        xhr.onload = function () {
          var d; try { d = JSON.parse(xhr.responseText); } catch (err) { d = { ok: false, message: xhr.status === 403 ? 'Refusé par le serveur (403)' : 'Erreur du serveur (' + xhr.status + ')' }; }
          if (xhr.status === 401) { d = { ok: false, message: 'Session expirée : reconnectez-vous' }; }
          if (!retried && refreshToken(d)) { resolve(true); return; }   // nouveau jeton : même fichier renvoyé
          if (d.ok) {
            batch.bytes += prep.file.size;
            if (prep.before) {
              batch.saved += prep.before - prep.after;
              finish(job, 'ok', 'Rangé · ' + size(prep.before) + ' → ' + size(prep.after) + ' (−' + Math.round((1 - prep.after / prep.before) * 100) + ' %)');
            } else finish(job, 'ok', prep.note ? 'Rangé · ' + prep.note : 'Rangé');
          }
          else if (d.duplicate) finish(job, 'dup', d.message);
          else finish(job, 'err', d.message || 'Échec');
          resolve();
        };
        xhr.onerror = function () { finish(job, 'err', 'Connexion interrompue'); resolve(); };
        xhr.send(fd);
      });
    }).then(function (again) {
      if (again) { run(job, true); return; }   // la place dans la file reste prise par ce fichier
      running--; trayStatus(); pump();
    }, function (e) {
      if (e.big) { job.offer = e.big; finish(job, 'big', e.message); } else finish(job, 'err', e.message || 'Échec de l\'envoi');
      running--; trayStatus(); pump();
    });
  }
  function setState(job, text, tone) {
    var s = job.row.querySelector('.box-tray__state');
    s.textContent = text; job.row.setAttribute('data-tone', tone);
  }
  function finish(job, result, text) {
    batch[result]++;
    setState(job, text, result);
    job.row.querySelector('.box-tray__progress span').style.width = '100%';
    if (result === 'big') {
      // Document trop lourd : compression proposée (ligne du fichier + bouton groupé en haut du panneau)
      var go = document.createElement('button');
      go.type = 'button'; go.className = 'btn btn--primary btn--sm box-tray__zip'; go.setAttribute('data-zip-job', '');
      go.innerHTML = <?= json_encode(vault_icon('compress')) ?> + '<span></span>';
      go.querySelector('span').textContent = job.offer === 'strong' ? 'Compresser au maximum' : 'Compresser et envoyer';
      go.addEventListener('click', function () { compressBig([job]); });
      job.zipBtn = go;
      job.row.appendChild(go);
      (batch.bigJobs = batch.bigJobs || []).push(job);
      return;
    }
    if (result === 'dup' || result === 'err') {
      var again = document.createElement('button');
      again.type = 'button'; again.className = 'vault-link-btn';
      again.textContent = result === 'dup' ? 'Ajouter quand même' : 'Réessayer';
      var sent = job.prepared ? job.prepared.file.size : (job.zip ? 0 : job.file.size);   // taille réellement envoyée (après compression)
      if (result === 'err' && (!OK_TYPES.test(job.file.name) || sent > MAX || job.file.size > UPLOAD_CAP || !job.file.size)) again = null;
      if (again) {
        again.addEventListener('click', function () {
          again.remove(); batch[result]--;
          job.force = result === 'dup';
          if (batch.done) { batch.done = false; }
          queue.push(job); trayStatus(); pump();
        });
        job.row.appendChild(again);
      }
    }
  }
  /** Compression acceptée pour des fichiers trop lourds : ils repartent dans la file, compressés. */
  function compressBig(jobs) {
    jobs.filter(function (j) { return j.zipBtn; }).forEach(function (j) {
      j.zipBtn.remove(); j.zipBtn = null; batch.big--;
      j.zip = j.offer === 'strong' ? 'strong' : zipLvl; j.offer = null; j.prepared = null;
      batch.bigJobs = batch.bigJobs.filter(function (x) { return x !== j; });
      queue.push(j);
    });
    batch.done = false;
    trayStatus(); pump();
  }
  tray.querySelector('[data-tray-offer-go]').addEventListener('click', function () { if (batch && batch.bigJobs) compressBig(batch.bigJobs.slice()); });
  function trayStatus() {
    var b = batch, handled = b.ok + b.dup + b.err + b.big;
    var busy = handled < b.total;
    tray.querySelector('[data-tray-title]').textContent = busy ? 'Dépôt en cours… ' + handled + ' / ' + b.total : 'Dépôt terminé';
    // Bandeau : fichiers trop lourds qu'une compression peut faire passer
    var offer = tray.querySelector('[data-tray-offer]');
    offer.hidden = !b.big;
    if (b.big) {
      offer.querySelector('[data-tray-offer-text]').textContent = b.big === 1
        ? '1 document est trop lourd pour être rangé tel quel. Le compresser d\'abord ?'
        : b.big + ' documents sont trop lourds pour être rangés tels quels. Les compresser d\'abord ?';
      offer.querySelector('[data-tray-offer-go] span').textContent = b.big === 1 ? 'Compresser et envoyer' : 'Tout compresser et envoyer (' + b.big + ')';
    }
    tray.querySelector('[data-tray-sub]').textContent = [b.ok ? b.ok + ' rangé' + (b.ok > 1 ? 's' : '') : '', b.dup ? b.dup + ' déjà dans la boîte' : '', b.err ? b.err + ' en erreur' : '',
      b.big ? b.big + ' à compresser' : '', b.saved ? size(b.saved) + ' gagnés' : '']
      .filter(Boolean).join(' · ') + ' — dans « ' + b.folderName + ' »';
    tray.querySelector('[data-tray-bar]').style.width = (b.total ? Math.round(handled / b.total * 100) : 0) + '%';
    tray.querySelector('[data-tray-close]').hidden = busy;
    tray.classList.toggle('is-busy', busy);
  }
  var reported = 0;
  function done() {
    batch.done = true;
    trayStatus();
    var fresh = batch.ok - reported;
    if (fresh > 0) {
      api('upload_done', { folder: batch.folder, count: fresh, bytes: batch.bytes });
      reported = batch.ok;
    }
    if (batch.ok) announce(batch.ok + ' document(s) rangé(s) dans « ' + batch.folderName + ' ».');
    refresh();
  }
  tray.querySelector('[data-tray-close]').addEventListener('click', function () { tray.hidden = true; batch = null; reported = 0; dirCache = {}; });
  tray.querySelector('[data-tray-toggle]').addEventListener('click', function () {
    var c = tray.classList.toggle('is-collapsed');
    this.setAttribute('aria-expanded', String(!c)); this.setAttribute('aria-label', c ? 'Afficher le détail' : 'Réduire');
  });
  window.addEventListener('beforeunload', function (e) { if (running || queue.length) { e.preventDefault(); e.returnValue = ''; } });

  // ---------- Option de dépôt : compression avant l'envoi (mémorisée sur ce poste) ----------
  var zipOn = false, zipLvl = 'balanced';
  try { zipOn = localStorage.getItem('gtc-box-zip') === '1'; zipLvl = localStorage.getItem('gtc-box-zip-level') === 'strong' ? 'strong' : 'balanced'; } catch (e) { /* stockage indisponible */ }
  /** Niveau à appliquer au prochain dépôt ('' : sans compression). */
  function zipLevel() { return zipOn && window.BoxCompress ? zipLvl : ''; }
  var zipOpt = document.querySelector('[data-zipopt]'), zipFlag = document.querySelector('[data-zip-flag]');
  function syncZip() {
    if (!zipOpt) return;
    zipOpt.querySelector('[data-zip-on]').checked = zipOn;
    zipOpt.classList.toggle('is-on', zipOn);
    zipOpt.querySelectorAll('[data-zip-level]').forEach(function (b) {
      b.setAttribute('aria-checked', String(b.getAttribute('data-zip-level') === zipLvl));
      b.disabled = !zipOn;
    });
    var label = 'Compression ' + (zipLvl === 'strong' ? 'maximale' : 'équilibrée');
    zipFlag.hidden = !zipLevel();
    zipFlag.querySelector('[data-zip-flag-text]').textContent = label;
    var dz = document.querySelector('[data-drop-zip]');
    dz.hidden = !zipLevel(); dz.querySelector('span').textContent = label + ' avant l\'envoi';
  }
  function saveZip() {
    try { localStorage.setItem('gtc-box-zip', zipOn ? '1' : '0'); localStorage.setItem('gtc-box-zip-level', zipLvl); } catch (e) { /* stockage indisponible */ }
    syncZip();
  }
  if (zipOpt) {
    if (!window.BoxCompress) zipOpt.hidden = true;   // script de compression indisponible : option masquée
    zipOpt.querySelector('[data-zip-on]').addEventListener('change', function (e) { zipOn = e.target.checked; saveZip(); announce(zipOn ? 'Compression activée pour les prochains dépôts.' : 'Compression désactivée.'); });
    zipOpt.querySelectorAll('[data-zip-level]').forEach(function (b) {
      b.addEventListener('click', function () { zipLvl = b.getAttribute('data-zip-level'); saveZip(); });
    });
    zipFlag.addEventListener('click', function () { if (addMenu) { addMenu.open = true; zipOpt.querySelector('[data-zip-on]').focus(); } });
    syncZip();
  }

  // ---------- Compresser des documents déjà rangés (la version allégée remplace l'original) ----------
  var zipDlg = document.getElementById('box-zip-dialog');
  var ZIP_EXT = { 'application/pdf': '.pdf', 'image/jpeg': '.jpg', 'image/png': '.png' };
  var ZIP_KEPT = { text: 'PDF avec texte : gardé tel quel', gain: 'Déjà léger : gardé tel quel', pages: 'Trop de pages : gardé tel quel', type: 'Format non compressible', error: 'Illisible ici : gardé tel quel' };
  var zipJob = null;
  function zipDialog(list) {
    if (!zipDlg || !window.BoxCompress) return;
    var files = [], seen = {};
    function add(f) { if (!seen[f.uuid]) { seen[f.uuid] = 1; files.push(f); } }
    list.filter(function (li) { return li.getAttribute('data-type') === 'file'; }).forEach(function (li) {
      add({ uuid: li.getAttribute('data-uuid'), nom: li.getAttribute('data-name'), size: +li.getAttribute('data-size') || 0 });
    });
    var folders = list.filter(function (li) { return li.getAttribute('data-type') === 'folder'; });
    zipJob = { files: [], running: false, cancel: false, done: 0, kept: 0, failed: 0, saved: 0, changed: false };
    formError(zipDlg, '');
    zipDlg.querySelector('[data-zip-setup]').hidden = false;
    zipDlg.querySelector('[data-zip-run]').hidden = true;
    zipDlg.querySelector('[data-zip-total]').textContent = '';
    var start = zipDlg.querySelector('[data-zip-start]'), cancel = zipDlg.querySelector('[data-zip-cancel]');
    start.hidden = false; start.disabled = true; cancel.textContent = 'Annuler';
    var sub = zipDlg.querySelector('[data-zip-sub]');
    sub.textContent = folders.length ? 'Recherche des fichiers…' : '';
    zipDlg.showModal();
    Promise.all(folders.map(function (li) {
      return fetch(API + '?op=compress_list&folder=' + encodeURIComponent(li.getAttribute('data-uuid')), { credentials: 'same-origin', headers: { Accept: 'application/json' } })
        .then(readJson).then(function (d) {
          if (!d.ok) throw new Error(d.message);
          d.files.forEach(function (f) { add({ uuid: f.uuid, nom: f.nom, size: f.size }); });
        });
    })).then(function () {
      zipJob.files = files;
      var total = files.reduce(function (s, f) { return s + f.size; }, 0);
      if (!files.length) { sub.textContent = 'Aucun fichier'; formError(zipDlg, 'Il n\'y a aucun fichier à compresser dans cette sélection.'); return; }
      sub.textContent = files.length === 1 ? '« ' + files[0].nom + ' » · ' + size(total) : files.length + ' fichiers · ' + size(total) + ' au total';
      start.disabled = false; start.focus();
    }, function (e) { formError(zipDlg, e.message || 'La liste des fichiers n\'a pas pu être chargée.'); });
  }
  if (zipDlg) {
    var zipStart = zipDlg.querySelector('[data-zip-start]'), zipCancel = zipDlg.querySelector('[data-zip-cancel]');
    function zipRow(f) {
      var li = document.createElement('li');
      li.innerHTML = '<span class="box-zipdlg__name"></span><span class="box-zipdlg__state">En attente</span>';
      li.querySelector('.box-zipdlg__name').textContent = f.nom;
      return li;
    }
    function zipState(f, text, tone) { var s = f.row.querySelector('.box-zipdlg__state'); s.textContent = text; f.row.setAttribute('data-tone', tone); }
    function zipProgress() {
      var j = zipJob, handled = j.done + j.kept + j.failed, n = j.files.length;
      zipDlg.querySelector('[data-zip-bar]').style.width = (n ? Math.round(handled / n * 100) : 0) + '%';
      zipDlg.querySelector('[data-zip-status]').textContent = (j.running ? 'Compression… ' + handled + ' / ' + n : (j.cancel ? 'Arrêtée' : 'Terminée'))
        + (j.saved ? ' · ' + size(j.saved) + ' gagnés' : '');
      zipDlg.querySelector('[data-zip-total]').textContent = [j.done ? j.done + ' compressé' + (j.done > 1 ? 's' : '') : '', j.kept ? j.kept + ' gardé' + (j.kept > 1 ? 's' : '') + ' tel' + (j.kept > 1 ? 's' : '') + ' quel' + (j.kept > 1 ? 's' : '') : '',
        j.failed ? j.failed + ' en erreur' : ''].filter(Boolean).join(' · ');
    }
    /** Un fichier : lecture de l'original, compression ici, remplacement sur le serveur s'il y a un gain. */
    function zipOne(f, level) {
      zipState(f, 'Lecture…', 'live');
      return fetch(API + '?op=source&id=' + encodeURIComponent(f.uuid), { credentials: 'same-origin', cache: 'no-store' })
        .then(function (r) {
          if (r.status === 401) { location.href = 'login.php?next=' + encodeURIComponent('vault/boite.php'); throw new Error('401'); }
          if (!r.ok) return r.text().then(function (t) { throw new Error(t && t.length < 200 ? t : 'Lecture impossible (' + r.status + ')'); });
          return r.blob();
        })
        .then(function (blob) {
          var mime = (blob.type || '').split(';')[0];
          var source = new File([blob], 'document' + (ZIP_EXT[mime] || ''), { type: mime });
          zipState(f, 'Compression…', 'live');
          return Promise.all([BoxCompress.sha256(source), BoxCompress.compress(source, level)]).then(function (res) {
            var sha = res[0], r = res[1];
            if (r.skipped) { zipJob.kept++; zipState(f, ZIP_KEPT[r.reason] || 'Gardé tel quel', 'dup'); return; }
            if (!sha) throw new Error('Connexion non sécurisée : compression impossible (HTTPS requis).');
            zipState(f, 'Enregistrement…', 'live');
            return api('replace', { id: f.uuid, expected_sha256: sha, file: r.file }).then(function (d) {
              if (!d.ok) throw new Error(d.message || 'Échec');
              zipJob.done++; zipJob.saved += d.before - d.after; zipJob.changed = true;
              zipState(f, size(d.before) + ' → ' + size(d.after) + ' (−' + Math.round((1 - d.after / d.before) * 100) + ' %)', 'ok');
            });
          });
        })
        .catch(function (e) { if (e.message === '401') throw e; zipJob.failed++; zipState(f, e.message || 'Échec', 'err'); });
    }
    zipStart.addEventListener('click', function () {
      var j = zipJob; if (!j || !j.files.length || j.running) return;
      var level = (zipDlg.querySelector('input[name="zip-level"]:checked') || {}).value || 'balanced';
      j.running = true; j.cancel = false;
      zipDlg.setAttribute('data-busy', '');
      zipDlg.querySelector('[data-zip-setup]').hidden = true;
      zipDlg.querySelector('[data-zip-run]').hidden = false;
      zipStart.hidden = true; zipCancel.textContent = 'Arrêter';
      var list = zipDlg.querySelector('[data-zip-list]'); list.innerHTML = '';
      j.files.forEach(function (f) { f.row = zipRow(f); list.appendChild(f.row); });
      zipProgress();
      var i = 0;
      (function next() {
        if (j.cancel || i >= j.files.length) return finishZip();
        var f = j.files[i++];
        f.row.scrollIntoView({ block: 'nearest' });
        zipOne(f, level).then(function () { zipProgress(); next(); }, function () { /* 401 : redirection en cours */ });
      })();
    });
    function finishZip() {
      var j = zipJob;
      j.running = false;
      zipDlg.removeAttribute('data-busy');
      zipCancel.disabled = false; zipCancel.textContent = 'Fermer';
      zipProgress();
      if (j.done) api('compress_done', { count: j.done, saved: j.saved });
      announce(j.done ? j.done + ' document(s) compressé(s), ' + size(j.saved) + ' gagnés.' : 'Aucun document n\'a été compressé.');
    }
    zipCancel.addEventListener('click', function () {
      if (zipJob && zipJob.running) { zipJob.cancel = true; zipCancel.disabled = true; zipCancel.textContent = 'Arrêt après ce fichier…'; return; }
      zipCancel.disabled = false;
      zipDlg.close();
    });
    zipDlg.querySelector('[data-zip-dismiss]').addEventListener('click', function () { if (!zipJob || !zipJob.running) zipDlg.close(); });
    zipDlg.addEventListener('close', function () { zipCancel.disabled = false; if (zipJob && zipJob.changed) refresh(); });
  }
  window.addEventListener('beforeunload', function (e) { if (zipJob && zipJob.running) { e.preventDefault(); e.returnValue = ''; } });

  // ---------- Dossiers « sur documents » rangés dans la boîte ----------
  var impDlg = document.getElementById('box-import-dialog');
  if (impDlg) {
    var impItems = impDlg.querySelectorAll('[data-import-item]'), impBtn = impDlg.querySelector('[data-import-submit]');
    function impSync() {
      var n = impDlg.querySelectorAll('[data-import-item]:checked').length;
      impBtn.disabled = !n;
      impBtn.lastChild.textContent = n ? ' Ranger ' + n + ' dossier' + (n > 1 ? 's' : '') : ' Ranger dans la boîte';
    }
    document.querySelector('[data-import-open]').addEventListener('click', function () {
      formError(impDlg, '');
      impDlg.querySelector('[data-import-dest]').textContent = 'Destination : « ' + state.folderName + ' »';
      impDlg.showModal();
    });
    impDlg.querySelector('[data-import-all]').addEventListener('change', function (e) { impItems.forEach(function (c) { c.checked = e.target.checked; }); impSync(); });
    impItems.forEach(function (c) { c.addEventListener('change', impSync); });
    impBtn.addEventListener('click', function () {
      var list = Array.prototype.filter.call(impItems, function (c) { return c.checked; }).map(function (c) { return c.value; });
      if (!confirm('Ranger ' + list.length + ' dossier(s) dans la boîte ?\n\nLeurs fiches seront retirées du répertoire KYC (documents et informations conservés dans la boîte).')) return;
      impBtn.disabled = true;
      api('import', { clients: list, to: state.folder }).then(function (d) {
        if (!d.ok && !(d.done || []).length) { impBtn.disabled = false; return formError(impDlg, d.message || 'Échec.'); }
        if ((d.skipped || []).length) alert('Non rangés :\n' + d.skipped.join('\n'));
        location.reload();   // bandeau et liste des dossiers à ranger mis à jour
      });
    });
  }

  // ---------- Lecteur sécurisé (aperçu filigrané) ----------
  var dialog = document.getElementById('viewer'), stage = document.getElementById('viewer-stage'), vContent = document.getElementById('viewer-content');
  var loading = document.getElementById('viewer-loading'), errorBox = document.getElementById('viewer-error');
  var session = 0, pdfDoc = null, opener = null;
  if (window.pdfjsLib) pdfjsLib.GlobalWorkerOptions.workerSrc = 'vault/assets/pdfjs/pdf.worker.min.js';

  function watermarkText() {
    var now = new Intl.DateTimeFormat('fr-FR', { timeZone: 'Africa/Douala', day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit' }).format(new Date()).replace(',', '');
    return 'GTC - USAGE INTERNE - ' + AGENT + ' - ' + now;
  }
  function paintWatermark(canvas, pageInfo) {
    var ctx = canvas.getContext('2d'), W = canvas.width, H = canvas.height, text = watermarkText();
    var sz = Math.max(14, Math.round(Math.min(W, H) / 30));
    ctx.save();
    ctx.font = '700 ' + sz + 'px Arial, sans-serif';
    var step = ctx.measureText(text).width + sz * 4;
    ctx.translate(W / 2, H / 2); ctx.rotate(-Math.PI / 6); ctx.translate(-W / 2, -H / 2);
    for (var y = -H, row = 0; y < H * 2; y += sz * 7, row++) {
      for (var x = -W + (row % 2) * step / 2; x < W * 2; x += step) {
        ctx.fillStyle = 'rgba(255,255,255,.25)'; ctx.fillText(text, x + 1, y + 1);
        ctx.fillStyle = 'rgba(15,23,42,.32)'; ctx.fillText(text, x, y);
      }
    }
    ctx.restore();
    var fs = Math.max(11, Math.round(sz * 0.7)), band = Math.round(fs * 2.6);
    ctx.fillStyle = 'rgba(15,23,42,.78)'; ctx.fillRect(0, H - band, W, band);
    ctx.fillStyle = '#fff'; ctx.font = '700 ' + fs + 'px Arial, sans-serif';
    ctx.fillText(text + '  ·  Boîte à documents · ' + pageInfo + ' · consultation enregistrée', Math.round(fs * 0.9), H - Math.round(band * 0.32));
  }
  function fail(message) { loading.hidden = true; errorBox.hidden = false; errorBox.querySelector('[data-text]').textContent = message; }
  function reset() { session++; if (pdfDoc) { pdfDoc.destroy(); pdfDoc = null; } vContent.innerHTML = ''; errorBox.hidden = true; loading.hidden = false; }
  function showImage(src, label) {
    var img = new Image();
    img.alt = label + ' (aperçu filigrané)'; img.draggable = false;
    img.onload = function () { loading.hidden = true; };
    img.onerror = function () { fail('L\'aperçu n\'a pas pu être chargé.'); };
    img.src = src; vContent.appendChild(img);
  }
  function showPdf(src) {
    var mine = session;
    if (!window.pdfjsLib) { fail('Le lecteur PDF n\'a pas pu être chargé.'); return; }
    fetch(src, { credentials: 'same-origin', cache: 'no-store', headers: { 'X-GTC-Viewer': '1' } })
      .then(function (r) { if (!r.ok) throw new Error('http'); return r.arrayBuffer(); })
      .then(function (data) { return pdfjsLib.getDocument({ data: new Uint8Array(data), isEvalSupported: false, enableXfa: false, disableAutoFetch: true }).promise; })
      .then(function (pdf) {
        if (mine !== session) { pdf.destroy(); return; }
        pdfDoc = pdf;
        var total = Math.min(pdf.numPages, 30), chain = Promise.resolve(), width = Math.min(stage.clientWidth - 40, 1000);
        for (var n = 1; n <= total; n++) {
          (function (n) {
            chain = chain.then(function () {
              if (mine !== session) return;
              return pdf.getPage(n).then(function (page) {
                var base = page.getViewport({ scale: 1 }), dpr = Math.min(window.devicePixelRatio || 1, 2);
                var vp = page.getViewport({ scale: (width / base.width) * dpr });
                var canvas = document.createElement('canvas');
                canvas.width = Math.floor(vp.width); canvas.height = Math.floor(vp.height);
                canvas.style.width = Math.floor(vp.width / dpr) + 'px';
                canvas.setAttribute('role', 'img'); canvas.setAttribute('aria-label', 'Page ' + n + ' sur ' + pdf.numPages + ' (aperçu filigrané)');
                return page.render({ canvasContext: canvas.getContext('2d'), viewport: vp }).promise.then(function () {
                  if (mine !== session) return;
                  paintWatermark(canvas, 'page ' + n + '/' + pdf.numPages);
                  vContent.appendChild(canvas); loading.hidden = true;
                });
              });
            });
          })(n);
        }
        return chain.then(function () {
          if (pdf.numPages > total && mine === session) { var p = document.createElement('p'); p.textContent = total + ' premières pages affichées sur ' + pdf.numPages + '.'; vContent.appendChild(p); }
        });
      })
      .catch(function () { if (mine === session) fail('Le document n\'a pas pu être affiché.'); });
  }
  function view(li) {
    reset(); opener = li.querySelector('[data-open]');
    document.getElementById('viewer-title').textContent = li.getAttribute('data-name');
    document.getElementById('viewer-meta').textContent = [li.getAttribute('data-nature') ? KINDS[li.getAttribute('data-nature')] : '', li.getAttribute('data-info'), li.getAttribute('data-where')].filter(Boolean).join(' · ');
    dialog.showModal();
    var mine = session;
    fetch(API + '?op=view&id=' + encodeURIComponent(li.getAttribute('data-uuid')), { credentials: 'same-origin', headers: { Accept: 'application/json' } }).then(readJson).then(function (d) {
      if (mine !== session) return;
      if (!d.ok) return fail(d.message);
      if (d.kind === 'pdf') showPdf(d.url); else showImage(d.url, d.label);
    });
  }
  dialog.querySelector('[data-close]').addEventListener('click', function () { dialog.close(); });
  dialog.addEventListener('click', function (e) { if (e.target === dialog) dialog.close(); });
  dialog.addEventListener('close', function () { reset(); loading.hidden = true; if (opener && document.contains(opener)) opener.focus(); });
  ['contextmenu', 'dragstart', 'copy'].forEach(function (t) { stage.addEventListener(t, function (e) { e.preventDefault(); }); });

  // Document demandé par la recherche globale (?voir=<uuid>) : repéré dans la liste et ouvert en aperçu
  if (/[?&]voir=/.test(location.search)) {
    history.replaceState({}, '', buildUrl({ voir: '' }));
    if (VOIR) {
      var found = content.querySelector('.box-item[data-type="file"][data-uuid="' + VOIR.uuid + '"]');
      if (found) {
        found.scrollIntoView({ block: 'center' });
        found.classList.add('is-found');
        setTimeout(function () { found.classList.remove('is-found'); }, 2600);
      } else {   // fichier hors de la page affichée (pagination) : aperçu ouvert quand même
        found = document.createElement('li');
        [['uuid', VOIR.uuid], ['name', VOIR.name], ['nature', VOIR.nature], ['info', VOIR.info], ['where', VOIR.where]]
          .forEach(function (a) { found.setAttribute('data-' + a[0], a[1]); });
      }
      view(found);
    }
  }

  // Ajout demandé depuis le choix « Que voulez-vous faire ? » (vault/clients.php) : zone de dépôt mise en avant
  if (CAN_EDIT && /[?&]ajouter=1/.test(location.search)) {
    history.replaceState({}, '', buildUrl({ ajouter: '' }));
    var empty = content.querySelector('[data-empty]');
    (empty || box).classList.add('is-highlight');
    setTimeout(function () { (empty || box).classList.remove('is-highlight'); }, 2400);
  }
})();
</script>

<?php dash_footer(); ?>
