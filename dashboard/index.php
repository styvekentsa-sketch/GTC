<?php
/**
 * Accueil du Dashboard — Hub.
 *
 *   1. Bandeau d'accueil : salutation, recherche globale, actions rapides (selon les droits du rôle) ;
 *   2. Chiffres clés : encaissé du mois (comparé au mois précédent), reçus du jour, à encaisser, messages ;
 *   3. « À traiter » : alertes affichées seulement s'il y a quelque chose à faire (retards, KYC à valider,
 *      sauvegarde ancienne, imprimante hors ligne) ;
 *   4. Modules regroupés par famille (dash_modules(), selon le rôle), avec un compteur vivant par module ;
 *   5. Derniers reçus, graphique sur 6 mois ; à droite : messages du site, fréquentation, imprimantes.
 */

// Serveur de développement lancé depuis dashboard\ : ce fichier reçoit aussi les adresses des CSS, images et pages du
// site, servies par includes/dev-router.php (sans effet sur un serveur correctement configuré)
require_once __DIR__ . '/../includes/dev-router.php';
if (($devPage = dev_route()) !== null) {
    require $devPage;
    exit;
}

require_once __DIR__ . '/../includes/dashboard.php';
require_once __DIR__ . '/../includes/courriers.php';   // courrier_long_date()
require_once __DIR__ . '/../includes/messages.php';    // messages_panel_html()

$user = require_login();
if ($user['role'] === 'secretaire') {
    redirect('messages.php');   // Secrétaire / Accueil : la messagerie est sa page d'accueil
}
require_roles(OPERATION_ROLES);

/** Valeur d'une requête de comptage, 0 si la table n'existe pas encore (installation incomplète). */
function hub_count(string $sql, array $params = []): int
{
    try {
        return (int) db_value($sql, $params);
    } catch (Throwable $e) {
        return 0;
    }
}

/** Petite courbe (SVG) d'une série de valeurs : ligne + aire dégradée. */
function hub_spark(array $values, string $tone): string
{
    $n = count($values);
    if ($n < 2) {
        return '';
    }
    $max = max($values) ?: 1;
    $w = 120;
    $h = 36;
    $pts = [];
    foreach (array_values($values) as $i => $v) {
        $pts[] = round($i / ($n - 1) * $w, 1) . ',' . round($h - 3 - ($v / $max) * ($h - 6), 1);
    }
    $line = implode(' ', $pts);
    $id = 'sp-' . $tone;
    return '<svg class="hx-spark hx-spark--' . e($tone) . '" viewBox="0 0 ' . $w . ' ' . $h . '" preserveAspectRatio="none" aria-hidden="true">'
        . '<defs><linearGradient id="' . $id . '" x1="0" x2="0" y1="0" y2="1"><stop offset="0" stop-color="currentColor" stop-opacity=".22"/><stop offset="1" stop-color="currentColor" stop-opacity="0"/></linearGradient></defs>'
        . '<polygon points="0,' . $h . ' ' . $line . ' ' . $w . ',' . $h . '" fill="url(#' . $id . ')"/>'
        . '<polyline points="' . $line . '" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" vector-effect="non-scaling-stroke"/></svg>';
}

// ---------- Statistiques ----------
$today      = date('Y-m-d');
$monthStart = date('Y-m-01');
// Même période du mois précédent (du 1er au même jour, borné à la fin du mois) : comparaison honnête en cours de mois
$prevStart  = date('Y-m-01', strtotime('first day of last month'));
$prevEnd    = date('Y-m-d', min(strtotime(date('Y-m-t', strtotime($prevStart))), strtotime($prevStart . ' +' . (date('j') - 1) . ' days')));

$stats = [
    'invoices_month' => (int) db_value('SELECT COUNT(*) FROM invoices WHERE issue_date >= ?', [$monthStart]),
    'pending'        => (int) db_value("SELECT COUNT(*) FROM invoices WHERE status = 'pending'"),
    'overdue'        => (int) db_value("SELECT COUNT(*) FROM invoices WHERE status = 'pending' AND due_date IS NOT NULL AND due_date < ?", [$today]),
    'paid_xaf_month' => (float) db_value("SELECT COALESCE(SUM(amount_given), 0) FROM invoices WHERE status = 'paid' AND source_currency = 'XAF' AND issue_date >= ?", [$monthStart]),
    'paid_xaf_prev'  => (float) db_value("SELECT COALESCE(SUM(amount_given), 0) FROM invoices WHERE status = 'paid' AND source_currency = 'XAF' AND issue_date BETWEEN ? AND ?", [$prevStart, $prevEnd]),
    // Factures commerciales, proformas et devis émis ce mois (hors annulés)
    'commercial_month' => (int) db_value("SELECT COUNT(*) FROM commercial_invoices WHERE issue_date >= ? AND status <> 'cancelled'", [$monthStart]),
    'unread'         => can_access_messages() ? (int) db_value("SELECT COUNT(*) FROM messages WHERE status = 'unread'") : 0,
];
$delta = $stats['paid_xaf_prev'] > 0 ? (int) round(($stats['paid_xaf_month'] - $stats['paid_xaf_prev']) / $stats['paid_xaf_prev'] * 100) : null;

// ---------- Synthèse : visiteurs du site & reçus du jour ----------
$summary = [
    'visitors_total' => hub_count('SELECT COUNT(*) FROM site_visits'),
    'visitors_today' => hub_count('SELECT COUNT(*) FROM site_visits WHERE visit_date = ?', [$today]),
    'invoices_today' => (int) db_value('SELECT COUNT(*) FROM invoices WHERE issue_date = ?', [$today]),
];

// ---------- Séries des 14 derniers jours (courbes des chiffres clés) et visites des 7 derniers jours ----------
$days = [];
for ($i = 13; $i >= 0; $i--) {
    $days[date('Y-m-d', strtotime("-{$i} days"))] = ['n' => 0, 'paid' => 0.0];
}
foreach (db_all("SELECT issue_date, status, source_currency, amount_given FROM invoices WHERE issue_date >= ?", [array_key_first($days)]) as $r) {
    $d = substr((string) $r['issue_date'], 0, 10);
    if (isset($days[$d])) {
        $days[$d]['n']++;
        if ($r['status'] === 'paid' && $r['source_currency'] === 'XAF') {
            $days[$d]['paid'] += (float) $r['amount_given'];
        }
    }
}
$visits = [];
for ($i = 6; $i >= 0; $i--) {
    $visits[date('Y-m-d', strtotime("-{$i} days"))] = 0;
}
try {
    foreach (db_all('SELECT visit_date, COUNT(*) AS n FROM site_visits WHERE visit_date >= ? GROUP BY visit_date', [array_key_first($visits)]) as $r) {
        if (isset($visits[$r['visit_date']])) {
            $visits[$r['visit_date']] = (int) $r['n'];
        }
    }
} catch (Throwable $e) {
    // table des visites absente : fréquentation à zéro
}
$maxVisit = max(1, ...array_values($visits));
$dayNames = ['Dim.', 'Lun.', 'Mar.', 'Mer.', 'Jeu.', 'Ven.', 'Sam.'];

// ---------- Graphique : reçus sur 6 mois ----------
$months = [];
for ($i = 5; $i >= 0; $i--) {
    $key = date('Y-m', strtotime("first day of -{$i} month"));
    $months[$key] = ['total' => 0, 'paid' => 0];
}
$rows = db_all('SELECT issue_date, status FROM invoices WHERE issue_date >= ?', [array_key_first($months) . '-01']);
foreach ($rows as $r) {
    $key = substr($r['issue_date'], 0, 7);
    if (isset($months[$key])) {
        $months[$key]['total']++;
        if ($r['status'] === 'paid') {
            $months[$key]['paid']++;
        }
    }
}
$maxBar = max(1, ...array_column($months, 'total'));
$monthNames = ['01' => 'Janv.', '02' => 'Févr.', '03' => 'Mars', '04' => 'Avr.', '05' => 'Mai', '06' => 'Juin',
               '07' => 'Juil.', '08' => 'Août', '09' => 'Sept.', '10' => 'Oct.', '11' => 'Nov.', '12' => 'Déc.'];

// ---------- Listes ----------
$recentInvoices = db_all('SELECT id, invoice_number, client_name, operation_type, receipt_mode, amount_given, source_currency, amount_received, target_currency, status, issue_date FROM invoices ORDER BY id DESC LIMIT 10');
$invoiceCount   = (int) db_value('SELECT COUNT(*) FROM invoices');
$printers       = db_all('SELECT printer_name, printer_location, is_default, last_status, last_checked_at FROM printers WHERE is_active = 1 ORDER BY is_default DESC, printer_name LIMIT 5');
$printersOff    = count(array_filter($printers, fn ($p) => $p['last_status'] === 'offline'));

$modules = dash_modules() + ['settings' => is_admin()
    ? ['href' => 'settings.php', 'icon' => 'settings', 'title' => 'Paramètres & BDD', 'desc' => 'Entreprise, sauvegardes, système', 'tone' => 'green']
    : ['href' => 'settings.php', 'icon' => 'settings', 'title' => 'Paramètres', 'desc' => 'Mon profil et mot de passe', 'tone' => 'green']];

// ---------- Compteurs vivants des modules et alertes « À traiter » ----------
$vaultRelative = isset($modules['vault']) && !preg_match('#^https?://#i', (string) $modules['vault']['href']);
$kycPending = isset($modules['vault']) && vault_can('verify', $user)
    ? hub_count("SELECT COUNT(*) FROM clients WHERE review_status = 'pending' AND archived_at IS NULL") : 0;
$shipActive = isset($modules['shipments']) ? hub_count("SELECT COUNT(*) FROM shipments WHERE status <> 'delivered'") : 0;
$reviewsPending = isset($modules['reviews']) ? hub_count("SELECT COUNT(*) FROM reviews WHERE status = 'pending'") : 0;
$annonce = isset($modules['annonces']) ? (string) (function (): string {
    try {
        return (string) db_value('SELECT status FROM annonces ORDER BY id DESC LIMIT 1');
    } catch (Throwable) {
        return '';
    }
})() : '';
$lastBackup = null;
if (isset($modules['backups'])) {
    try {
        require_once __DIR__ . '/../includes/backup.php';
        $lastBackup = backup_list(null, array_keys(BACKUP_KINDS))[0]['time'] ?? 0;
    } catch (Throwable $e) {
        $lastBackup = null;
    }
}
$backupAge = $lastBackup ? (int) floor((time() - $lastBackup) / 86400) : null;

$counters = [
    'invoices'   => $summary['invoices_today'] ? [$summary['invoices_today'] . ' aujourd\'hui', 'blue'] : null,
    'commercial' => [$stats['commercial_month'] . ' ce mois', 'muted'],
    'shipments'  => $shipActive ? [$shipActive . ' en cours', 'green'] : null,
    'vault'      => $kycPending ? [$kycPending . ' à valider', 'gold'] : null,
    'reviews'    => $reviewsPending ? [$reviewsPending . ' à modérer', 'gold'] : null,
    'annonces'   => ['pending' => ['À valider', 'gold'], 'approved' => ['À publier', 'green']][$annonce] ?? null,
    'backups'    => $lastBackup === null ? null : ($lastBackup === 0 ? ['Aucune', 'red'] : [$backupAge === 0 ? 'Aujourd\'hui' : 'Il y a ' . $backupAge . ' j', $backupAge > 3 ? 'red' : 'muted']),
];

$alerts = [];
// Caisse : journées passées non clôturées (includes/cash_reminder.php), pour les rôles qui valident la clôture
if (closing_reminder_for($user)) {
    $cp = closing_pending();
    $alerts[] = ['tone' => 'red', 'icon' => 'wallet', 'href' => 'cash-closing.php?date=' . $cp[0]['date'],
                 'text' => count($cp) === 1 ? 'Caisse du ' . fdate($cp[0]['date']) . ($cp[0]['state'] === 'changed' ? ' modifiée après clôture' : ' non clôturée')
                                            : count($cp) . ' journées de caisse à clôturer',
                 'cta' => in_array($user['role'], CLOSING_VALIDATORS, true) ? 'Clôturer' : 'Voir la caisse'];
}
if ($stats['overdue']) {
    $alerts[] = ['tone' => 'red', 'icon' => 'clock', 'href' => 'invoices.php?action=list',
                 'text' => $stats['overdue'] . ' reçu' . ($stats['overdue'] > 1 ? 's' : '') . ' en retard de paiement', 'cta' => 'Voir les reçus'];
}
if ($kycPending && $vaultRelative) {
    $alerts[] = ['tone' => 'gold', 'icon' => 'vault', 'href' => 'vault/clients.php?etat=provisoires',
                 'text' => $kycPending . ' dossier' . ($kycPending > 1 ? 's' : '') . ' KYC provisoire' . ($kycPending > 1 ? 's' : '') . ' à valider', 'cta' => 'Contrôler'];
}
if ($lastBackup !== null && ($lastBackup === 0 || $backupAge > 3)) {
    $alerts[] = ['tone' => 'red', 'icon' => 'archive', 'href' => 'backups.php',
                 'text' => $lastBackup === 0 ? 'Aucune sauvegarde de la base de données' : 'Dernière sauvegarde il y a ' . $backupAge . ' jours', 'cta' => 'Sauvegarder'];
}
if ($printersOff) {
    $alerts[] = ['tone' => 'gold', 'icon' => 'printer', 'href' => is_admin() ? 'settings.php#systeme' : null,
                 'text' => $printersOff . ' imprimante' . ($printersOff > 1 ? 's' : '') . ' hors ligne', 'cta' => 'Vérifier'];
}

// ---------- Familles de modules (une couleur par famille, communes au menu latéral : DASH_FAMILIES) ----------
$groups = dash_group_modules($modules);

// ---------- Actions rapides (selon les droits) ----------
$quick = [];
if (isset($modules['invoices']))   { $quick[] = ['invoices.php?action=new', 'receipt', 'Nouveau reçu']; }
if (isset($modules['commercial'])) { $quick[] = ['invoices-list.php?action=new', 'file', 'Nouvelle facture']; }
if ($vaultRelative && vault_can('create', $user)) { $quick[] = ['vault/clients-nouveau.php', 'vault', 'Client KYC']; }
if (isset($modules['courriers']))  { $quick[] = ['courriers.php?action=new', 'letter', 'Courrier']; }

$hour = (int) date('G');
$greeting = $hour < 12 ? 'Bonjour' : ($hour < 18 ? 'Bon après-midi' : 'Bonsoir');
$firstName = explode(' ', trim((string) $user['name']))[0] ?: $user['name'];

dash_header('Accueil', 'index');
?>

<!-- ==================== BANDEAU D'ACCUEIL ==================== -->
<section class="hx-hero" aria-labelledby="hub-title">
    <div class="hx-hero__bg" aria-hidden="true"></div>
    <div class="hx-hero__top">
        <div class="hx-hero__hello">
            <p class="hx-hero__date"><?= icon('clock') ?><?= e(ucfirst(courrier_long_date($today))) ?></p>
            <h2 class="hx-hero__title" id="hub-title"><?= e($greeting) ?>, <?= e($firstName) ?></h2>
            <p class="hx-hero__sub"><span class="hx-hero__role"><?= e(role_label($user['role'])) ?></span> Voici l'essentiel de votre journée.</p>
        </div>
        <div class="hx-hero__actions">
            <button type="button" class="hx-glass" data-pwa-install hidden><?= icon('download') ?><span>Installer l'application</span></button>
            <a href="<?= e(site_root()) ?>index.php" class="hx-glass" target="_blank" rel="noopener"><?= icon('external') ?><span>Voir le site</span></a>
            <form action="logout.php" method="post">
                <?= csrf_field() ?>
                <button type="submit" class="hx-glass"><?= icon('logout') ?><span>Déconnexion</span></button>
            </form>
        </div>
    </div>

    <!-- Recherche globale (assets/js/global-search.js) : clients GTC-Vault, reçus, factures, colis, Boîte à documents, modules -->
    <div class="gs-hub hx-search" data-gs-inline data-gs-user="<?= (int) $user['id'] ?>" role="search">
        <div class="gs-field gs-field--hub" data-gs-field>
            <span class="gs-field__icon" aria-hidden="true"><?= icon('search') ?></span>
            <label class="visually-hidden" for="gs-hub-input">Recherche globale</label>
            <input type="search" id="gs-hub-input" data-gs-input autocomplete="off" spellcheck="false" maxlength="80"
                   placeholder="Rechercher un client, un reçu, une facture, un colis, un document…"
                   role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="gs-hub-results">
            <kbd class="gs-field__kbd" data-gs-kbd aria-hidden="true">Ctrl K</kbd>
        </div>
        <div class="gs-results gs-results--dropdown" id="gs-hub-results" role="listbox" aria-label="Résultats de la recherche" data-gs-results hidden></div>
    </div>

    <?php if ($quick): ?>
        <nav class="hx-quick" aria-label="Actions rapides">
            <?php foreach ($quick as [$href, $ic, $label]): ?>
                <a href="<?= e($href) ?>" class="hx-quick__btn"><span class="hx-quick__plus"><?= icon('plus') ?></span><span><?= e($label) ?></span></a>
            <?php endforeach; ?>
        </nav>
    <?php endif; ?>
</section>

<!-- ==================== CHIFFRES CLÉS ==================== -->
<section class="hx-kpis" aria-label="Chiffres clés">
    <article class="hx-kpi hx-kpi--green">
        <header class="hx-kpi__head"><span class="hx-kpi__icon"><?= icon('wallet') ?></span><h3>Encaissé ce mois</h3></header>
        <?php $paid = money($stats['paid_xaf_month'], 'XAF'); $unit = str_ends_with($paid, 'FCFA') ? 'FCFA' : ''; ?>
        <p class="hx-kpi__value"><?= e(trim($unit ? substr($paid, 0, -4) : $paid)) ?><?php if ($unit): ?> <small>FCFA</small><?php endif; ?></p>
        <footer class="hx-kpi__foot">
            <?php if ($delta !== null): ?>
                <span class="hx-trend hx-trend--<?= $delta >= 0 ? 'up' : 'down' ?>" title="Du 1er au <?= (int) date('j') ?> du mois précédent : <?= e(money($stats['paid_xaf_prev'], 'XAF')) ?>">
                    <svg viewBox="0 0 12 12" aria-hidden="true"><path d="<?= $delta >= 0 ? 'M2 8l4-4 4 4' : 'M2 4l4 4 4-4' ?>" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg><?= abs($delta) ?> %</span><span class="hx-kpi__note">vs mois dernier</span>
            <?php else: ?>
                <span class="hx-kpi__note">Reçus payés en FCFA</span>
            <?php endif; ?>
            <?= hub_spark(array_column($days, 'paid'), 'green') ?>
        </footer>
    </article>

    <a class="hx-kpi hx-kpi--blue hx-kpi--link" href="invoices.php">
        <header class="hx-kpi__head"><span class="hx-kpi__icon"><?= icon('receipt') ?></span><h3>Reçus du jour</h3><span class="hx-kpi__go"><?= icon('arrow') ?></span></header>
        <p class="hx-kpi__value"><?= $summary['invoices_today'] ?></p>
        <footer class="hx-kpi__foot">
            <span class="hx-kpi__note"><strong><?= $stats['invoices_month'] ?></strong> ce mois · voir les transactions</span>
            <?= hub_spark(array_column($days, 'n'), 'blue') ?>
        </footer>
    </a>

    <article class="hx-kpi hx-kpi--<?= $stats['overdue'] ? 'red' : 'gold' ?>">
        <header class="hx-kpi__head"><span class="hx-kpi__icon"><?= icon('clock') ?></span><h3>En attente de paiement</h3></header>
        <p class="hx-kpi__value"><?= $stats['pending'] ?></p>
        <footer class="hx-kpi__foot">
            <?php if ($stats['overdue']): ?>
                <span class="hx-trend hx-trend--down"><?= $stats['overdue'] ?> en retard</span>
            <?php elseif (!$stats['pending']): ?>
                <span class="hx-kpi__ok"><?= icon('check') ?> Tout est encaissé</span>
            <?php else: ?>
                <span class="hx-kpi__note">Aucun retard</span>
            <?php endif; ?>
        </footer>
    </article>

    <?php if (can_access_messages()): ?>
        <a class="hx-kpi hx-kpi--magenta hx-kpi--link" href="messages.php">
            <header class="hx-kpi__head"><span class="hx-kpi__icon"><?= icon('mail') ?></span><h3>Messages du site</h3><span class="hx-kpi__go"><?= icon('arrow') ?></span></header>
            <p class="hx-kpi__value" data-unread-value><?= $stats['unread'] ?></p>
            <footer class="hx-kpi__foot"><span class="hx-kpi__note">non lu<?= $stats['unread'] > 1 ? 's' : '' ?> · ouvrir la messagerie</span></footer>
        </a>
    <?php else: ?>
        <a class="hx-kpi hx-kpi--magenta hx-kpi--link" href="invoices-list.php">
            <header class="hx-kpi__head"><span class="hx-kpi__icon"><?= icon('file') ?></span><h3>Factures ce mois</h3><span class="hx-kpi__go"><?= icon('arrow') ?></span></header>
            <p class="hx-kpi__value"><?= $stats['commercial_month'] ?></p>
            <footer class="hx-kpi__foot"><span class="hx-kpi__note">Proformas, devis et factures</span></footer>
        </a>
    <?php endif; ?>
</section>

<?php if ($alerts): ?>
<!-- ==================== À TRAITER (seulement s'il y a quelque chose à faire) ==================== -->
<section class="hx-alerts" aria-label="À traiter">
    <h2 class="hx-alerts__title"><?= icon('bell') ?> À traiter</h2>
    <ul class="hx-alerts__list">
        <?php foreach ($alerts as $a): ?>
            <li class="hx-alert hx-alert--<?= e($a['tone']) ?>">
                <span class="hx-alert__icon"><?= icon($a['icon']) ?></span>
                <span class="hx-alert__text"><?= e($a['text']) ?></span>
                <?php if ($a['href']): ?><a href="<?= e($a['href']) ?>" class="hx-alert__cta"><?= e($a['cta']) ?><?= icon('arrow') ?></a><?php endif; ?>
            </li>
        <?php endforeach; ?>
    </ul>
</section>
<?php endif; ?>

<!-- ==================== MODULES (par famille) ==================== -->
<section class="hx-modules" aria-labelledby="hx-modules-title">
    <header class="hx-head">
        <h2 id="hx-modules-title">Modules</h2>
        <span class="hx-head__count"><?= count($modules) ?></span>
    </header>
    <div class="hx-groups">
        <?php foreach ($groups as $fk => $g): $n = count($g['items']); ?>
            <section class="hx-group hx-group--<?= e($g['tone']) ?>" style="--span: <?= $n >= 4 ? 12 : $n * 3 ?>; --cols: <?= min($n, 5) ?>" aria-label="<?= e($g['label']) ?>">
                <h3 class="hx-group__label"><span class="hx-group__dot" aria-hidden="true"></span><?= e($g['label']) ?></h3>
                <nav class="hx-group__tiles">
                    <?php foreach ($g['items'] as $key): $m = $modules[$key]; $c = $counters[$key] ?? null; ?>
                        <a href="<?= e($m['href']) ?>" class="hx-tile">
                            <span class="hx-tile__icon"><?= icon($m['icon']) ?></span>
                            <span class="hx-tile__body">
                                <span class="hx-tile__title"><?= e($m['title']) ?><?php if (!empty($m['tag'])): ?> <span class="hx-tile__tag"><?= icon('lock') ?><?= e($m['tag']) ?></span><?php endif; ?></span>
                                <span class="hx-tile__desc"><?= e($m['desc']) ?></span>
                                <?php if ($key === 'messages'): ?>
                                    <span class="hx-count hx-count--magenta" data-unread-badge<?= $stats['unread'] ? '' : ' hidden' ?>><?= $stats['unread'] ?> non lu<?= $stats['unread'] > 1 ? 's' : '' ?></span>
                                <?php elseif ($c): ?>
                                    <span class="hx-count hx-count--<?= e($c[1]) ?>"><?= e($c[0]) ?></span>
                                <?php endif; ?>
                            </span>
                            <span class="hx-tile__go" aria-hidden="true"><?= icon('arrow') ?></span>
                        </a>
                    <?php endforeach; ?>
                </nav>
            </section>
        <?php endforeach; ?>
    </div>
</section>

<!-- ==================== ACTIVITÉ ==================== -->
<div class="hx-split">
    <div class="hx-split__main">
        <!-- Derniers reçus de caisse (donnée la plus consultée) -->
        <section class="panel hx-panel">
            <header class="panel__head">
                <h2 class="panel__title">Derniers reçus de caisse <span class="cell-sub">(<?= $invoiceCount ?> au total)</span></h2>
                <div class="panel__actions">
                    <a href="invoices.php?action=list" class="panel__link">Tous les reçus</a>
                    <a href="invoices.php?action=new" class="btn btn--primary btn--sm"><?= icon('plus') ?> Nouveau reçu</a>
                </div>
            </header>
            <?php if (!$recentInvoices): ?>
                <p class="empty">Aucun reçu de caisse pour le moment. <a href="invoices.php?action=new">Créer le premier reçu</a></p>
            <?php else: ?>
                <div class="table-wrap">
                    <table class="table hx-table">
                        <thead><tr><th>N°</th><th>Client</th><th>Date</th><th class="num">Montant</th><th>Statut</th></tr></thead>
                        <tbody>
                        <?php foreach ($recentInvoices as $inv): ?>
                            <tr>
                                <td><a href="invoices.php?action=view&amp;id=<?= (int) $inv['id'] ?>" class="link-strong"><?= e($inv['invoice_number']) ?></a></td>
                                <td class="hx-table__client"><span class="hx-avatar" aria-hidden="true"><?= e(mb_strtoupper(mb_substr(trim(preg_replace('/^(M\.|Mme|Mlle|Mr|Mrs|Dr)\s+/iu', '', (string) $inv['client_name'])) ?: '?', 0, 1))) ?></span><span><?= e($inv['client_name']) ?></span></td>
                                <td class="hx-table__date"><?= e(fdate($inv['issue_date'])) ?></td>
                                <td class="num hx-table__amount"><?= e(invoice_list_amount($inv)) ?></td>
                                <td><?= badge($inv['status'], INVOICE_STATUSES) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>

        <!-- Graphique : reçus sur 6 mois -->
        <section class="panel hx-panel">
            <header class="panel__head">
                <h2 class="panel__title">Reçus de caisse sur 6 mois</h2>
                <div class="legend">
                    <span class="legend__item"><span class="legend__dot legend__dot--total"></span>Émis</span>
                    <span class="legend__item"><span class="legend__dot legend__dot--paid"></span>Payés</span>
                </div>
            </header>
            <div class="chart hx-chart" role="img" aria-label="Nombre de reçus émis et payés par mois sur les 6 derniers mois">
                <?php foreach ($months as $key => $m): ?>
                    <div class="chart__col<?= $key === date('Y-m') ? ' is-current' : '' ?>">
                        <span class="chart__value"><?= $m['total'] ?></span>
                        <div class="chart__bars">
                            <span class="chart__bar chart__bar--total" style="height: <?= round($m['total'] / $maxBar * 100) ?>%" title="<?= $m['total'] ?> émis"></span>
                            <span class="chart__bar chart__bar--paid" style="height: <?= round($m['paid'] / $maxBar * 100) ?>%" title="<?= $m['paid'] ?> payés"></span>
                        </div>
                        <span class="chart__label"><?= $monthNames[substr($key, 5, 2)] ?></span>
                    </div>
                <?php endforeach; ?>
            </div>
        </section>
    </div>

    <aside class="hx-split__side">
        <?php if (can_access_messages()): ?>
        <!-- Messages du site (aperçu ; gestion complète : messages.php) -->
        <section class="panel hx-panel hx-side" id="messages">
            <header class="panel__head">
                <h2 class="panel__title">Messages du site <span class="badge badge--info" data-unread-badge<?= $stats['unread'] ? '' : ' hidden' ?>><?= $stats['unread'] ?> non lu<?= $stats['unread'] > 1 ? 's' : '' ?></span></h2>
                <a href="messages.php" class="panel__link">Messagerie</a>
            </header>
            <!-- Mis à jour en direct par assets/js/messages-live.js (messages-api.php?panel=1) -->
            <div data-messages-panel><?= messages_panel_html() ?></div>
        </section>
        <?php endif; ?>

        <!-- Fréquentation du site -->
        <section class="panel hx-panel hx-side">
            <header class="panel__head"><h2 class="panel__title">Fréquentation du site</h2></header>
            <div class="hx-visits">
                <div><p class="hx-visits__value"><?= number_format($summary['visitors_today'], 0, ',', "\u{202F}") ?></p><p class="hx-visits__label">visiteurs aujourd'hui</p></div>
                <div><p class="hx-visits__value"><?= number_format($summary['visitors_total'], 0, ',', "\u{202F}") ?></p><p class="hx-visits__label">depuis le lancement</p></div>
            </div>
            <div class="hx-mini" role="img" aria-label="Visiteurs uniques des 7 derniers jours">
                <?php foreach ($visits as $d => $v): ?>
                    <span class="hx-mini__col<?= $d === $today ? ' is-today' : '' ?>" title="<?= e(fdate($d)) ?> : <?= $v ?> visiteur<?= $v > 1 ? 's' : '' ?>">
                        <span class="hx-mini__bar" style="height: <?= max(4, round($v / $maxVisit * 78)) ?>%"></span>
                        <span class="hx-mini__day"><?= $dayNames[(int) date('w', strtotime($d))] ?></span>
                    </span>
                <?php endforeach; ?>
            </div>
        </section>

        <!-- Imprimantes -->
        <section class="panel hx-panel hx-side">
            <header class="panel__head">
                <h2 class="panel__title">Imprimantes</h2>
                <?php if (is_admin()): ?><a href="settings.php#systeme" class="panel__link">Gérer</a><?php endif; ?>
            </header>
            <?php if (!$printers): ?>
                <p class="empty">Aucune imprimante configurée.</p>
            <?php else: ?>
                <ul class="hx-printers">
                    <?php foreach ($printers as $p):
                        $st = $p['last_status'] === 'online' ? 'success' : ($p['last_status'] === 'offline' ? 'danger' : 'muted'); ?>
                        <li class="hx-printer">
                            <span class="hx-printer__icon hx-printer__icon--<?= $st ?>"><?= icon('printer') ?></span>
                            <span class="hx-printer__main">
                                <strong><?= e($p['printer_name']) ?></strong>
                                <small><?= e($p['printer_location']) ?><?= (int) $p['is_default'] === 1 ? ' · par défaut' : '' ?></small>
                            </span>
                            <span class="hx-printer__state hx-printer__state--<?= $st ?>"><?= $p['last_status'] === 'online' ? 'En ligne' : ($p['last_status'] === 'offline' ? 'Hors ligne' : ($p['last_checked_at'] ? 'Testée le ' . e(fdate($p['last_checked_at'], true)) : 'Jamais testée')) ?></span>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>
    </aside>
</div>

<?php dash_footer(); ?>
