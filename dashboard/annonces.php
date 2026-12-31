<?php
/**
 * Annonces & Vœux Clients — préparer, faire valider et diffuser une annonce (vœux de fin d'année et événements de toute l'année).
 *
 *   1. Statut et étapes : Brouillon → En attente de validation → Approuvé → Publié
 *   2. Trois options synchronisées : institutionnelle, courte, chaleureuse — éditeur à gauche, aperçu à droite
 *   3. Studio visuel : affiche validée ou autre image, formats, marge, cadre, filigrane, export PNG
 *   4. Planification (heure de Douala), liste de contrôle, versions enregistrées, journal
 *
 * Règles et contenu initial : includes/annonces.php · Enregistrement : annonces-api.php
 * Scripts : assets/js/annonces-studio.js (dessin du visuel), assets/js/annonces.js (éditeur, aperçus, statuts).
 * Accès : droit « Flyers » (includes/annonces_access.php, réglé dans annonces-acces.php) ; seul un administrateur approuve.
 */
require_once __DIR__ . '/../includes/dashboard.php';
require_once __DIR__ . '/../includes/annonces.php';

$user = require_login();
annonces_require('flyers');

$img  = fn (string $file) => asset_url('assets/img/annonces/' . $file, site_root());
$boot = [
    'state'     => annonce_public(),
    'api'       => 'annonces-api.php',
    'csrf'      => csrf_token(),
    'user'      => (int) $user['id'],
    'admin'     => is_admin(),
    'company'   => GTC_NAME,
    'site'      => GTC_WEBSITE,
    'phone'     => GTC_PHONE,
    'email'     => GTC_EMAIL,
    'address'   => GTC_ADDRESS,
    'siteUrl'   => rtrim(seo_url(), '/'),
    'statuses'  => ANNONCE_STATUSES,
    'checklist' => ANNONCE_CHECKLIST,
    'posters'   => ['portrait' => $img('voeux-2027-portrait.svg'), 'carre' => $img('voeux-2027-carre.svg'),
                    'banniere' => $img('voeux-2027-banniere.svg'), 'large' => $img('voeux-2027-large.svg'),
                    'original' => $img('voeux-2027-original.jpg')],
    'posterYear' => '2027',
    'messages'   => ANNONCE_MESSAGES,
    'fonts'      => array_map(fn ($f) => ['family' => $f[0], 'weight' => $f[1], 'style' => $f[2], 'url' => asset_url('assets/fonts/' . $f[3], site_root())], [
        ['GTC Montserrat', '400', 'normal', 'montserrat-400.woff2'], ['GTC Montserrat', '600', 'normal', 'montserrat-600.woff2'], ['GTC Montserrat', '800', 'normal', 'montserrat-800.woff2'],
        ['GTC Playfair', '500', 'italic', 'playfair-500-italic.woff2'],
    ]),
    'pages'      => ['facebook' => GTC_SOCIAL['facebook'] ?? ''],
];
$options = [
    'institutionnelle' => ['Institutionnelle', 'LinkedIn, site web, newsletter', 'bank'],
    'courte'           => ['Courte et percutante', 'WhatsApp, statut, X', 'zap'],
    'chaleureuse'      => ['Chaleureuse', 'Instagram, Facebook', 'users'],
];
$variables = ['annee' => 'Année', 'entreprise' => 'Entreprise', 'signature' => 'Signature', 'site' => 'Site web', 'telephone' => 'Téléphone'];

/** Cases des décorations du flyer, à combiner librement (présentes dans l'envoi et dans le studio, synchronisées). */
function an_decors(): string
{
    $html = '<fieldset class="an-decors"><legend>Décorations</legend>';
    foreach (ANNONCE_DECORS as $key => $label) {
        $html .= '<label class="check"><input type="checkbox" data-decor="' . e($key) . '"> ' . e($label) . '</label>';
    }
    return $html . '</fieldset>';
}

/** Boutons d'un choix unique (format, aperçu…) : <div role="group"> de boutons aria-pressed. */
function an_segment(string $name, string $label, array $choices, string $active): string
{
    $html = '<div class="an-seg" role="group" aria-label="' . e($label) . '" data-seg="' . e($name) . '">';
    foreach ($choices as $value => $text) {
        $html .= '<button type="button" data-value="' . e((string) $value) . '" aria-pressed="' . ($value === $active ? 'true' : 'false') . '">' . $text . '</button>';
    }
    return $html . '</div>';
}

dash_header('Annonces & Vœux Clients', 'annonces', ['assets/css/annonces.css']);
echo annonces_tabs('flyers');
?>
<!-- ==================== STATUT ==================== -->
<section class="panel an-status" aria-labelledby="an-campagne">
    <script>try { if (localStorage.getItem('gtc.annonces.theme') === 'dark') document.documentElement.classList.add('an-dark'); } catch (e) { /* stockage indisponible */ }</script>
    <div class="an-status__top">
        <div>
            <h2 class="an-status__title" id="an-campagne"><span data-campaign>Annonces et vœux</span> <span data-status-badge></span></h2>
            <p class="cell-sub" data-saved></p>
        </div>
        <div class="an-status__actions">
            <button type="button" class="icon-btn an-theme" data-theme-toggle aria-pressed="false" title="Thème sombre">
                <span data-theme-moon><?= icon('moon') ?></span><span data-theme-sun hidden><?= icon('sun') ?></span><span class="visually-hidden">Thème sombre</span>
            </button>
            <button type="button" class="btn btn--ghost" data-save disabled><?= icon('save') ?> <span>Enregistrer</span></button>
            <span class="an-status__next" data-status-actions></span>
        </div>
    </div>
    <ol class="an-steps" data-steps>
        <?php foreach (ANNONCE_STATUSES as $key => $s): ?>
            <li data-step="<?= e($key) ?>"><span class="an-steps__dot" aria-hidden="true"><?= icon('check') ?></span><span><?= e($s['label']) ?></span></li>
        <?php endforeach; ?>
    </ol>
    <div class="alert alert--info an-draft" data-draft-notice hidden><?= icon('history') ?>
        <p>Vos modifications non enregistrées ont été reprises. <button type="button" class="an-link" data-draft-drop>Les abandonner</button></p></div>
</section>

<!-- ==================== ENVOYER ==================== -->
<section class="panel an-send" aria-labelledby="an-envoyer">
    <h2 class="panel__title" id="an-envoyer"><?= icon('send') ?> Envoyer l'annonce</h2>
    <p class="cell-sub">Choisissez un modèle, un message, puis un réseau : seul le flyer est partagé, en image.</p>
    <h3 class="an-send__title" id="an-modele">Modèle de flyer</h3>
    <?php foreach ([['Avec le logo GTC, sans année : utilisables chaque année', array_diff_key(ANNONCE_MODELES, array_flip(ANNONCE_MODELES_2027))],
                    ['Avec l’année pour les vœux', array_intersect_key(ANNONCE_MODELES, array_flip(ANNONCE_MODELES_2027))]] as $i => [$title, $models]): ?>
    <p class="an-models__title" id="an-modele-<?= $i ?>"><?= e($title) ?></p>
    <div class="an-models" role="group" aria-labelledby="an-modele an-modele-<?= $i ?>">
        <?php foreach ($models as $key => $name): ?>
            <button type="button" class="an-model" data-modele="<?= e($key) ?>" aria-pressed="false"><canvas width="270" height="360" aria-hidden="true"></canvas><span><?= e($name) ?></span></button>
        <?php endforeach; ?>
    </div>
    <?php endforeach; ?>
    <div class="an-year">
        <label class="an-year__field" for="an-annee">Année affichée <input type="number" id="an-annee" min="2020" max="2099" step="1" inputmode="numeric" data-annee></label>
        <label class="check"><input type="checkbox" data-sans-annee> <span>Retirer aussi « <span data-annee-texte>2027</span> » de ces six modèles</span></label>
    </div>

    <h3 class="an-send__title" id="an-message">Message</h3>
    <?= an_segment('groupe', 'Occasion', ANNONCE_GROUPES + ['perso' => 'Mon message'], 'voeux') ?>
    <div class="an-messages" role="group" aria-labelledby="an-message">
        <?php foreach (ANNONCE_MESSAGES as $key => $m): ?>
            <button type="button" class="an-message" data-message="<?= e($key) ?>" data-groupe="<?= e($m['groupe']) ?>" aria-pressed="false"><strong><?= e($m['nom']) ?></strong><span data-message-text><?= e($m['titre'] . '. ' . $m['texte']) ?></span></button>
        <?php endforeach; ?>
        <button type="button" class="an-message" data-message="perso" data-groupe="perso" aria-pressed="false"><strong>Mon message</strong><span>Écrivez votre propre titre et votre propre texte.</span></button>
    </div>
    <p class="an-edit" data-own-copy hidden><button type="button" class="btn btn--ghost btn--sm"><?= icon('edit') ?> <span>Modifier ce message</span></button></p>
    <div class="an-own form" data-own hidden>
        <div class="form-grid">
            <div class="field"><label for="an-titre">Titre</label><input type="text" id="an-titre" maxlength="40" data-own-field="titre"></div>
            <div class="field"><label for="an-signe">Signature</label><input type="text" id="an-signe" maxlength="60" data-own-field="signe"></div>
            <div class="field"><label for="an-motif">Dessin</label><select id="an-motif" data-own-field="motif">
                <?php foreach (ANNONCE_MOTIFS as $key => $name): ?><option value="<?= e($key) ?>"><?= e($name) ?></option><?php endforeach; ?>
            </select></div>
        </div>
        <div class="field"><label for="an-texte">Texte <small>(260 caractères au maximum)</small></label><textarea id="an-texte" rows="3" maxlength="260" data-own-field="texte"></textarea></div>
    </div>

    <h3 class="an-send__title" id="an-reseau">Réseau</h3>
    <div class="an-nets" role="group" aria-labelledby="an-reseau">
        <?php foreach (ANNONCE_CANAUX as $key => $name): ?>
            <button type="button" class="an-net" data-channel="<?= e($key) ?>" aria-pressed="false"><?= brand_icon($key) ?><span><?= e($name) ?></span></button>
        <?php endforeach; ?>
    </div>
    <div class="an-send__body">
        <figure class="an-send__preview"><img data-send-preview alt="Flyer qui sera partagé"></figure>
        <div>
            <?= an_segment('send', 'Format du flyer', ['portrait' => 'Portrait', 'carre' => 'Carré', 'banniere' => 'Bannière', 'large' => 'Écran large'], 'portrait') ?>
            <?= an_decors() ?>
            <div class="an-send__actions">
                <button type="button" class="btn btn--primary" data-send-share><span class="an-send__logo" data-send-logo aria-hidden="true"></span> <span data-send-label>Partager sur WhatsApp</span></button>
                <button type="button" class="btn btn--ghost" data-send-download><?= icon('download') ?> <span>Télécharger le flyer</span></button>
            </div>
            <p class="an-send__help" data-send-help></p>
            <p class="cell-sub">Pour partager un autre flyer : Studio visuel, puis « Autre image ».</p>
        </div>
    </div>
</section>

<!-- ==================== TEXTES : masqués, l'annonce ne partage que le flyer (retirer « hidden » pour les retrouver) ==================== -->
<div data-textes hidden>
<div class="an-options" role="tablist" aria-label="Version du message">
    <?php $i = 0; foreach ($options as $key => [$label, $where, $ic]): ?>
        <button type="button" role="tab" id="tab-<?= e($key) ?>" aria-controls="an-editor" aria-selected="<?= $i ? 'false' : 'true' ?>" tabindex="<?= $i ? '-1' : '0' ?>" data-option="<?= e($key) ?>" class="an-option">
            <span class="an-option__icon"><?= icon($ic) ?></span>
            <span class="an-option__text"><strong><?= e($label) ?></strong><small><?= e($where) ?></small></span>
        </button>
    <?php $i++; endforeach; ?>
</div>

<div class="an-grid" id="an-editor" role="tabpanel" aria-labelledby="tab-institutionnelle">
    <!-- Éditeur -->
    <section class="panel" aria-label="Éditeur">
        <div class="panel__head">
            <h2 class="panel__title"><?= icon('edit') ?> Texte</h2>
            <button type="button" class="btn btn--ghost btn--sm" data-reset><?= icon('refresh') ?> Réinitialiser vers le texte validé</button>
        </div>
        <div class="form">
            <div class="field" data-only="institutionnelle">
                <label for="an-objet">Objet de l'e-mail</label>
                <input type="text" id="an-objet" maxlength="200" data-objet>
            </div>
            <div class="field">
                <label for="an-corps">Message</label>
                <textarea id="an-corps" rows="19" data-corps aria-describedby="an-counts an-warn"></textarea>
                <div class="an-vars" role="group" aria-label="Insérer une variable">
                    <span class="field__hint">Insérer :</span>
                    <?php foreach ($variables as $key => $label): ?>
                        <button type="button" class="an-var" data-var="<?= e($key) ?>" title="<?= e($label) ?>">{{<?= e($key) ?>}}</button>
                    <?php endforeach; ?>
                </div>
                <p class="field__error" id="an-warn" data-warn role="status" hidden></p>
            </div>
            <div class="an-counts" id="an-counts" data-counts aria-label="Longueur par canal"></div>

            <fieldset class="an-tags" data-only="chaleureuse" hidden>
                <legend>Hashtags et mentions</legend>
                <label class="check"><input type="checkbox" data-tags-on> Ajouter à la fin du message</label>
                <div class="an-tags__list" data-tags></div>
                <div class="an-tags__add">
                    <label class="visually-hidden" for="an-tag">Nouveau hashtag ou mention</label>
                    <input type="text" id="an-tag" maxlength="60" placeholder="#MotClé ou @compte" autocomplete="off" data-tag-input>
                    <button type="button" class="btn btn--ghost" data-tag-add><?= icon('plus') ?> Ajouter</button>
                </div>
            </fieldset>

            <details class="an-more">
                <summary>Valeurs des variables</summary>
                <div class="form-grid">
                    <div class="field"><label for="an-annee">Année</label><input type="text" id="an-annee" inputmode="numeric" pattern="\d{4}" maxlength="4" data-varval="annee"></div>
                    <div class="field"><label for="an-signature">Signature</label><input type="text" id="an-signature" maxlength="120" data-varval="signature"></div>
                </div>
                <p class="field__hint">Le nom, le site et le téléphone de l'entreprise viennent de Paramètres → Entreprise &amp; facturation.</p>
            </details>
        </div>
    </section>

    <!-- Aperçu -->
    <section class="panel an-preview" aria-label="Aperçu">
        <div class="panel__head">
            <h2 class="panel__title"><?= icon('eye') ?> Aperçu</h2>
            <div data-only="institutionnelle"><?= an_segment('pv-institutionnelle', 'Aperçu', ['mail' => 'Newsletter', 'linkedin' => 'LinkedIn'], 'mail') ?></div>
            <div data-only="courte" hidden><?= an_segment('pv-courte', 'Aperçu', ['bulle' => 'Message', 'statut' => 'Statut', 'x' => 'X'], 'bulle') ?></div>
            <div data-only="chaleureuse" hidden><?= an_segment('pv-chaleureuse', 'Aperçu', ['carre' => 'Carré', 'portrait' => 'Portrait 3:4'], 'carre') ?></div>
        </div>

        <div class="an-stage" data-stage>
            <article class="pv pv-mail" data-pv="mail">
                <header><p class="pv-mail__subject" data-out="objet"></p><p class="pv-mail__from"><?= e(GTC_NAME) ?> &lt;<?= e(GTC_EMAIL) ?>&gt;</p></header>
                <canvas data-visuel="banniere" role="img" aria-label="Visuel de l'annonce, format bannière"></canvas>
                <div class="pv-mail__body" data-out="html"></div>
                <footer><?= e(GTC_NAME) ?><br><?= e(GTC_ADDRESS) ?><br><?= e(GTC_PHONE) ?> · <?= e(GTC_WEBSITE) ?></footer>
            </article>
            <article class="pv pv-social" data-pv="linkedin carre portrait" hidden>
                <header><img src="<?= e(site_root()) ?>assets/img/icon-192.png" alt="" width="40" height="40"><p><strong><?= e(GTC_NAME) ?></strong><small data-pv-when></small></p></header>
                <div class="pv-social__text pv-social__text--top" data-out="text"></div>
                <canvas data-visuel="banniere" data-visuel-social role="img" aria-label="Visuel de l'annonce"></canvas>
                <div class="pv-social__text pv-social__text--bottom" data-out="text"></div>
            </article>
            <article class="pv pv-wa" data-pv="bulle" hidden>
                <div class="pv-wa__bubble"><canvas data-visuel="portrait" role="img" aria-label="Visuel de l'annonce"></canvas>
                    <div class="pv-wa__text" data-out="text"></div><time data-pv-time></time></div>
            </article>
            <article class="pv pv-story" data-pv="statut" hidden>
                <div class="pv-story__bar" aria-hidden="true"></div>
                <header><img src="<?= e(site_root()) ?>assets/img/icon-192.png" alt="" width="34" height="34"><p><strong><?= e(GTC_NAME) ?></strong><small data-pv-time></small></p></header>
                <canvas data-visuel="portrait" role="img" aria-label="Visuel de l'annonce, format portrait"></canvas>
                <div class="pv-story__text" data-out="text"></div>
            </article>
            <article class="pv pv-social pv-x" data-pv="x" hidden>
                <header><img src="<?= e(site_root()) ?>assets/img/icon-192.png" alt="" width="40" height="40"><p><strong><?= e(GTC_NAME) ?></strong></p></header>
                <div class="pv-social__text" data-out="text"></div>
                <canvas data-visuel="large" role="img" aria-label="Visuel de l'annonce, format 16:9"></canvas>
            </article>
        </div>

        <div class="an-actions">
            <button type="button" class="btn btn--primary" data-copy="text"><?= icon('copy') ?> <span>Copier le texte</span></button>
            <span class="an-actions__group" data-only="institutionnelle">
                <button type="button" class="btn btn--ghost" data-copy="rich"><?= icon('file') ?> <span>Copier la newsletter</span></button>
                <button type="button" class="btn btn--ghost" data-email-html><?= icon('download') ?> E-mail HTML</button>
            </span>
        </div>
        <p class="field__hint an-note" data-only="institutionnelle">La bannière de l'e-mail HTML est chargée depuis <?= e(GTC_WEBSITE) ?> : le site doit être à jour en ligne avant l'envoi.</p>
    </section>
</div>

</div>

<!-- ==================== STUDIO VISUEL ==================== -->
<section class="panel" aria-labelledby="an-studio">
    <div class="panel__head"><h2 class="panel__title" id="an-studio"><?= icon('image') ?> Studio visuel</h2></div>
    <div class="an-studio">
        <div class="an-studio__stage"><canvas data-studio role="img" aria-label="Aperçu du visuel à exporter"></canvas>
            <p class="cell-sub" data-studio-size></p></div>
        <div class="form">
            <div class="field"><span class="an-label">Format</span>
                <?= an_segment('ratio', 'Format', ['portrait' => 'Portrait 3:4', 'carre' => 'Carré 1:1', 'banniere' => 'Bannière 1200 × 628', 'large' => 'Écran 16:9'], 'portrait') ?></div>
            <div class="field"><span class="an-label">Image</span>
                <?= an_segment('source', 'Image', ['valide' => 'Modèle GTC', 'original' => 'Fichier d\'origine', 'perso' => 'Autre image'], 'valide') ?>
                <p class="field__hint" data-source-hint></p>
                <div class="an-upload" data-upload hidden>
                    <label class="btn btn--ghost" for="an-file"><?= icon('image') ?> <span data-upload-label>Choisir une image</span></label>
                    <input type="file" id="an-file" class="visually-hidden" accept="image/png,image/jpeg" data-file>
                    <span class="field__hint">JPG ou PNG, 8 Mo au maximum</span>
                </div>
            </div>
            <div class="field" data-ajust hidden><span class="an-label">Ajustement</span>
                <?= an_segment('ajust', 'Ajustement', ['contain' => 'Image entière', 'cover' => 'Remplir le format'], 'contain') ?></div>
            <div class="field"><label for="an-marge">Marge : <output data-marge-out for="an-marge">0 %</output></label>
                <input type="range" id="an-marge" min="0" max="15" step="1" data-marge></div>
            <?= an_decors() ?>
            <label class="check"><input type="checkbox" data-cadre> Ajouter un cadre bleu et vert</label>
            <div class="field"><label for="an-filigrane">Filigrane</label>
                <select id="an-filigrane" data-filigrane><option value="aucun">Aucun</option><option value="interne">Aperçu interne</option><option value="validation">En attente de validation (Direction)</option></select>
                <p class="field__hint" data-filigrane-hint></p></div>
            <div class="field"><label for="an-scale">Définition</label>
                <select id="an-scale" data-scale><option value="1">Standard (réseaux sociaux)</option><option value="2" selected>Haute (× 2)</option><option value="3">Très haute (× 3, impression)</option></select></div>
            <div class="form-actions">
                <button type="button" class="btn btn--primary" data-export><?= icon('download') ?> <span>Exporter en PNG</span></button>
                <button type="button" class="btn btn--ghost" data-export-all><?= icon('download') ?> <span>Tous les formats</span></button>
            </div>
        </div>
    </div>
</section>

<!-- ==================== PLANIFICATION & JOURNAL ==================== -->
<div class="an-grid an-grid--even">
    <section class="panel" aria-labelledby="an-plan">
        <div class="panel__head"><h2 class="panel__title" id="an-plan"><?= icon('calendar') ?> Publication</h2></div>
        <div class="form">
            <div class="field"><label for="an-date">Date et heure prévues <small>(heure de Douala, WAT, UTC+1)</small></label>
                <input type="datetime-local" id="an-date" data-date aria-describedby="an-when">
                <div class="an-vars"><button type="button" class="an-var" data-preset="<?= date('Y') ?>-12-31T18:00">31/12/<?= date('Y') ?> à 18 h</button><button type="button" class="an-var" data-preset="<?= date('Y') + 1 ?>-01-01T08:00">01/01/<?= date('Y') + 1 ?> à 8 h</button></div>
                <p class="field__hint" id="an-when" data-when></p></div>
            <p class="field__hint">La date sert de repère à l'équipe. La publication se fait à la main sur chaque réseau : rien n'est envoyé automatiquement.</p>
            <fieldset class="an-check"><legend>Avant de publier</legend>
                <p class="an-check__auto" data-auto="approved"><span aria-hidden="true"><?= icon('check') ?></span> Approuvé par la Direction <em class="visually-hidden" data-auto-text></em></p>
                <p class="an-check__auto" data-auto="date"><span aria-hidden="true"><?= icon('check') ?></span> Date de publication choisie <em class="visually-hidden" data-auto-text></em></p>
                <?php foreach (ANNONCE_CHECKLIST as $key => $label): ?>
                    <label class="check"><input type="checkbox" data-check="<?= e($key) ?>"> <span><?= e($label) ?></span></label>
                <?php endforeach; ?>
            </fieldset>
        </div>
    </section>
    <section class="panel" aria-labelledby="an-histo">
        <div class="panel__head"><h2 class="panel__title" id="an-histo"><?= icon('history') ?> Historique</h2>
            <?= an_segment('histo', 'Historique', ['journal' => 'Journal', 'versions' => 'Versions'], 'journal') ?></div>
        <ol class="an-log" data-journal></ol>
        <ol class="an-log" data-versions hidden></ol>
    </section>
</div>

<script type="application/json" id="an-boot"><?= json_encode($boot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
<script src="<?= e(asset_url('assets/js/annonces-formes.js', site_root())) ?>" defer></script>
<script src="<?= e(asset_url('assets/js/annonces-modeles.js', site_root())) ?>" defer></script>
<script src="<?= e(asset_url('assets/js/annonces-studio.js', site_root())) ?>" defer></script>
<script src="<?= e(asset_url('assets/js/annonces.js', site_root())) ?>" defer></script>
<?php dash_footer();
