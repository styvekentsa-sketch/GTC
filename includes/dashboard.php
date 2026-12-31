<?php
/**
 * Gabarit & utilitaires du Dashboard — Global Trading Corporation
 *
 * Usage dans une page de dashboard/ :
 *   require_once __DIR__ . '/../includes/dashboard.php';
 *   $user = require_login();
 *   dash_header('Titre', 'cle-du-menu');
 *   … contenu …
 *   dash_footer();
 */

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/icons.php';
require_once __DIR__ . '/user_avatar.php';   // user_avatar() : photo de profil des comptes
require_once __DIR__ . '/seo.php';      // asset_url() : fichiers CSS / JS versionnés

/* ==========================================================================
   Référentiels
   ========================================================================== */

const DASH_CURRENCIES = [
    'XAF' => ['label' => 'FCFA',            'decimals' => 0],
    'EUR' => ['label' => 'Euro',            'decimals' => 2],
    'USD' => ['label' => 'Dollar US',       'decimals' => 2],
    'CAD' => ['label' => 'Dollar canadien', 'decimals' => 2],
    'NGN' => ['label' => 'Naira',           'decimals' => 2],
    'AED' => ['label' => 'Dirham (Dubaï)',  'decimals' => 2],
    'CNY' => ['label' => 'Yuan',            'decimals' => 2],
];

/** Rôles des collaborateurs (table users). */
const USER_ROLES = [
    'admin'      => 'Administrateur',
    'caissier'   => 'Caissier',
    'agent'      => 'Agent',
    'secretaire' => 'Secrétaire / Accueil',
];

/** Rôles autorisés sur les opérations (tableau de bord, factures, simulateur, impression). */
const OPERATION_ROLES = ['admin', 'caissier', 'agent'];

/** Rôles autorisés sur la messagerie (messages du formulaire de contact). */
const MESSAGE_ROLES = ['admin', 'secretaire'];

/**
 * Rôles autorisés sur GTC-Vault (coffre-fort KYC : dossiers clients, CNI, pièces d'identité).
 * Mêmes rôles que KYC_VIEW_ROLES dans GTC-Vault. « conformite » n'existe pas encore dans USER_ROLES :
 * il prendra effet dès que ce rôle sera créé. Caissiers et accueil n'y ont pas accès.
 */
const VAULT_ROLES = ['admin', 'conformite', 'agent'];   // rôles d'origine ; les droits réels sont réglés dans vault/acces.php

require_once __DIR__ . '/cash_reminder.php';  // rappel « Caisse non clôturée » (fenêtre à la réouverture, bandeau)
require_once __DIR__ . '/annonces_access.php'; // annonces_can() : accès à Annonces & Vœux par employé
require_once __DIR__ . '/vault_access.php';   // vault_can() : droits GTC-Vault par rôle, réglés par l'administration

/**
 * Adresse de GTC-Vault vue depuis le Dashboard (GTC_VAULT_URL, includes/config.php), ou null si le module
 * n'est pas installé : une adresse locale n'est proposée que si le fichier existe (pas de carte menant à une
 * page introuvable). Une adresse complète (https://…) est toujours proposée.
 */
function vault_url(): ?string
{
    $url = defined('GTC_VAULT_URL') ? trim((string) GTC_VAULT_URL) : '';
    if ($url === '') {
        return null;
    }
    if (preg_match('#^https://#i', $url)) {
        return $url;
    }
    $file = __DIR__ . '/../dashboard/' . ltrim((string) parse_url($url, PHP_URL_PATH), '/');
    return !str_contains($url, '..') && is_file($file) ? $url : null;
}

/** Le compte connecté peut-il consulter les messages du site ? */
function can_access_messages(): bool
{
    return in_array(current_user()['role'] ?? '', MESSAGE_ROLES, true);
}

/** Statuts d'un message (valeurs de la colonne messages.status). */
const MESSAGE_STATUSES = [
    'unread'   => ['label' => 'Non lu',   'tone' => 'info'],
    'read'     => ['label' => 'Lu',       'tone' => 'muted'],
    'replied'  => ['label' => 'Répondu',  'tone' => 'success'],
    'archived' => ['label' => 'Archivé',  'tone' => 'warning'],
];

function role_label(?string $role): string
{
    return USER_ROLES[$role ?? ''] ?? 'Collaborateur';
}

const INVOICE_STATUSES = [
    'draft'     => ['label' => 'Brouillon',  'tone' => 'muted'],
    'pending'   => ['label' => 'En attente', 'tone' => 'warning'],
    'paid'      => ['label' => 'Payée',      'tone' => 'success'],
    'cancelled' => ['label' => 'Annulée',    'tone' => 'danger'],
];

/** Types d'opération (valeurs de la colonne invoices.operation_type). */
const OPERATION_TYPES = [
    'Dépôt'         => 'Dépôt',
    'Retrait'       => 'Retrait',
    'Exchange'      => 'Change / Exchange',
    'Transfert'     => 'Transfert de fonds',
    'Import/Export' => 'Import/Export',
    'Fret/Transit'  => 'Fret / Transit',
];

/**
 * Paiements de prestations (fret, transit) : le client règle une somme à l'agence, sans conversion ni remise d'argent.
 * Devise cible = devise source, taux 1, sans commission ; montant reçu = montant réglé (enregistré tel quel).
 * Reçu : « Montant réglé » au lieu de « Montant net à remettre » ; clôture de caisse : entrée seulement, pas de sortie.
 */
const PAYMENT_OPERATIONS = ['Fret/Transit'];

function invoice_is_payment(array $inv): bool
{
    return in_array($inv['operation_type'] ?? '', PAYMENT_OPERATIONS, true);
}

/**
 * Reçu en mode simple : les montants sont ceux saisis par l'agent, sans taux, commission ni calcul.
 *   amount_given    = montant reçu du client (0 si aucun)   · source_currency
 *   amount_received = montant remis au client (0 si aucun)  · target_currency
 * Un paiement de fret / transit reste un paiement (aucune conversion non plus), quel que soit le mode de saisie.
 */
function invoice_is_simple(array $inv): bool
{
    return ($inv['receipt_mode'] ?? '') === 'simple' && !invoice_is_payment($inv);
}

/** Montant principal du reçu : [montant, devise]. Mode simple : montant remis au client, à défaut montant reçu. */
function invoice_total(array $inv): array
{
    return invoice_is_simple($inv) && (float) $inv['amount_received'] <= 0
        ? [(float) $inv['amount_given'], (string) $inv['source_currency']]
        : [(float) $inv['amount_received'], (string) $inv['target_currency']];
}

/** Montant affiché dans les listes compactes : celui du client, ou le montant principal en mode simple. */
function invoice_list_amount(array $inv): string
{
    return invoice_is_simple($inv) ? money(...invoice_total($inv)) : money($inv['amount_given'], $inv['source_currency']);
}

/** Mode simple avec les deux montants : ligne « Montant reçu du client » au-dessus du total ; sinon ''. */
function invoice_simple_given(array $inv): string
{
    return invoice_is_simple($inv) && (float) $inv['amount_given'] > 0 && (float) $inv['amount_received'] > 0
        ? money($inv['amount_given'], $inv['source_currency']) : '';
}

/** Libellé du montant final du reçu (écran, impression, PDF, ticket). */
function invoice_total_label(array $inv): string
{
    if (invoice_is_simple($inv)) {
        return (float) $inv['amount_received'] > 0 ? 'Montant remis' : 'Montant reçu';
    }
    return invoice_is_payment($inv) ? 'Montant réglé' : 'Montant net à remettre';
}

/**
 * Texte de la ligne « Motif » d'une facture : motif et/ou nom de la personne qui effectue l'opération.
 * Les factures plus anciennes qui avaient un « Émetteur » séparé le reprennent ici.
 */
function invoice_reason_text(array $inv): string
{
    $reason = trim((string) ($inv['transaction_reason'] ?? ''));
    $sender = trim((string) ($inv['sender_name'] ?? ''));
    if ($reason !== '' && $sender !== '') {
        return $reason . ' (' . $sender . ')';
    }
    return $reason !== '' ? $reason : ($sender !== '' ? $sender : 'Non spécifié');
}

/** Modes de paiement (valeurs de la colonne invoices.payment_method). */
const PAYMENT_METHODS = [
    'Espèces'      => 'Espèces',
    'Orange Money' => 'Orange Money',
    'Mobile Money' => 'Mobile Money',
    'Virement'     => 'Virement',
];

/** Sens de saisie du taux. */
const RATE_DIRECTIONS = ['multiply', 'divide'];

/** Libellé d'affichage d'une devise (XAF → FCFA). */
function currency_label(string $code): string
{
    return $code === 'XAF' ? 'FCFA' : $code;
}

/**
 * Montant à recevoir.
 *   multiply : taux saisi « 1 devise source = X devise cible »  → montant × taux
 *   divide   : taux saisi « 1 devise cible = X devise source »  → montant ÷ taux
 * Arrondi selon la devise cible (0 décimale pour le FCFA).
 */
function compute_received(float $given, float $rate, string $direction, string $target): float
{
    $decimals = DASH_CURRENCIES[$target]['decimals'] ?? 2;
    $value    = $direction === 'divide' ? $given / $rate : $given * $rate;
    return round($value, $decimals);
}

/** Opération sans conversion : devise remise = devise reçue (ex. dépôt ou retrait en FCFA). */
function invoice_same_currency(array $inv): bool
{
    return (string) $inv['source_currency'] === (string) $inv['target_currency'];
}

/**
 * Montants d'un reçu en une ligne : « 100,00 EUR → 64 284 FCFA » pour un change ;
 * « 50 000 FCFA » sans conversion (« 50 000 FCFA, net 49 000 FCFA » si une commission est prélevée).
 */
function invoice_amounts_text(array $inv): string
{
    $given = money($inv['amount_given'], $inv['source_currency']);
    if (invoice_is_simple($inv)) {
        $both = invoice_simple_given($inv) !== '';
        return $both ? 'reçu ' . $given . ', remis ' . money($inv['amount_received'], $inv['target_currency'])
            : mb_strtolower(mb_substr(invoice_total_label($inv), 8)) . ' ' . money(...invoice_total($inv));
    }
    if (!invoice_same_currency($inv)) {
        return $given . ' → ' . money($inv['amount_received'], $inv['target_currency']);
    }
    return (float) $inv['fees'] > 0 ? $given . ', net ' . money($inv['amount_received'], $inv['target_currency']) : $given;
}

/** Taux lisible : « 1 EUR = 655,957 FCFA » (selon le sens de saisie). */
function rate_text(array $inv): string
{
    $src = currency_label($inv['source_currency']);
    $tgt = currency_label($inv['target_currency']);
    $rate = rate_format($inv['exchange_rate']);
    return ($inv['rate_direction'] ?? 'multiply') === 'divide'
        ? "1 {$tgt} = {$rate} {$src}"
        : "1 {$src} = {$rate} {$tgt}";
}

/** Taux formaté : jusqu'à 4 décimales, sans zéros inutiles (655,957 / 0,9215). */
function rate_format(float|string|null $rate): string
{
    $formatted = rtrim(rtrim(number_format((float) $rate, 4, ',', "\u{202F}"), '0'), ',');
    return $formatted === '' ? '0' : $formatted;
}

const JOB_STATUSES = [
    'queued'    => ['label' => 'En file',  'tone' => 'muted'],
    'printing'  => ['label' => 'En cours', 'tone' => 'info'],
    'done'      => ['label' => 'Terminé',  'tone' => 'success'],
    'failed'    => ['label' => 'Échec',    'tone' => 'danger'],
    'cancelled' => ['label' => 'Annulé',   'tone' => 'muted'],
];

const JOB_PRIORITIES = [
    'low'    => 'Basse',
    'normal' => 'Normale',
    'high'   => 'Urgente',
];

/* ==========================================================================
   Formatage
   ========================================================================== */

/** Montant formaté à la française : 1 250 000 FCFA / 1 250,50 EUR */
function money(float|string|null $amount, string $currency = 'XAF'): string
{
    $decimals = DASH_CURRENCIES[$currency]['decimals'] ?? 2;
    $label    = $currency === 'XAF' ? 'FCFA' : $currency;
    return number_format((float) $amount, $decimals, ',', "\u{202F}") . "\u{00A0}" . $label;
}

/** Date SQL → JJ/MM/AAAA (avec heure si demandé). */
function fdate(?string $value, bool $withTime = false): string
{
    if (!$value) {
        return '—';
    }
    $ts = strtotime($value);
    return $ts ? date($withTime ? 'd/m/Y H:i' : 'd/m/Y', $ts) : '—';
}

/**
 * Bouton « Supprimer » (réservé aux administrateurs : rien n'est affiché pour les autres rôles).
 * Formulaire POST avec jeton CSRF et confirmation obligatoire (data-confirm, assets/js/dashboard.js) ;
 * « back » ramène, après suppression, à la page d'origine (liste filtrée, page en cours).
 * $label vide : icône seule (tableaux) ; sinon bouton rouge avec texte (pages de détail).
 */
function delete_button(int $id, string $confirm, string $label = ''): string
{
    if (!is_admin()) {
        return '';
    }
    $back = basename((string) parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH)) . (($q = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_QUERY)) ? '?' . $q : '');
    $button = $label === ''
        ? '<button type="submit" class="icon-btn icon-btn--danger" title="Supprimer" data-confirm="' . e($confirm) . '">' . icon('trash') . '<span class="visually-hidden">Supprimer</span></button>'
        : '<button type="submit" class="btn btn--danger btn--sm" data-confirm="' . e($confirm) . '">' . icon('trash') . ' ' . e($label) . '</button>';
    return '<form method="post" class="inline-form">' . csrf_field()
        . '<input type="hidden" name="op" value="delete"><input type="hidden" name="id" value="' . $id . '">'
        . '<input type="hidden" name="back" value="' . e($back) . '">' . $button . '</form>';
}

/** Adresse de la page en cours (fichier + paramètres), pour revenir au même endroit après une action. */
function current_back(): string
{
    $uri = (string) ($_SERVER['REQUEST_URI'] ?? '');
    $q   = parse_url($uri, PHP_URL_QUERY);
    return basename((string) parse_url($uri, PHP_URL_PATH)) . ($q ? '?' . $q : '');
}

/**
 * Menu d'actions d'une ligne de tableau (bouton « ⋮ ») — assets/js/dashboard.js (§ Menus d'actions) l'ouvre au-dessus
 * de la page (jamais coupé par un tableau à défilement), le ferme au clic ailleurs, à Échap ou au défilement.
 * Sans JavaScript, l'élément <details> natif l'ouvre et le ferme quand même.
 *
 * Éléments :
 *   ['link', 'Libellé', 'url', 'icône', ['target' => '_blank']]
 *   ['post', 'Libellé', 'icône', ['op' => 'delete', 'id' => 3], 'confirmation ou null', 'danger' => bool, 'action' => 'page.php']
 *   ['sub',  'Libellé', 'icône', '<html du sous-panneau>']          sous-panneau dépliable (formulaire, choix…)
 *   ['off',  'Libellé', 'icône', 'raison affichée']                 action indisponible, expliquée
 *   ['sep']                                                        séparateur
 */
function action_menu(array $items, string $label): string
{
    $html = '';
    foreach ($items as $it) {
        $kind = $it[0];
        if ($kind === 'sep') {
            $html .= '<hr class="amenu__sep">';
        } elseif ($kind === 'link') {
            $attrs = '';
            foreach (($it[4] ?? []) as $k => $v) {
                $attrs .= ' ' . e($k) . '="' . e($v) . '"';
            }
            if (($it[4]['target'] ?? '') === '_blank') {
                $attrs .= ' rel="noopener"';
            }
            $html .= '<a href="' . e($it[2]) . '" class="amenu__item" role="menuitem"' . $attrs . '>' . icon($it[3]) . '<span>' . e($it[1]) . '</span></a>';
        } elseif ($kind === 'post') {
            $fields = '';
            foreach ($it[3] as $k => $v) {
                $fields .= '<input type="hidden" name="' . e($k) . '" value="' . e((string) $v) . '">';
            }
            $danger = !empty($it['danger']);
            $html .= '<form method="post"' . (isset($it['action']) ? ' action="' . e($it['action']) . '"' : '') . ' class="amenu__form">' . csrf_field() . $fields
                . '<button type="submit" class="amenu__item' . ($danger ? ' amenu__item--danger' : '') . '" role="menuitem"'
                . (!empty($it[4]) ? ' data-confirm="' . e($it[4]) . '"' : '') . '>' . icon($it[2]) . '<span>' . e($it[1]) . '</span></button></form>';
        } elseif ($kind === 'sub') {
            $html .= '<details class="amenu__sub"><summary class="amenu__item" role="menuitem">' . icon($it[2]) . '<span>' . e($it[1]) . '</span>'
                . icon('arrow') . '</summary><div class="amenu__subpanel">' . $it[3] . '</div></details>';
        } elseif ($kind === 'off') {
            $html .= '<span class="amenu__item amenu__item--off" role="menuitem" aria-disabled="true">' . icon($it[2])
                . '<span>' . e($it[1]) . '<small>' . e($it[3]) . '</small></span></span>';
        }
    }
    return '<details class="amenu" data-amenu><summary class="icon-btn amenu__toggle" title="Actions" aria-label="' . e($label) . '" aria-haspopup="menu">'
        . icon('more') . '</summary><div class="amenu__panel" role="menu" aria-label="' . e($label) . '">' . $html . '</div></details>';
}

/** Élément « Supprimer » d'un menu d'actions (administrateurs uniquement : rien pour les autres rôles). */
function delete_menu_item(int $id, string $confirm, string $label = 'Supprimer'): array
{
    return is_admin() ? ['post', $label, 'trash', ['op' => 'delete', 'id' => $id, 'back' => current_back()], $confirm, 'danger' => true] : [];
}

/** Page de retour sûre : uniquement $page (avec ses paramètres), jamais une autre page ni un autre site. */
function safe_back(string $back, string $page, string $default): string
{
    return preg_match('/^' . preg_quote($page, '/') . '(\?[a-z0-9_=&%+.,:-]*)?$/i', $back) ? $back : $default;
}

/** Pastille de statut. */
function badge(string $key, array $map): string
{
    $item = $map[$key] ?? ['label' => $key, 'tone' => 'muted'];
    return '<span class="badge badge--' . e($item['tone']) . '">' . e($item['label']) . '</span>';
}

/** Valeur POST nettoyée (UTF-8 garanti : une saisie Windows-1252 est convertie). */
function post(string $key, string $default = ''): string
{
    $value = trim((string) ($_POST[$key] ?? $default));
    return mb_check_encoding($value, 'UTF-8') ? $value : mb_convert_encoding($value, 'UTF-8', 'Windows-1252');
}

/** Valeur GET nettoyée. */
function query(string $key, string $default = ''): string
{
    return trim((string) ($_GET[$key] ?? $default));
}

/* ==========================================================================
   Gabarit
   ========================================================================== */

/**
 * Identité de la session affichée (compte + éventuelle prise de contrôle), comparée entre onglets
 * par assets/js/dashboard.js : un onglet resté ouvert sur une autre identité est averti.
 */
function session_identity(): string
{
    if (empty($_SESSION['user_id'])) {
        return '';
    }
    return 'u' . (int) $_SESSION['user_id'] . (impersonation_active() ? '-par-' . (int) $_SESSION['original_admin_id'] : '');
}

/**
 * Familles de modules : même regroupement et mêmes couleurs dans le menu latéral, le fil d'Ariane et le Hub.
 * clé => [libellé, couleur (blue, green, indigo, magenta, slate), modules dans l'ordre d'affichage].
 */
const DASH_FAMILIES = [
    'finance' => ['Caisse & change',        'blue',    ['invoices', 'closing', 'rates', 'simulator']],
    'docs'    => ['Documents & logistique', 'green',   ['commercial', 'courriers', 'shipments']],
    'kyc'     => ['Clients & conformité',   'indigo',  ['vault']],
    'web'     => ['Site web',               'magenta', ['messages', 'annonces', 'reviews', 'team', 'partners']],
    'admin'   => ['Administration',         'slate',   ['users', 'activity', 'sdrive', 'backups', 'settings']],
];

/**
 * Modules regroupés par famille : [clé famille => ['label', 'tone', 'items' => [clés de modules]]].
 * Un module sans famille (ajouté plus tard) rejoint l'administration : il n'est jamais perdu.
 */
function dash_group_modules(array $modules): array
{
    $groups = [];
    $placed = [];
    foreach (DASH_FAMILIES as $fk => [$label, $tone, $keys]) {
        $items = array_values(array_filter($keys, fn ($k) => isset($modules[$k])));
        if ($items) {
            $groups[$fk] = ['label' => $label, 'tone' => $tone, 'items' => $items];
            $placed = array_merge($placed, $items);
        }
    }
    foreach (array_diff(array_keys($modules), $placed) as $k) {
        $groups['admin'] ??= ['label' => DASH_FAMILIES['admin'][0], 'tone' => DASH_FAMILIES['admin'][1], 'items' => []];
        $groups['admin']['items'][] = $k;
    }
    return $groups;
}

/** Famille d'un module : ['key', 'label', 'tone'] ou null. */
function dash_family_of(string $module): ?array
{
    foreach (DASH_FAMILIES as $fk => [$label, $tone, $keys]) {
        if (in_array($module, $keys, true)) {
            return ['key' => $fk, 'label' => $label, 'tone' => $tone];
        }
    }
    return null;
}

/**
 * Modules accessibles au compte connecté — source unique du menu latéral et du Hub d'accueil (dashboard/index.php).
 * label : libellé court du menu ; title / desc : bouton du Hub ; tone : couleur de la charte (blue, green, magenta).
 * accent (facultatif) : couleur fixe du bouton du Hub, hors alternance (ex. 'indigo' pour GTC-Vault) ;
 * tag (facultatif) : mention courte affichée sous le titre.
 * La secrétaire / l'accueil ne voit que la messagerie (et ses paramètres).
 */
function dash_modules(): array
{
    $user    = current_user();
    $modules = [];
    if (in_array($user['role'] ?? '', OPERATION_ROLES, true)) {
        $modules = [
            'invoices'   => ['href' => 'invoices.php',      'icon' => 'receipt',  'label' => 'Reçus de caisse',   'title' => 'Reçus de caisse',            'desc' => 'Émettre et imprimer un reçu',      'tone' => 'blue'],
            'closing'    => ['href' => 'cash-closing.php',  'icon' => 'wallet',   'label' => 'Clôture de caisse', 'title' => 'Clôture de caisse',          'desc' => 'Totaux du jour par devise et paiement', 'tone' => 'magenta'],
            'commercial' => ['href' => 'invoices-list.php', 'icon' => 'file',     'label' => 'Factures',          'title' => 'Factures',                   'desc' => 'Proformas et factures commerciales', 'tone' => 'green'],
            'courriers'  => ['href' => 'courriers.php',     'icon' => 'letter',   'label' => 'Courriers',         'title' => 'Courriers & Correspondances', 'desc' => 'Lettres sur papier à en-tête',     'tone' => 'magenta'],
            'shipments'  => ['href' => 'shipments.php',     'icon' => 'ship',     'label' => 'Suivi des colis',   'title' => 'Suivi des colis',            'desc' => 'Conteneurs et colis en transit',   'tone' => 'blue'],
            'simulator'  => ['href' => 'simulator.php',     'icon' => 'calc',     'label' => 'Simulateur Avancé', 'title' => 'Simulateur Avancé',          'desc' => 'Calculer une opération de change', 'tone' => 'blue'],
            'rates'      => ['href' => 'rates.php',         'icon' => 'exchange', 'label' => 'Taux de change',    'title' => 'Taux de change',             'desc' => 'Grille des devises du jour',       'tone' => 'green'],
            // « Impression réseau » (file des travaux) retiré le 11/11/2026 ; les imprimantes des reçus restent dans Paramètres
        ];
    }
    // GTC-Vault : coffre-fort KYC, pour les rôles qui ont le droit « Ouvrir le GTC-Vault » (vault/acces.php)
    if (vault_can('access', $user) && ($vault = vault_url()) !== null) {
        $modules['vault'] = ['href' => $vault, 'icon' => 'vault', 'label' => 'GTC-Vault (KYC)', 'title' => 'GTC-Vault',
                             'tag' => 'Coffre-Fort & KYC', 'desc' => 'Gestion des dossiers clients, CNI et pièces d\'identité',
                             'tone' => 'blue', 'accent' => 'indigo'];
    }
    if (can_access_messages()) {
        $modules['messages'] = ['href' => 'messages.php', 'icon' => 'mail', 'label' => 'Messages', 'title' => 'Messages', 'desc' => 'Demandes reçues par le site', 'tone' => 'blue'];
        $modules['reviews']  = ['href' => 'reviews.php', 'icon' => 'star', 'label' => 'Avis clients', 'title' => 'Avis clients', 'desc' => 'Modérer les avis déposés sur le site', 'tone' => 'magenta'];
    }
    if ($annonces = annonces_perms($user)) {   // accès réglé employé par employé (annonces-acces.php)
        $modules['annonces'] = ['href' => in_array('flyers', $annonces, true) ? 'annonces.php' : 'client-messages.php', 'icon' => 'megaphone', 'label' => 'Annonces & Vœux', 'title' => 'Annonces & Vœux Clients', 'desc' => 'Flyers et messages personnels aux clients', 'tone' => 'blue'];
    }
    if (is_admin()) {
        $modules['team']     = ['href' => 'team.php',     'icon' => 'users',  'label' => 'Équipe',       'title' => 'Gestion d\'équipe', 'desc' => 'Membres affichés sur le site',  'tone' => 'green'];
        $modules['partners'] = ['href' => 'partners.php', 'icon' => 'hand',   'label' => 'Partenaires',  'title' => 'Partenaires',       'desc' => 'Logos des partenaires du site', 'tone' => 'magenta'];
        $modules['users']    = ['href' => 'users.php',    'icon' => 'shield', 'label' => 'Utilisateurs', 'title' => 'Utilisateurs',      'desc' => 'Comptes et droits d\'accès',    'tone' => 'blue'];
        $modules['activity'] = ['href' => 'activity.php', 'icon' => 'history', 'label' => "Journal d'activité", 'title' => "Journal d'activité", 'desc' => 'Qui a fait quoi, et quand', 'tone' => 'green'];
        $modules['sdrive']   = ['href' => 'sdrive.php',   'icon' => 'cloud', 'label' => 'S-Drive', 'title' => 'S-Drive', 'desc' => 'Documents envoyés au cloud en temps réel', 'tone' => 'blue'];
        $modules['backups']  = ['href' => 'backups.php',  'icon' => 'archive', 'label' => 'Sauvegardes', 'title' => 'Sauvegardes', 'desc' => 'Base de données : historique et restauration', 'tone' => 'magenta'];
    }
    return $modules;
}

/**
 * Avertissement visible si le serveur web a pour racine le dossier dashboard/ (ex. « php -S » lancé depuis ce dossier) :
 * les fichiers du site (assets/ : CSS, scripts, images) sont alors hors d'atteinte et le Dashboard s'affiche sans
 * mise en page — aucun chemin dans le code ne peut y remédier. Styles en ligne : la feuille de style ne se charge pas.
 */
function dash_root_warning(): string
{
    if (dev_docroot_is_dashboard()) {
        return '';   // serveur intégré de PHP : rattrapé automatiquement (includes/dev-router.php)
    }
    $script  =str_replace('\\', '/', (string) realpath($_SERVER['SCRIPT_FILENAME'] ?? ''));
    $dashDir = str_replace('\\', '/', (string) realpath(__DIR__ . '/../dashboard'));
    $name    = (string) ($_SERVER['SCRIPT_NAME'] ?? '');
    // Adresse « /dashboard/page.php » ou « /dashboard/sous-dossier/page.php » (GTC-Vault : /dashboard/vault/…) : configuration correcte
    if ($dashDir === '' || stripos($script, $dashDir . '/') !== 0 || preg_match('#/dashboard/(?:[^/]+/)*[^/]+$#i', $name)) {
        return '';
    }
    $root = str_replace('/', DIRECTORY_SEPARATOR, dirname($dashDir));
    return '<div role="alert" style="margin:0;padding:12px 16px;background:#7C2D12;color:#fff;font:15px/1.5 Arial,sans-serif">'
        . '<strong>Serveur mal configuré :</strong> sa racine est le dossier <code>dashboard</code>, la mise en page et les images '
        . 'du site ne peuvent pas se charger. Lancez le serveur depuis le dossier du site :<br>'
        . '<code style="background:rgba(255,255,255,.15);padding:2px 6px">php -S 127.0.0.1:8080 -t "' . e($root) . '"</code> '
        . 'puis ouvrez <code>http://127.0.0.1:8080/dashboard/</code></div>';
}

/**
 * En-tête commun des pages du Dashboard (barre latérale, barre supérieure, messages flash).
 * $styles : feuilles de style supplémentaires (chemins depuis la racine du site, ex. 'assets/css/vault.css').
 * $inSubfolder : page d'un sous-dossier du Dashboard (ex. dashboard/vault/) — une balise <base> fait pointer tous les
 *   liens relatifs du menu, de la barre supérieure et des scripts communs vers dashboard/ ; les liens propres à la
 *   page doivent alors inclure leur dossier (ex. 'vault/client.php').
 */
function dash_header(string $title, string $active = '', array $styles = [], bool $inSubfolder = false): void
{
    $user = current_user();
    $unread = can_access_messages() ? (int) db_value("SELECT COUNT(*) FROM messages WHERE status = 'unread'") : 0;
    // Actualisation automatique de la messagerie (assets/js/messages-live.js) : dernier message connu au chargement
    $liveAttrs = can_access_messages()
        ? ' data-messages-api="messages-api.php" data-messages-last="' . (int) db_value('SELECT COALESCE(MAX(id), 0) FROM messages') . '"'
        : '';

    // Hub d'accueil (dashboard/index.php) : pas de barre latérale, toute la largeur pour la grille des modules
    $hub = $active === 'index';
    // Page affichée DANS une fenêtre d'une autre page (define('DASH_EMBED', true), ex. formulaire GTC-Vault ouvert
    // depuis la caisse) : ni menu, ni barre supérieure, ni pied de page
    $embed = defined('DASH_EMBED') && DASH_EMBED;
    $hasHub = in_array($user['role'] ?? '', OPERATION_ROLES, true);
    $modules = dash_modules();
    $menu = ($hasHub ? ['index' => ['href' => 'index.php', 'icon' => 'grid', 'label' => 'Accueil (Hub)']] : []) + $modules;
    // En-tête de la page : icône de la famille du module, fil d'Ariane (Accueil › Famille › Module) puis titre
    $current = $modules[$active] ?? ($active === 'settings' ? ['href' => 'settings.php', 'icon' => 'settings', 'label' => 'Paramètres', 'title' => 'Paramètres'] : null);
    $family = $current ? dash_family_of($active) : null;
    $crumbs = [];
    if ($current && !$hub) {
        if ($hasHub) {
            $crumbs[] = ['Accueil', 'index.php'];
        }
        if ($family) {
            $crumbs[] = [$family['label'], null];
        }
        $moduleName = $current['title'] ?? $current['label'];
        if (mb_strtolower($moduleName) !== mb_strtolower($title)) {
            $crumbs[] = [$current['label'], $current['href']];
        }
    }
    // Messages de réussite : notification discrète (coin de l'écran) ; erreurs et avertissements restent dans la page
    $flashes = flash_pull();
    $toasts = array_filter($flashes, fn ($f) => in_array($f['type'], ['success', 'info'], true));
    $inline = array_filter($flashes, fn ($f) => !in_array($f['type'], ['success', 'info'], true));
    ?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <?php if ($inSubfolder): /* liens relatifs du menu et des scripts communs → dossier dashboard/ */ ?>
    <base href="<?= e(site_root()) ?>dashboard/">
    <?php endif; ?>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title><?= e($title) ?> | Dashboard GTC</title>
    <!-- Police Inter hébergée sur le site (assets/fonts/, assets/css/fonts.css) : aucune requête vers Google -->
    <link rel="preload" href="<?= e(site_root()) ?>assets/fonts/inter-latin.woff2" as="font" type="font/woff2" crossorigin>
    <link rel="stylesheet" href="<?= e(asset_url('assets/css/fonts.css', site_root())) ?>">
    <link rel="icon" href="<?= e(site_root()) ?>assets/img/favicon.svg" type="image/svg+xml">
    <link rel="icon" href="<?= e(site_root()) ?>assets/img/favicon-32.png" sizes="32x32" type="image/png">
    <link rel="apple-touch-icon" href="<?= e(site_root()) ?>assets/img/apple-touch-icon.png">
    <!-- Application installable « GTC Dashboard » (dashboard/manifest.webmanifest, assets/js/pwa-install.js) -->
    <link rel="manifest" href="<?= e(site_root()) ?>dashboard/manifest.webmanifest">
    <meta name="theme-color" content="#1F2630">
    <meta name="application-name" content="GTC Dashboard">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-title" content="GTC Dashboard">
    <meta name="apple-mobile-web-app-status-bar-style" content="default">
    <link rel="stylesheet" href="<?= e(asset_url('assets/css/custom-select.css', site_root())) ?>">
    <link rel="stylesheet" href="<?= e(asset_url('assets/css/dashboard.css', site_root())) ?>">
    <link rel="stylesheet" href="<?= e(asset_url('assets/css/global-search.css', site_root())) ?>">
    <!-- Barre latérale réduite (rail d'icônes) : choix mémorisé, appliqué avant l'affichage (assets/js/dashboard.js § 1 bis) -->
    <script>try { if (localStorage.getItem('gtc.sidebar') === 'collapsed') document.documentElement.classList.add('sb-collapsed'); } catch (e) { /* stockage indisponible */ }</script>
    <?php foreach ($styles as $css): ?>
    <link rel="stylesheet" href="<?= e(asset_url($css, site_root())) ?>">
    <?php endforeach; ?>
    <link rel="stylesheet" href="<?= e(asset_url('assets/css/dashboard-mobile.css', site_root())) ?>">
</head>
<body class="dash<?= $hub ? ' dash--hub' : '' ?><?= $embed ? ' dash--embed' : '' ?>" data-session="<?= e(session_identity()) ?>" data-session-name="<?= e($user['name'] ?? '') ?>"<?= $liveAttrs ?>>
<?= dash_root_warning() ?>

<?php if (!$hub && !$embed): ?>
<aside class="sidebar" id="sidebar" aria-label="Menu du dashboard">
    <div class="sidebar__brand">
        <span class="sidebar__logo"><img src="<?= e(asset_url('assets/img/logo-gtc-436.png', site_root())) ?>" alt="<?= e(GTC_NAME) ?>" width="166" height="41"></span>
        <img class="sidebar__mark" src="<?= e(site_root()) ?>assets/img/favicon.svg" alt="" width="34" height="34" aria-hidden="true">
        <span class="sidebar__name"><small>Dashboard</small></span>
    </div>

    <nav class="sidebar__nav">
        <?php if ($hasHub): ?>
            <a href="index.php" class="sidebar__link sidebar__link--home" data-tip="Accueil (Hub)"><?= icon('grid') ?><span>Accueil (Hub)</span></a>
        <?php endif; ?>
        <?php foreach (dash_group_modules($modules) as $g): ?>
            <p class="sidebar__group sidebar__group--<?= e($g['tone']) ?>" aria-hidden="true"><span><?= e($g['label']) ?></span></p>
            <?php foreach ($g['items'] as $key): $item = $modules[$key]; ?>
                <a href="<?= e($item['href']) ?>" class="sidebar__link sidebar__link--<?= e($g['tone']) ?><?= $key === $active ? ' is-active' : '' ?>" data-tip="<?= e($item['label']) ?>"
                   <?= $key === $active ? 'aria-current="page"' : '' ?>>
                    <?= icon($item['icon']) ?>
                    <span><?= e($item['label']) ?></span>
                    <?php if ($key === 'messages' && $unread > 0): ?>
                        <span class="sidebar__count" data-unread-count title="<?= $unread ?> message<?= $unread > 1 ? 's' : '' ?> non lu<?= $unread > 1 ? 's' : '' ?>"><?= $unread ?></span>
                    <?php endif; ?>
                </a>
            <?php endforeach; ?>
        <?php endforeach; ?>
    </nav>

    <div class="sidebar__footer">
        <button type="button" class="sidebar__link sidebar__link--btn sidebar__link--install" data-pwa-install hidden data-tip="Installer l'application">
            <?= icon('download') ?><span>Installer l'application</span>
        </button>
        <a href="<?= e(site_root()) ?>index.php" class="sidebar__link" target="_blank" rel="noopener" data-tip="Voir le site">
            <?= icon('external') ?><span>Voir le site</span>
        </a>
        <a href="settings.php" data-tip="Paramètres" class="sidebar__link<?= in_array($active, ['settings', 'password'], true) ? ' is-active' : '' ?>"
           <?= in_array($active, ['settings', 'password'], true) ? 'aria-current="page"' : '' ?>>
            <?= icon('settings') ?><span>Paramètres</span>
        </a>
        <form action="logout.php" method="post">
            <?= csrf_field() ?>
            <button type="submit" class="sidebar__link sidebar__link--btn" data-tip="Déconnexion">
                <?= icon('logout') ?><span>Déconnexion</span>
            </button>
        </form>
    </div>
</aside>
<div class="sidebar-backdrop" id="sidebar-backdrop" hidden></div>
<?php endif; ?>

<div class="dash-main">
    <?php if (impersonation_active() && !$embed): ?>
        <!-- Prise de contrôle de compte en cours (dashboard/switch-user.php) -->
        <div class="impersonation-bar" role="alert">
            <p class="impersonation-bar__text">
                <?= icon('alert') ?>
                Vous êtes actuellement connecté en tant que <strong><?= e($user['name'] ?? '') ?></strong>
                (<?= e(role_label($user['role'] ?? null)) ?>) — <em>Prise de contrôle Admin</em>.
            </p>
            <form action="switch-user.php" method="post" class="impersonation-bar__form">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="stop">
                <button type="submit" class="impersonation-bar__btn"><?= icon('arrow-left') ?> Revenir au compte Administrateur</button>
            </form>
        </div>
    <?php endif; ?>
    <?php if (!$embed): ?>
    <header class="topbar">
        <?php if ($hub): ?>
            <a href="index.php" class="topbar__brand" aria-label="<?= e(GTC_NAME) ?> — Accueil du Dashboard">
                <img src="<?= e(asset_url('assets/img/logo-gtc-436.png', site_root())) ?>" alt="" width="166" height="41">
            </a>
        <?php else: ?>
            <!-- Ordinateur : réduire le menu en rail d'icônes (Ctrl + B) ; mobile : bouton « menu » ci-dessous -->
            <button class="topbar__collapse" id="sidebar-collapse" type="button" aria-controls="sidebar" aria-expanded="true"
                    aria-keyshortcuts="Control+B Meta+B" aria-label="Masquer le menu">
                <?= icon('sidebar') ?>
                <span class="topbar__tip" role="tooltip"><span data-collapse-label>Masquer le menu</span><kbd data-collapse-kbd>Ctrl B</kbd></span>
            </button>
            <button class="topbar__menu" id="sidebar-toggle" type="button" aria-label="Ouvrir le menu"
                    aria-controls="sidebar" aria-expanded="false">
                <?= icon('menu') ?>
            </button>
            <?php if ($hasHub): ?>
                <a href="index.php" class="topbar__hub" title="Retour au Hub : tous les modules"><?= icon('arrow-left') ?><span>Hub</span></a>
            <?php endif; ?>
        <?php endif; ?>
        <div class="topbar__heading">
            <?php if ($current && !$hub): ?>
                <span class="topbar__icon topbar__icon--<?= e($family['tone'] ?? 'blue') ?>" aria-hidden="true"><?= icon($current['icon']) ?></span>
            <?php endif; ?>
            <div class="topbar__text">
                <?php if ($crumbs): ?>
                    <nav class="topbar__crumbs" aria-label="Fil d'Ariane">
                        <ol>
                            <?php foreach ($crumbs as [$label, $href]): ?>
                                <li><?= $href ? '<a href="' . e($href) . '">' . e($label) . '</a>' : '<span>' . e($label) . '</span>' ?></li>
                            <?php endforeach; ?>
                        </ol>
                    </nav>
                <?php endif; ?>
                <h1 class="topbar__title"><?= e($title) ?></h1>
            </div>
        </div>
        <!-- Recherche globale : palette ouverte par ce bouton ou par Ctrl + K (assets/js/global-search.js) -->
        <button type="button" class="topbar__search" data-gs-open aria-haspopup="dialog" aria-keyshortcuts="Control+K Meta+K" title="Recherche globale (Ctrl + K)">
            <?= icon('search') ?><span class="topbar__search-label">Rechercher…</span><kbd data-gs-kbd>Ctrl K</kbd>
        </button>
        <a href="settings.php#profil" class="topbar__user" title="Mon profil" aria-label="Mon profil : <?= e($user['name'] ?? '') ?>">
            <?= user_avatar($user ?? [], 'topbar__avatar') ?>
            <span class="topbar__meta">
                <strong><?= e($user['name'] ?? '') ?></strong>
                <small><?= e(role_label($user['role'] ?? null)) ?></small>
            </span>
        </a>
    </header>
    <?= dash_mobile_nav($modules, $active, $hasHub) ?>
    <?php endif; ?>

    <!-- Notifications (messages de réussite) : assets/js/dashboard.js § 5 ; window.gtcToast(message, type) pour les scripts -->
    <div class="toasts" data-toasts aria-live="polite">
        <?php foreach ($toasts as $f): ?>
            <div class="toast alert alert--<?= e($f['type']) ?>" role="status" data-autohide>
                <span class="toast__icon"><?= icon($f['type'] === 'success' ? 'check' : 'bell') ?></span>
                <p><?= e($f['message']) ?></p>
                <button type="button" class="toast__close" data-toast-close aria-label="Fermer"><?= icon('x') ?></button>
            </div>
        <?php endforeach; ?>
    </div>

    <main class="dash-content" id="contenu">
        <?= $embed ? '' : closing_reminder_html($user, $active, !$hub) ?>
        <?php foreach ($inline as $f): ?>
            <div class="alert alert--<?= e($f['type']) ?>" role="status" data-autohide>
                <?= icon($f['type'] === 'success' ? 'check' : 'alert') ?>
                <p><?= e($f['message']) ?></p>
            </div>
        <?php endforeach; ?>
    <?php
}

/**
 * Téléphone : barre de navigation du bas (assets/css/dashboard-mobile.css). Accueil, les modules les plus utiles auxquels le
 * compte a droit, la recherche et le menu complet (sur le Hub, qui montre déjà tous les modules : le compte).
 */
function dash_mobile_nav(array $modules, string $active, bool $hasHub): string
{
    $short = ['invoices' => 'Reçus', 'vault' => 'Clients', 'messages' => 'Messages', 'annonces' => 'Annonces', 'reviews' => 'Avis', 'commercial' => 'Factures'];
    $keys  = array_slice(array_keys(array_intersect_key($short, $modules)), 0, $hasHub ? 2 : 3);
    $link  = fn (string $href, string $ic, string $label, bool $on) => '<a href="' . e($href) . '" class="mnav__item"' . ($on ? ' aria-current="page"' : '') . '>' . icon($ic) . '<span>' . e($label) . '</span></a>';

    $html = $hasHub ? $link('index.php', 'grid', 'Accueil', $active === 'index') : '';
    foreach ($keys as $key) {
        $html .= $link($modules[$key]['href'], $modules[$key]['icon'], $short[$key], $key === $active);
    }
    $html .= '<button type="button" class="mnav__item" data-gs-open aria-haspopup="dialog">' . icon('search') . '<span>Recherche</span></button>';
    $html .= $active === 'index'
        ? $link('settings.php', 'settings', 'Compte', false)
        : '<button type="button" class="mnav__item" data-sidebar-open aria-controls="sidebar" aria-expanded="false">' . icon('menu') . '<span>Menu</span></button>';
    return '<nav class="mnav" aria-label="Navigation rapide">' . $html . '</nav>';
}

function dash_footer(): void
{
    ?>
    </main>
    <?php if (!(defined('DASH_EMBED') && DASH_EMBED)): ?>
    <footer class="dash-footer">© <?= date('Y') ?> <?= e(GTC_NAME) ?> — Espace de gestion interne</footer>
    <?php endif; ?>
</div>

<?= defined('DASH_EMBED') && DASH_EMBED ? '' : gs_palette_html() ?>

<script src="<?= e(asset_url('assets/js/custom-select.js', site_root())) ?>" defer></script>
<script src="<?= e(asset_url('assets/js/dashboard.js', site_root())) ?>" defer></script>
<script src="<?= e(asset_url('assets/js/pwa-install.js', site_root())) ?>" defer></script>
<script src="<?= e(asset_url('assets/js/global-search.js', site_root())) ?>" defer></script>
<?php if (can_access_messages()): ?>
<script src="<?= e(asset_url('assets/js/messages-live.js', site_root())) ?>" defer></script>
<?php endif; ?>
</body>
</html>
    <?php
}

/**
 * Fenêtre de la recherche globale (palette « Ctrl + K »), commune à toutes les pages du Dashboard.
 * Résultats : dashboard/search-api.php ; comportement : assets/js/global-search.js.
 */
function gs_palette_html(): string
{
    if (!current_user()) {
        return '';
    }
    ob_start(); ?>
<div class="gs-palette" data-gs-palette data-gs-user="<?= (int) (current_user()['id'] ?? 0) ?>" hidden>
    <div class="gs-dialog" role="dialog" aria-modal="true" aria-labelledby="gs-palette-title">
        <h2 class="visually-hidden" id="gs-palette-title">Recherche globale</h2>
        <div class="gs-field gs-field--palette" data-gs-field>
            <span class="gs-field__icon" aria-hidden="true"><?= icon('search') ?></span>
            <input type="search" id="gs-palette-input" data-gs-input autocomplete="off" spellcheck="false" maxlength="80"
                   placeholder="Client, N° de reçu ou de facture, téléphone, colis, document de la Boîte…"
                   role="combobox" aria-autocomplete="list" aria-expanded="true" aria-controls="gs-palette-results" aria-label="Recherche globale">
            <button type="button" class="gs-field__esc" data-gs-close aria-label="Fermer la recherche"><kbd data-gs-close>Échap</kbd><span class="gs-field__close" data-gs-close>Fermer</span></button>
        </div>
        <div class="gs-results" id="gs-palette-results" role="listbox" aria-label="Résultats de la recherche" data-gs-results>
            <?= gs_idle_html() ?>
        </div>
        <footer class="gs-dialog__foot" aria-hidden="true">
            <span><kbd>↑</kbd><kbd>↓</kbd> parcourir</span><span><kbd>Entrée</kbd> ouvrir</span><span><kbd>Échap</kbd> fermer</span>
        </footer>
    </div>
</div>
    <?php
    return (string) ob_get_clean();
}

/** Aide affichée avant la saisie : ce que le compte connecté peut chercher. */
function gs_idle_html(): string
{
    require_once __DIR__ . '/global_search.php';
    return '<div class="gs-msg gs-msg--idle"><strong>Recherche globale</strong><span>Tapez au moins 2 caractères. Recherche dans : '
        . e(implode(', ', gs_scopes(current_user() ?? []))) . '.</span></div>';
}

/** Gabarit des pages publiques du Dashboard (connexion, installation). */
function auth_layout_open(string $title, string $subtitle, ?string $heading = null): void
{
    ?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title><?= e($title) ?> | Dashboard GTC</title>
    <!-- Police Inter hébergée sur le site (assets/fonts/, assets/css/fonts.css) : aucune requête vers Google -->
    <link rel="preload" href="<?= e(site_root()) ?>assets/fonts/inter-latin.woff2" as="font" type="font/woff2" crossorigin>
    <link rel="stylesheet" href="<?= e(asset_url('assets/css/fonts.css', site_root())) ?>">
    <link rel="icon" href="<?= e(site_root()) ?>assets/img/favicon.svg" type="image/svg+xml">
    <link rel="icon" href="<?= e(site_root()) ?>assets/img/favicon-32.png" sizes="32x32" type="image/png">
    <link rel="apple-touch-icon" href="<?= e(site_root()) ?>assets/img/apple-touch-icon.png">
    <!-- Application installable « GTC Dashboard » (dashboard/manifest.webmanifest, assets/js/pwa-install.js) -->
    <link rel="manifest" href="<?= e(site_root()) ?>dashboard/manifest.webmanifest">
    <meta name="theme-color" content="#1F2630">
    <meta name="application-name" content="GTC Dashboard">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-title" content="GTC Dashboard">
    <meta name="apple-mobile-web-app-status-bar-style" content="default">
    <link rel="stylesheet" href="<?= e(asset_url('assets/css/custom-select.css', site_root())) ?>">
    <link rel="stylesheet" href="<?= e(asset_url('assets/css/dashboard.css', site_root())) ?>">
    <link rel="stylesheet" href="<?= e(asset_url('assets/css/dashboard-mobile.css', site_root())) ?>">
</head>
<body class="auth" data-session="">
<?= dash_root_warning() ?>
<main class="auth-shell">
<aside class="auth-aside" aria-label="<?= e(GTC_NAME) ?>">
    <span class="auth-aside__badge"><img src="<?= e(asset_url('assets/img/app-192.png', site_root())) ?>" alt="" width="96" height="96"></span>
    <p class="auth-aside__title">Bienvenue</p>
    <p class="auth-aside__text">Suivez les opérations, la caisse et les clients en toute sécurité, depuis n'importe quel appareil.</p>
    <p class="auth-aside__tag"><?= e(GTC_NAME) ?></p>
</aside>
<div class="auth-card">
    <h1 class="auth-card__title"><?= e($heading ?? $title) ?></h1>
    <p class="auth-card__subtitle"><?= e($subtitle) ?></p>
    <?php foreach (flash_pull() as $f): ?>
        <div class="alert alert--<?= e($f['type']) ?>" role="status">
            <?= icon($f['type'] === 'success' ? 'check' : 'alert') ?>
            <p><?= e($f['message']) ?></p>
        </div>
    <?php endforeach; ?>
    <?php
}

function auth_layout_close(): void
{
    ?>
    <p class="auth-card__install" data-pwa-install hidden>
        <button type="button" class="btn btn--ghost btn--block"><?= icon('download') ?> Installer l'application GTC Dashboard</button>
    </p>
    <p class="auth-card__back"><a href="<?= e(site_root()) ?>index.php"><?= icon('arrow-left') ?> Retour au site</a></p>
</div>
</main>
<script src="<?= e(asset_url('assets/js/custom-select.js', site_root())) ?>" defer></script>
<script src="<?= e(asset_url('assets/js/dashboard.js', site_root())) ?>" defer></script>
<script src="<?= e(asset_url('assets/js/pwa-install.js', site_root())) ?>" defer></script>
<?php if (can_access_messages()): ?>
<script src="<?= e(asset_url('assets/js/messages-live.js', site_root())) ?>" defer></script>
<?php endif; ?>
</body>
</html>
    <?php
}

/** Pagination simple. */
function pagination(int $total, int $page, int $perPage, array $params = []): string
{
    $pages = (int) ceil($total / $perPage);
    if ($pages <= 1) {
        return '';
    }
    $html = '<nav class="pagination" aria-label="Pagination">';
    for ($i = 1; $i <= $pages; $i++) {
        $url = '?' . http_build_query(array_merge($params, ['page' => $i]));
        $html .= $i === $page
            ? '<span class="pagination__item is-active" aria-current="page">' . $i . '</span>'
            : '<a class="pagination__item" href="' . e($url) . '">' . $i . '</a>';
    }
    return $html . '</nav>';
}
