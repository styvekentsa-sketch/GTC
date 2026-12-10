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
require_once __DIR__ . '/../includes/sdrive_vault.php';   // dossiers KYC, archives chiffrées
require_once __DIR__ . '/../includes/sdrive_box.php';     // fichiers de la Boîte à documents

$user = require_login();
require_role('admin');

const SDRIVE_SWITCHES = [
    'sdrive_documents'        => ['PDF des documents', 'Chaque reçu, facture et courrier est déposé en PDF, rangé par année et par mois.'],
    'sdrive_stream_documents' => ['Reçus, factures et courriers', 'Créations, modifications, changements de statut, suppressions.'],
    'sdrive_stream_shipments' => ['Suivi des colis', 'Dossiers et étapes de transport.'],
    'sdrive_stream_finance'   => ['Taux et caisse', 'Changements de taux, clôtures de caisse.'],
];

/** Le mot de passe saisi est-il celui du compte connecté ? (échec inscrit au journal) */
function sdrive_confirm_password(array $user): bool
{
    $ok = password_verify((string) ($_POST['account_password'] ?? ''), (string) db_value('SELECT password FROM users WHERE id = ?', [$user['id']]));
    if (!$ok) {
        sleep(1);   // ralentit les essais
        activity_log('security', 'sdrive', null, 'Mot de passe des archives GTC-Vault : accès refusé');
        flash('error', 'Mot de passe de votre compte incorrect.');
    }
    return $ok;
}

$vaultPassword = null;   // affiché une fois, sur cette réponse seulement (jamais en session)

if (is_post()) {
    csrf_verify();
    switch (post('op')) {
        case 'vault_on':
            try {
                $n = sdrive_vault_enable();
                sdrive_flush_after_response();
                activity_log('security', 'sdrive', null, 'Transmission de GTC-Vault activée', ['dossiers' => $n, 'format' => 'archives chiffrées AES-256']);
                flash('success', 'GTC-Vault est transmis à S-Drive, chiffré (' . $n . ' dossier' . ($n > 1 ? 's' : '') . ' en cours d\'envoi). Affichez le mot de passe des archives et gardez-le en lieu sûr.');
            } catch (RuntimeException $e) {
                flash('error', $e->getMessage());
            }
            break;
        case 'vault_off':
            settings_save(['sdrive_vault' => '0']);
            $n = isset($_POST['remove']) ? sdrive_vault_remove_all() : 0;
            sdrive_flush_after_response();
            activity_log('security', 'sdrive', null, 'Transmission de GTC-Vault désactivée', ['retirés de S-Drive' => $n]);
            flash('success', 'GTC-Vault n\'est plus transmis.' . (isset($_POST['remove']) ? ' ' . $n . ' dossier' . ($n > 1 ? 's' : '') . ' en cours de retrait (corbeille S-Drive, 30 jours).' : ' Les archives déjà déposées restent dans S-Drive.'));
            break;
        case 'vault_show':
            if (sdrive_confirm_password($user)) {
                activity_log('security', 'sdrive', null, 'Mot de passe des archives GTC-Vault affiché');
                $vaultPassword = sdrive_secret('sdrive_vault_secret');
            }
            break;
        case 'vault_renew':
            if (sdrive_confirm_password($user)) {
                $n = sdrive_vault_renew();
                sdrive_flush_after_response();
                activity_log('security', 'sdrive', null, 'Mot de passe des archives GTC-Vault changé', ['dossiers renvoyés' => $n]);
                $vaultPassword = sdrive_secret('sdrive_vault_secret');
            }
            break;
        case 'box_on':
            settings_save(['sdrive_box' => '1', 'sdrive_box_seeded' => '1']);
            $n = sdrive_box_queue_all();
            sdrive_flush_after_response();
            activity_log('update', 'sdrive', null, 'Copie de la Boîte à documents dans S-Drive activée', ['fichiers' => $n]);
            flash('success', 'La Boîte à documents est copiée dans S-Drive' . ($n ? ' : ' . $n . ' fichier' . ($n > 1 ? 's' : '') . ' en cours d\'envoi.' : '.'));
            break;
        case 'box_off':
            settings_save(['sdrive_box' => '0']);
            $n = isset($_POST['remove']) ? sdrive_box_remove_all() : 0;
            if (!isset($_POST['remove'])) {   // envois en attente abandonnés, copies déjà faites conservées
                db_query("DELETE FROM sdrive_outbox WHERE kind = 'document' AND type = 'document.upload' AND entity = 'box_file' AND status IN ('pending', 'failed')");
            }
            sdrive_flush_after_response();
            activity_log('update', 'sdrive', null, 'Copie de la Boîte à documents dans S-Drive désactivée', ['retirés de S-Drive' => $n]);
            flash('success', 'La Boîte à documents n\'est plus copiée.' . (isset($_POST['remove']) ? ' ' . $n . ' fichier' . ($n > 1 ? 's' : '') . ' en cours de retrait (corbeille S-Drive, 30 jours).' : ' Les copies déjà déposées restent dans S-Drive.'));
            break;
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
    if ($vaultPassword === null) {
        redirect('sdrive.php');
    }
}

$connected = sdrive_connected();
$enabled   = sdrive_setting('sdrive_enabled', '1') === '1';
$state     = sdrive_state();
$beat      = (int) ($state['heartbeat_at'] ?? 0);
$cronOk    = $beat > time() - 600;
[$tone, $label, $text] = sdrive_health();
$n    = sdrive_numbers();
$vaultOn    = sdrive_vault_enabled();
$vaultCount = (int) db_value("SELECT COUNT(*) FROM sdrive_documents WHERE entity = 'kyc_client' AND status = 'synced'");
$vaultTotal = (int) db_value('SELECT COUNT(*) FROM clients');
if ($connected && sdrive_box_seed() > 0) {   // première visite après la mise à jour : les fichiers déjà rangés partent
    sdrive_flush_after_response();
}
$boxOn = sdrive_box_enabled();
$boxN  = sdrive_box_numbers();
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
                <p class="field__hint">Comptes, connexions et messages ne sont jamais transmis.</p>
                <button class="btn btn--primary"><?= icon('check') ?> Enregistrer</button>
            </form>

            <section class="panel sdrive-tools" id="vault">
                <header class="panel__head"><h2 class="panel__title">GTC-Vault (KYC)</h2>
                    <?php if ($vaultOn): ?><span class="badge badge--success">Transmis, chiffré</span><?php else: ?><span class="badge badge--muted">Non transmis</span><?php endif; ?></header>
                <?php if ($vaultPassword !== null): ?>
                    <div class="sdrive-secret" role="status">
                        <strong>Mot de passe des archives</strong>
                        <code><?= e($vaultPassword) ?></code>
                        <small>Notez-le en lieu sûr, hors de S-Drive. Il disparaît en quittant cette page.</small>
                    </div>
                <?php endif; ?>
                <?php if (!$vaultOn): ?>
                    <p class="cell-sub">Chaque dossier client (fiche, pièces d'identité, photo) est déposé dans une archive ZIP chiffrée AES-256. Un dossier supprimé ici est aussi retiré de S-Drive.</p>
                    <form method="post"><?= csrf_field() ?><input type="hidden" name="op" value="vault_on">
                        <button class="btn btn--primary btn--block" data-confirm="Transmettre les <?= $vaultTotal ?> dossier(s) KYC à S-Drive, en archives chiffrées ?"><?= icon('lock') ?> Transmettre GTC-Vault</button></form>
                <?php else: ?>
                    <p class="cell-sub"><?= $vaultCount ?> dossier<?= $vaultCount > 1 ? 's' : '' ?> sur <?= $vaultTotal ?> dans « <?= e(SDRIVE_VAULT_FOLDER) ?> ». Les archives s'ouvrent avec 7-Zip ou WinRAR.</p>
                <?php endif; ?>
                <?php if ($vaultOn || $vaultCount > 0): ?>
                    <form method="post" class="form" autocomplete="off">
                        <?= csrf_field() ?>
                        <div class="field">
                            <label for="sd-pw">Votre mot de passe GTC</label>
                            <input id="sd-pw" name="account_password" type="password" required autocomplete="current-password">
                        </div>
                        <button class="btn btn--ghost btn--block" name="op" value="vault_show"><?= icon('eye') ?> Afficher le mot de passe des archives</button>
                        <?php if ($vaultOn): ?><button class="btn btn--ghost btn--block" name="op" value="vault_renew" data-confirm="Créer un nouveau mot de passe et renvoyer toutes les archives ? Les copies déjà téléchargées gardent l'ancien."><?= icon('refresh') ?> Changer ce mot de passe</button><?php endif; ?>
                    </form>
                    <form method="post">
                        <?= csrf_field() ?>
                        <input type="hidden" name="op" value="vault_off">
                        <label class="check"><input type="checkbox" name="remove" value="1"> <span>Retirer aussi les archives de S-Drive</span></label>
                        <button class="btn btn--ghost btn--block" data-confirm="Arrêter la transmission de GTC-Vault ?"><?= icon('x') ?> <?= $vaultOn ? 'Arrêter la transmission' : 'Appliquer' ?></button>
                    </form>
                <?php endif; ?>
            </section>

            <section class="panel sdrive-tools" id="boite">
                <header class="panel__head"><h2 class="panel__title">Boîte à documents</h2>
                    <?php if ($boxOn): ?><span class="badge badge--success">Copie automatique</span><?php else: ?><span class="badge badge--muted">Non copiée</span><?php endif; ?></header>
                <?php if ($boxOn): ?>
                    <p class="cell-sub">Chaque fichier rangé dans la boîte est copié dans « <?= e(SDRIVE_BOX_FOLDER) ?> », avec les mêmes dossiers. Renommé, déplacé ou compressé : la copie suit. Supprimé : la copie part à la corbeille de S-Drive.</p>
                    <p class="sdrive-box-count"><strong><?= $boxN['synced'] ?></strong> fichier<?= $boxN['synced'] > 1 ? 's' : '' ?> sur <?= $boxN['total'] ?> dans S-Drive<?php if ($boxN['pending']): ?> · <?= $boxN['pending'] ?> en cours d'envoi<?php endif; ?></p>
                    <form method="post">
                        <?= csrf_field() ?>
                        <input type="hidden" name="op" value="box_off">
                        <label class="check"><input type="checkbox" name="remove" value="1"> <span>Retirer aussi les copies de S-Drive</span></label>
                        <button class="btn btn--ghost btn--block" data-confirm="Arrêter la copie de la Boîte à documents dans S-Drive ?"><?= icon('x') ?> Arrêter la copie</button>
                    </form>
                <?php else: ?>
                    <p class="cell-sub">Les <?= $boxN['total'] ?> fichier<?= $boxN['total'] > 1 ? 's' : '' ?> de la boîte ne sont pas copiés dans S-Drive.</p>
                    <form method="post"><?= csrf_field() ?><input type="hidden" name="op" value="box_on">
                        <button class="btn btn--primary btn--block"><?= icon('cloud') ?> Copier la Boîte dans S-Drive</button></form>
                <?php endif; ?>
            </section>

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
