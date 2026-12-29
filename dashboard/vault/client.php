<?php
/**
 * GTC-Vault — Fiche d'un client KYC et consultation sécurisée de ses pièces
 *
 *   client.php?uuid=xxxxxxxx-xxxx-4xxx-xxxx-xxxxxxxxxxxx
 *
 * - Accès : session + rôle KYC (KYC_VIEW_ROLES) ; l'ouverture de la fiche est journalisée (audit_logs).
 * - Pièces : jamais de lien direct vers les fichiers (stockés hors de la racine web). « Consulter » ouvre un lecteur
 *   qui passe par viewer.php avec un lien signé valable 10 minutes dans cette session :
 *     · image : filigrane incrusté côté serveur dans les pixels ;
 *     · PDF   : rendu par PDF.js (hébergé dans assets/pdfjs) dans un canevas, filigrane peint sur chaque page.
 */
declare(strict_types=1);

require_once __DIR__ . '/../../includes/vault.php';
require_once __DIR__ . '/../../includes/commercial_invoices.php';   // passerelle facturation (includes/kyc_link.php)

$user = vault_guard();   // connexion du Dashboard + droit « Ouvrir le GTC-Vault » ; boutons selon les droits (vault/acces.php)

// Page sensible : jamais en cache, jamais dans un cadre d'un autre site
header('Cache-Control: no-store, private, max-age=0');
header('X-Frame-Options: DENY');
header("Content-Security-Policy: frame-ancestors 'none'");
header('Referrer-Policy: same-origin');

/** Page « dossier introuvable » (aucun détail sur l'existence du dossier). */
function client_not_found(): never
{
    http_response_code(404);
    vault_header('GTC-Vault · Dossier introuvable');
    echo '<div class="toolbar"><a href="vault/clients.php" class="btn btn--ghost">' . icon('arrow-left') . ' Répertoire KYC</a></div>'
       . '<section class="panel"><div class="empty vault-empty" role="alert"><span class="vault-empty__icon">' . icon('search') . '</span>'
       . '<h2>Dossier introuvable</h2><p>Ce lien ne correspond à aucun dossier client. Il a peut-être été supprimé ou mal copié.</p></div></section>';
    dash_footer();
    exit;
}

$uuid = strtolower(trim((string) ($_GET['uuid'] ?? '')));
if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $uuid)) {
    client_not_found();
}

// ---------- Client et pièces (une requête, jointure) ----------
$st = vault_db()->prepare('SELECT c.id, c.uuid, c.type_client, c.nom_complet, c.telephone, c.email, c.adresse, c.numero_identifiant,
                                  c.created_at, c.updated_at, c.avatar_path, c.created_by, u.name AS created_by_name,
                                  c.archived_at, ua.name AS archived_by_name,
                                  c.review_status, c.review_source, c.reviewed_at, ur.name AS reviewed_by_name,
                                  d.id AS doc_id, d.type_document, d.libelle, d.nom_original, d.taille_fichier, d.mime_type, d.created_at AS doc_created_at
                           FROM clients c
                           LEFT JOIN users u ON u.id = c.created_by
                           LEFT JOIN users ua ON ua.id = c.archived_by
                           LEFT JOIN users ur ON ur.id = c.reviewed_by
                           LEFT JOIN client_documents d ON d.client_id = c.id
                           WHERE c.uuid = ?
                           ORDER BY d.created_at ASC, d.id ASC');
$st->execute([$uuid]);
$rows = $st->fetchAll();
if (!$rows) {
    vault_audit('client_not_found', null, null, 'Fiche demandée inexistante : ' . $uuid);
    client_not_found();
}
$client = $rows[0];
$docs = [];
foreach ($rows as $r) {
    if ($r['doc_id'] === null) {
        continue;
    }
    $isPdf = $r['mime_type'] === 'application/pdf';
    $docs[] = [
        'id'    => (int) $r['doc_id'],
        'type'  => $r['type_document'],
        'label' => kyc_doc_label((string) $r['type_document'], $r['libelle']),
        'name'  => (string) $r['nom_original'],
        'size'  => vault_size((int) $r['taille_fichier']),
        'date'  => vault_date($r['doc_created_at']),
        'kind'  => $isPdf ? 'pdf' : 'image',
        'src'   => vault_viewer_url((int) $r['doc_id'], $isPdf ? 'pdf' : 'image'),
    ];
}

// Pièces en image dans lesquelles recadrer la photo de profil (CNI recto et passeport en premier)
$order = ['cni_recto' => 0, 'passeport' => 1];
$photoDocs = array_values(array_filter($docs, fn ($d) => $d['kind'] === 'image' && $d['type'] !== 'cni_verso'));
usort($photoDocs, fn ($a, $b) => ($order[$a['type']] ?? 9) <=> ($order[$b['type']] ?? 9));
$photoDocs = array_map(fn ($d) => ['id' => $d['id'], 'type' => $d['type'], 'label' => $d['label'], 'src' => $d['src']], $photoDocs);

vault_audit('client_view', $client, null, $user['name'] . ' a ouvert la fiche du client ' . $client['nom_complet'] . ' (' . count($docs) . ' pièce' . (count($docs) > 1 ? 's' : '') . ')');

// Liens signés et jeton CSRF (photo de profil) créés : la session peut être libérée
$csrf = csrf_token();

// ---------- Complétude du dossier ----------
// Règle unique (includes/kyc_link.php), reprise par le badge de conformité des reçus et des factures
$missing = kyc_missing((string) $client['type_client'], array_column($docs, 'type'));

// ---------- Documents financiers liés (passerelle facturation : reçus de caisse, factures commerciales) ----------
$finance = [];
try {
    $finance = kyc_finance_documents((int) $client['id'], 20);
} catch (Throwable $e) {
    error_log('[GTC-Vault client] documents financiers : ' . $e->getMessage());
}
$canOpenFinance = in_array($user['role'] ?? '', OPERATION_ROLES, true);

// ---------- Dernières consultations de ce dossier ----------
$journal = [];
try {
    $st = vault_db()->prepare("SELECT created_at, user_name, action, details FROM audit_logs
                               WHERE client_uuid = ? AND action IN ('client_create', 'client_view', 'document_view', 'finance_link', 'client_archive', 'client_restore', 'client_verify', 'document_add')
                               ORDER BY id DESC LIMIT 8");
    $st->execute([$uuid]);
    $journal = $st->fetchAll();
} catch (Throwable $e) {
    error_log('[GTC-Vault client] journal : ' . $e->getMessage());
}

$isCompany = $client['type_client'] === 'entreprise';
[$createdDay, $createdTime] = vault_date($client['created_at']);
$initials = mb_strtoupper(implode('', array_map(fn ($w) => mb_substr($w, 0, 1),
    array_slice(array_values(array_filter(preg_split('/[\s&\-]+/u', $client['nom_complet']) ?: [],
        fn ($w) => preg_match('/^\p{L}/u', $w) && !in_array(mb_strtoupper($w), ['SARL', 'SA', 'SAS', 'SARLU', 'ETS', 'ET', 'DE', 'DU', 'LA', 'LE'], true)))
    , 0, 2))));

vault_header('GTC-Vault · ' . $client['nom_complet']);
session_write_close();   // en-tête affiché (messages flash consommés) : la session est libérée pour le lecteur
?>

<div class="toolbar">
    <a href="vault/clients.php" id="back-link" class="btn btn--ghost no-print"><?= icon('arrow-left') ?> Répertoire KYC</a>
    <div class="toolbar__actions no-print">
        <!-- Archiver / restaurer (droit « archive »), supprimer définitivement (droit « delete ») : vault/client-action.php -->
        <?php if (vault_can('archive') || vault_can('delete')): ?>
        <form method="post" action="vault/client-action.php" class="inline-form">
            <?= csrf_field() ?>
            <input type="hidden" name="uuid" value="<?= h($client['uuid']) ?>">
            <input type="hidden" name="back" value="vault/client.php?uuid=<?= h($client['uuid']) ?>">
            <?php if (!vault_can('archive')): ?>
            <?php elseif ($client['archived_at']): ?>
                <button type="submit" name="op" value="restore" class="btn btn--ghost" data-client-restore><?= icon('refresh') ?> Restaurer</button>
            <?php else: ?>
                <button type="submit" name="op" value="archive" class="btn btn--ghost" data-client-archive
                        data-confirm="Archiver le dossier de <?= h($client['nom_complet']) ?> ?&#10;&#10;Il sera retiré du répertoire et de la recherche de la facturation, mais conservé intact et restaurable."><?= icon('archive') ?> Archiver</button>
            <?php endif; ?>
            <?php if (vault_can('delete')): ?>
                <button type="submit" name="op" value="delete" class="btn btn--danger" data-client-delete
                        data-confirm="Supprimer DÉFINITIVEMENT le dossier de <?= h($client['nom_complet']) ?><?= $docs ? ' et ses ' . count($docs) . ' pièce' . (count($docs) > 1 ? 's' : '') . ' d\'identité' : '' ?> ?&#10;&#10;Cette action est irréversible. Pour retirer simplement le dossier du répertoire, préférez « Archiver »."><?= icon('trash') ?> Supprimer</button>
            <?php endif; ?>
        </form>
        <?php endif; ?>
        <?php if (vault_can('create')): ?><a href="vault/clients-nouveau.php" class="btn btn--ghost"><?= icon('plus') ?> Nouveau dossier</a><?php endif; ?>
        <?php if (vault_can('print')): ?>
        <!-- Dossier complet imprimé (print.php : papier à en-tête, identité, pièces filigranées), impression journalisée -->
        <a href="vault/print.php?uuid=<?= h($client['uuid']) ?>" class="btn btn--primary" data-print-dossier target="_blank" rel="noopener">
            <span data-icon><?= icon('printer') ?></span><span class="vault-spin" data-spinner hidden aria-hidden="true"></span>
            <span data-label>Imprimer le dossier complet</span>
        </a>
        <?php endif; ?>
    </div>
</div>

<?php $fromPieces = ($client['review_source'] ?? '') === 'pieces_commerciales';   // entreprise-pieces.php
if ($client['review_status'] === 'pending'):
    // Administrateur : peut valider en attendant les pièces (le dossier reste signalé incomplet)
    $isAdmin = ($user['role'] ?? '') === 'admin';
    $canVerify = $isAdmin || (!$missing && (int) $client['created_by'] !== (int) $user['id']);
    $canBox = false;
    if ($fromPieces) {   // dossier « sur documents » qui n'est qu'une archive : peut rejoindre la Boîte à documents
        require_once __DIR__ . '/../../includes/vault_box.php';
        $canBox = vault_can('box_edit') && box_import_refusal($client) === null;
    } ?>
    <!-- Dossier provisoire créé depuis la caisse (dashboard/client-quick.php) : à compléter puis valider (double contrôle) -->
    <div class="alert alert--info vault-review" role="status" data-review-banner>
        <?= icon('clock') ?>
        <div>
            <p><strong>Dossier provisoire — en attente de vérification</strong></p>
            <p><?= $fromPieces ? 'Dossier créé à partir de documents (factures, paiements…)' : 'Créé depuis le poste de caisse' ?> par <?= h($client['created_by_name'] ?: '—') ?> le <?= h(implode(' à ', vault_date($client['created_at']))) ?>.
                <?= $missing ? 'Pièces à ajouter : ' . h(implode(', ', $missing)) . '. ' : 'Pièces au complet : ' ?>
                <?= $missing && $isAdmin && vault_can('verify')
                    ? 'Vous pouvez valider le dossier dès maintenant et ajouter les pièces plus tard.'
                    : 'vérifiez-les avec l\'original puis validez le dossier.' ?></p>
        </div>
        <form method="post" action="vault/client-action.php" class="vault-review__form">
            <?= csrf_field() ?>
            <input type="hidden" name="uuid" value="<?= h($client['uuid']) ?>">
            <input type="hidden" name="back" value="vault/client.php?uuid=<?= h($client['uuid']) ?>">
            <?php if ($canBox): ?>
                <!-- Simple archive (ancien reçu, ancienne facture) : dossier rangé dans la Boîte à documents (vault/boite.php) -->
                <button type="submit" name="op" value="to_box" class="btn btn--ghost btn--sm" data-client-to-box
                        data-confirm="Ranger « <?= h($client['nom_complet']) ?> » dans la Boîte à documents ?&#10;&#10;Ses documents y passent dans un dossier à son nom (téléphone, adresse et N° conservés dans la note du dossier). La fiche client est retirée du répertoire KYC."><?= icon('archive') ?> Ranger dans la Boîte</button>
            <?php endif; ?>
            <?php if (vault_can('verify')): ?>
            <button type="submit" name="op" value="verify" class="btn btn--primary btn--sm" data-client-verify<?= $canVerify ? '' : ' disabled' ?>
                    data-confirm="Valider le dossier KYC de <?= h($client['nom_complet']) ?> ?&#10;&#10;<?= $missing ? 'Pièces manquantes : ' . h(implode(', ', $missing)) . '. Le client sera utilisable tout de suite ; son dossier restera signalé incomplet jusqu\'à l\'ajout des pièces.' : 'Confirmez que les pièces correspondent à l\'original présenté par le client.' ?>"
                    title="<?= $canVerify ? ($missing ? 'Valider en attendant les pièces' : 'Valider le dossier') : ($missing ? 'Ajoutez d\'abord les pièces manquantes (ou demandez à un administrateur)' : 'Vous avez créé ce dossier : une autre personne doit le valider') ?>"><?= icon('check') ?> <?= $missing && $canVerify ? 'Valider sans les pièces' : 'Valider le dossier' ?></button>
            <?php endif; ?>
        </form>
    </div>
<?php elseif ($client['review_source'] && $client['reviewed_at']): ?>
    <p class="vault-reviewed" data-reviewed><?= icon('check') ?> <?= $fromPieces ? 'Dossier créé sur documents' : 'Dossier créé depuis la caisse' ?>, <?= $missing ? 'validé en attendant les pièces' : 'vérifié et validé' ?> par <?= h($client['reviewed_by_name'] ?: '—') ?> le <?= h(implode(' à ', vault_date($client['reviewed_at']))) ?>.</p>
<?php endif; ?>

<?php if ($client['archived_at']): [$ad, $at] = vault_date($client['archived_at']); ?>
    <div class="alert alert--warning" role="status" data-archived-banner>
        <?= icon('archive') ?>
        <p><strong>Dossier archivé</strong> le <?= h($ad) ?> à <?= h($at) ?><?= $client['archived_by_name'] ? ' par ' . h($client['archived_by_name']) : '' ?> :
            il n'apparaît plus dans le répertoire ni dans la recherche de la facturation. Ses pièces restent consultables ; « Restaurer » le remet en service.</p>
    </div>
<?php endif; ?>

<!-- ==================== EN-TÊTE DU DOSSIER ==================== -->
<article class="panel" aria-labelledby="client-name">
    <header class="detail-head">
        <div class="vault-head">
            <!-- Photo de profil (recadrée dans la pièce d'identité) ou initiales -->
            <div class="vault-head__photo" id="photo" data-initials="<?= h($initials ?: '?') ?>">
                <?= avatar_html($client, $initials, 'lg') ?>
                <?php if ($photoDocs && vault_can('create')): ?>
                    <button type="button" class="vault-head__edit no-print" data-avatar-edit title="Photo de profil"
                            aria-label="<?= $client['avatar_path'] ? 'Modifier la photo de profil' : 'Définir la photo de profil' ?>"><?= vault_icon('camera') ?></button>
                <?php endif; ?>
            </div>
            <div class="vault-head__main">
                <p class="detail-head__label">Dossier KYC</p>
                <div class="vault-head__title">
                    <h2 id="client-name" class="detail-head__number"><?= h($client['nom_complet']) ?></h2>
                    <?= $isCompany ? '<span class="badge badge--info" data-type-badge>Entreprise</span>' : '<span class="badge badge--success" data-type-badge>Particulier</span>' ?>
                </div>
                <p class="vault-head__meta">Dossier créé le <?= h($createdDay) ?> à <?= h($createdTime) ?> · Réf. <span class="vault-mono"><?= h($client['uuid']) ?></span></p>
                <?php if ($photoDocs && !$client['avatar_path'] && vault_can('create')): ?>
                    <button type="button" class="vault-head__photo-link no-print" data-avatar-edit>
                        <?= vault_icon('user') ?> Définir la photo de profil à partir de la pièce d'identité
                    </button>
                <?php endif; ?>
            </div>
        </div>
        <?php if ($missing): ?>
            <div class="alert alert--warning vault-head__state" data-completeness>
                <?= icon('alert') ?>
                <div><p><strong>Dossier incomplet</strong></p><p>Manque : <?= h(implode(', ', $missing)) ?></p></div>
            </div>
        <?php else: ?>
            <span class="badge badge--success vault-head__state" data-completeness><?= icon('check') ?> Dossier complet</span>
        <?php endif; ?>
    </header>

    <!-- Coordonnées -->
    <div class="detail-grid vault-detail">
        <dl class="detail-list">
            <div><dt>Téléphone</dt><dd><?php if ($client['telephone'] !== ''): ?><a href="tel:<?= h($client['telephone']) ?>"><?= h(vault_phone($client['telephone'])) ?></a><?php else: ?><span class="vault-muted">Non renseigné</span><?php endif; ?></dd></div>
            <div><dt>E-mail</dt><dd><?= $client['email'] ? '<a href="mailto:' . h($client['email']) . '">' . h($client['email']) . '</a>' : '<span class="vault-muted">Non renseigné</span>' ?></dd></div>
            <div><dt><?= $isCompany ? 'N° RCCM' : 'N° CNI / passeport' ?></dt>
                <dd><span class="vault-copy">
                    <span class="vault-mono" id="client-id-number"><?= $client['numero_identifiant'] !== null ? h($client['numero_identifiant']) : '—' ?></span>
                    <?php if ($client['numero_identifiant'] !== null): ?>
                        <button type="button" class="icon-btn no-print" data-copy="#client-id-number" aria-label="Copier le numéro" title="Copier"><?= vault_icon('copy') ?></button>
                    <?php endif; ?>
                </span></dd></div>
            <div><dt>Adresse</dt><dd><?= $client['adresse'] ? nl2br(h($client['adresse'])) : '<span class="vault-muted">Non renseignée</span>' ?></dd></div>
        </dl>
        <dl class="detail-list">
            <div><dt>Type de client</dt><dd><?= $isCompany ? 'Entreprise (personne morale)' : 'Particulier (personne physique)' ?></dd></div>
            <div><dt>Pièces versées</dt><dd><?= count($docs) ?></dd></div>
            <div><dt>Enregistré le</dt><dd><?= h($createdDay) ?> à <?= h($createdTime) ?></dd></div>
            <div><dt>Créé par</dt><dd data-created-by><?= h($client['created_by_name'] ?: 'Compte supprimé (n° ' . (int) $client['created_by'] . ')') ?></dd></div>
            <div><dt>Dernière mise à jour</dt><dd><?= h(implode(' à ', vault_date($client['updated_at']))) ?></dd></div>
        </dl>
    </div>
</article>

<div class="dash-grid dash-grid--aside">
    <!-- ==================== PIÈCES JUSTIFICATIVES ==================== -->
    <section class="panel" aria-labelledby="docs-title">
        <header class="panel__head">
            <h2 class="panel__title" id="docs-title"><?= icon('file') ?> Pièces Justificatives du Dossier</h2>
            <span class="cell-sub"><?= count($docs) ?> pièce<?= count($docs) > 1 ? 's' : '' ?> · consultation filigranée et enregistrée</span>
        </header>
        <?php if (!$docs): ?>
            <p class="empty">Aucune pièce n'a encore été versée à ce dossier.</p>
        <?php else: ?>
            <ul class="vault-docs">
                <?php foreach ($docs as $d): ?>
                    <li class="vault-doc">
                        <div class="vault-doc__top">
                            <span class="vault-doc__icon<?= $d['kind'] === 'pdf' ? ' vault-doc__icon--pdf' : '' ?>"><?= vault_icon($d['kind'] === 'pdf' ? 'pdf' : 'image') ?></span>
                            <div class="vault-doc__body">
                                <p class="vault-doc__title"><?= h($d['label']) ?></p>
                                <p class="vault-doc__name" title="<?= h($d['name']) ?>"><?= h($d['name']) ?></p>
                                <p class="vault-doc__meta"><?= $d['kind'] === 'pdf' ? 'PDF' : 'Image' ?> · <?= h($d['size']) ?> · ajoutée le <?= h($d['date'][0]) ?></p>
                            </div>
                        </div>
                        <button type="button" class="btn btn--primary btn--sm btn--block no-print"
                                data-view data-kind="<?= h($d['kind']) ?>" data-src="<?= h($d['src']) ?>"
                                data-label="<?= h($d['label']) ?>" data-meta="<?= h(($d['kind'] === 'pdf' ? 'PDF' : 'Image') . ' · ' . $d['size'] . ' · ajoutée le ' . $d['date'][0] . ' à ' . $d['date'][1]) ?>">
                            <?= icon('eye') ?> Consulter / Prévisualiser
                        </button>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
        <!-- Ajouter une pièce (compléter un dossier provisoire, renouveler une CNI expirée…) : vault/client-action.php -->
        <?php if (vault_can('create')): ?>
        <details class="vault-add-doc no-print"<?= $client['review_status'] === 'pending' && $missing ? ' open' : '' ?> data-add-doc>
            <summary class="btn btn--ghost btn--sm"><?= icon('plus') ?> Ajouter une pièce</summary>
            <!-- Même dépôt que le formulaire de nouveau dossier : fichier du poste (clic ou glisser-déposer, scanner)
                 ou photo prise avec un téléphone (QR code : capture-api.php → capture.php), aperçu avant l'envoi -->
            <form method="post" action="vault/client-action.php" enctype="multipart/form-data" class="vault-add-doc__form" id="add-doc-form" data-max-bytes="<?= KYC_MAX_BYTES ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="op" value="add_document">
                <input type="hidden" name="uuid" value="<?= h($client['uuid']) ?>">
                <input type="hidden" name="back" value="vault/client.php?uuid=<?= h($client['uuid']) ?>">
                <div class="field vault-add-doc__type">
                    <label for="add-doc-type">Type de pièce</label>
                    <select id="add-doc-type" name="type_document" required>
                        <?php // Pièce proposée d'office : la première qui manque au dossier
                        $toAdd = ['Registre du commerce (RCCM)' => 'rccm', 'CNI — verso' => 'cni_verso'][$missing[0] ?? ''] ?? ($missing ? 'cni_recto' : 'autre');
                        foreach (KYC_DOC_LABELS as $key => $label): ?>
                            <option value="<?= h($key) ?>"<?= $key === $toAdd ? ' selected' : '' ?>><?= h($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="kyc-slot vault-add-doc__slot" data-add-slot>
                    <div class="kyc-slot__head">
                        <span class="kyc-slot__label" id="add-doc-label">Fichier ou photo de la pièce</span>
                        <span class="kyc-slot__tools">
                            <button type="button" class="kyc-mobile-btn" data-mobile title="Photographier la pièce avec un téléphone">
                                <?= vault_icon('phone') ?> Scanner avec un mobile
                            </button>
                        </span>
                    </div>
                    <label for="add-doc-file" data-drop class="kyc-drop">
                        <input type="file" id="add-doc-file" name="document" class="visually-hidden" required
                               accept=".jpg,.jpeg,.png,.pdf,image/jpeg,image/png,application/pdf"
                               aria-labelledby="add-doc-label" aria-describedby="add-doc-hint add-doc-error">
                        <span class="kyc-drop__icon"><?= vault_icon('upload') ?></span>
                        <span class="kyc-drop__text"><strong>Choisir un fichier</strong> ou glissez-le ici</span>
                        <span class="kyc-drop__hint" id="add-doc-hint">Photo, scan ou PDF · JPG, PNG ou PDF, 5 Mo au maximum</span>
                    </label>
                    <div data-preview hidden class="kyc-file">
                        <div data-thumb class="kyc-file__thumb"></div>
                        <div class="kyc-file__body">
                            <p data-name class="kyc-file__name"></p>
                            <p data-meta class="kyc-file__meta"></p>
                        </div>
                        <button type="button" data-replace class="btn btn--ghost btn--sm">Remplacer</button>
                        <button type="button" data-remove class="icon-btn icon-btn--danger" aria-label="Retirer le fichier" title="Retirer"><?= vault_icon('x') ?></button>
                    </div>
                    <p class="field__error" id="add-doc-error" data-error role="alert"></p>
                </div>
                <button type="submit" class="btn btn--primary btn--sm vault-add-doc__submit" data-add-submit disabled><?= icon('save') ?> Enregistrer la pièce</button>
            </form>
        </details>
        <?php endif; ?>
    </section>
    <!-- ==================== JOURNAL DES CONSULTATIONS ==================== -->
    <section class="panel no-print" aria-labelledby="audit-title">
        <header class="panel__head">
            <h2 class="panel__title" id="audit-title"><?= icon('history') ?> Dernières consultations</h2>
        </header>
        <p class="vault-note">Chaque ouverture de la fiche et de ses pièces est enregistrée.</p>
        <ol class="vault-journal" style="margin-top: 1rem">
            <?php foreach ($journal as $j):
                [$jd, $jt] = vault_date($j['created_at']);
                [$dot, $verb] = ['document_view' => ['doc', 'a consulté une pièce'], 'client_create' => ['create', 'a créé le dossier'],
                    'finance_link' => ['create', 'a émis un document financier'], 'client_archive' => ['', 'a archivé le dossier'],
                    'client_restore' => ['create', 'a restauré le dossier'], 'client_verify' => ['create', 'a validé le dossier'],
                    'document_add' => ['doc', 'a ajouté une pièce']][$j['action']] ?? ['', 'a ouvert la fiche']; ?>
                <li>
                    <span class="vault-journal__dot<?= $dot ? ' vault-journal__dot--' . $dot : '' ?>" aria-hidden="true"></span>
                    <div>
                        <p><strong><?= h($j['user_name']) ?></strong> <?= $verb ?></p>
                        <p class="cell-sub"><?= h($jd) ?> à <?= h($jt) ?></p>
                    </div>
                </li>
            <?php endforeach; ?>
        </ol>
    </section>
</div>

<!-- ==================== DOCUMENTS FINANCIERS LIÉS (traçabilité croisée) ==================== -->
<section class="panel no-print" aria-labelledby="finance-title" data-finance>
    <header class="panel__head">
        <h2 class="panel__title" id="finance-title"><?= icon('receipt') ?> Documents financiers liés</h2>
        <span class="cell-sub">Reçus de caisse et factures émis pour ce client · état du dossier KYC à l'émission</span>
    </header>
    <?php if (!$finance): ?>
        <p class="empty">Aucun reçu ni facture n'a encore été rattaché à ce dossier.</p>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table table--stack">
                <thead><tr><th>Document</th><th>Date</th><th class="num">Montant</th><th>Agent</th><th>Dossier KYC à l'émission</th></tr></thead>
                <tbody>
                    <?php foreach ($finance as $f): [$fd, $ft] = vault_date($f['date']); ?>
                        <tr>
                            <td data-label="Document"><span class="cell-stack">
                                <?= $canOpenFinance ? '<a href="' . h($f['url']) . '" class="link-strong">' . h($f['number']) . '</a>' : '<strong>' . h($f['number']) . '</strong>' ?>
                                <small class="cell-sub"><?= h($f['label']) ?></small></span></td>
                            <td data-label="Date"><?= h($fd) ?> à <?= h($ft) ?></td>
                            <td data-label="Montant" class="num"><?= h($f['amount']) ?></td>
                            <td data-label="Agent"><?= h($f['agent']) ?></td>
                            <td data-label="Dossier KYC"><?= $f['kyc'] ? kyc_badge($f['kyc'], [], true) : '<span class="cell-sub">—</span>' ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>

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
        <div id="viewer-error" class="vault-viewer__state" hidden>
            <p data-text></p>
            <button type="button" class="btn btn--ghost btn--sm" onclick="location.reload()"><?= icon('refresh') ?> Recharger la fiche</button>
        </div>
        <div id="viewer-content" class="vault-viewer__content"></div>
    </div>
    <footer class="vault-viewer__foot">
        <?= icon('shield') ?>
        <span>Document confidentiel — usage interne. Consultation par <strong><?= h($user['name']) ?></strong> enregistrée dans le journal d'audit.</span>
    </footer>
</dialog>

<?php if ($photoDocs): ?>
<!-- ==================== PHOTO DE PROFIL : RECADRAGE DANS LA PIÈCE D'IDENTITÉ ==================== -->
<dialog id="avatar-dialog" class="vault-dialog vault-dialog--wide" aria-labelledby="avatar-title">
    <div class="vault-dialog__head">
        <span class="vault-dialog__icon"><?= vault_icon('user') ?></span>
        <div>
            <h2 id="avatar-title">Photo de profil</h2>
            <p>Placez le cadre sur le visage, sur la photo de la pièce d'identité.</p>
        </div>
        <button type="button" class="icon-btn" data-avatar-close aria-label="Fermer"><?= vault_icon('x') ?></button>
    </div>

    <?php if (count($photoDocs) > 1): ?>
        <div class="vault-segbtns" role="group" aria-label="Pièce source">
            <?php foreach ($photoDocs as $i => $pd): ?>
                <button type="button" data-avatar-doc="<?= $i ?>" aria-pressed="<?= $i === 0 ? 'true' : 'false' ?>"><?= h($pd['label']) ?></button>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <div class="crop-layout">
        <div id="crop-stage" class="crop-stage">
            <img id="crop-img" alt="" draggable="false">
            <div id="crop-box" class="crop-box" hidden tabindex="0" role="group" aria-label="Cadre de la photo : flèches pour déplacer, + et − pour agrandir ou réduire">
                <span class="crop-box__ring"></span>
                <span class="crop-box__handle" data-handle></span>
            </div>
            <div id="crop-loading" class="crop-loading"><span class="vault-spin"></span></div>
        </div>
        <div class="crop-side">
            <p class="vault-overline">Aperçu</p>
            <canvas id="crop-preview" class="crop-preview" width="224" height="224"></canvas>
            <label>Taille du cadre
                <input type="range" id="crop-zoom" min="8" max="100" value="40">
            </label>
            <p>Le filigrane de l'aperçu n'apparaît pas sur la photo enregistrée.</p>
        </div>
    </div>

    <p id="avatar-error" class="alert alert--error" role="alert" hidden></p>

    <div class="vault-dialog__actions">
        <?php if ($client['avatar_path']): ?>
            <button type="button" class="vault-link-btn vault-link-btn--danger" data-avatar-delete>Retirer la photo</button>
        <?php endif; ?>
        <span class="vault-dialog__end">
            <button type="button" class="btn btn--ghost btn--sm" data-avatar-close>Annuler</button>
            <button type="button" class="btn btn--primary btn--sm" data-avatar-save disabled><?= icon('save') ?> Enregistrer la photo</button>
        </span>
    </div>
</dialog>
<?php endif; ?>

<script src="vault/assets/pdfjs/pdf.min.js"></script>
<script>
(function () {
  'use strict';

  var AGENT = <?= json_encode($user['name'], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
  var REF = <?= json_encode(substr($client['uuid'], 0, 8)) ?>;
  var dialog = document.getElementById('viewer');
  var stage = document.getElementById('viewer-stage');
  var content = document.getElementById('viewer-content');
  var loading = document.getElementById('viewer-loading');
  var errorBox = document.getElementById('viewer-error');
  var session = 0, pdfDoc = null, opener = null;

  if (window.pdfjsLib) pdfjsLib.GlobalWorkerOptions.workerSrc = 'vault/assets/pdfjs/pdf.worker.min.js';

  /** Texte du filigrane, à l'heure de Douala au moment de la consultation. */
  function watermarkText() {
    var now = new Intl.DateTimeFormat('fr-FR', { timeZone: 'Africa/Douala', day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit' }).format(new Date()).replace(',', '');
    return 'GTC - USAGE INTERNE - ' + AGENT + ' - ' + now;
  }

  /** Filigrane peint dans le canevas (même dessin que viewer.php pour les images). */
  function paintWatermark(canvas, pageInfo) {
    var ctx = canvas.getContext('2d'), W = canvas.width, H = canvas.height, text = watermarkText();
    var size = Math.max(14, Math.round(Math.min(W, H) / 30));
    ctx.save();
    ctx.font = '700 ' + size + 'px Arial, sans-serif';
    var step = ctx.measureText(text).width + size * 4;
    ctx.translate(W / 2, H / 2); ctx.rotate(-Math.PI / 6); ctx.translate(-W / 2, -H / 2);
    for (var y = -H, row = 0; y < H * 2; y += size * 7, row++) {
      for (var x = -W + (row % 2) * step / 2; x < W * 2; x += step) {
        ctx.fillStyle = 'rgba(255,255,255,.25)'; ctx.fillText(text, x + 1, y + 1);
        ctx.fillStyle = 'rgba(15,23,42,.32)'; ctx.fillText(text, x, y);
      }
    }
    ctx.restore();
    var fs = Math.max(11, Math.round(size * 0.7)), band = Math.round(fs * 2.6);
    ctx.fillStyle = 'rgba(15,23,42,.78)'; ctx.fillRect(0, H - band, W, band);
    ctx.fillStyle = '#fff'; ctx.font = '700 ' + fs + 'px Arial, sans-serif';
    ctx.fillText(text + '  ·  Réf. ' + REF + ' · ' + pageInfo + ' · consultation enregistrée', Math.round(fs * 0.9), H - Math.round(band * 0.32));
  }

  function fail(message) {
    loading.hidden = true;
    errorBox.hidden = false;
    errorBox.querySelector('[data-text]').textContent = message;
  }

  function reset() {
    session++;
    if (pdfDoc) { pdfDoc.destroy(); pdfDoc = null; }
    content.innerHTML = ''; errorBox.hidden = true; loading.hidden = false;
  }

  // ---------- Image : déjà filigranée par le serveur ----------
  function showImage(src, label) {
    var img = new Image();
    img.alt = label + ' (aperçu filigrané)';
    img.draggable = false;
    img.onload = function () { loading.hidden = true; };
    img.onerror = function () { fail('L\'aperçu n\'a pas pu être chargé. Le lien de consultation a peut-être expiré (10 minutes) : rechargez la fiche.'); };
    img.src = src;
    content.appendChild(img);
  }

  // ---------- PDF : rendu page par page dans des canevas ----------
  function showPdf(src) {
    var mine = session;
    if (!window.pdfjsLib) { fail('Le lecteur PDF n\'a pas pu être chargé.'); return; }
    fetch(src, { credentials: 'same-origin', cache: 'no-store', headers: { 'X-GTC-Viewer': '1' } })
      .then(function (r) {
        if (!r.ok) throw new Error(r.status === 403 ? 'expired' : 'http');
        return r.arrayBuffer();
      })
      .then(function (data) {
        // isEvalSupported:false : aucun code généré par le document n'est exécuté (protection contre les PDF piégés)
        return pdfjsLib.getDocument({ data: new Uint8Array(data), isEvalSupported: false, enableXfa: false, disableAutoFetch: true }).promise;
      })
      .then(function (pdf) {
        if (mine !== session) { pdf.destroy(); return; }
        pdfDoc = pdf;
        var total = Math.min(pdf.numPages, 30), chain = Promise.resolve();
        var width = Math.min(stage.clientWidth - 40, 1000);
        for (var n = 1; n <= total; n++) {
          (function (n) {
            chain = chain.then(function () {
              if (mine !== session) return;
              return pdf.getPage(n).then(function (page) {
                var base = page.getViewport({ scale: 1 });
                var dpr = Math.min(window.devicePixelRatio || 1, 2);
                var vp = page.getViewport({ scale: (width / base.width) * dpr });
                var canvas = document.createElement('canvas');
                canvas.width = Math.floor(vp.width); canvas.height = Math.floor(vp.height);
                canvas.style.width = Math.floor(vp.width / dpr) + 'px';
                canvas.setAttribute('role', 'img');
                canvas.setAttribute('aria-label', 'Page ' + n + ' sur ' + pdf.numPages + ' (aperçu filigrané)');
                return page.render({ canvasContext: canvas.getContext('2d'), viewport: vp }).promise.then(function () {
                  if (mine !== session) return;
                  paintWatermark(canvas, 'page ' + n + '/' + pdf.numPages);   // filigrane peint AVANT l'affichage
                  content.appendChild(canvas);
                  loading.hidden = true;
                });
              });
            });
          })(n);
        }
        return chain.then(function () {
          if (pdf.numPages > total && mine === session) {
            var p = document.createElement('p');
            p.textContent = total + ' premières pages affichées sur ' + pdf.numPages + '.'; content.appendChild(p);
          }
        });
      })
      .catch(function (e) {
        if (mine !== session) return;
        fail(e.message === 'expired'
          ? 'Le lien de consultation a expiré (10 minutes). Rechargez la fiche pour consulter cette pièce.'
          : 'Le document n\'a pas pu être affiché.');
      });
  }

  document.querySelectorAll('[data-view]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      reset();
      opener = btn;
      document.getElementById('viewer-title').textContent = btn.getAttribute('data-label');
      document.getElementById('viewer-meta').textContent = btn.getAttribute('data-meta');
      dialog.showModal();
      if (btn.getAttribute('data-kind') === 'pdf') showPdf(btn.getAttribute('data-src'));
      else showImage(btn.getAttribute('data-src'), btn.getAttribute('data-label'));
    });
  });
  dialog.querySelector('[data-close]').addEventListener('click', function () { dialog.close(); });
  dialog.addEventListener('click', function (e) { if (e.target === dialog) dialog.close(); });   // clic sur le fond
  dialog.addEventListener('close', function () { reset(); loading.hidden = true; if (opener) opener.focus(); });

  // Pas de menu « Enregistrer l'image », de glisser-déposer ni de copie depuis le lecteur
  ['contextmenu', 'dragstart', 'copy'].forEach(function (t) { stage.addEventListener(t, function (e) { e.preventDefault(); }); });
  // Impression : le lecteur est masqué (feuille de style @media print) ; on le ferme aussi
  window.addEventListener('beforeprint', function () { if (dialog.open) dialog.close(); });

  // Retour à la liste : on revient à la recherche en cours si l'on vient du répertoire
  document.getElementById('back-link').addEventListener('click', function (e) {
    try {
      var ref = new URL(document.referrer);
      if (ref.origin === location.origin && /\/clients\.php$/.test(ref.pathname) && history.length > 1) { e.preventDefault(); history.back(); }
    } catch (err) { /* pas de page précédente : lien normal */ }
  });

  // ---------- Impression du dossier complet ----------
  // Le document (vault/print.php) est préparé dans un cadre invisible : pièces filigranées chargées, puis fenêtre
  // d'impression du navigateur. L'impression est journalisée par le serveur à l'ouverture du document.
  // Sans cadre utilisable (navigateur restrictif) : le document s'ouvre dans un nouvel onglet, avec son bouton Imprimer.
  var printBtn = document.querySelector('[data-print-dossier]'), printFrame = null, printTimer = null;
  function printBusy(on) {
    printBtn.classList.toggle('is-busy', on);
    printBtn.setAttribute('aria-disabled', on ? 'true' : 'false');
    printBtn.querySelector('[data-icon]').hidden = on;
    printBtn.querySelector('[data-spinner]').hidden = !on;
    printBtn.querySelector('[data-label]').textContent = on ? 'Préparation de l\'impression…' : 'Imprimer le dossier complet';
  }
  printBtn.addEventListener('click', function (e) {
    if (e.ctrlKey || e.metaKey || e.shiftKey) return;           // ouverture volontaire dans un onglet
    e.preventDefault();
    if (printBtn.classList.contains('is-busy')) return;
    printBusy(true);
    if (printFrame) printFrame.remove();
    printFrame = document.createElement('iframe');
    printFrame.title = 'Dossier à imprimer';
    printFrame.setAttribute('aria-hidden', 'true');
    printFrame.className = 'vault-print-frame';
    printFrame.src = printBtn.getAttribute('href') + '&auto=1';
    document.body.appendChild(printFrame);
    clearTimeout(printTimer);
    printTimer = setTimeout(function () {                        // rien après 45 s : document ouvert dans un onglet
      if (!printBtn.classList.contains('is-busy')) return;
      printBusy(false); window.open(printBtn.href, '_blank', 'noopener');
    }, 45000);
  });
  window.addEventListener('message', function (e) {
    if (e.origin !== location.origin || !e.data || e.data.source !== 'gtc-vault-print') return;
    if (e.data.type === 'printing' || e.data.type === 'done') { clearTimeout(printTimer); printBusy(false); }
  });

  // Ctrl+P sur la fiche : la page s'imprime sans menus ni boutons (feuille @media print) ; l'impression est journalisée
  window.addEventListener('beforeprint', function () {
    var fd = new FormData();
    fd.append('csrf_token', <?= json_encode($csrf) ?>); fd.append('uuid', <?= json_encode($client['uuid']) ?>); fd.append('log', 'shortcut');
    if (navigator.sendBeacon) navigator.sendBeacon('vault/print.php', fd);
  });

  // Copier le N° d'identifiant
  document.querySelectorAll('[data-copy]').forEach(function (b) {
    b.addEventListener('click', function () {
      var text = document.querySelector(b.getAttribute('data-copy')).textContent.trim();
      (navigator.clipboard ? navigator.clipboard.writeText(text) : Promise.reject()).then(function () {
        b.setAttribute('title', 'Copié !'); b.classList.add('is-copied');
        setTimeout(function () { b.setAttribute('title', 'Copier'); b.classList.remove('is-copied'); }, 1500);
      }, function () {});
    });
  });

  // ---------- Photo de profil : recadrage dans la pièce d'identité ----------
  var av = document.getElementById('avatar-dialog');
  if (!av) return;
  var DOCS = <?= json_encode($photoDocs, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
  var CSRF = <?= json_encode($csrf) ?>, UUID = <?= json_encode($client['uuid']) ?>;
  var img = document.getElementById('crop-img'), box = document.getElementById('crop-box'), stageEl = document.getElementById('crop-stage');
  var zoom = document.getElementById('crop-zoom'), preview = document.getElementById('crop-preview'), saveBtn = av.querySelector('[data-avatar-save]');
  var saveHtml = saveBtn.innerHTML;
  var errBox = document.getElementById('avatar-error');
  var current = 0, crop = null;   // crop : { x, y, s } en fractions de la LARGEUR affichée (x, s) et de la HAUTEUR (y)

  /** Cadre proposé : emplacement habituel de la photo sur la pièce (CNI : à gauche ; passeport : page photo). */
  function defaultCrop(type, ratio) {           // ratio = hauteur / largeur de l'image
    var s, x, yc;
    if (type === 'cni_recto') { s = 0.27; x = 0.04; yc = 0.56; }
    else if (type === 'passeport') { s = 0.26; x = 0.05; yc = 0.52; }
    else { s = Math.min(0.5, 0.5 * ratio); x = (1 - s) / 2; yc = 0.5; }
    var y = yc - (s / ratio) / 2;                  // s est relatif à la largeur : en hauteur il vaut s / ratio
    return clampCrop({ x: x, y: y, s: s }, ratio);
  }
  function clampCrop(c, ratio) {
    var maxS = Math.min(1, ratio);                 // le carré tient dans la largeur et dans la hauteur
    c.s = Math.max(0.05, Math.min(c.s, maxS));
    c.x = Math.max(0, Math.min(c.x, 1 - c.s));
    c.y = Math.max(0, Math.min(c.y, 1 - c.s / ratio));
    return c;
  }
  function ratio() { return img.naturalHeight / img.naturalWidth || 1; }

  function render() {
    if (!crop) return;
    var W = img.clientWidth, H = img.clientHeight;
    box.style.left = (crop.x * W) + 'px'; box.style.top = (crop.y * H) + 'px';
    box.style.width = box.style.height = (crop.s * W) + 'px';
    zoom.value = Math.round(crop.s / Math.min(1, ratio()) * 100);
    var ctx = preview.getContext('2d'), N = img.naturalWidth;
    ctx.clearRect(0, 0, preview.width, preview.height);
    ctx.drawImage(img, crop.x * N, crop.y * img.naturalHeight, crop.s * N, crop.s * N, 0, 0, preview.width, preview.height);
  }

  function load(i) {
    current = i; crop = null; box.hidden = true; saveBtn.disabled = true; errBox.hidden = true;
    document.getElementById('crop-loading').hidden = false;
    av.querySelectorAll('[data-avatar-doc]').forEach(function (b) { b.setAttribute('aria-pressed', String(+b.getAttribute('data-avatar-doc') === i)); });
    img.onload = function () {
      document.getElementById('crop-loading').hidden = true;
      crop = defaultCrop(DOCS[i].type, ratio());
      box.hidden = false; saveBtn.disabled = false;
      render(); box.focus({ preventScroll: true });
    };
    img.onerror = function () {
      document.getElementById('crop-loading').hidden = true;
      showErr('La pièce n\'a pas pu être chargée (lien expiré au bout de 10 minutes) : rechargez la fiche.');
    };
    img.src = DOCS[i].src;
  }
  function showErr(m) { errBox.textContent = m; errBox.hidden = !m; }

  // Déplacement et redimensionnement (souris, doigt, stylet)
  var drag = null;
  box.addEventListener('pointerdown', function (e) {
    e.preventDefault(); box.setPointerCapture(e.pointerId);
    drag = { mode: e.target.hasAttribute('data-handle') ? 'resize' : 'move', x0: e.clientX, y0: e.clientY, c: { x: crop.x, y: crop.y, s: crop.s } };
  });
  box.addEventListener('pointermove', function (e) {
    if (!drag) return;
    var W = img.clientWidth, H = img.clientHeight, dx = (e.clientX - drag.x0), dy = (e.clientY - drag.y0);
    if (drag.mode === 'move') crop = clampCrop({ x: drag.c.x + dx / W, y: drag.c.y + dy / H, s: drag.c.s }, ratio());
    else crop = clampCrop({ x: drag.c.x, y: drag.c.y, s: drag.c.s + Math.max(dx, dy) / W }, ratio());
    render();
  });
  ['pointerup', 'pointercancel'].forEach(function (t) { box.addEventListener(t, function () { drag = null; }); });
  // Clavier : flèches (Maj : pas plus grand), + / − pour la taille
  box.addEventListener('keydown', function (e) {
    var st = e.shiftKey ? 0.05 : 0.01, c = { x: crop.x, y: crop.y, s: crop.s };
    if (e.key === 'ArrowLeft') c.x -= st; else if (e.key === 'ArrowRight') c.x += st;
    else if (e.key === 'ArrowUp') c.y -= st; else if (e.key === 'ArrowDown') c.y += st;
    else if (e.key === '+' || e.key === '=') { c.s += st; c.x -= st / 2; c.y -= st / 2 / ratio(); }
    else if (e.key === '-') { c.s -= st; c.x += st / 2; c.y += st / 2 / ratio(); }
    else return;
    e.preventDefault(); crop = clampCrop(c, ratio()); render();
  });
  // Taille du cadre (autour de son centre)
  zoom.addEventListener('input', function () {
    if (!crop) return;
    var r = ratio(), s = Math.min(1, r) * zoom.value / 100, cx = crop.x + crop.s / 2, cy = crop.y + crop.s / r / 2;
    crop = clampCrop({ x: cx - s / 2, y: cy - s / r / 2, s: s }, r); render();
  });
  if (window.ResizeObserver) new ResizeObserver(render).observe(stageEl);

  function openAvatar() { showErr(''); av.showModal(); load(0); }
  document.querySelectorAll('[data-avatar-edit]').forEach(function (b) { b.addEventListener('click', openAvatar); });
  av.querySelectorAll('[data-avatar-doc]').forEach(function (b) { b.addEventListener('click', function () { load(+b.getAttribute('data-avatar-doc')); }); });
  av.querySelectorAll('[data-avatar-close]').forEach(function (b) { b.addEventListener('click', function () { av.close(); }); });
  av.addEventListener('click', function (e) { if (e.target === av) av.close(); });

  function post(data) {
    var fd = new FormData(); fd.append('csrf_token', CSRF); fd.append('c', UUID);
    Object.keys(data).forEach(function (k) { fd.append(k, data[k]); });
    return fetch('vault/avatar.php', { method: 'POST', body: fd, credentials: 'same-origin' })
      .then(function (r) { return r.json().then(function (d) { if (!r.ok || !d.ok) throw new Error(d.error || 'Erreur'); return d; }); });
  }
  saveBtn.addEventListener('click', function () {
    if (!crop) return;
    saveBtn.disabled = true; saveBtn.textContent = 'Enregistrement…'; showErr('');
    post({ action: 'save', doc: DOCS[current].id, x: crop.x.toFixed(5), y: crop.y.toFixed(5), size: crop.s.toFixed(5) })
      .then(function (d) {
        // Avatar de l'en-tête remplacé par la nouvelle photo
        var holder = document.getElementById('photo'), old = holder.querySelector('[data-avatar]');
        var pic = new Image(); pic.src = d.url; pic.alt = ''; pic.draggable = false; pic.setAttribute('data-avatar', '');
        pic.className = 'member-thumb vault-avatar vault-avatar--lg';
        old.replaceWith(pic);
        av.close();
        saveBtn.innerHTML = saveHtml; saveBtn.disabled = false;
        document.querySelectorAll('[data-avatar-edit]:not(.vault-head__edit)').forEach(function (b) { b.remove(); });
      })
      .catch(function (e) { showErr(e.message); saveBtn.innerHTML = saveHtml; saveBtn.disabled = false; });
  });
  var del = av.querySelector('[data-avatar-delete]');
  if (del) del.addEventListener('click', function () {
    post({ action: 'delete' }).then(function () { location.reload(); }).catch(function (e) { showErr(e.message); });
  });

  // Arrivée depuis « Définir la photo de profil » (création du dossier) : recadrage ouvert directement
  if (location.hash === '#photo' && !<?= json_encode((bool) $client['avatar_path']) ?>) openAvatar();
})();
</script>

<!-- ==================== AJOUT D'UNE PIÈCE : DÉPÔT DE FICHIER ET CAPTURE PAR TÉLÉPHONE ==================== -->
<?= vault_capture_dialog(true) ?>
<script src="vault/assets/qrcode/qrcode.min.js"></script>
<script>
(function () {
  'use strict';

  var form = document.getElementById('add-doc-form');
  if (!form) return;
  var MAX = parseInt(form.getAttribute('data-max-bytes'), 10);
  var TYPES = { 'image/jpeg': 'JPG', 'image/png': 'PNG', 'application/pdf': 'PDF' };
  var EXT = /\.(jpe?g|png|pdf)$/i;
  var CSRF = form.elements.csrf_token.value;
  var typeSel = document.getElementById('add-doc-type');
  var submit = form.querySelector('[data-add-submit]');
  var el = form.querySelector('[data-add-slot]');
  var s = { input: el.querySelector('input[type=file]'), drop: el.querySelector('[data-drop]'), preview: el.querySelector('[data-preview]'),
            thumb: el.querySelector('[data-thumb]'), name: el.querySelector('[data-name]'), meta: el.querySelector('[data-meta]'), error: el.querySelector('[data-error]'), url: null };
  var SVG = function (p) { return '<svg class="icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' + p + '</svg>'; };
  var ICON_OK = SVG('<path d="m5 12 5 5 9-10"/>'), ICON_PHONE = SVG('<rect x="6" y="2" width="12" height="20" rx="2"/><path d="M11 18h2"/>');
  var ICON_PDF = SVG('<path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8l-5-5Z"/><path d="M14 3v5h5"/>');
  function esc(t) { return String(t).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
  function fmtSize(b) { return b < 1048576 ? Math.max(1, Math.round(b / 1024)) + ' Ko' : (b / 1048576).toFixed(1).replace('.', ',') + ' Mo'; }

  // ---------- Dépôt : clic, glisser-déposer, aperçu, remplacer / retirer (comme le formulaire de nouveau dossier) ----------
  function setError(msg) { s.error.textContent = msg; s.drop.classList.toggle('is-invalid', !!msg); }
  function clear() {
    s.input.value = '';
    if (s.url) { URL.revokeObjectURL(s.url); s.url = null; }
    s.preview.hidden = true; s.drop.hidden = false; s.thumb.innerHTML = ''; s.thumb.className = 'kyc-file__thumb';
    submit.disabled = true;
  }
  function show(file, source) {
    if (s.url) URL.revokeObjectURL(s.url);
    s.thumb.innerHTML = ''; s.thumb.className = 'kyc-file__thumb';
    if (/^image\//.test(file.type)) {
      s.url = URL.createObjectURL(file);
      var img = new Image(); img.src = s.url; img.alt = ''; s.thumb.appendChild(img);
    } else {
      s.thumb.className = 'kyc-file__thumb kyc-file__thumb--pdf';
      s.thumb.innerHTML = ICON_PDF + '<span>PDF</span>';
    }
    s.name.textContent = file.name; s.name.title = file.name;
    s.meta.textContent = (TYPES[file.type] || 'Fichier') + ' · ' + fmtSize(file.size);
    if (source === 'mobile') s.meta.insertAdjacentHTML('afterbegin', '<span class="kyc-file__mobile">' + ICON_PHONE + 'Photo prise au mobile</span> · ');
    s.drop.hidden = true; s.preview.hidden = false;
    setError('');
    submit.disabled = false;
  }
  function check(file) {
    if (!(file.type in TYPES) || !EXT.test(file.name)) return 'Format refusé : seuls JPG, PNG et PDF sont acceptés.';
    if (file.size > MAX) return 'Fichier trop lourd (' + fmtSize(file.size) + ') : 5 Mo au maximum.';
    if (file.size === 0) return 'Le fichier est vide.';
    return '';
  }
  function accept(files, source) {
    if (!files || !files.length) return false;
    if (files.length > 1) { setError('Une seule pièce à la fois.'); return false; }
    var file = files[0], msg = check(file);
    if (msg) { clear(); setError(msg); return false; }
    if (s.input.files[0] !== file) {
      try { var dt = new DataTransfer(); dt.items.add(file); s.input.files = dt.files; }
      catch (e) { setError('Votre navigateur ne gère pas le glisser-déposer : cliquez sur « Choisir un fichier ».'); return false; }
    }
    show(file, source);
    return true;
  }
  s.input.addEventListener('change', function () { s.input.files.length ? accept(s.input.files) : clear(); });
  ['dragenter', 'dragover'].forEach(function (t) { s.drop.addEventListener(t, function (e) { e.preventDefault(); s.drop.classList.add('is-dragover'); }); });
  ['dragleave', 'dragend', 'drop'].forEach(function (t) { s.drop.addEventListener(t, function () { s.drop.classList.remove('is-dragover'); }); });
  s.drop.addEventListener('drop', function (e) { e.preventDefault(); accept(e.dataTransfer.files); });
  el.querySelector('[data-remove]').addEventListener('click', function () { clear(); s.input.focus(); });
  el.querySelector('[data-replace]').addEventListener('click', function () { s.input.click(); });
  form.addEventListener('submit', function (e) {
    if (!s.input.files.length) { e.preventDefault(); setError('Choisissez le fichier de la pièce ou photographiez-la avec un téléphone.'); return; }
    submit.disabled = true;
    submit.lastChild.textContent = ' Enregistrement…';
  });

  // ---------- « Scanner avec un mobile » : un QR code pour la pièce choisie (capture-api.php → capture.php) ----------
  // Type de pièce → pièce de capture (le téléphone affiche son nom ; pièce d'identité : CNI ou passeport)
  var SLOT = { cni_recto: ['doc_identite', 'cni'], passeport: ['doc_identite', 'passeport'], cni_verso: ['doc_verso', 'cni'],
               rccm: ['doc_rccm', 'cni'], statut_entreprise: ['doc_statuts', 'cni'], autre: ['doc_autre', 'cni'] };
  var dlg = document.getElementById('capture-dialog');
  var qrBox = document.getElementById('capture-qr'), statusBox = document.getElementById('capture-status'), list = document.getElementById('capture-steps');
  var cap = { id: null, url: '', end: 0, poll: null, tick: null, run: 0, version: '', received: false, label: '', thumb: null };

  function state(text, tone) { statusBox.querySelector('[data-text]').textContent = text; statusBox.setAttribute('data-tone', tone); }
  function stop() { clearTimeout(cap.poll); clearInterval(cap.tick); cap.poll = cap.tick = null; }
  function expired(msg) {
    stop(); cap.id = null;
    qrBox.classList.add('is-dim');
    statusBox.querySelector('[data-timer]').textContent = '';
    state(msg || 'QR code expiré. Générez-en un nouveau.', 'error');
    dlg.querySelector('[data-capture-renew]').hidden = false;
  }
  function render() {
    list.className = 'cap-steps';
    list.innerHTML = '<li class="cap-step"><span class="cap-step__thumb">' + (cap.thumb ? '<img src="' + cap.thumb + '" alt="">' : '1') + '</span><div class="cap-step__body"><p class="cap-step__label">'
      + esc(cap.label) + '</p>' + (cap.received ? '<span class="cap-step__state is-ok">' + ICON_OK + ' Reçue</span>' : '<span class="cap-step__state">En attente</span>') + '</div></li>';
    document.getElementById('capture-scan').hidden = cap.received;
    dlg.querySelector('[data-capture-validate]').hidden = !cap.received;
    dlg.querySelector('[data-cancel-label]').hidden = cap.received;
    if (cap.received) state('Photo reçue. Vérifiez qu\'elle est nette, puis validez (une photo reprise sur le téléphone remplacera celle-ci).', 'ok');
  }
  function open() {
    var run = ++cap.run;
    stop();
    var map = SLOT[typeSel.value] || SLOT.autre;
    cap.id = null; cap.version = ''; cap.received = false;
    cap.label = typeSel.options[typeSel.selectedIndex].text;
    if (cap.thumb) { URL.revokeObjectURL(cap.thumb); cap.thumb = null; }
    document.getElementById('capture-sub').textContent = 'Pièce : ' + cap.label + '.';
    qrBox.classList.remove('is-dim'); qrBox.innerHTML = '<span class="vault-spin"></span>';
    dlg.querySelector('[data-capture-renew]').hidden = true;
    dlg.querySelector('[data-capture-copy]').hidden = true;
    statusBox.querySelector('[data-timer]').textContent = '';
    state('Préparation du QR code…', 'wait');
    render();
    if (!dlg.open) dlg.showModal();
    var fd = new FormData();
    fd.append('csrf_token', CSRF); fd.append('slots', map[0]); fd.append('piece', map[1]); fd.append('optional', '');
    fetch('vault/capture-api.php?action=create', { method: 'POST', body: fd, credentials: 'same-origin' })
      .then(function (r) { return r.json().then(function (d) { return { ok: r.ok, status: r.status, d: d }; }); })
      .then(function (res) {
        if (run !== cap.run) return;
        if (!res.ok) { expired(res.d.message || (res.status === 401 ? 'Session expirée : reconnectez-vous.' : 'Le QR code n\'a pas pu être créé.')); return; }
        cap.id = res.d.id; cap.url = res.d.url; cap.end = Date.now() + res.d.expires_in * 1000; cap.step = res.d.steps[0].id;
        if (typeof qrcode !== 'function') { expired('Le générateur de QR code n\'a pas pu être chargé.'); return; }
        var qr = qrcode(0, 'M'); qr.addData(cap.url); qr.make();
        qrBox.innerHTML = qr.createSvgTag({ cellSize: 6, margin: 2, scalable: true });
        var svg = qrBox.querySelector('svg'); svg.setAttribute('width', '100%'); svg.setAttribute('height', '100%'); svg.setAttribute('aria-hidden', 'true');
        dlg.querySelector('[data-capture-copy]').hidden = false;
        state('En attente du téléphone…', 'wait');
        tick(); cap.tick = setInterval(tick, 1000);
        poll(run);
      })
      .catch(function () { if (run === cap.run) expired('Connexion au serveur impossible. Réessayez.'); });
  }
  function tick() {
    var sec = Math.max(0, Math.round((cap.end - Date.now()) / 1000));
    statusBox.querySelector('[data-timer]').textContent = Math.floor(sec / 60) + ':' + String(sec % 60).padStart(2, '0');
    if (!sec) expired(cap.received ? 'QR code expiré. La photo reçue reste dans le formulaire.' : null);
  }
  function poll(run) {
    cap.poll = setTimeout(function () {
      if (run !== cap.run || !cap.id) return;
      fetch('vault/capture-api.php?action=status&id=' + cap.id, { cache: 'no-store', credentials: 'same-origin' })
        .then(function (r) { if (r.status === 401) throw new Error('401'); return r.json(); })
        .then(function (d) {
          if (run !== cap.run) return;
          if (d.status === 'expired' || d.status === 'cancelled') { expired(d.status === 'expired' ? null : 'Ce QR code n\'est plus actif. Générez-en un nouveau.'); return; }
          var st = d.steps[0] || {};
          if (st.status === 'uploaded' && st.version && st.version !== cap.version) {
            cap.version = st.version;
            return fetchPhoto(run).then(function () { if (run === cap.run) poll(run); });
          }
          if (!cap.received) state(d.status === 'opened' ? 'Téléphone connecté · photo en cours…' : 'En attente du téléphone…', d.status === 'opened' ? 'live' : 'wait');
          poll(run);
        })
        .catch(function (e) { if (run !== cap.run) return; if (e.message === '401') expired('Session expirée : reconnectez-vous.'); else poll(run); });
    }, 1500);
  }
  function fetchPhoto(run) {
    return fetch('vault/capture-api.php?action=file&id=' + cap.step, { cache: 'no-store', credentials: 'same-origin' })
      .then(function (r) { if (!r.ok) throw new Error('http'); return r.blob(); })
      .then(function (blob) {
        if (run !== cap.run) return;
        var type = blob.type === 'image/png' ? 'image/png' : 'image/jpeg';
        var file = new File([blob], 'photo-mobile-' + typeSel.value.replace(/_/g, '-') + (type === 'image/png' ? '.png' : '.jpg'), { type: type, lastModified: Date.now() });
        if (!accept([file], 'mobile')) { state('Photo refusée : ' + s.error.textContent, 'error'); return; }
        if (cap.thumb) URL.revokeObjectURL(cap.thumb);
        cap.thumb = URL.createObjectURL(file); cap.received = true;
        render();
      })
      .catch(function () { if (run === cap.run) state('La photo n\'a pas pu être récupérée : reprenez-la sur le téléphone.', 'error'); });
  }
  // Fermeture (validation ou annulation) : la session est close côté serveur
  dlg.addEventListener('close', function () {
    cap.run++; stop();
    if (cap.id) {
      var fd = new FormData(); fd.append('csrf_token', CSRF); fd.append('id', cap.id);
      fetch('vault/capture-api.php?action=cancel', { method: 'POST', body: fd, credentials: 'same-origin', keepalive: true }).catch(function () {});
    }
    cap.id = null;
    if (cap.received) submit.focus(); else el.querySelector('[data-mobile]').focus();
  });
  el.querySelector('[data-mobile]').addEventListener('click', open);
  dlg.querySelectorAll('[data-capture-close]').forEach(function (b) { b.addEventListener('click', function () { dlg.close(); }); });
  dlg.querySelector('[data-capture-validate]').addEventListener('click', function () { dlg.close(); });
  dlg.addEventListener('click', function (e) { if (e.target === dlg) dlg.close(); });
  dlg.querySelector('[data-capture-renew]').addEventListener('click', open);
  dlg.querySelector('[data-capture-copy]').addEventListener('click', function () {
    var b = this;
    (navigator.clipboard ? navigator.clipboard.writeText(cap.url) : Promise.reject()).then(function () {
      b.textContent = 'Lien copié'; setTimeout(function () { b.textContent = 'Copier le lien (WhatsApp…)'; }, 1800);
    }, function () { window.prompt('Lien de capture (valable 15 minutes) :', cap.url); });
  });
})();
</script>

<?php dash_footer(); ?>
