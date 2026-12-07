<?php
/**
 * Factures / bordereaux de transaction.
 *
 *   (défaut)      Saisie rapide + 10 dernières transactions
 *   ?action=list  Tous les reçus (recherche, filtres, pagination)
 *   ?action=view  Détail d'une facture
 *
 * Montant à recevoir = (montant versé − commission) × taux (taux « 1 source = X cible »)
 *                   ou (montant versé − commission) ÷ taux (taux « 1 cible = X source »).
 * La commission est exprimée dans la devise source.
 * Pré-remplissage possible depuis le simulateur (dashboard/simulator.php) via l'URL.
 * Mode simple (receipt_mode = simple) : montants reçu et / ou remis enregistrés et imprimés tels que saisis,
 * sans taux, commission ni arrondi (voir invoice_is_simple(), includes/dashboard.php).
 * Calcul affiché en direct (dashboard.js) et TOUJOURS recalculé côté serveur.
 * « Imprimante de sortie » : enregistrée avec la facture puis transmise à print-invoice.php?id=X&printer_id=Y.
 */
require_once __DIR__ . '/../includes/dashboard.php';
require_once __DIR__ . '/../includes/settings.php';
require_once __DIR__ . '/../includes/printers.php';
require_once __DIR__ . '/../includes/csv_export.php';
require_once __DIR__ . '/../includes/shipments.php';   // reçus « Fret / Transit » rattachés à un dossier de suivi
require_once __DIR__ . '/../includes/kyc_link.php';    // passerelle GTC-Vault : client lié à son dossier KYC

$user   = require_login();   // exige une session valide ($_SESSION['logged_in'] === true)
require_roles(OPERATION_ROLES);   // pas d'accès pour le rôle Secrétaire / Accueil
$action = query('action', 'new');
$id     = (int) query('id');

/* ==========================================================================
   Fonctions locales
   ========================================================================== */

/** Numéro unique du jour : GTC-20261015-0001 */
function next_invoice_number(): string
{
    $prefix = 'GTC-' . date('Ymd') . '-';
    $last   = db_value('SELECT invoice_number FROM invoices WHERE invoice_number LIKE ? ORDER BY invoice_number DESC LIMIT 1', [$prefix . '%']);
    $seq    = $last ? ((int) substr($last, strlen($prefix))) + 1 : 1;
    return $prefix . str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
}

/** Nombre saisi à la française (« 1 250 000,50 ») → chaîne numérique. */
function parse_number(string $value): string
{
    return str_replace([' ', "\u{202F}", "\u{00A0}", ','], ['', '', '', '.'], trim($value));
}

/**
 * Montant du mode simple : [valeur, erreur]. Chaîne vide = 0. Rien n'est arrondi ni deviné : une écriture ambiguë
 * (« 12.500 » en FCFA : douze mille cinq cents ou douze et demi ?) est refusée.
 */
function parse_exact_amount(string $raw, string $currency): array
{
    $value = parse_number($raw);
    if ($value === '') {
        return ['0', null];
    }
    if (!preg_match('/^\d{1,12}(?:\.(\d+))?$/D', $value, $m)) {
        return ['0', 'Montant invalide : chiffres uniquement, 12 au plus (ex. 1 250 000).'];
    }
    $decimals = DASH_CURRENCIES[$currency]['decimals'] ?? 2;
    if (strlen($m[1] ?? '') > $decimals) {
        return ['0', $decimals === 0
            ? 'Pas de décimales en ' . currency_label($currency) . ' : pour séparer les milliers, utilisez une espace.'
            : $decimals . ' décimales au plus en ' . currency_label($currency) . '.'];
    }
    return [$value, null];
}

/** Valide la saisie. Retourne [données, erreurs]. */
function invoice_input(): array
{
    $d = [
        'client_name'     => post('client_name'),
        'client_phone'    => post('client_phone'),
        'client_address'  => post('client_address'),
        'client_email'    => mb_strtolower(post('client_email')),
        'client_id_number' => strtoupper(post('client_id_number')),
        'operation_type'  => post('operation_type'),
        'amount_given'    => parse_number(post('amount_given')),
        'source_currency' => post('source_currency', 'XAF'),
        'target_currency' => post('target_currency', 'XAF'),
        'exchange_rate'   => parse_number(post('exchange_rate')),
        'rate_direction'  => post('rate_direction', 'multiply'),
        'fees'            => parse_number(post('fees', '0')) ?: '0',
        'payment_method'  => post('payment_method', 'Espèces'),
        'transaction_reason' => post('transaction_reason'),
        'printer_id'      => (int) post('printer_id'),
        'shipment_code'   => post('shipment_code'),
        'shipment_id'     => null,
        'receipt_mode'    => post('receipt_mode') === 'simple' ? 'simple' : 'standard',
        'simple_in'       => post('simple_in'),
        'simple_in_currency'  => post('simple_in_currency', 'XAF'),
        'simple_out'      => post('simple_out'),
        'simple_out_currency' => post('simple_out_currency', 'XAF'),
    ];
    $e = [];

    // Mode simple : les montants viennent des deux champs dédiés, les champs du change sont ignorés
    $simple = invoice_is_simple($d);
    if ($d['receipt_mode'] === 'simple') {
        $d['source_currency'] = $d['simple_in_currency'];
        $d['target_currency'] = $d['simple_out_currency'];
        [$d['amount_given'], $inError] = parse_exact_amount($d['simple_in'], $d['source_currency']);
        [$out, $outError] = $simple ? parse_exact_amount($d['simple_out'], $d['target_currency']) : ['0', null];
        foreach (['simple_in' => [$inError, $d['source_currency']], 'simple_out' => [$outError, $d['target_currency']]] as $key => [$error, $cur]) {
            if ($error !== null || !isset(DASH_CURRENCIES[$cur])) {
                $e[$key] = $error ?? 'Devise invalide.';
            }
        }
        if (!isset($e['simple_in']) && (float) $d['amount_given'] <= 0 && (!$simple || (float) $out <= 0)) {
            $e['simple_in'] = $simple ? 'Saisissez au moins un montant.' : 'Saisissez le montant réglé.';
        }
        if ($simple) {
            // Un seul montant : une seule devise sur le reçu
            if ((float) $out <= 0) {
                $d['target_currency'] = $d['source_currency'];
            } elseif ((float) $d['amount_given'] <= 0) {
                $d['source_currency'] = $d['target_currency'];
            }
            $d['exchange_rate']  = '0';   // aucun taux
            $d['rate_direction'] = 'multiply';
            $d['fees']           = '0';
        }
    }

    // Paiement de fret / transit : aucune conversion (même devise, taux 1, sans commission), dossier de suivi facultatif
    if (invoice_is_payment($d)) {
        $d['target_currency'] = $d['source_currency'];
        $d['exchange_rate']   = '1';
        $d['rate_direction']  = 'multiply';
        $d['fees']            = '0';
        if ($d['shipment_code'] !== '') {
            $shipment = db_one('SELECT id, tracking_number FROM shipments WHERE ' . shipment_sql_normalized('tracking_number') . ' = ?',
                [shipment_normalize($d['shipment_code'])]);
            if ($shipment) {
                $d['shipment_id']   = (int) $shipment['id'];
                $d['shipment_code'] = $shipment['tracking_number'];
            } else {
                $e['shipment_code'] = 'Aucun dossier de suivi ne porte ce code.';
            }
        }
    } else {
        $d['shipment_code'] = '';
    }

    if (mb_strlen($d['client_name']) < 2 || mb_strlen($d['client_name']) > 150) {
        $e['client_name'] = 'Indiquez le nom et prénom du client.';
    }
    if ($d['client_phone'] !== '' && !preg_match('/^[0-9+().\s-]{6,50}$/', $d['client_phone'])) {
        $e['client_phone'] = 'Numéro de téléphone invalide.';
    }
    if (mb_strlen($d['client_address']) > 255) {
        $e['client_address'] = 'Adresse trop longue (255 caractères au plus).';
    } elseif (preg_match(KYC_EMAIL_PATTERN, $d['client_address'])) {
        $e['client_address'] = 'L\'adresse ne doit pas contenir d\'e-mail : indiquez-le dans le champ « E-mail ».';
    }
    if ($d['client_email'] !== '' && (!filter_var($d['client_email'], FILTER_VALIDATE_EMAIL) || mb_strlen($d['client_email']) > 190)) {
        $e['client_email'] = 'Adresse e-mail invalide.';
    }
    if ($d['client_id_number'] !== '' && !preg_match('/^[A-Z0-9\/.\s-]{4,100}$/u', $d['client_id_number'])) {
        $e['client_id_number'] = 'N° de pièce invalide (lettres, chiffres, / . -).';
    }
    // Dossier GTC-Vault choisi dans la recherche : relu côté serveur (identité et état KYC jamais repris du navigateur)
    [$d['vault'], $vaultError] = kyc_link_from_post();
    if ($vaultError) {
        $e['vault_client'] = $vaultError;
    }
    if (!isset(OPERATION_TYPES[$d['operation_type']])) {
        $e['operation_type'] = "Choisissez le type d'opération.";
    }
    if ($d['receipt_mode'] !== 'simple' && (!is_numeric($d['amount_given']) || (float) $d['amount_given'] <= 0 || (float) $d['amount_given'] > 1e13)) {
        $e['amount_given'] = 'Montant invalide.';
    }
    if (!isset(DASH_CURRENCIES[$d['source_currency']])) {
        $e['source_currency'] = 'Devise source invalide.';
    }
    if (!isset(DASH_CURRENCIES[$d['target_currency']])) {
        $e['target_currency'] = 'Devise cible invalide.';
    }
    if (!$simple && (!is_numeric($d['exchange_rate']) || (float) $d['exchange_rate'] <= 0 || (float) $d['exchange_rate'] > 1e9)) {
        $e['exchange_rate'] = 'Taux invalide.';
    }
    if (!in_array($d['rate_direction'], RATE_DIRECTIONS, true)) {
        $e['rate_direction'] = 'Sens du taux invalide.';
    }
    if (!isset(PAYMENT_METHODS[$d['payment_method']])) {
        $e['payment_method'] = 'Mode de paiement invalide.';
    }
    if (mb_strlen($d['transaction_reason']) > 255) {
        $e['transaction_reason'] = 'Motif trop long (255 caractères au plus).';
    }
    // Imprimante de sortie : obligatoire dès qu'au moins une imprimante active existe
    if ($d['printer_id'] ? !printer_find($d['printer_id']) : (bool) printer_default()) {
        $e['printer_id'] = "Choisissez l'imprimante de sortie.";
    }
    if (!is_numeric($d['fees']) || (float) $d['fees'] < 0) {
        $e['fees'] = 'Commission invalide.';
    } elseif (!$simple && is_numeric($d['amount_given']) && (float) $d['fees'] >= (float) $d['amount_given']) {
        $e['fees'] = 'La commission doit être inférieure au montant versé.';
    }

    $d['amount_received'] = null;
    if (!$e) {
        $d['exchange_rate']   = round((float) $d['exchange_rate'], 4);
        $d['amount_given']    = round((float) $d['amount_given'], 2);
        $d['fees']            = round((float) $d['fees'], 2);
        $d['amount_received'] = $simple ? (float) $out : compute_received($d['amount_given'] - $d['fees'], $d['exchange_rate'], $d['rate_direction'], $d['target_currency']);
        if (!$simple && $d['amount_received'] <= 0) {
            $e['exchange_rate'] = 'Le montant à recevoir est nul : vérifiez le taux et son sens.';
        }
    }
    if ($e && $d['receipt_mode'] === 'simple') {
        $d['amount_given'] = $d['exchange_rate'] = '';   // formulaire renvoyé : champs du change vierges si l'agent change de mode
    }
    $d['client_phone'] = $d['client_phone'] === '' ? null : $d['client_phone'];
    $d['client_address'] = $d['client_address'] === '' ? null : $d['client_address'];
    $d['client_email'] = $d['client_email'] === '' ? null : $d['client_email'];
    $d['client_id_number'] = $d['client_id_number'] === '' ? null : $d['client_id_number'];
    $d['transaction_reason'] = $d['transaction_reason'] === '' ? null : $d['transaction_reason'];
    $d['sender_name'] = null;   // champ retiré : le motif peut contenir le nom de l'expéditeur (colonne gardée pour l'historique)
    return [$d, $e];
}

/* ==========================================================================
   Actions POST
   ========================================================================== */

$errors = [];
$form   = null;
// Option « Clôture obligatoire » (Paramètres) : pas de nouveau reçu tant qu'une journée passée n'est pas clôturée
// (includes/cash_reminder.php) ; un administrateur peut passer outre.
$closingBlock = closing_required() && ($user['role'] ?? '') !== 'admin' ? closing_pending() : [];

if (is_post()) {
    csrf_verify();
    $op = post('op');

    if ($op === 'save') {
        if ($closingBlock) {
            flash('error', 'Clôturez d\'abord la caisse du ' . fdate($closingBlock[0]['date']) . ' : la saisie de nouveaux reçus est bloquée jusque-là.');
            redirect('cash-closing.php?date=' . $closingBlock[0]['date']);
        }
        [$form, $errors] = invoice_input();

        if (!$errors) {
            // Création (nouvelle tentative si deux factures sont enregistrées au même instant)
            for ($try = 0; $try < 3; $try++) {
                try {
                    $number = next_invoice_number();
                    db_query(
                        'INSERT INTO invoices (receipt_mode, invoice_number, client_name, client_phone, operation_type, source_currency,
                         target_currency, amount_given, exchange_rate, rate_direction, amount_received, fees, payment_method,
                         transaction_reason, sender_name, printer_id, status, issue_date, agent_id, agent_name, created_at, shipment_id,
                         client_address, client_id_number, vault_client_id, kyc_status, client_email)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                        [$form['receipt_mode'], $number, $form['client_name'], $form['client_phone'], $form['operation_type'], $form['source_currency'],
                         $form['target_currency'], $form['amount_given'], $form['exchange_rate'], $form['rate_direction'],
                         $form['amount_received'], $form['fees'], $form['payment_method'], $form['transaction_reason'], $form['sender_name'],
                         $form['printer_id'] ?: null, 'paid', date('Y-m-d'),
                         (int) $_SESSION['user_id'], (string) $_SESSION['user_name'], db_now(), $form['shipment_id'],
                         $form['client_address'], $form['client_id_number'], $form['vault']['id'] ?? null, $form['vault']['status'] ?? null, $form['client_email']]
                    );
                    $newId = (int) db()->lastInsertId();
                    activity_log('create', 'invoice', $newId, $number, array_filter([
                        'client'  => $form['client_name'],
                        'montant' => invoice_amounts_text($form),
                        'mode'    => invoice_is_simple($form) ? 'simple' : '',
                        'paiement' => $form['payment_method'],
                        'dossier'  => $form['shipment_code'],
                        'GTC-Vault' => $form['vault'] ? KYC_LINK_STATES[$form['vault']['status']]['label'] : '',
                    ]));
                    // Traçabilité croisée : le reçu apparaît dans le journal et la fiche du dossier KYC
                    if ($form['vault']) {
                        kyc_link_audit($form['vault'], 'Reçu de caisse', $number,
                            (OPERATION_TYPES[$form['operation_type']] ?? $form['operation_type']) . ', ' . invoice_amounts_text($form), $user);
                    }
                    flash('success', "Reçu {$number} enregistré.");
                    redirect('print-invoice.php?' . http_build_query(array_filter(['id' => $newId, 'printer_id' => $form['printer_id'], 'autoprint' => 1])));
                } catch (PDOException $ex) {
                    if ($try === 2) {
                        throw $ex;
                    }
                }
            }
        }
        $action = 'new';
    }

    if ($op === 'status') {
        $status = post('status');
        if (isset(INVOICE_STATUSES[$status])) {
            $before = db_one('SELECT invoice_number, status FROM invoices WHERE id = ?', [(int) post('id')]);
            db_query('UPDATE invoices SET status = ?, updated_at = ? WHERE id = ?', [$status, db_now(), (int) post('id')]);
            if ($before && $before['status'] !== $status) {
                activity_log('status', 'invoice', (int) post('id'), $before['invoice_number'],
                    ['statut' => (INVOICE_STATUSES[$before['status']]['label'] ?? $before['status']) . ' → ' . INVOICE_STATUSES[$status]['label']]);
            }
            flash('success', 'Statut mis à jour : ' . INVOICE_STATUSES[$status]['label'] . '.');
        }
        redirect('invoices.php?action=view&id=' . (int) post('id'));
    }

    // Suppression définitive : administrateurs uniquement (jeton CSRF vérifié plus haut), journal d'activité obligatoire
    if ($op === 'delete') {
        require_role('admin');
        $delId   = (int) post('id');
        $back    = safe_back(post('back'), 'invoices.php', 'invoices.php?action=list');
        if (str_contains($back, 'action=view')) {
            $back = 'invoices.php?action=list';   // la page du reçu supprimé n'existe plus
        }
        $deleted = db_one('SELECT * FROM invoices WHERE id = ?', [$delId]);
        if (!$deleted) {
            flash('error', 'Ce reçu n\'existe plus (déjà supprimé ?).');
            redirect($back);
        }
        db_query('DELETE FROM invoices WHERE id = ?', [$delId]);
        activity_log('delete', 'invoice', $delId, $deleted['invoice_number'], [
            'date du reçu' => fdate($deleted['created_at'] ?: $deleted['issue_date'], true),
            'client'       => $deleted['client_name'],
            'montant'      => invoice_amounts_text($deleted),
            'statut'       => INVOICE_STATUSES[$deleted['status']]['label'] ?? $deleted['status'],
        ]);
        flash('success', "Reçu {$deleted['invoice_number']} supprimé.");
        redirect($back);
    }
}

/** Ligne de tableau (liste récente et liste complète). */
function invoice_row(array $inv): string
{
    ob_start(); ?>
    <tr>
        <td data-label="N° reçu">
            <a href="invoices.php?action=view&amp;id=<?= (int) $inv['id'] ?>" class="link-strong"><?= e($inv['invoice_number']) ?></a>
        </td>
        <td data-label="Date"><?= e(fdate($inv['created_at'] ?: $inv['issue_date'], true)) ?></td>
        <td data-label="Client"><span class="cell-stack">
            <?= e($inv['client_name']) ?>
            <?php if ($inv['client_phone']): ?><small class="cell-sub"><?= e($inv['client_phone']) ?></small><?php endif; ?>
            <?php if (!empty($inv['kyc_status'])): ?><?= kyc_badge($inv['kyc_status'], [], true) ?><?php endif; ?>
        </span></td>
        <td data-label="Opération"><span class="cell-stack"><?= e(OPERATION_TYPES[$inv['operation_type']] ?? $inv['operation_type']) ?><?php if (invoice_is_simple($inv)): ?><small class="cell-sub">Mode simple</small><?php endif; ?></span></td>
        <td data-label="Montants" class="num"><span class="cell-stack">
            <?php if (invoice_is_simple($inv)): ?>
                <?= e(money(...invoice_total($inv))) ?>
                <small class="cell-sub"><?= invoice_simple_given($inv) !== '' ? 'remis · reçu ' . e(invoice_simple_given($inv)) : ((float) $inv['amount_received'] > 0 ? 'remis' : 'reçu') ?></small>
            <?php else: ?>
            <?= e(money($inv['amount_given'], $inv['source_currency'])) ?>
            <?php endif; ?>
            <?php if (invoice_is_simple($inv)): ?>
            <?php elseif (!invoice_same_currency($inv)): ?>
                <small class="cell-sub">→ <?= e(money($inv['amount_received'], $inv['target_currency'])) ?></small>
            <?php elseif ((float) $inv['fees'] > 0): ?>
                <small class="cell-sub">net <?= e(money($inv['amount_received'], $inv['target_currency'])) ?></small>
            <?php endif; ?>
        </span></td>
        <td data-label="Agent"><?= e($inv['agent_name']) ?></td>
        <td class="actions">
            <?= action_menu(array_filter([
                ['link', 'Voir le reçu', 'invoices.php?action=view&id=' . (int) $inv['id'], 'eye'],
                ['link', 'Imprimer', 'print-invoice.php?id=' . (int) $inv['id'], 'printer', ['target' => '_blank']],
                ['link', 'Exporter en PDF', 'pdf.php?type=receipt&id=' . (int) $inv['id'], 'download'],
                is_admin() ? ['sep'] : [],
                delete_menu_item((int) $inv['id'], "Êtes-vous sûr de vouloir supprimer définitivement le reçu {$inv['invoice_number']} ? Cette action est irréversible.", 'Supprimer le reçu'),
            ]), 'Actions du reçu ' . $inv['invoice_number']) ?>
        </td>
    </tr>
    <?php
    return (string) ob_get_clean();
}

const INVOICE_TABLE_HEAD = '<thead><tr><th>N° reçu</th><th>Date</th><th>Client</th><th>Opération</th><th class="num">Montants</th><th>Agent</th><th class="actions"><span class="visually-hidden">Actions</span></th></tr></thead>';

/* ==========================================================================
   Vue : détail
   ========================================================================== */

if ($action === 'view') {
    $inv = db_one('SELECT * FROM invoices WHERE id = ?', [$id]);
    if (!$inv) {
        flash('error', 'Reçu introuvable.');
        redirect('invoices.php');
    }

    dash_header('Reçu de caisse ' . $inv['invoice_number'], 'invoices', ['assets/css/kyc-link.css']);
    ?>
    <div class="toolbar">
        <a href="invoices.php?action=list" class="btn btn--ghost"><?= icon('arrow-left') ?> Tous les reçus</a>
        <div class="toolbar__actions">
            <form method="post" class="inline-form">
                <?= csrf_field() ?>
                <input type="hidden" name="op" value="status">
                <input type="hidden" name="id" value="<?= (int) $inv['id'] ?>">
                <label class="visually-hidden" for="status-change">Changer le statut</label>
                <select name="status" id="status-change" data-autosubmit>
                    <?php foreach (INVOICE_STATUSES as $key => $s): ?>
                        <option value="<?= e($key) ?>" <?= $key === $inv['status'] ? 'selected' : '' ?>><?= e($s['label']) ?></option>
                    <?php endforeach; ?>
                </select>
            </form>
            <a href="pdf.php?type=receipt&amp;id=<?= (int) $inv['id'] ?>" class="btn btn--ghost" download><?= icon('download') ?> Télécharger le PDF</a>
            <a href="print-invoice.php?id=<?= (int) $inv['id'] ?>&amp;autoprint=1" class="btn btn--primary" target="_blank" rel="noopener"><?= icon('printer') ?> Imprimer</a>
        </div>
    </div>

    <section class="panel">
        <div class="detail-head">
            <div>
                <p class="detail-head__label"><?= e(OPERATION_TYPES[$inv['operation_type']] ?? $inv['operation_type']) ?></p>
                <h2 class="detail-head__number"><?= e($inv['invoice_number']) ?></h2>
                <p class="cell-sub"><?= e(fdate($inv['created_at'] ?: $inv['issue_date'], true)) ?> · Agent : <?= e($inv['agent_name']) ?></p>
            </div>
            <?= badge($inv['status'], INVOICE_STATUSES) ?>
        </div>

        <div class="detail-grid">
            <dl class="detail-list">
                <div><dt>Client</dt><dd><?= e($inv['client_name']) ?></dd></div>
                <div><dt>Téléphone / WhatsApp</dt><dd><?= e($inv['client_phone'] ?? '—') ?></dd></div>
                <?php if (!empty($inv['client_id_number'])): ?><div><dt>N° CNI / passeport / RCCM</dt><dd><?= e($inv['client_id_number']) ?></dd></div><?php endif; ?>
                <?php if (!empty($inv['client_address'])): ?><div><dt>Adresse</dt><dd><?= e($inv['client_address']) ?></dd></div><?php endif; ?>
                <?php if (!empty($inv['client_email'])): ?><div><dt>E-mail</dt><dd><a href="mailto:<?= e($inv['client_email']) ?>"><?= e($inv['client_email']) ?></a></dd></div><?php endif; ?>
                <div><dt>Dossier GTC-Vault</dt><dd data-kyc-detail><?= kyc_link_summary(!empty($inv['vault_client_id']) ? (kyc_clients_by_ids([(int) $inv['vault_client_id']])[(int) $inv['vault_client_id']] ?? null) : null, $inv['kyc_status'] ?? null) ?></dd></div>
                <div><dt>Mode de paiement</dt><dd><?= e(PAYMENT_METHODS[$inv['payment_method']] ?? $inv['payment_method']) ?></dd></div>
                <div><dt>Motif</dt><dd><?= e(invoice_reason_text($inv)) ?></dd></div>
                <?php if (!empty($inv['shipment_id']) && ($shp = shipment_find((int) $inv['shipment_id']))): ?>
                    <div><dt>Dossier de suivi</dt><dd><a href="shipments.php?id=<?= (int) $shp['id'] ?>" class="link-strong"><?= e($shp['tracking_number']) ?></a></dd></div>
                <?php endif; ?>
                <?php if ($inv['printer_id'] && ($prn = printer_find((int) $inv['printer_id'], false))): ?><div><dt>Imprimante</dt><dd><?= e($prn['printer_name']) ?></dd></div><?php endif; ?>
            </dl>
            <dl class="detail-list">
                <?php if (invoice_is_simple($inv)): ?>
                    <div><dt>Mode</dt><dd>Simple, sans conversion</dd></div>
                    <?php if (invoice_simple_given($inv) !== ''): ?><div><dt>Montant reçu</dt><dd><?= e(invoice_simple_given($inv)) ?></dd></div><?php endif; ?>
                <?php else: ?>
                    <div><dt>Montant versé</dt><dd><?= e(money($inv['amount_given'], $inv['source_currency'])) ?></dd></div>
                <?php endif; ?>
                <?php if (!invoice_is_simple($inv) && !invoice_same_currency($inv)): ?>
                    <div><dt>Taux appliqué</dt><dd><?= e(rate_text($inv)) ?></dd></div>
                <?php endif; ?>
                <?php if ((float) $inv['fees'] > 0): ?>
                    <div><dt>Commission</dt><dd><?= e(money($inv['fees'], $inv['source_currency'])) ?></dd></div>
                <?php endif; ?>
                <div class="detail-list__total"><dt><?= invoice_is_simple($inv) ? e(invoice_total_label($inv)) : (invoice_is_payment($inv) ? 'Montant réglé' : 'Montant à recevoir') ?></dt><dd><?= e(money(...invoice_total($inv))) ?></dd></div>
            </dl>
        </div>
        <?php if ($inv['description']): ?>
            <p class="detail-notes"><strong>Notes :</strong> <?= nl2br(e($inv['description'])) ?></p>
        <?php endif; ?>
    </section>

    <?php if (is_admin()): ?>
        <div class="danger-zone">
            <?= delete_button((int) $inv['id'], "Êtes-vous sûr de vouloir supprimer définitivement le reçu {$inv['invoice_number']} ? Cette action est irréversible.", 'Supprimer le reçu') ?>
        </div>
    <?php endif; ?>
    <?php
    dash_footer();
    exit;
}

/* ==========================================================================
   Vue : toutes les factures
   ========================================================================== */

if ($action === 'list') {
    $q       = query('q');
    $type    = query('type');
    $page    = max(1, (int) query('page', '1'));
    $perPage = 25;

    $where  = [];
    $params = [];
    if ($q !== '') {
        $where[] = '(invoice_number LIKE ? OR client_name LIKE ? OR client_phone LIKE ? OR agent_name LIKE ? OR sender_name LIKE ? OR transaction_reason LIKE ? OR client_id_number LIKE ?)';
        $like    = '%' . $q . '%';
        array_push($params, $like, $like, $like, $like, $like, $like, $like);
    }
    if (isset(OPERATION_TYPES[$type])) {
        $where[]  = 'operation_type = ?';
        $params[] = $type;
    }
    // Même date que la colonne « Date » de la liste (invoice_row) : création du reçu, à défaut date d'émission
    [$from, $to, $dateWhere, $dateParams] = list_date_range('COALESCE(created_at, issue_date)');
    array_push($where, ...$dateWhere);
    array_push($params, ...$dateParams);
    $whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';
    $filters  = array_filter(['action' => 'list', 'q' => $q, 'type' => $type, 'from' => $from, 'to' => $to]);

    // Export Excel / CSV : toutes les lignes correspondant aux filtres affichés (includes/csv_export.php)
    if ($format = export_format()) {
        activity_log('export', 'invoice', null, 'Export ' . strtoupper($format) . ' des reçus', array_filter(['filtres' => http_build_query(array_diff_key($filters, ['action' => 1]))]));
        $stmt = db_query("SELECT * FROM invoices {$whereSql} ORDER BY id DESC", $params);
        $dec  = fn (?string $cur) => DASH_CURRENCIES[$cur]['decimals'] ?? 2;
        export_send($format, 'recus-de-caisse', 'Reçus de caisse', [
            ['label' => 'N° reçu',            'width' => 20],
            ['label' => 'Date',               'type' => 'date',   'width' => 12],
            ['label' => 'Heure',              'type' => 'time',   'width' => 8],
            ['label' => 'Client',             'width' => 26],
            ['label' => 'Téléphone',          'width' => 16],
            ['label' => 'Opération',          'width' => 18],
            ['label' => 'Montant remis',      'type' => 'amount', 'width' => 17],
            ['label' => 'Devise remise',      'width' => 9],
            ['label' => 'Montant reçu',       'type' => 'amount', 'width' => 17],
            ['label' => 'Devise reçue',       'width' => 9],
            ['label' => 'Taux',               'type' => 'amount', 'decimals' => 6, 'width' => 13],
            ['label' => 'Sens du taux',       'width' => 14],
            ['label' => 'Commission',         'type' => 'amount', 'width' => 13],
            ['label' => 'Mode de paiement',   'width' => 16],
            ['label' => 'Motif',              'width' => 34],
            ['label' => 'Émetteur',           'width' => 22],
            ['label' => 'Statut',             'width' => 11],
            ['label' => 'Agent',              'width' => 20],
            ['label' => 'E-mail',             'width' => 26],
            ['label' => "Date d'émission",    'type' => 'date',   'width' => 12],
            ['label' => 'Mode',               'width' => 10],
        ], (function () use ($stmt, $dec) {
            while ($r = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $simple = invoice_is_simple($r);   // montant absent, taux et sens : cases vides
                $when = $r['created_at'] ?: $r['issue_date'];   // même date que la colonne « Date » de la liste
                yield [$r['invoice_number'], $when, $r['created_at'] ?: null, $r['client_name'], $r['client_phone'],
                    OPERATION_TYPES[$r['operation_type']] ?? $r['operation_type'],
                    ...($simple && (float) $r['amount_given'] <= 0 ? [null, ''] : [[$r['amount_given'], $dec($r['source_currency'])], currency_label((string) $r['source_currency'])]),
                    ...($simple && (float) $r['amount_received'] <= 0 ? [null, ''] : [[$r['amount_received'], $dec($r['target_currency'])], currency_label((string) $r['target_currency'])]),
                    ...($simple ? [null, ''] : [$r['exchange_rate'], $r['rate_direction'] === 'divide' ? 'Division' : 'Multiplication']),
                    [$r['fees'], $dec($r['source_currency'])], $r['payment_method'], $r['transaction_reason'], $r['sender_name'],
                    INVOICE_STATUSES[$r['status']]['label'] ?? $r['status'], $r['agent_name'], $r['client_email'], $r['issue_date'],
                    $simple ? 'Simple' : 'Standard'];
            }
        })());
    }

    $total    = (int) db_value("SELECT COUNT(*) FROM invoices {$whereSql}", $params);
    $offset   = ($page - 1) * $perPage;
    $rows     = db_all("SELECT * FROM invoices {$whereSql} ORDER BY id DESC LIMIT {$perPage} OFFSET {$offset}", $params);

    dash_header('Tous les reçus', 'invoices', ['assets/css/kyc-link.css']);
    ?>
    <div class="toolbar">
        <form method="get" class="filters" role="search">
            <input type="hidden" name="action" value="list">
            <div class="search">
                <?= icon('search') ?>
                <label class="visually-hidden" for="q">Rechercher</label>
                <input id="q" name="q" type="search" placeholder="N°, client, motif, agent…" value="<?= e($q) ?>">
            </div>
            <label class="visually-hidden" for="f-type">Type</label>
            <select id="f-type" name="type" data-autosubmit>
                <option value="">Toutes opérations</option>
                <?php foreach (OPERATION_TYPES as $key => $label): ?>
                    <option value="<?= e($key) ?>" <?= $key === $type ? 'selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?>
            </select>
            <?= list_date_inputs($from, $to) ?>
            <?php if ($q !== '' || $type !== '' || $from !== '' || $to !== ''): ?><a href="invoices.php?action=list" class="btn btn--ghost btn--sm">Réinitialiser</a><?php endif; ?>
        </form>
        <div class="toolbar__actions">
            <?= export_buttons('invoices.php', $filters, $total, $total > 1 ? 'reçus' : 'reçu') ?>
            <a href="invoices.php" class="btn btn--primary"><?= icon('plus') ?> Nouveau reçu</a>
        </div>
    </div>
    <?php if ($from !== '' || $to !== ''): ?>
        <p class="page-intro list-period"><?= icon('clock') ?> <?= $total ?> reçu<?= $total > 1 ? 's' : '' ?> <?= $from !== '' && $to !== '' ? 'du ' . e(fdate($from)) . ' au ' . e(fdate($to)) : ($from !== '' ? 'depuis le ' . e(fdate($from)) : 'jusqu\'au ' . e(fdate($to))) ?></p>
    <?php endif; ?>

    <section class="panel">
        <?php if (!$rows): ?>
            <p class="empty">Aucun reçu ne correspond à ces critères.</p>
        <?php else: ?>
            <div class="table-wrap">
                <table class="table table--hover table--stack"><?= INVOICE_TABLE_HEAD ?><tbody>
                    <?php foreach ($rows as $inv) { echo invoice_row($inv); } ?>
                </tbody></table>
            </div>
            <?= pagination($total, $page, $perPage, $filters) ?>
        <?php endif; ?>
    </section>
    <?php
    dash_footer();
    exit;
}

/* ==========================================================================
   Vue par défaut : saisie rapide + 10 dernières transactions
   ========================================================================== */

$prefilled = false;
if ($form === null) {
    $form = [
        'client_name' => '', 'client_phone' => '', 'client_email' => '', 'client_address' => '', 'client_id_number' => '', 'vault' => null, 'operation_type' => 'Exchange',
        // Devise source par défaut : FCFA (la plupart des opérations du guichet) ; une autre devise se choisit dans la liste
        'amount_given' => '', 'source_currency' => 'XAF', 'target_currency' => settings_currency(),
        'exchange_rate' => '', 'rate_direction' => 'multiply', 'fees' => '0', 'payment_method' => 'Espèces', 'transaction_reason' => '',
        'printer_id' => (int) db_value('SELECT printer_id FROM invoices WHERE agent_id = ? AND printer_id IS NOT NULL ORDER BY id DESC LIMIT 1', [$user['id']]),
        'shipment_code' => '',
        // Mode : celui demandé (?mode=simple), sinon celui du dernier reçu de l'agent
        'receipt_mode' => in_array(query('mode'), ['simple', 'standard'], true) ? query('mode')
            : (db_value('SELECT receipt_mode FROM invoices WHERE agent_id = ? ORDER BY id DESC LIMIT 1', [$user['id']]) === 'simple' ? 'simple' : 'standard'),
        'simple_in' => '', 'simple_in_currency' => 'XAF', 'simple_out' => '', 'simple_out_currency' => 'XAF',
    ];
    // Paiement d'un dossier de suivi (bouton « Encaisser un paiement » de dashboard/shipments.php) : client, dossier et motif repris
    if (($shipment = (int) query('shipment') ? shipment_find((int) query('shipment')) : null)) {
        $form = array_merge($form, [
            'operation_type' => 'Fret/Transit', 'target_currency' => 'XAF', 'source_currency' => 'XAF',
            'client_name' => $shipment['client_name'], 'client_phone' => (string) $shipment['client_phone'],
            'shipment_code' => $shipment['tracking_number'],
            'transaction_reason' => 'Fret ' . mb_strtolower(SHIPMENT_MODES[$shipment['transport_mode']] ?? '') . ' — dossier ' . $shipment['tracking_number'],
        ]);
        $fromShipment = $shipment;
    }
    // Pré-remplissage depuis le simulateur : chaque paramètre est validé, les autres sont ignorés
    $prefill = [
        'operation_type'  => fn ($v) => isset(OPERATION_TYPES[$v]),
        'source_currency' => fn ($v) => isset(DASH_CURRENCIES[$v]),
        'target_currency' => fn ($v) => isset(DASH_CURRENCIES[$v]),
        'rate_direction'  => fn ($v) => in_array($v, RATE_DIRECTIONS, true),
        'amount_given'    => fn ($v) => is_numeric($v) && (float) $v > 0,
        'exchange_rate'   => fn ($v) => is_numeric($v) && (float) $v > 0,
        'fees'            => fn ($v) => is_numeric($v) && (float) $v >= 0,
    ];
    foreach ($prefill as $key => $isValid) {
        $value = query($key);
        if ($value !== '' && $isValid($value)) {
            $form[$key] = in_array($key, ['amount_given', 'exchange_rate', 'fees'], true)
                ? str_replace('.', ',', $value) : $value;
            $prefilled = true;
            $form['receipt_mode'] = 'standard';   // calcul repris du simulateur
        }
    }
}
$printers = printers_list(true);
if (!in_array((int) $form['printer_id'], array_map('intval', array_column($printers, 'id')), true)) {
    $form['printer_id'] = (int) ($printers[0]['id'] ?? 0);   // imprimante par défaut (première de la liste)
}
// Commission de guichet par défaut (Paramètres → Taux & commissions) : appliquée en direct à un nouveau reçu,
// jamais à un formulaire renvoyé avec erreurs ni à des frais déjà repris du simulateur
$autoCommission = empty($errors) && query('fees') === '' ? max(0.0, (float) setting('commission_percent', '0')) : 0.0;
$recent = db_all('SELECT * FROM invoices ORDER BY id DESC LIMIT 10');
$err = fn (string $k) => isset($errors[$k]) ? '<small class="field__error">' . e($errors[$k]) . '</small>' : '';
$inv = fn (string $k) => isset($errors[$k]) ? ' aria-invalid="true"' : '';
$currencyOptions = function (string $selected): string {
    $html = '';
    foreach (DASH_CURRENCIES as $code => $c) {
        $html .= '<option value="' . e($code) . '"' . ($code === $selected ? ' selected' : '') . '>' . e(currency_label($code)) . ' — ' . e($c['label']) . '</option>';
    }
    return $html;
};

// Liste courte (code seul) à côté des montants du mode simple
$currencyCodes = function (string $selected): string {
    $html = '';
    foreach (DASH_CURRENCIES as $code => $c) {
        $html .= '<option value="' . e($code) . '" title="' . e($c['label']) . '"' . ($code === $selected ? ' selected' : '') . '>' . e(currency_label($code)) . '</option>';
    }
    return $html;
};
$isSimple = $form['receipt_mode'] === 'simple';
$hideSimple   = $isSimple ? '' : ' hidden';
$hideStandard = $isSimple ? ' hidden' : '';

dash_header('Reçus de caisse', 'invoices', ['assets/css/kyc-link.css']);
?>

<?php if ($errors): ?>
    <div class="alert alert--error" role="alert"><?= icon('alert') ?><p>Merci de corriger les champs indiqués.</p></div>
<?php elseif (!empty($fromShipment)): ?>
    <div class="alert alert--success" role="status"><?= icon('ship') ?><p>Paiement du dossier <strong><?= e($fromShipment['tracking_number']) ?></strong> : saisissez le montant réglé puis enregistrez.</p></div>
<?php elseif ($prefilled): ?>
    <div class="alert alert--success" role="status"><?= icon('calc') ?><p>Reçu pré-rempli depuis le simulateur : complétez les informations du client puis enregistrez.</p></div>
<?php endif; ?>

<?php if ($closingBlock): $cb = $closingBlock[0]; ?>
<!-- ==================== SAISIE BLOQUÉE : CLÔTURE OBLIGATOIRE ==================== -->
<section class="panel closing-block" role="alert">
    <span class="closing-block__icon"><?= icon('lock') ?></span>
    <h2>Clôturez d'abord la caisse du <?= e(closing_day_label($cb['date'])) ?></h2>
    <p>Une journée passée n'a pas été clôturée<?= count($closingBlock) > 1 ? ' (' . count($closingBlock) . ' journées au total)' : '' ?>.
        Vérifiez la caisse physique et validez la clôture : la saisie des reçus reprendra aussitôt.</p>
    <div class="closing-block__actions">
        <a href="cash-closing.php?date=<?= e($cb['date']) ?>" class="btn btn--primary btn--lg"><?= icon('check') ?> Clôturer la caisse du <?= e(fdate($cb['date'])) ?></a>
        <a href="invoices.php?action=list" class="btn btn--ghost btn--lg">Consulter les reçus</a>
    </div>
    <p class="help-text">Règle fixée par l'administration (Paramètres → Taux &amp; commissions → Clôture de caisse).</p>
</section>
<?php else: ?>
<!-- ==================== SAISIE RAPIDE ==================== -->
<form method="post" class="panel form invoice-form" id="invoice-form" novalidate
      data-rates="<?= e(json_encode(company_rates_js())) ?>"
      data-rates-updated="<?= e(company_rates_updated_label()) ?>"
      data-rates-api="rates-api.php"
      data-payment-ops="<?= e(json_encode(PAYMENT_OPERATIONS)) ?>"
      data-commission="<?= e((string) $autoCommission) ?>"
      data-decimals="<?= e(json_encode(array_map(fn ($c) => $c['decimals'], DASH_CURRENCIES))) ?>">
    <?= csrf_field() ?>
    <input type="hidden" name="op" value="save">

    <header class="panel__head">
        <h2 class="panel__title"><?= icon('file') ?> Nouveau reçu</h2>
        <p class="cell-sub">N° attribué automatiquement · Agent : <strong><?= e($user['name']) ?></strong></p>
    </header>

    <div class="receipt-mode" role="radiogroup" aria-label="Mode du reçu">
        <label class="receipt-mode__item">
            <input type="radio" name="receipt_mode" value="standard" <?= $isSimple ? '' : 'checked' ?>>
            <span class="receipt-mode__icon" aria-hidden="true"><?= icon('exchange') ?></span>
            <span class="receipt-mode__text"><strong>Avec conversion</strong><small>Taux et commission calculés</small></span>
        </label>
        <label class="receipt-mode__item">
            <input type="radio" name="receipt_mode" value="simple" <?= $isSimple ? 'checked' : '' ?>>
            <span class="receipt-mode__icon" aria-hidden="true"><?= icon('receipt') ?></span>
            <span class="receipt-mode__text"><strong>Simple</strong><small>Montants imprimés tels que saisis</small></span>
        </label>
    </div>

    <fieldset class="form-section">
        <legend>Client</legend>
        <div class="form-grid">
            <!-- Passerelle GTC-Vault : recherche du dossier KYC, remplissage des champs, badge de conformité -->
            <?= kyc_link_field($form['vault'] ?? null,
                ['name' => 'client_name', 'phone' => 'client_phone', 'email' => 'client_email', 'address' => 'client_address', 'idNumber' => 'client_id_number'],
                $errors['vault_client'] ?? null) ?>
            <div class="field">
                <label for="client_name">Nom &amp; Prénom *</label>
                <input id="client_name" name="client_name" required maxlength="150" autocomplete="off" value="<?= e($form['client_name']) ?>"<?= $inv('client_name') ?>>
                <?= $err('client_name') ?>
            </div>
            <div class="field">
                <label for="client_phone">Téléphone / WhatsApp</label>
                <input id="client_phone" name="client_phone" type="tel" maxlength="50" autocomplete="off" placeholder="+237 6XX XX XX XX" value="<?= e($form['client_phone'] ?? '') ?>"<?= $inv('client_phone') ?>>
                <?= $err('client_phone') ?>
            </div>
            <div class="field">
                <label for="client_id_number">N° CNI / passeport / RCCM</label>
                <input id="client_id_number" name="client_id_number" maxlength="100" autocomplete="off" style="text-transform: uppercase" value="<?= e((string) ($form['client_id_number'] ?? '')) ?>"<?= $inv('client_id_number') ?>>
                <?= $err('client_id_number') ?>
            </div>
            <div class="field">
                <label for="client_address">Adresse</label>
                <input id="client_address" name="client_address" maxlength="255" autocomplete="off" placeholder="Quartier, ville" value="<?= e((string) ($form['client_address'] ?? '')) ?>"<?= $inv('client_address') ?>>
                <?= $err('client_address') ?>
            </div>
            <div class="field">
                <label for="client_email">E-mail</label>
                <input id="client_email" name="client_email" type="email" maxlength="190" autocomplete="off" inputmode="email" placeholder="nom@exemple.com" value="<?= e((string) ($form['client_email'] ?? '')) ?>"<?= $inv('client_email') ?>>
                <?= $err('client_email') ?>
            </div>
            <div class="field">
                <label for="operation_type">Type d'opération *</label>
                <select id="operation_type" name="operation_type"<?= $inv('operation_type') ?>>
                    <?php foreach (OPERATION_TYPES as $key => $label): ?>
                        <option value="<?= e($key) ?>" <?= $key === $form['operation_type'] ? 'selected' : '' ?>><?= e($label) ?></option>
                    <?php endforeach; ?>
                </select>
                <?= $err('operation_type') ?>
            </div>
            <!-- Paiement de fret / transit uniquement (assets/js/dashboard.js) -->
            <div class="field" data-payment-only>
                <label for="shipment_code">Dossier de suivi <small>(facultatif)</small></label>
                <input id="shipment_code" name="shipment_code" maxlength="20" autocomplete="off" placeholder="GTC-XXXX-XXXX" value="<?= e((string) ($form['shipment_code'] ?? '')) ?>"<?= $inv('shipment_code') ?>>
                <small class="field__hint">Le reçu mentionne le dossier et apparaît dans sa fiche.</small>
                <?= $err('shipment_code') ?>
            </div>
        </div>
    </fieldset>

    <fieldset class="form-section">
        <legend data-legend-standard="Montants &amp; taux" data-legend-simple="Montants"><?= $isSimple ? 'Montants' : 'Montants &amp; taux' ?></legend>
        <div class="form-grid form-grid--amounts">
            <!-- Mode simple : montants imprimés tels que saisis -->
            <div class="field receipt-amount" data-simple-only<?= $hideSimple ?>>
                <label for="simple_in" data-label-exchange="Montant reçu du client" data-label-payment="Montant réglé">Montant reçu du client</label>
                <div class="input-action">
                    <input id="simple_in" name="simple_in" inputmode="decimal" autocomplete="off" placeholder="0" value="<?= e((string) $form['simple_in']) ?>"<?= $inv('simple_in') ?>>
                    <select name="simple_in_currency" id="simple_in_currency" aria-label="Devise du montant reçu"><?= $currencyCodes($form['simple_in_currency']) ?></select>
                </div>
                <?= $err('simple_in') ?>
            </div>
            <div class="field receipt-amount" data-simple-only data-exchange-only<?= $hideSimple ?>>
                <label for="simple_out">Montant remis au client <small class="field__hint">(facultatif)</small></label>
                <div class="input-action">
                    <input id="simple_out" name="simple_out" inputmode="decimal" autocomplete="off" placeholder="0" value="<?= e((string) $form['simple_out']) ?>"<?= $inv('simple_out') ?>>
                    <select name="simple_out_currency" id="simple_out_currency" aria-label="Devise du montant remis"><?= $currencyCodes($form['simple_out_currency']) ?></select>
                </div>
                <?= $err('simple_out') ?>
            </div>
            <div class="field" data-standard-only<?= $hideStandard ?>>
                <label for="amount_given" data-label-exchange="Montant versé *" data-label-payment="Montant réglé *">Montant versé *</label>
                <input id="amount_given" name="amount_given" inputmode="decimal" required autocomplete="off" value="<?= e((string) $form['amount_given']) ?>"<?= $inv('amount_given') ?>>
                <?= $err('amount_given') ?>
            </div>
            <div class="field" data-standard-only<?= $hideStandard ?>>
                <label for="source_currency" data-label-exchange="Devise source" data-label-payment="Devise du paiement">Devise source</label>
                <select id="source_currency" name="source_currency"<?= $inv('source_currency') ?>><?= $currencyOptions($form['source_currency']) ?></select>
                <?= $err('source_currency') ?>
            </div>
            <div class="field" data-standard-only data-exchange-only<?= $hideStandard ?>>
                <label for="target_currency">Devise cible</label>
                <select id="target_currency" name="target_currency"<?= $inv('target_currency') ?>><?= $currencyOptions($form['target_currency']) ?></select>
                <?= $err('target_currency') ?>
            </div>
            <div class="field" data-standard-only data-exchange-only<?= $hideStandard ?>>
                <label for="exchange_rate">Taux appliqué *</label>
                <div class="input-action">
                    <input id="exchange_rate" name="exchange_rate" inputmode="decimal" required autocomplete="off" value="<?= e((string) $form['exchange_rate']) ?>"<?= $inv('exchange_rate') ?>>
                    <button type="button" class="btn btn--ghost btn--sm" id="rate-suggest" title="Reprendre le taux de la grille de l'entreprise (Taux de change)">Taux GTC</button>
                </div>
                <small class="rate-badge" id="rate-badge" aria-live="polite"></small>
                <?= $err('exchange_rate') ?>
            </div>
            <div class="field" data-standard-only data-exchange-only<?= $hideStandard ?>>
                <label for="rate_direction">Sens du taux</label>
                <select id="rate_direction" name="rate_direction">
                    <option value="multiply" <?= $form['rate_direction'] === 'multiply' ? 'selected' : '' ?>>1 source = taux cible (×)</option>
                    <option value="divide" <?= $form['rate_direction'] === 'divide' ? 'selected' : '' ?>>1 cible = taux source (÷)</option>
                </select>
                <?= $err('rate_direction') ?>
            </div>
            <div class="field" data-standard-only data-exchange-only<?= $hideStandard ?>>
                <label for="fees">Commission / frais <small class="field__hint">(en devise source)</small></label>
                <input id="fees" name="fees" inputmode="decimal" autocomplete="off" value="<?= e((string) ($form['fees'] ?? '0')) ?>"<?= $inv('fees') ?>>
                <?php if ($autoCommission > 0): ?>
                    <small class="field__hint" id="fees-hint">Commission par défaut : <?= e(str_replace('.', ',', (string) $autoCommission)) ?> % du montant versé (Paramètres → Taux &amp; commissions), modifiable.</small>
                <?php endif; ?>
                <?= $err('fees') ?>
            </div>
            <div class="field">
                <label for="payment_method">Mode de paiement</label>
                <select id="payment_method" name="payment_method"<?= $inv('payment_method') ?>>
                    <?php foreach (PAYMENT_METHODS as $key => $label): ?>
                        <option value="<?= e($key) ?>" <?= $key === $form['payment_method'] ? 'selected' : '' ?>><?= e($label) ?></option>
                    <?php endforeach; ?>
                </select>
                <?= $err('payment_method') ?>
            </div>
        </div>
    </fieldset>

    <fieldset class="form-section">
        <legend>Informations complémentaires</legend>
        <div class="form-grid">
            <div class="field field--full">
                <label for="transaction_reason">Motif / Expéditeur</label>
                <input id="transaction_reason" name="transaction_reason" maxlength="255" autocomplete="off" list="reason-suggestions"
                       placeholder="Ex. Frais de scolarité — ou nom de l'expéditeur" value="<?= e((string) ($form['transaction_reason'] ?? '')) ?>"<?= $inv('transaction_reason') ?>>
                <datalist id="reason-suggestions">
                    <option value="Assistance familiale">
                    <option value="Frais de scolarité">
                    <option value="Achat d'équipements">
                    <option value="Achat de marchandises">
                    <option value="Frais médicaux">
                    <option value="Voyage">
                    <option value="Règlement fournisseur">
                </datalist>
                <small class="field__hint">Motif de l'opération et/ou nom de la personne qui dépose ou envoie (ex. « Assistance familiale — Jean Mbarga »). Facultatif : « Non spécifié » sur le reçu s'il est laissé vide.</small>
                <?= $err('transaction_reason') ?>
            </div>
        </div>
    </fieldset>

    <!-- Montant calculé automatiquement -->
    <div class="net-box" aria-live="polite">
        <span class="net-box__label" id="net-label">Montant à recevoir</span>
        <strong class="net-box__value" id="net-amount">—</strong>
        <span class="net-box__detail" id="net-detail">Saisissez le montant versé et le taux.</span>
    </div>

    <div class="form-actions invoice-form__submit">
        <div class="field invoice-form__printer">
            <label for="printer_id">Imprimante de sortie</label>
            <?php if ($printers): ?>
                <!-- Liste actualisée en temps réel (assets/js/printers.js → printers-api.php) -->
                <div class="printer-picker" data-printer-picker data-api="printers-api.php">
                    <div class="printer-picker__row">
                        <select id="printer_id" name="printer_id"<?= $inv('printer_id') ?>>
                            <?php foreach ($printers as $p): ?>
                                <option value="<?= (int) $p['id'] ?>" title="<?= e($p['printer_location']) ?>" <?= (int) $form['printer_id'] === (int) $p['id'] ? 'selected' : '' ?>>
                                    <?= e($p['printer_name']) ?> · <?= e(['a4' => 'A4', 'a5' => 'A5', 'ticket' => 'Ticket 80 mm'][$p['paper_format']] ?? $p['paper_format']) ?><?= (int) $p['is_default'] === 1 ? ' (par défaut)' : '' ?><?= printer_is_direct($p) ? ' · envoi direct' : '' ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <button type="button" class="btn btn--ghost printer-picker__refresh" data-printer-refresh title="Actualiser la liste et détecter les imprimantes du réseau"><?= icon('refresh') ?> Actualiser / Détecter les imprimantes</button>
                    </div>
                    <p class="printer-picker__status" data-printer-status aria-live="polite"></p>
                </div>
                <?= $err('printer_id') ?>
            <?php else: ?>
                <p class="field__hint">Aucune imprimante configurée : le reçu sortira sur l'imprimante par défaut du poste<?= is_admin() ? ' (<a href="settings.php#systeme">ajouter une imprimante</a>)' : '' ?>.</p>
            <?php endif; ?>
        </div>
        <button type="submit" class="btn btn--primary btn--lg"><?= icon('printer') ?> Enregistrer &amp; Imprimer le reçu</button>
    </div>
</form>
<?php endif; ?>

<!-- ==================== 10 DERNIÈRES TRANSACTIONS ==================== -->
<section class="panel">
    <header class="panel__head">
        <h2 class="panel__title">Dernières transactions</h2>
        <a href="invoices.php?action=list" class="panel__link">Tous les reçus</a>
    </header>
    <?php if (!$recent): ?>
        <p class="empty">Aucun reçu enregistré pour le moment.</p>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table table--hover table--stack"><?= INVOICE_TABLE_HEAD ?><tbody>
                <?php foreach ($recent as $row) { echo invoice_row($row); } ?>
            </tbody></table>
        </div>
    <?php endif; ?>
</section>

<script src="<?= e(asset_url('assets/js/printers.js', site_root())) ?>" defer></script>
<script src="<?= e(asset_url('assets/js/kyc-link.js', site_root())) ?>" defer></script>
<?php dash_footer(); ?>
