<?php
/**
 * Rappel de clôture de caisse : une journée passée qui a des reçus de caisse mais n'a pas été clôturée
 * (dashboard/cash-closing.php) — ou dont les reçus ont changé depuis la clôture — est signalée à la réouverture
 * du Dashboard par une fenêtre « Caisse non clôturée », puis par un bandeau sur chaque page jusqu'à la clôture.
 *
 * Réglages (Paramètres → Taux & commissions → « Clôture de caisse », company_settings) :
 *   closing_reminder        '1' (défaut) : fenêtre et bandeau actifs ; '0' : désactivé
 *   closing_required        '1' : un nouveau reçu ne peut être saisi tant qu'une journée passée reste à clôturer
 *                           (les administrateurs peuvent passer outre) ; '0' (défaut) : simple rappel
 *   closing_reminder_since  date à partir de laquelle les journées sont vérifiées (posée à J-7 à la première
 *                           vérification : l'historique d'avant l'activation n'est pas réclamé)
 * Concernés : tous les comptes qui utilisent la caisse (administrateurs, caissiers, agents). Seuls les administrateurs et
 * les caissiers valident une clôture : un agent est invité à les prévenir.
 * Fenêtre : à CHAQUE page, pour chaque compte, tant que la journée n'est pas clôturée (« Fermer » ne la masque que
 * pour la page en cours) ; bandeau : sur toutes les pages.
 */

require_once __DIR__ . '/settings.php';

const CLOSING_ROLES = ['admin', 'caissier', 'agent'];   // voient le rappel
const CLOSING_VALIDATORS = ['admin', 'caissier'];       // valident la clôture (dashboard/cash-closing.php)
const CLOSING_LOOKBACK_MAX = 90;   // jours vérifiés au plus (une journée plus ancienne n'est plus réclamée)

/**
 * Empreinte des reçus d'une journée (identifiant, montants, statut, devises), triés par identifiant : détecte un reçu
 * ajouté, modifié ou supprimé après la clôture. Même calcul que la validation (dashboard/cash-closing.php).
 */
function closing_fingerprint(array $rows): string
{
    return hash('sha256', implode('|', array_map(fn ($r) => implode(':', [$r['id'], $r['amount_given'], $r['amount_received'], $r['fees'],
        $r['status'], $r['source_currency'], $r['target_currency']]), $rows)));
}

/** Rappel actif ? */
function closing_reminder_enabled(): bool
{
    return setting('closing_reminder', '1') !== '0';
}

/** Saisie des reçus bloquée tant qu'une journée passée n'est pas clôturée ? */
function closing_required(): bool
{
    return setting('closing_reminder', '1') !== '0' && setting('closing_required', '0') === '1';
}

/** Première journée vérifiée (AAAA-MM-JJ). */
function closing_reminder_since(): string
{
    $since = setting('closing_reminder_since');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $since)) {
        // Première vérification : la semaine écoulée seulement (l'historique ancien n'est pas réclamé)
        $since = date('Y-m-d', strtotime('-7 days'));
        try {
            settings_save(['closing_reminder_since' => $since]);
        } catch (Throwable $e) {
            error_log('[GTC] Rappel de clôture : ' . $e->getMessage());
        }
    }
    return max($since, date('Y-m-d', strtotime('-' . CLOSING_LOOKBACK_MAX . ' days')));
}

/**
 * Journées passées à clôturer, de la plus ancienne à la plus récente :
 * [['date' => AAAA-MM-JJ, 'state' => 'open' | 'changed', 'receipts' => n reçus, 'paid' => n payés], …]
 */
function closing_pending(): array
{
    static $pending = null;
    if ($pending !== null) {
        return $pending;
    }
    $pending = [];
    try {
        $since = closing_reminder_since();
        $today = date('Y-m-d');
        if ($since >= $today) {
            return $pending;
        }
        $days = [];
        foreach (db_all('SELECT id, amount_given, amount_received, fees, status, source_currency, target_currency, COALESCE(created_at, issue_date) AS d
                         FROM invoices WHERE COALESCE(created_at, issue_date) >= ? AND COALESCE(created_at, issue_date) < ? ORDER BY id', [$since, $today]) as $r) {
            $days[substr((string) $r['d'], 0, 10)][] = $r;
        }
        if (!$days) {
            return $pending;
        }
        $closed = [];
        foreach (db_all('SELECT closing_date, fingerprint FROM cash_closings WHERE closing_date >= ? AND closing_date < ?', [$since, $today]) as $c) {
            $closed[substr((string) $c['closing_date'], 0, 10)] = (string) $c['fingerprint'];
        }
        ksort($days);
        foreach ($days as $date => $rows) {
            $state = !isset($closed[$date]) ? 'open' : (hash_equals($closed[$date], closing_fingerprint($rows)) ? null : 'changed');
            if ($state) {
                $pending[] = ['date' => $date, 'state' => $state, 'receipts' => count($rows),
                              'paid' => count(array_filter($rows, fn ($r) => $r['status'] === 'paid'))];
            }
        }
    } catch (Throwable $e) {
        error_log('[GTC] Rappel de clôture : ' . $e->getMessage());
        $pending = [];
    }
    return $pending;
}

/** Le compte connecté doit-il voir le rappel ? */
function closing_reminder_for(?array $user): bool
{
    return $user && in_array($user['role'] ?? '', CLOSING_ROLES, true) && closing_reminder_enabled() && closing_pending();
}

/** « lundi 6 décembre 2026 » */
function closing_day_label(string $date): string
{
    $ts = strtotime($date);
    $days = ['dimanche', 'lundi', 'mardi', 'mercredi', 'jeudi', 'vendredi', 'samedi'];
    $months = ['janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];
    return $days[(int) date('w', $ts)] . ' ' . (int) date('j', $ts) . ' ' . $months[(int) date('n', $ts) - 1] . ' ' . date('Y', $ts);
}

/**
 * Fenêtre « Caisse non clôturée » et bandeau, sur chaque page tant que la clôture n'est pas faite (dash_header()).
 * $active : page en cours ('closing' : pas de fenêtre ni de bandeau, la page affiche sa propre liste) ;
 * $bar : false sur le Hub (les journées à clôturer y figurent dans « À traiter »).
 */
function closing_reminder_html(?array $user, string $active, bool $bar = true): string
{
    if ($active === 'closing' || !closing_reminder_for($user)) {
        return '';
    }
    $pending = closing_pending();
    $first = $pending[0];
    $n = count($pending);
    $strict = closing_required();
    // Fenêtre à chaque page : ignorée, elle revient à la page suivante, jusqu'à la clôture
    $prompt = true;
    $canValidate = in_array($user['role'] ?? '', CLOSING_VALIDATORS, true);
    $url = 'cash-closing.php?date=' . $first['date'];
    ob_start(); ?>
    <?php if ($bar): ?>
    <div class="closing-bar" role="status">
        <span class="closing-bar__icon"><?= icon('wallet') ?></span>
        <p>
            <?php if ($n === 1): ?>
                <strong>Caisse du <?= e(closing_day_label($first['date'])) ?> <?= $first['state'] === 'changed' ? 'modifiée depuis sa clôture' : 'non clôturée' ?>.</strong>
            <?php else: ?>
                <strong><?= $n ?> journées de caisse à clôturer</strong>, depuis le <?= e(fdate($first['date'])) ?>.
            <?php endif; ?>
            <?= $strict && ($user['role'] ?? '') !== 'admin' ? 'La saisie de nouveaux reçus est bloquée jusqu\'à la clôture.' : '' ?>
        </p>
        <a href="<?= e($url) ?>" class="closing-bar__cta"><?= $canValidate ? 'Clôturer' . ($n > 1 ? ' le ' . e(fdate($first['date'])) : '') : 'Voir la caisse' ?><?= icon('arrow') ?></a>
    </div>
    <?php endif; ?>
    <?php if ($prompt): ?>
    <dialog class="closing-dialog" data-open-on-load aria-labelledby="closing-dialog-title" aria-describedby="closing-dialog-text">
        <div class="closing-dialog__head">
            <span class="closing-dialog__icon"><?= icon('wallet') ?></span>
            <div>
                <h2 id="closing-dialog-title"><?= $n === 1 ? 'Caisse non clôturée' : $n . ' journées de caisse à clôturer' ?></h2>
                <p id="closing-dialog-text">
                    <?= $n === 1
                        ? 'La journée du ' . e(closing_day_label($first['date'])) . ($first['state'] === 'changed' ? ' a été modifiée après sa clôture.' : ' n\'a pas été clôturée.')
                        : 'Ces journées ont des reçus de caisse, mais leur clôture n\'a pas été validée.' ?>
                    <?= $canValidate
                        ? 'Vérifiez la caisse physique puis validez la clôture avant de commencer la journée.'
                        : 'Prévenez un caissier ou un administrateur : eux seuls peuvent valider la clôture.' ?>
                </p>
            </div>
        </div>
        <ul class="closing-dialog__days">
            <?php foreach (array_slice($pending, 0, 6) as $p): ?>
                <li>
                    <span class="closing-dialog__day"><strong><?= e(ucfirst(closing_day_label($p['date']))) ?></strong>
                        <small><?= $p['paid'] ?> reçu<?= $p['paid'] > 1 ? 's' : '' ?> payé<?= $p['paid'] > 1 ? 's' : '' ?><?= $p['receipts'] > $p['paid'] ? ' · ' . ($p['receipts'] - $p['paid']) . ' hors totaux' : '' ?></small></span>
                    <span class="badge badge--<?= $p['state'] === 'changed' ? 'danger' : 'warning' ?>"><?= $p['state'] === 'changed' ? 'Modifiée après clôture' : 'Non clôturée' ?></span>
                    <a href="cash-closing.php?date=<?= e($p['date']) ?>" class="closing-dialog__go" aria-label="Clôturer le <?= e(fdate($p['date'])) ?>"><?= icon('arrow') ?></a>
                </li>
            <?php endforeach; ?>
            <?php if ($n > 6): ?><li class="closing-dialog__more">et <?= $n - 6 ?> autre<?= $n - 6 > 1 ? 's' : '' ?> journée<?= $n - 6 > 1 ? 's' : '' ?></li><?php endif; ?>
        </ul>
        <?php if ($strict): ?>
            <p class="closing-dialog__strict"><?= icon('lock') ?> <?= ($user['role'] ?? '') === 'admin'
                ? 'La saisie des reçus est bloquée pour les caissiers jusqu\'à la clôture (en tant qu\'administrateur, vous pouvez continuer).'
                : 'La saisie de nouveaux reçus est bloquée jusqu\'à la clôture.' ?></p>
        <?php endif; ?>
        <p class="closing-dialog__note"><?= icon('bell') ?> Ce rappel s'affichera à chaque page tant que la caisse ne sera pas clôturée.</p>
        <div class="closing-dialog__actions">
            <form method="dialog"><button type="submit" class="btn btn--ghost">Fermer pour l'instant</button></form>
            <?php if ($canValidate): ?>
                <a href="<?= e($url) ?>" class="btn btn--primary"><?= icon('check') ?> Clôturer <?= $n > 1 ? 'le ' . e(fdate($first['date'])) : 'maintenant' ?></a>
            <?php else: ?>
                <a href="<?= e($url) ?>" class="btn btn--primary"><?= icon('eye') ?> Voir la caisse du <?= e(fdate($first['date'])) ?></a>
            <?php endif; ?>
        </div>
    </dialog>
    <?php endif;
    return (string) ob_get_clean();
}
