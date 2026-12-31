<?php
/**
 * Carte de vœux interactive, envoyée aux clients par WhatsApp (dashboard/annonces.php → Envoyer l'annonce).
 *
 * Le client ouvre l'enveloppe, lit la carte et répond en touchant un bouton (WhatsApp prérempli, appel, taux…).
 * WhatsApp affiche le lien avec son image et son titre (balises Open Graph).
 * Texte montré : le dernier approuvé par la Direction, sinon le texte d'origine. Un brouillon n'est jamais public.
 * Sans JavaScript, la carte est directement ouverte.
 *
 * voeux.php?ping : réponse vide, lue par le Dashboard pour savoir si la page est en ligne.
 */
if (isset($_GET['ping'])) {
    header('Access-Control-Allow-Origin: *');
    header('Cache-Control: no-store');
    http_response_code(204);
    exit;
}

require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/icons.php';
require_once __DIR__ . '/includes/media.php';
require_once __DIR__ . '/includes/seo.php';
require_once __DIR__ . '/includes/social.php';
require_once __DIR__ . '/includes/visits.php';
require_once __DIR__ . '/includes/annonces.php';

if (!function_exists('e')) {
    function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
track_visit();

$card  = annonce_card();
$root  = site_root();
$year  = $card['vars']['annee'];
$title = 'Bonne année ' . $year . ' — ' . GTC_NAME;
$intro = 'Une carte de vœux vous attend. Touchez pour l\'ouvrir.';
$url   = seo_url('voeux');
$thanks = 'Bonjour GTC, merci pour votre carte. Bonne année ' . $year . ' à toute l\'équipe !';
$shareText = 'Bonne année ' . $year . ' ! Je vous partage cette carte de vœux de ' . GTC_NAME . " :\n" . $url;
$replies = [
    ['Merci, bonne année à vous aussi', $thanks],
    ['Je voudrais le taux du jour', 'Bonjour GTC, bonne année ' . $year . ' ! Je souhaite connaître le taux du jour pour :'],
    ['J\'ai une opération à faire', 'Bonjour GTC, bonne année ' . $year . ' ! Je souhaite réaliser une opération :'],
];
$links = [
    ['tel:' . GTC_PHONE_LINK, 'phone', 'Appeler'],
    [$root . 'taux.php', 'exchange', 'Taux du jour'],
    [$root . 'suivi.php', 'ship', 'Suivre un colis'],
    [$root . 'services.php', 'globe', 'Nos services'],
];
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e($title) ?></title>
    <meta name="description" content="<?= e($intro) ?>">
    <meta name="robots" content="noindex, follow">
    <link rel="canonical" href="<?= e($url) ?>">
    <meta name="theme-color" content="#0051A5">
    <meta property="og:type" content="website">
    <meta property="og:site_name" content="<?= e(GTC_NAME) ?>">
    <meta property="og:locale" content="fr_FR">
    <meta property="og:title" content="<?= e($title) ?>">
    <meta property="og:description" content="<?= e($intro) ?>">
    <meta property="og:url" content="<?= e($url) ?>">
    <meta property="og:image" content="<?= e($card['share']) ?>">
    <?php if ($card['banner']): ?>
    <meta property="og:image:type" content="image/png">
    <meta property="og:image:width" content="1200">
    <meta property="og:image:height" content="628">
    <?php endif; ?>
    <meta property="og:image:alt" content="<?= e($title) ?>">
    <meta name="twitter:card" content="summary_large_image">
    <link rel="icon" href="<?= e($root) ?>assets/img/favicon.svg" type="image/svg+xml">
    <link rel="stylesheet" href="<?= e(asset_url('assets/css/fonts.css', $root)) ?>">
    <link rel="stylesheet" href="<?= e(asset_url('assets/css/voeux.css', $root)) ?>">
    <script>document.documentElement.classList.add('is-closed');</script>
</head>
<body>
<canvas class="confetti" data-confetti aria-hidden="true"></canvas>

<div class="cover" data-cover>
    <p class="cover__from"><?= e(GTC_NAME) ?><br>vous a envoyé une carte</p>
    <button type="button" class="envelope" data-open aria-label="Ouvrir la carte">
        <span class="envelope__letter"></span>
        <span class="envelope__front"></span>
        <span class="envelope__flap"></span>
        <img class="envelope__seal" src="<?= e($root) ?>assets/img/icon-192.png" alt="" width="64" height="64">
    </button>
    <button type="button" class="act act--main" data-open>Ouvrir la carte</button>
</div>

<main class="card" data-card tabindex="-1">
    <h1 class="sr-only"><?= e($title) ?></h1>
    <img class="card__poster" src="<?= e($card['image']) ?>" alt="Bonne année <?= e($year) ?>. <?= e($card['vars']['signature']) ?>" width="1080" height="1440">
    <div class="card__text">
        <?php foreach (preg_split('/\n{2,}/', $card['text']) as $p): ?>
            <p><?= nl2br(e($p), false) ?></p>
        <?php endforeach; ?>
    </div>

    <section class="card__block" aria-labelledby="repondre">
        <h2 id="repondre">Répondez-nous en un geste</h2>
        <?php foreach ($replies as $i => [$label, $message]): ?>
            <a class="act<?= $i ? '' : ' act--main' ?>" href="<?= e(wa_link($message)) ?>" target="_blank" rel="noopener"><?= brand_icon('whatsapp') ?><span><?= e($label) ?></span></a>
        <?php endforeach; ?>
    </section>

    <nav class="card__links" aria-label="Accès rapides">
        <?php foreach ($links as [$href, $ic, $label]): ?>
            <a href="<?= e($href) ?>"><?= icon($ic) ?><span><?= e($label) ?></span></a>
        <?php endforeach; ?>
    </nav>

    <footer class="card__foot">
        <a class="act act--wa" href="https://wa.me/?text=<?= e(rawurlencode($shareText)) ?>" target="_blank" rel="noopener"><?= brand_icon('whatsapp') ?><span>Partager sur WhatsApp</span></a>
        <button type="button" class="act" data-share hidden data-title="<?= e($title) ?>" data-url="<?= e($url) ?>"><?= icon('share') ?><span>Partager autrement</span></button>
        <?= social_links(['facebook', 'instagram', 'linkedin', 'youtube', 'twitter']) ?>
        <p><strong><?= e(GTC_NAME) ?></strong><br><?= e(GTC_ADDRESS) ?><br><a href="<?= e($root) ?>"><?= e(GTC_WEBSITE) ?></a></p>
    </footer>
</main>
<script src="<?= e(asset_url('assets/js/voeux.js', $root)) ?>" defer></script>
</body>
</html>
