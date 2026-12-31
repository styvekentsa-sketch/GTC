<?php
/**
 * Statuts WhatsApp et messages personnels aux clients (vœux, remerciements, demande d'avis…), section « Annonces & Vœux ».
 *
 *   client-messages.php               Statut WhatsApp : un texte pour tous les contacts, copié et ouvert dans WhatsApp
 *   client-messages.php?vue=clients   Un message par client :
 *   1. Message : modèle par occasion, texte modifiable, lien facultatif, signature ; aperçu avec le nom du client
 *   2. Clients : répertoire (si le compte y a droit), saisie à la main ou liste collée
 *   3. File d'envoi : un message par client, ouvert dans WhatsApp, Gmail, e-mail ou SMS ; puis historique
 *
 * Règles : includes/client_messages.php · Recherche et suivi : client-messages-api.php · Script : client-messages.js
 * Accès : droit « Statuts et messages » (includes/annonces_access.php). Chacun a sa propre file d'envoi.
 */
require_once __DIR__ . '/../includes/dashboard.php';
require_once __DIR__ . '/../includes/client_messages.php';

$user = require_login();
annonces_require('messages');
$uid = (int) $user['id'];
$directory = annonces_can('repertoire');
$templates = cm_templates();

/* ==========================================================================
   Actions (POST + CSRF)
   ========================================================================== */
if (is_post()) {
    csrf_verify();
    $op = post('op');

    if ($op === 'prepare') {
        $occasion = post('occasion');
        $t = $templates[$occasion] ?? null;
        $m = [
            'occasion'  => $occasion,
            'bonjour'   => in_array(post('bonjour'), CM_HELLOS, true) ? post('bonjour') : 'Bonjour',
            'texte'     => cm_text(post('texte'), CM_BODY_MAX, true),
            'lien'      => isset(CM_LINKS[post('lien')]) ? post('lien') : 'aucun',
            'signature' => cm_text(post('signature'), 120),
            'objet'     => cm_text(post('objet'), 150),
        ];
        $in = json_decode((string) ($_POST['clients'] ?? ''), true);
        $people = cm_recipients(is_array($in) ? $in : []);
        if (!$t || $m['texte'] === '' || !$people) {
            flash('error', !$people ? 'Ajoutez au moins un client avec un téléphone ou un e-mail valide.' : 'Choisissez un modèle et écrivez un message.');
            redirect('client-messages.php?vue=clients');
        }
        $m['objet'] = $m['objet'] !== '' ? $m['objet'] : $t['objet'];
        $skipped = 0;
        if (post('eviter') === '1') {
            $done = cm_already($occasion);
            $keep = array_filter($people, fn ($p) => !isset($done[$p['phone']]) && !isset($done[$p['email']]));
            $skipped = count($people) - count($keep);
            $people = array_values($keep);
        }
        $over = max(0, count($people) - CM_BATCH_MAX);
        $people = array_slice($people, 0, CM_BATCH_MAX);
        if (!$people) {
            flash('error', 'Rien à préparer : ' . ($skipped > 1 ? 'ces clients ont' : 'ce client a') . ' déjà ce message depuis moins de ' . CM_REPEAT_DAYS . ' jours.');
            redirect('client-messages.php?vue=clients');
        }
        $n = cm_prepare($m, $people, $user);
        activity_log('create', 'client_message', null, $t['nom'] . ' : ' . $n . ' client' . ($n > 1 ? 's' : ''));
        flash('success', $n . ' message' . ($n > 1 ? 's prêts' : ' prêt') . ' à envoyer.');
        if ($skipped) {
            flash('info', $skipped . ' client' . ($skipped > 1 ? 's laissés' : ' laissé') . ' de côté : message déjà reçu ou déjà en attente.');
        }
        if ($over) {
            flash('error', $over . ' client' . ($over > 1 ? 's' : '') . ' de trop : ' . CM_BATCH_MAX . ' au maximum par préparation. Préparez le reste ensuite.');
        }
        redirect('client-messages.php?vue=clients#envoi');
    }

    if ($op === 'clear') {
        $rows = db_all("SELECT * FROM client_messages WHERE created_by = ? AND status = 'prepared'", [$uid]);
        cm_delete($rows);
        flash('success', 'File d\'envoi vidée.');
        redirect('client-messages.php?vue=clients');
    }

    $row = db_one('SELECT * FROM client_messages WHERE id = ?', [(int) post('id')]);
    $mine = $row && (int) $row['created_by'] === $uid;
    if ($op === 'remove' && $mine && $row['status'] === 'prepared') {
        cm_delete([$row]);
        flash('success', 'Message retiré de la file d\'envoi.');
        redirect('client-messages.php?vue=clients#envoi');
    }
    if ($op === 'undo' && $mine && $row['status'] === 'sent' && $row['channel'] !== 'statut') {   // sent_at reste : le lien d'avis a pu être envoyé
        db_query("UPDATE client_messages SET status = 'prepared' WHERE id = ?", [(int) $row['id']]);
        flash('success', 'Message remis dans la file d\'envoi.');
        redirect('client-messages.php?vue=clients#envoi');
    }
    if ($op === 'delete' && $row && is_admin()) {
        cm_delete([$row]);
        activity_log('delete', 'client_message', (int) $row['id'], 'Message à ' . ($row['client_name'] ?: 'un client'));
        flash('success', 'Message supprimé de l\'historique.');
        redirect('client-messages.php' . (post('vue') === 'clients' ? '?vue=clients' : '') . '#historique');
    }
    flash('error', 'Action impossible : le message n\'existe plus ou ne vous appartient pas.');
    redirect('client-messages.php?vue=clients');
}

/* ==========================================================================
   Données
   ========================================================================== */
$status = query('vue') !== 'clients';   // vue ouverte par défaut : le statut WhatsApp
if ($status) {
    $templates = array_diff_key($templates, array_flip(CM_STATUS_SKIP));
}
$left  = (int) db_value("SELECT COUNT(*) FROM client_messages WHERE created_by = ? AND status = 'prepared'", [$uid]);
$queue = db_all("SELECT * FROM client_messages WHERE created_by = ? AND status = 'prepared' ORDER BY id LIMIT 31", [$uid]);
$next  = array_shift($queue);

// Historique : les siens ; toute l'équipe avec le droit « Répertoire des clients »
$q      = mb_substr(query('q'), 0, 80);
$where  = $directory ? "(m.status = 'sent' OR m.created_by <> ?)" : "m.status = 'sent' AND m.created_by = ?";
$params = [$uid];
if ($q !== '') {
    $where .= ' AND (m.client_name LIKE ? OR m.client_phone LIKE ? OR m.client_email LIKE ?)';
    $digits = preg_replace('/\D+/', '', $q);
    array_push($params, '%' . $q . '%', '%' . ($digits !== '' ? $digits : $q) . '%', '%' . $q . '%');
}
$perPage = 20;
$total   = (int) db_value("SELECT COUNT(*) FROM client_messages m WHERE {$where}", $params);
$page    = min(max(1, (int) query('page', '1')), max(1, (int) ceil($total / $perPage)));
$history = db_all("SELECT m.*, i.id AS inv, i.review_id, i.opened_at, i.last_opened_at, i.open_count, i.reviewed_at
                   FROM client_messages m LEFT JOIN review_invites i ON i.id = m.invite_id
                   WHERE {$where} ORDER BY COALESCE(m.sent_at, m.created_at) DESC, m.id DESC LIMIT {$perPage} OFFSET " . ($page - 1) * $perPage, $params);

$boot = [
    'api'       => 'client-messages-api.php',
    'csrf'      => csrf_token(),
    'templates' => $templates,
    'first'     => cm_default_template(),
    'site'      => rtrim(GTC_SITE_URL, '/'),
    'review'    => review_invite_link($status ? null : 'lien-personnel'),
    'status'    => $status,
    'statusMax' => CM_STATUS_MAX,
    'max'       => CM_BATCH_MAX,
];
$contact = fn (array $r) => implode(' · ', array_filter([cm_phone_label((string) $r['client_phone']), (string) $r['client_email']]));

/** Bouton d'envoi : ouvre l'application avec le message et note l'envoi (client-messages.js). */
function cm_send_button(array $r, string $channel, string $href, string $class, string $label): string
{
    $icons = ['whatsapp' => 'whatsapp', 'gmail' => 'gmail', 'email' => 'mail', 'sms' => 'phone'];
    return '<a href="' . e($href) . '" class="' . e($class) . '" data-send="' . (int) $r['id'] . '" data-channel="' . e($channel) . '"'
        . (in_array($channel, ['whatsapp', 'gmail'], true) ? ' target="_blank" rel="noopener noreferrer"' : '') . '>' . icon($icons[$channel]) . '<span>' . e($label) . '</span></a>';
}

dash_header($status ? 'Statuts WhatsApp' : 'Messages aux clients', 'annonces', ['assets/css/annonces.css']);
?>
<script>try { if (localStorage.getItem('gtc.annonces.theme') === 'dark') document.documentElement.classList.add('an-dark'); } catch (e) { /* stockage indisponible */ }</script>
<?= annonces_tabs('messages') ?>

<nav class="an-options cm-views" aria-label="Façon d'envoyer">
    <?php foreach ([['client-messages.php', 'whatsapp', 'Statut WhatsApp', 'Un seul texte, vu par tous vos contacts pendant 24 h', $status],
                    ['client-messages.php?vue=clients', 'users', 'Un message par client' . ($left ? ' (' . $left . ' à envoyer)' : ''), 'Avec le nom de chaque client', !$status]] as [$href, $ic, $label, $hint, $on]): ?>
        <a href="<?= e($href) ?>" class="an-option"<?= $on ? ' aria-current="page"' : '' ?>><span class="an-option__icon"><?= icon($ic) ?></span><span class="an-option__text"><strong><?= e($label) ?></strong><small><?= e($hint) ?></small></span></a>
    <?php endforeach; ?>
</nav>

<?php if (!$status): ?>
<!-- ==================== FILE D'ENVOI ==================== -->
<section class="panel cm-queue" id="envoi" aria-labelledby="cm-envoi-titre"<?= $next ? '' : ' hidden' ?>>
<?php if ($next): $links = cm_links($next); $main = array_key_first(array_intersect_key($links, ['whatsapp' => 1, 'gmail' => 1])); ?>
    <div class="panel__head">
        <h2 class="panel__title" id="cm-envoi-titre"><?= $left ?> message<?= $left > 1 ? 's' : '' ?> à envoyer</h2>
        <form method="post"><?= csrf_field() ?><input type="hidden" name="op" value="clear">
            <button type="submit" class="btn btn--ghost btn--sm" data-confirm="Retirer les <?= $left ?> message(s) en attente ? Rien n'est envoyé."><?= icon('trash') ?> Vider la file</button></form>
    </div>
    <div class="cm-next">
        <div>
            <p class="cm-next__name"><strong><?= e($next['client_name'] ?: 'Client sans nom') ?></strong><span class="cell-sub"><?= e($contact($next)) ?></span></p>
            <?= cm_send_button($next, $main, $links[$main], 'btn btn--primary cm-next__main', 'Envoyer sur ' . CM_CHANNELS[$main]) ?>
            <div class="cm-next__more">
                <?php foreach ($links as $ch => $href): if ($ch !== $main) echo cm_send_button($next, $ch, $href, 'btn btn--ghost btn--sm', CM_CHANNELS[$ch]); endforeach; ?>
                <button type="button" class="btn btn--ghost btn--sm" data-copy-message><?= icon('copy') ?> <span>Copier</span></button>
                <button type="button" class="btn btn--ghost btn--sm" data-send="<?= (int) $next['id'] ?>" data-channel="copie"><?= icon('check') ?> <span>Marquer envoyé</span></button>
                <form method="post"><?= csrf_field() ?><input type="hidden" name="op" value="remove"><input type="hidden" name="id" value="<?= (int) $next['id'] ?>">
                    <button type="submit" class="btn btn--ghost btn--sm"><?= icon('x') ?> Retirer</button></form>
            </div>
            <p class="field__hint"><?= $main === 'whatsapp' ? 'WhatsApp s\'ouvre avec le message déjà écrit : appuyez sur envoyer, puis revenez ici pour le client suivant.' : 'Gmail s\'ouvre avec le message déjà écrit : envoyez-le, puis revenez ici pour le client suivant.' ?></p>
        </div>
        <div class="cm-chat"><p class="cm-bubble" data-message-full><?= e($next['message']) ?></p></div>
    </div>
    <?php if ($queue): ?>
        <h3 class="cm-sub">Ensuite</h3>
        <ul class="cm-list">
            <?php foreach ($queue as $r): $l = cm_links($r); $ch = isset($l['whatsapp']) ? 'whatsapp' : 'gmail'; ?>
                <li><span class="cm-list__who"><strong><?= e($r['client_name'] ?: 'Client sans nom') ?></strong><small class="cell-sub"><?= e(CM_TEMPLATES[$r['occasion']][1] ?? $r['occasion']) ?> · <?= e($contact($r)) ?></small></span>
                    <?= cm_send_button($r, $ch, $l[$ch], 'btn btn--ghost btn--sm', 'Envoyer') ?>
                    <form method="post"><?= csrf_field() ?><input type="hidden" name="op" value="remove"><input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
                        <button type="submit" class="icon-btn" title="Retirer de la file" aria-label="Retirer <?= e($r['client_name'] ?: 'ce client') ?> de la file"><?= icon('x') ?></button></form></li>
            <?php endforeach; ?>
        </ul>
        <?php if ($left > 1 + count($queue)): ?><p class="cell-sub">Et <?= $left - 1 - count($queue) ?> de plus, affichés au fur et à mesure.</p><?php endif; ?>
    <?php endif; ?>
<?php endif; ?>
</section>
<?php endif; ?>

<!-- ==================== PRÉPARER ==================== -->
<form method="post" class="an-grid" id="cm-form" novalidate>
    <?= csrf_field() ?>
    <input type="hidden" name="op" value="prepare">
    <input type="hidden" name="occasion" data-occasion>
    <input type="hidden" name="clients" data-clients>
    <div class="cm-col">
        <section class="panel" aria-labelledby="cm-message">
            <h2 class="panel__title" id="cm-message"><?= $status ? 'Le texte du statut' : '1. Le message' ?></h2>
            <div class="an-seg" role="group" aria-label="Type de message" data-groups>
                <?php foreach (CM_GROUPES as $key => $label): ?><button type="button" data-value="<?= e($key) ?>" aria-pressed="false"><?= e($label) ?></button><?php endforeach; ?>
            </div>
            <div class="chips cm-models" role="group" aria-label="Modèle">
                <?php foreach ($templates as $key => $t): ?><button type="button" class="chip" data-template="<?= e($key) ?>" data-group="<?= e($t['groupe']) ?>" aria-pressed="false" hidden><?= e($t['nom']) ?></button><?php endforeach; ?>
            </div>
            <div class="field">
                <label for="cm-texte">Texte</label>
                <textarea id="cm-texte" name="texte" rows="6" maxlength="<?= CM_BODY_MAX ?>"></textarea>
                <small class="field__hint"><?= $status ? 'La salutation, le lien et la signature s\'ajoutent tout seuls.' : 'Le nom du client, le lien et la signature s\'ajoutent tout seuls.' ?> <button type="button" class="an-link" data-restore hidden>Remettre le texte d'origine</button></small>
            </div>
            <fieldset class="an-decors"><legend>Lien dans le message</legend>
                <?php foreach (CM_LINKS as $key => $label): ?><label class="check"><input type="radio" name="lien" value="<?= e($key) ?>"> <?= e($status && $key === 'avis' ? 'Page pour donner son avis' : $label) ?></label><?php endforeach; ?>
            </fieldset>
            <details class="cm-more"><summary><?= $status ? 'Salutation et signature' : 'Salutation, signature et objet de l\'e-mail' ?></summary>
                <div class="form-grid">
                    <div class="field"><label for="cm-bonjour">Salutation</label>
                        <?php if ($status): ?><input id="cm-bonjour" type="text" maxlength="60"><?php else: ?>
                        <select id="cm-bonjour" name="bonjour"><?php foreach (CM_HELLOS as $h): ?><option><?= e($h) ?></option><?php endforeach; ?></select><?php endif; ?></div>
                    <div class="field"><label for="cm-signature">Signature</label><input id="cm-signature" name="signature" type="text" maxlength="120"></div>
                    <?php if (!$status): ?><div class="field field--full"><label for="cm-objet">Objet de l'e-mail</label><input id="cm-objet" name="objet" type="text" maxlength="150"></div><?php endif; ?>
                </div>
            </details>
        </section>

        <?php if (!$status): ?>
        <section class="panel" aria-labelledby="cm-clients">
            <h2 class="panel__title" id="cm-clients">2. Les clients</h2>
            <?php if ($directory): ?>
                <div class="field cm-search">
                    <label for="cm-q">Chercher un client enregistré</label>
                    <input id="cm-q" type="search" placeholder="Nom ou téléphone" autocomplete="off" data-search>
                    <ul class="cm-results" data-results hidden></ul>
                </div>
                <button type="button" class="btn btn--ghost btn--sm" data-add-all><?= icon('users') ?> <span>Ajouter tous les clients enregistrés</span></button>
            <?php endif; ?>
            <div class="cm-manual">
                <div class="field"><label for="cm-nom">Nom du client</label><input id="cm-nom" type="text" maxlength="<?= CM_NAME_MAX ?>" placeholder="Ex. M. Kamga" autocomplete="off"></div>
                <div class="field"><label for="cm-tel">WhatsApp</label><input id="cm-tel" type="tel" maxlength="30" placeholder="6 XX XX XX XX" autocomplete="off"></div>
                <div class="field"><label for="cm-mail">E-mail <small class="field__hint">(facultatif)</small></label><input id="cm-mail" type="email" maxlength="150" autocomplete="off"></div>
                <button type="button" class="btn btn--ghost" data-add><?= icon('plus') ?> <span>Ajouter</span></button>
            </div>
            <details class="cm-more"><summary>Coller une liste de clients</summary>
                <div class="field"><label for="cm-liste">Un client par ligne : nom, puis téléphone</label>
                    <textarea id="cm-liste" rows="4" placeholder="M. Kamga ; 6 XX XX XX XX"></textarea></div>
                <button type="button" class="btn btn--ghost btn--sm" data-add-list><?= icon('plus') ?> Ajouter la liste</button>
            </details>
            <p class="cm-error" role="alert" data-error hidden></p>
            <div class="cm-picked" data-picked-box hidden>
                <p class="cm-sub"><span data-count></span> <button type="button" class="an-link" data-clear>Tout retirer</button></p>
                <ul class="cm-tags" data-picked></ul>
            </div>
            <label class="check"><input type="checkbox" name="eviter" value="1" checked> Ne pas renvoyer le même message à un client qui l'a déjà depuis moins de <?= CM_REPEAT_DAYS ?> jours</label>
        </section>
        <?php endif; ?>
    </div>

    <section class="panel an-preview" aria-labelledby="cm-apercu">
        <h2 class="panel__title" id="cm-apercu">Aperçu</h2>
        <?php if ($status): ?>
        <div class="cm-status" data-status-frame><div class="cm-status__bar" aria-hidden="true"></div><p class="cm-status__text" data-preview></p></div>
        <p class="field__hint cm-count" data-length></p>
        <a href="https://wa.me/" target="_blank" rel="noopener noreferrer" class="btn btn--primary cm-submit" data-publish><?= icon('whatsapp') ?> <span>Publier dans mon statut</span></a>
        <div class="cm-next__more">
            <button type="button" class="btn btn--ghost btn--sm" data-copy-status><?= icon('copy') ?> <span>Copier le texte</span></button>
            <button type="button" class="btn btn--ghost btn--sm" data-share-status hidden><?= icon('share') ?> <span>Autres applications</span></button>
            <?php if (annonces_can('flyers')): ?><a href="annonces.php" class="btn btn--ghost btn--sm"><?= icon('image') ?> <span>Mettre un flyer en statut</span></a><?php endif; ?>
        </div>
        <p class="field__hint" data-help></p>
        <?php else: ?>
        <div class="cm-chat"><p class="cm-bubble" data-preview></p></div>
        <button type="submit" class="btn btn--primary cm-submit" data-submit disabled><?= icon('send') ?> <span>Ajoutez un client</span></button>
        <p class="field__hint">Rien ne part tout de suite. Vous envoyez ensuite chaque message d'un clic : WhatsApp demande une confirmation par client.</p>
        <?php endif; ?>
    </section>
</form>

<!-- ==================== HISTORIQUE ==================== -->
<section class="panel" id="historique" aria-labelledby="cm-histo">
    <div class="panel__head">
        <h2 class="panel__title" id="cm-histo">Statuts et messages envoyés</h2>
        <?php if ($total || $q !== ''): ?>
        <form method="get" action="client-messages.php#historique" class="filters" role="search"><?php if (!$status): ?><input type="hidden" name="vue" value="clients"><?php endif; ?><div class="search"><?= icon('search') ?>
            <label class="visually-hidden" for="q">Rechercher</label><input id="q" name="q" type="search" placeholder="Nom, téléphone…" value="<?= e($q) ?>"></div></form>
        <?php endif; ?>
    </div>
    <?php if (!$history): ?>
        <p class="empty"><?= $q !== '' ? 'Aucun message ne correspond à cette recherche.' : 'Aucun message envoyé pour le moment.' ?></p>
    <?php else: ?>
        <div class="table-wrap"><table class="table table--hover table--stack table--card-menu">
            <thead><tr><th>Client</th><th>Message</th><th>Envoi</th><th>Suivi</th><th class="actions"><span class="visually-hidden">Actions</span></th></tr></thead>
            <tbody>
            <?php foreach ($history as $r): $mine = (int) $r['created_by'] === $uid; $l = cm_links($r); $id = (int) $r['id']; ?>
                <tr>
                    <td data-label="Client"><span class="cell-stack"><strong><?= e($r['client_name'] ?: 'Sans nom') ?></strong><small class="cell-sub"><?= e($r['channel'] === 'statut' ? mb_strimwidth((string) $r['message'], 0, 90, '…') : $contact($r)) ?></small></span></td>
                    <td data-label="Message"><?= e(CM_TEMPLATES[$r['occasion']][1] ?? $r['occasion']) ?></td>
                    <td data-label="Envoi"><span class="cell-stack"><?= $r['status'] === 'sent' ? e(CM_CHANNELS[$r['channel']] === 'Copie' ? 'À la main' : CM_CHANNELS[$r['channel']]) . ', ' . e(fdate($r['sent_at'], true)) : 'Pas encore envoyé' ?><small class="cell-sub">par <?= e($r['created_by_name']) ?></small></span></td>
                    <td data-label="Suivi"><?= $r['inv'] ? review_invite_status_html($r) : '—' ?></td>
                    <td class="actions"><?= $r['channel'] === 'statut' && !is_admin() ? '' : action_menu(array_values(array_filter([
                        isset($l['whatsapp']) ? ['link', 'Rouvrir dans WhatsApp', $l['whatsapp'], 'whatsapp', ['target' => '_blank']] : [],
                        isset($l['gmail']) ? ['link', 'Rouvrir dans Gmail', $l['gmail'], 'gmail', ['target' => '_blank']] : [],
                        $mine && $r['status'] === 'sent' && $r['channel'] !== 'statut' ? ['post', 'Remettre à envoyer', 'history', ['op' => 'undo', 'id' => $id], null] : [],
                        is_admin() && $l ? ['sep'] : [],
                        is_admin() ? ['post', 'Supprimer', 'trash', ['op' => 'delete', 'id' => $id, 'vue' => $status ? '' : 'clients'], 'Supprimer ce message de l\'historique ?', 'danger' => true] : [],
                    ])), 'Actions du message à ' . ($r['client_name'] ?: 'ce client')) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody></table></div>
        <?= pagination($total, $page, $perPage, array_filter(['vue' => $status ? '' : 'clients', 'q' => $q])) ?>
    <?php endif; ?>
</section>

<script type="application/json" id="cm-boot"><?= json_encode($boot, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
<script src="<?= e(asset_url('assets/js/client-messages.js', site_root())) ?>" defer></script>
<?php dash_footer(); ?>
