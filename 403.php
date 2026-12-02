<?php
/**
 * Accès refusé (erreur 403) — affichée par le serveur à la place de la page brute de l'hébergeur (.htaccess : ErrorDocument).
 * Cas : dossier sans page (listage interdit), fichier protégé (.ini, .md, fichiers cachés), dossiers internes
 * (includes/, data/, tools/), ou requête refusée par le serveur.
 * - L'adresse refusée est affichée (chemin seul : jamais les paramètres, qui peuvent contenir un lien signé) et
 *   inscrite au journal d'erreurs PHP, pour retrouver la cause ;
 * - liens adaptés : Dashboard (adresses /dashboard/…) ou site public. Non indexée par les moteurs de recherche.
 */
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/icons.php';
require_once __DIR__ . '/includes/media.php';
require_once __DIR__ . '/includes/seo.php';

http_response_code(403);
header('Cache-Control: no-store');

// Adresse demandée : chemin d'origine transmis par le serveur (ErrorDocument), sans paramètres
$path = (string) ($_SERVER['REDIRECT_URL'] ?? strtok((string) ($_SERVER['REQUEST_URI'] ?? '/'), '?'));
$path = mb_substr(rawurldecode($path), 0, 300);
if ($path === '' || $path === '/403.php') {
    $path = '';
}
$fromDashboard = str_starts_with($path, '/dashboard');
$referer = (string) parse_url((string) ($_SERVER['HTTP_REFERER'] ?? ''), PHP_URL_PATH);
error_log('[GTC 403] ' . ($_SERVER['REDIRECT_REQUEST_METHOD'] ?? $_SERVER['REQUEST_METHOD'] ?? 'GET') . ' ' . ($path ?: '?')
    . ($referer !== '' ? ' (depuis ' . mb_substr($referer, 0, 200) . ')' : ''));

$root            = site_root();   // « / » : chemins absolus
$pageTitle       = 'Accès refusé';
$seoTitle        = 'Accès refusé | ' . GTC_NAME;
$pageDescription = "L'accès à cette adresse n'est pas autorisé.";
$robots          = 'noindex, nofollow';
$currentPage     = '';

include __DIR__ . '/includes/header.php';

$links = $fromDashboard
    ? [
        ['dashboard/', 'grid', 'Tableau de bord', "Retour à l'accueil du Dashboard"],
        ['dashboard/vault/clients.php', 'vault', 'GTC-Vault', 'Répertoire des dossiers KYC'],
        ['dashboard/invoices.php', 'receipt', 'Reçus de caisse', 'Caisse et reçus du jour'],
        ['dashboard/settings.php', 'settings', 'Paramètres', 'Profil, entreprise, intégrations'],
    ]
    : [
        ['index.php', 'globe', 'Accueil', "Retour à la page d'accueil"],
        ['services.php', 'exchange', 'Nos services', 'Change, transfert, fret et négoce'],
        ['taux.php', 'calc', 'Taux du jour', 'Notre grille de change en FCFA'],
        ['contact.php', 'pin', 'Contact', 'Adresse, horaires et formulaire'],
    ];
?>

<section class="section section--white notfound">
    <div class="container notfound__inner">
        <p class="notfound__code" aria-hidden="true">403</p>
        <span class="section__eyebrow">Accès refusé</span>
        <h1 class="notfound__title">Cette adresse n'est pas accessible</h1>
        <p class="notfound__lead"><?= $fromDashboard
            ? 'Le serveur a refusé d\'ouvrir cette adresse du Dashboard : il s\'agit d\'un dossier ou d\'un fichier protégé, ou d\'une action bloquée par l\'hébergeur. Revenez à la page précédente et réessayez.'
            : 'Le contenu demandé est protégé. Voici les pages les plus consultées :' ?></p>

        <?php if ($path !== ''): ?>
            <p class="notfound__url"><span>Adresse refusée</span><code><?= e($path) ?></code></p>
        <?php endif; ?>

        <p class="notfound__actions">
            <button type="button" class="btn btn--primary" onclick="history.length > 1 ? history.back() : location.assign('<?= e($root . ($fromDashboard ? 'dashboard/' : '')) ?>')">
                <?= icon('arrow-left') ?> Page précédente
            </button>
        </p>

        <ul class="notfound__links">
            <?php foreach ($links as [$href, $ico, $title, $text]): ?>
                <li>
                    <a href="<?= e($root . $href) ?>" class="notfound__link">
                        <span class="card__icon"><?= icon($ico) ?></span>
                        <span><strong><?= e($title) ?></strong><small><?= e($text) ?></small></span>
                        <?= icon('arrow') ?>
                    </a>
                </li>
            <?php endforeach; ?>
        </ul>

        <p class="notfound__help"><?= $fromDashboard
            ? 'Le problème se répète ? Envoyez à l\'administrateur une capture de cette page : l\'adresse refusée permet d\'en trouver la cause.'
            : 'Besoin d\'aide ? Écrivez-nous sur <a href="https://wa.me/' . e(GTC_WHATSAPP) . '" target="_blank" rel="noopener">WhatsApp</a> ou appelez le <a href="tel:' . e(GTC_PHONE_LINK) . '">' . e(GTC_PHONE) . '</a>.' ?></p>
    </div>
</section>

<?php include __DIR__ . '/includes/footer.php'; ?>
