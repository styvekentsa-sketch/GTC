<?php
/**
 * Connexion temps réel avec S-Drive (cloud privé de l'entreprise) — administrateurs. Moteur : includes/sdrive.php.
 *   - relier / couper la connexion (code créé dans S-Drive → Tableau de bord → Intégrations) ;
 *   - choisir ce qui est transmis ; envoyer les documents manquants ; relancer les échecs ;
 *   - suivre les échanges en direct (dashboard/sdrive-api.php, assets/js/sdrive-live.js).
 * La sauvegarde hebdomadaire complète reste dans Sauvegardes (dashboard/backups.php).
 */
require_once __DIR__ . '/../includes/dashboard.php';
require_once __DIR__ . '/../includes/sdrive.php';

$user = require_login();
require_role('admin');

const SDRIVE_SWITCHES = [
    'sdrive_documents'        => ['PDF des documents', 'Chaque reçu, facture et courrier est déposé en PDF, rangé par année et par mois.'],
    'sdrive_stream_documents' => ['Reçus, factures et courriers', 'Créations, modifications, changements de statut, suppressions.'],
    'sdrive_stream_shipments' => ['Suivi des colis', 'Dossiers et étapes de transport.'],
    'sdrive_stream_finance'   => ['Taux et caisse', 'Changements de taux, clôtures de caisse.'],
];

if (is_post()) {
    csrf_verify();
    switch (post('op')) {
        case 'connect':
            try {
                $r = sdrive_connect((string) ($_POST['code'] ?? ''));
                activity_log('security', 'sdrive', null, 'Connexion à S-Drive établie', ['dossier' => (string) ($r['folder'] ?? '')]);
                flash('success', 'S-Drive connecté : dossier « ' . ($r['folder'] ?? '') . ' ». Les nouvelles opérations y arrivent en temps réel.');
            } catch (InvalidArgumentException | RuntimeException $e) {
                flash('error', 'Connexion impossible : ' . $e->getMessage() . '.');
            }
            break;
        case 'disconnect':
            sdrive_disconnect();
            activity_log('security', 'sdrive', null, 'Connexion à S-Drive coupée');
            flash('success', 'S-Drive déconnecté. Les fichiers déjà déposés y restent.');
            break;
        case 'toggle':
            $on = sdrive_setting('sdrive_enabled', '1') !== '1';
            settings_save(['sdrive_enabled' => $on ? '1' : '0']);
            activity_log('update', 'sdrive', null, $on ? 'Envois vers S-Drive repris' : 'Envois vers S-Drive suspendus');
            flash('success', $on ? 'Envois repris.' : 'Envois suspendus.');
            break;
        case 'prefs':
            $values = [];
            foreach (array_keys(SDRIVE_SWITCHES) as $k) {
                $values[$k] = isset($_POST[$k]) ? '1' : '0';
            }
            settings_save($values);
            activity_log('update', 'sdrive', null, 'Données transmises à S-Drive modifiées');
            flash('success', 'Choix enregistrés.');
            break;
        case 'backfill':
            $n = sdrive_queue_missing();
            sdrive_flush_after_response();
            flash('success', $n > 0 ? $n . ' document' . ($n > 1 ? 's' : '') . ' en cours d\'envoi.' : 'Tous les documents sont déjà dans S-Drive ou en cours d\'envoi.');
            break;
        case 'retry':
            $n = sdrive_retry_all();
            sdrive_flush_after_response();
            flash('success', $n . ' envoi' . ($n > 1 ? 's' : '') . ' relancé' . ($n > 1 ? 's' : '') . '.');
            break;
    }
    redirect('sdrive.php');
}

$connected = sdrive_connected();
$enabled   = sdrive_setting('sdrive_enabled', '1') === '1';
$state     = sdrive_state();
$beat      = (int) ($state['heartbeat_at'] ?? 0);
$cronOk    = $beat > time() - 600;
[$tone, $label, $text] = sdrive_health();
$n    = sdrive_numbers();
$cron = '* * * * *  php ' . str_replace('\\', '/', (string) realpath(__DIR__ . '/../tools/sdrive-sync.php'));

dash_header('S-Drive', 'sdrive', ['assets/css/sdrive.css']);
?>

<?php if (!$connected): ?>
    <section class="panel sdrive-connect">
        <div>
            <h2 class="panel__title"><?= icon('cloud') ?> Relier le Dashboard à S-Drive</h2>
            <p class="sdrive-lead">Vos reçus, factures et courriers arrivent dans votre cloud dès leur création, et le Dashboard est prévenu de ce qui change dans S-Drive.</p>
            <ol class="sdrive-steps">
                <li>Dans S-Drive, ouvrez <strong>Tableau de bord → Intégrations</strong> et cliquez sur <strong>Connecter une application</strong>.</li>
                <li>Copiez le <strong>code de connexion</strong> affiché (il n'est montré qu'une fois).</li>
                <li>Collez-le ici.</li>
            </ol>
        </div>
        <form method="post" class="form" autocomplete="off">
            <?= csrf_field() ?>
            <input type="hidden" name="op" value="connect">
            <div class="field">
                <label for="sd-code">Code de connexion</label>
                <textarea id="sd-code" name="code" rows="5" required spellcheck="false" autocomplete="off" placeholder="sdc1.…"></textarea>
                <small class="field__hint">Stocké chiffré sur ce serveur.</small>
            </div>
            <button type="submit" class="btn btn--primary btn--block"><?= icon('cloud') ?> Connecter</button>
        </form>
    </section>
<?php else: ?>
<div data-sdrive-live="sdrive-api.php">
    <section class="panel sdrive-status">
        <div class="sdrive-status__main">
            <span class="badge badge--<?= e($tone) ?>" data-sd-badge><?= e($label) ?></span>
            <p data-sd-text><?= e($text) ?></p>
            <p class="cell-sub"><?= e((string) parse_url(sdrive_setting('sdrive_url'), PHP_URL_HOST)) ?> · dossier « <?= e((string) ($state['folder'] ?? '')) ?> »<?php
                if (!empty($state['connected_at'])): ?> · relié le <?= e(date('d/m/Y à H:i', (int) $state['connected_at'])) ?><?php endif; ?></p>
        </div>
        <div class="sdrive-status__actions">
            <form method="post"><?= csrf_field() ?><input type="hidden" name="op" value="toggle">
                <button class="btn btn--ghost btn--sm"><?= $enabled ? 'Suspendre les envois' : 'Reprendre les envois' ?></button></form>
            <form method="post"><?= csrf_field() ?><input type="hidden" name="op" value="disconnect">
                <button class="btn btn--ghost btn--sm" data-confirm="Couper la connexion avec S-Drive ? Les fichiers déjà déposés y restent, mais les envois en attente sont abandonnés."><?= icon('x') ?> Déconnecter</button></form>
        </div>
    </section>

    <section class="stats stats--summary" aria-label="Synchronisation">
        <article class="stat"><span class="stat__icon stat__icon--green"><?= icon('file-check') ?></span>
            <div><p class="stat__label">Documents dans S-Drive</p><p class="stat__value" data-sd="synced"><?= $n['synced'] ?></p>
                <p class="stat__note stat__note--danger" data-sd-note="missing"<?= $n['missing'] ? '' : ' hidden' ?>><span data-sd="missing"><?= $n['missing'] ?></span> supprimé(s) dans S-Drive</p></div></article>
        <article class="stat"><span class="stat__icon stat__icon--blue"><?= icon('send') ?></span>
            <div><p class="stat__label">En attente d'envoi</p><p class="stat__value" data-sd="pending"><?= $n['pending'] ?></p>
                <p class="stat__note stat__note--danger" data-sd-note="failed"<?= $n['failed'] ? '' : ' hidden' ?>><span data-sd="failed"><?= $n['failed'] ?></span> en échec</p></div></article>
        <article class="stat"><span class="stat__icon stat__icon--slate"><?= icon('cloud') ?></span>
            <div><p class="stat__label">Espace utilisé</p><p class="stat__value" data-sd="used"><?= $n['used'] === null ? '—' : e(sdrive_size($n['used'])) ?></p>
                <?php if ($n['quota']): ?><p class="stat__note">sur <?= e(sdrive_size($n['quota'])) ?></p><?php endif; ?></div></article>
    </section>

    <div class="sdrive-grid">
        <section class="panel">
            <header class="panel__head">
                <h2 class="panel__title">Échanges en direct</h2>
                <span class="cell-sub">Actualisé toutes les 4 secondes</span>
            </header>
            <ul class="sdrive-feed" data-sd-feed aria-live="polite"><?= sdrive_feed_html() ?></ul>
        </section>

        <aside class="sdrive-side">
            <form method="post" class="panel form">
                <?= csrf_field() ?>
                <input type="hidden" name="op" value="prefs">
                <h2 class="panel__title">Données transmises</h2>
                <?php foreach (SDRIVE_SWITCHES as $k => [$title, $hint]): ?>
                    <label class="check sdrive-check">
                        <input type="checkbox" name="<?= e($k) ?>" value="1" <?= sdrive_setting($k, '1') === '1' ? 'checked' : '' ?>>
                        <span><strong><?= e($title) ?></strong><small><?= e($hint) ?></small></span>
                    </label>
                <?php endforeach; ?>
                <p class="field__hint">GTC-Vault, comptes, connexions et messages ne sont jamais transmis.</p>
                <button class="btn btn--primary"><?= icon('check') ?> Enregistrer</button>
            </form>

            <section class="panel sdrive-tools">
                <h2 class="panel__title">Documents existants</h2>
                <form method="post"><?= csrf_field() ?><input type="hidden" name="op" value="backfill">
                    <button class="btn btn--ghost btn--block" data-confirm="Envoyer dans S-Drive tous les documents qui n'y sont pas ? Ceux supprimés dans S-Drive y seront remis."><?= icon('refresh') ?> Envoyer les documents manquants</button></form>
                <form method="post" data-sd-note="failed"<?= $n['failed'] ? '' : ' hidden' ?>><?= csrf_field() ?><input type="hidden" name="op" value="retry">
                    <button class="btn btn--ghost btn--block"><?= icon('history') ?> Relancer les envois en échec</button></form>
                <p class="cell-sub">Tâche planifiée :
                    <?php if ($cronOk): ?><span class="badge badge--success">Active</span><?php else: ?><span class="badge badge--warning">À programmer</span><?php endif; ?></p>
                <?php if (!$cronOk): ?>
                    <p class="backup-cron">Pour reprendre seul les envois après une coupure (hPanel → Avancé → Tâches cron) : <code><?= e($cron) ?></code></p>
                <?php endif; ?>
            </section>
        </aside>
    </div>
</div>
<script src="<?= e(asset_url('assets/js/sdrive-live.js', site_root())) ?>" defer></script>
<?php endif; ?>
<?php dash_footer(); ?>
