<?php
/**
 * Icônes des réseaux sociaux (adresses définies dans config.php → GTC_SOCIAL).
 * Usage : <?= social_links(['facebook', 'linkedin'], 'social--nav') ?>
 */

require_once __DIR__ . '/icons.php';

/** Réseaux pris en charge : libellé et logo (BRAND_LOGOS, includes/icons.php). */
const SOCIAL_NETWORKS = [
    'facebook'  => ['label' => 'Facebook', 'logo' => 'facebook'],
    'linkedin'  => ['label' => 'LinkedIn', 'logo' => 'linkedin'],
    'instagram' => ['label' => 'Instagram', 'logo' => 'instagram'],
    'youtube'   => ['label' => 'YouTube', 'logo' => 'youtube'],
    'twitter'   => ['label' => 'X (Twitter)', 'logo' => 'x'],
];

/** Réseaux demandés dont l'adresse est renseignée et valide (http/https) : [clé => adresse]. */
function social_available(array $networks): array
{
    $urls = defined('GTC_SOCIAL') ? GTC_SOCIAL : [];
    $list = [];
    foreach ($networks as $key) {
        $url = trim((string) ($urls[$key] ?? ''));
        if (isset(SOCIAL_NETWORKS[$key]) && filter_var($url, FILTER_VALIDATE_URL) && preg_match('#^https?://#i', $url)) {
            $list[$key] = $url;
        }
    }
    return $list;
}

/**
 * Liste d'icônes sociales : liens externes ouverts dans un nouvel onglet (rel="noopener noreferrer").
 * Un réseau sans adresse n'est pas affiché ; aucune adresse → chaîne vide.
 */
function social_links(array $networks, string $modifier = ''): string
{
    $available = social_available($networks);
    if (!$available) {
        return '';
    }
    $html = '<ul class="social' . ($modifier !== '' ? ' ' . htmlspecialchars($modifier, ENT_QUOTES) : '') . '">';
    foreach ($available as $key => $url) {
        $label = SOCIAL_NETWORKS[$key]['label'];
        $html .= '<li><a class="social__link social__link--' . $key . '" href="' . htmlspecialchars($url, ENT_QUOTES)
               . '" target="_blank" rel="noopener noreferrer" aria-label="Suivez-nous sur ' . htmlspecialchars($label, ENT_QUOTES)
               . ' (s\'ouvre dans un nouvel onglet)" title="' . htmlspecialchars($label, ENT_QUOTES) . '">'
               . brand_icon(SOCIAL_NETWORKS[$key]['logo']) . '</a></li>';
    }
    return $html . '</ul>';
}
