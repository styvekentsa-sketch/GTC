<?php
/**
 * Annonces & Vœux Clients — règles communes (dashboard/annonces.php, dashboard/annonces-api.php).
 *
 * Une campagne = trois textes synchronisés (institutionnelle, courte, chaleureuse), un visuel et une planification.
 *   annonces          état courant : contenu (data, JSON), planification (plan, JSON), statut, version
 *   annonces_journal  qui a fait quoi et quand ; « snapshot » garde le contenu enregistré (historique des versions)
 *
 * Statuts : draft → pending → approved → published. Seul un administrateur (Direction) approuve. Modifier le contenu
 * d'une annonce soumise, approuvée ou publiée la remet en brouillon : ce qui est approuvé est ce qui a été relu.
 * La publication sur les réseaux se fait à la main : la date prévue est un repère, rien n'est envoyé automatiquement.
 * Accès : Administrateur et Secrétaire / Accueil (MESSAGE_ROLES), comme les avis clients.
 */
declare(strict_types=1);

require_once __DIR__ . '/uploads.php';

const ANNONCE_CAMPAGNE = 'voeux-2027';

const ANNONCE_STATUSES = [
    'draft'     => ['label' => 'Brouillon',                'tone' => 'muted'],
    'pending'   => ['label' => 'En attente de validation', 'tone' => 'warning'],
    'approved'  => ['label' => 'Approuvé',                 'tone' => 'success'],
    'published' => ['label' => 'Publié',                   'tone' => 'info'],
];

/** Changements de statut permis : [de => [vers => réservé à l'administrateur]]. */
const ANNONCE_TRANSITIONS = [
    'draft'     => ['pending' => false],
    'pending'   => ['approved' => true, 'draft' => false],
    'approved'  => ['published' => false, 'draft' => false],
    'published' => ['draft' => true],
];

/** Contrôles avant publication cochés à la main (deux autres sont automatiques : approbation et date prévue). */
const ANNONCE_CHECKLIST = [
    'visuel'      => 'Le visuel est vérifié dans chaque format',
    'coordonnees' => 'Le site et les coordonnées affichés sont exacts',
    'canaux'      => 'Les comptes WhatsApp, LinkedIn, Facebook et Instagram sont accessibles',
];

/** Actions faites dans le navigateur, notées dans le journal de la section. */
const ANNONCE_LOGGABLE = ['copy' => 'Copie', 'export' => 'Export', 'share' => 'Partage'];

/** Réseaux du panneau « Envoyer l'annonce » (logos : includes/icons.php). Texte, format et étapes : CHANNELS dans annonces.js. */
const ANNONCE_CANAUX = ['whatsapp' => 'WhatsApp', 'facebook' => 'Facebook', 'instagram' => 'Instagram', 'linkedin' => 'LinkedIn', 'x' => 'X', 'gmail' => 'Gmail'];

/** Décorations du flyer, à cocher (dessin : DECORS dans assets/js/annonces-studio.js). */
const ANNONCE_DECORS = ['feux' => 'Feux d\'artifice', 'confettis' => 'Confettis', 'etoiles' => 'Étoiles', 'ballons' => 'Ballons',
                        'guirlande' => 'Guirlande lumineuse', 'serpentins' => 'Serpentins'];

/** Modèles de flyers (dessin : MODELES dans assets/js/annonces-modeles.js et annonces-formes.js). */
const ANNONCE_MODELES = ['classique' => 'Classique', 'nuit' => 'Bleu nuit', 'dore' => 'Cadre doré', 'bandeau' => 'Bandeau bleu', 'emeraude' => 'Vert émeraude', 'moderne' => 'Moderne',
                         'planete' => 'Grand globe', 'medaillon' => 'Médaillon', 'diagonale' => 'Diagonale', 'vagues' => 'Vagues', 'carte' => 'Carte verte', 'arche' => 'Arche',
                         'alveoles' => 'Alvéoles', 'ruban' => 'Ruban', 'affiche' => 'Grand titre', 'billet' => 'Billet',
                         'enveloppe' => 'Enveloppe', 'fanions' => 'Fanions', 'bulle' => 'Bulle', 'mosaique' => 'Mosaïque'];
/** Modèles qui portent l'année (« 2027 », modifiable dans la page) avec un message de vœux ; tous les autres ont le logo GTC sans année. */
const ANNONCE_MODELES_2027 = ['classique', 'nuit', 'dore', 'bandeau', 'emeraude', 'moderne'];

/** Messages écrits sur le flyer, par groupe ; motif : « annee » (l'année, ou rien sur les modèles sans année) ou dessin de l'événement ;
    annuel : texte utilisé quand « 2027 » n'est pas affiché ; « perso » : titre, texte et signature saisis dans la page. */
const ANNONCE_MESSAGES = [
    'valide'      => ['groupe' => 'voeux', 'motif' => 'annee', 'nom' => 'Message validé', 'titre' => 'Bonne année', 'texte' => 'Chers clients, merci pour votre confiance. Que cette nouvelle année vous apporte santé, réussite et prospérité.', 'signature' => 'La Direction et toute l’équipe'],
    'merci'       => ['groupe' => 'voeux', 'motif' => 'annee', 'nom' => 'Remerciement', 'titre' => 'Merci à vous', 'texte' => 'Votre fidélité est notre plus belle réussite. Que 2027 vous apporte joie, santé et succès.', 'annuel' => 'Votre fidélité est notre plus belle réussite. Que la nouvelle année vous apporte joie, santé et succès.', 'signature' => 'La Direction et toute l’équipe'],
    'projets'     => ['groupe' => 'voeux', 'motif' => 'annee', 'nom' => 'Projets et réussite', 'titre' => 'Meilleurs vœux', 'texte' => 'Que 2027 ouvre la voie à tous vos projets et fasse grandir vos affaires.', 'annuel' => 'Que cette nouvelle année ouvre la voie à tous vos projets et fasse grandir vos affaires.', 'signature' => 'Votre équipe GTC'],
    'famille'     => ['groupe' => 'voeux', 'motif' => 'annee', 'nom' => 'Famille', 'titre' => 'Bonne année', 'texte' => 'À vous et à tous ceux que vous aimez : la santé, la paix et le bonheur, chaque jour de 2027.', 'annuel' => 'À vous et à tous ceux que vous aimez : la santé, la paix et le bonheur, chaque jour de la nouvelle année.', 'signature' => 'La Direction et toute l’équipe'],
    'partenaires' => ['groupe' => 'voeux', 'motif' => 'annee', 'nom' => 'Partenaires', 'titre' => 'Meilleurs vœux', 'texte' => 'Chers partenaires, merci pour cette belle collaboration. Continuons d’avancer ensemble en 2027.', 'annuel' => 'Chers partenaires, merci pour cette belle collaboration. Continuons d’avancer ensemble cette nouvelle année.', 'signature' => 'La Direction'],
    'court'       => ['groupe' => 'voeux', 'motif' => 'annee', 'nom' => 'Très court', 'titre' => 'Heureuse année', 'texte' => 'Toute l’équipe GTC vous souhaite le meilleur pour 2027.', 'annuel' => 'Toute l’équipe GTC vous souhaite le meilleur pour la nouvelle année.', 'signature' => ''],
    'priere'      => ['groupe' => 'voeux', 'motif' => 'annee', 'nom' => 'Bénédiction', 'titre' => 'Année bénie', 'texte' => 'Que cette nouvelle année soit pour vous une année de grâce, de paix et d’abondance.', 'signature' => 'La Direction et toute l’équipe'],
    'anglais'     => ['groupe' => 'voeux', 'motif' => 'annee', 'nom' => 'Anglais', 'titre' => 'Happy New Year', 'texte' => 'Dear clients, thank you for your trust. May this new year bring you health, success and prosperity.', 'signature' => 'The Management and the whole team'],
    // Fêtes de l'année
    'jeunesse'    => ['groupe' => 'fetes', 'motif' => 'etoile', 'nom' => 'Fête de la Jeunesse (11 février)', 'titre' => 'Bonne fête, la jeunesse', 'texte' => 'À tous les jeunes qui apprennent, entreprennent et construisent demain : bonne fête de la Jeunesse.', 'signature' => 'La Direction et toute l’équipe'],
    'femme'       => ['groupe' => 'fetes', 'motif' => 'fleur', 'nom' => 'Droits des femmes (8 mars)', 'titre' => 'Bonne fête à toutes', 'texte' => 'En cette Journée internationale des droits des femmes, merci à nos clientes, partenaires et collègues pour leur talent et leur force.', 'signature' => 'La Direction et toute l’équipe'],
    'travail'     => ['groupe' => 'fetes', 'motif' => 'outil', 'nom' => 'Fête du Travail (1er mai)', 'titre' => 'Bonne fête du Travail', 'texte' => 'Hommage à toutes celles et à tous ceux qui, chaque jour, font avancer les choses par leur travail.', 'signature' => 'La Direction et toute l’équipe'],
    'nationale'   => ['groupe' => 'fetes', 'motif' => 'cameroun', 'nom' => 'Fête nationale (20 mai)', 'titre' => 'Bonne fête nationale', 'texte' => 'Unis et fiers, célébrons ensemble le Cameroun. Bonne fête de l’Unité à toutes et à tous.', 'signature' => 'La Direction et toute l’équipe'],
    'meres'       => ['groupe' => 'fetes', 'motif' => 'coeur', 'nom' => 'Fête des Mères', 'titre' => 'Bonne fête, mamans', 'texte' => 'Pour votre amour, votre patience et votre courage : merci à toutes les mamans.', 'signature' => 'La Direction et toute l’équipe'],
    'peres'       => ['groupe' => 'fetes', 'motif' => 'cravate', 'nom' => 'Fête des Pères', 'titre' => 'Bonne fête, papas', 'texte' => 'Pour vos conseils, votre présence et votre soutien : merci à tous les papas.', 'signature' => 'La Direction et toute l’équipe'],
    'rentree'     => ['groupe' => 'fetes', 'motif' => 'livre', 'nom' => 'Rentrée scolaire', 'titre' => 'Bonne rentrée', 'texte' => 'Aux élèves, aux étudiants, aux parents et aux enseignants : une très bonne année scolaire, pleine de réussite.', 'signature' => 'La Direction et toute l’équipe'],
    // Fêtes religieuses
    'paques'      => ['groupe' => 'religion', 'motif' => 'oeuf', 'nom' => 'Pâques', 'titre' => 'Joyeuses Pâques', 'texte' => 'Que cette fête vous apporte la paix, l’espérance et de beaux moments en famille.', 'signature' => 'La Direction et toute l’équipe'],
    'ramadan'     => ['groupe' => 'religion', 'motif' => 'croissant', 'nom' => 'Début du Ramadan', 'titre' => 'Ramadan Moubarak', 'texte' => 'Que ce mois béni soit pour vous et vos proches un temps de paix, de partage et de sérénité.', 'signature' => 'La Direction et toute l’équipe'],
    'aid'         => ['groupe' => 'religion', 'motif' => 'croissant', 'nom' => 'Fin du Ramadan', 'titre' => 'Aïd Moubarak', 'texte' => 'À tous nos clients et partenaires musulmans : une très belle fête de fin de Ramadan, dans la joie et le partage.', 'signature' => 'La Direction et toute l’équipe'],
    'tabaski'     => ['groupe' => 'religion', 'motif' => 'croissant', 'nom' => 'Tabaski', 'titre' => 'Bonne fête de Tabaski', 'texte' => 'Que cette fête apporte la paix, la santé et l’abondance dans vos foyers.', 'signature' => 'La Direction et toute l’équipe'],
    'noel'        => ['groupe' => 'religion', 'motif' => 'sapin', 'nom' => 'Noël', 'titre' => 'Joyeux Noël', 'texte' => 'Que la magie de Noël remplisse votre maison de joie, de paix et de chaleur.', 'signature' => 'La Direction et toute l’équipe'],
    // Vie de l'entreprise : à compléter avec « Modifier ce message »
    'promo'       => ['groupe' => 'entreprise', 'motif' => 'promo', 'nom' => 'Offre spéciale', 'titre' => 'Offre spéciale', 'texte' => 'Une offre à ne pas manquer vous attend. Contactez-nous pour en profiter.', 'signature' => 'Votre équipe GTC'],
    'service'     => ['groupe' => 'entreprise', 'motif' => 'colis', 'nom' => 'Nouveau service', 'titre' => 'Du nouveau chez GTC', 'texte' => 'Un nouveau service est disponible pour vous accompagner. Parlons-en ensemble.', 'signature' => 'Votre équipe GTC'],
    'info'        => ['groupe' => 'entreprise', 'motif' => 'annonce', 'nom' => 'Information importante', 'titre' => 'Information', 'texte' => 'Chers clients, une information importante vous concerne. Notre équipe reste à votre écoute.', 'signature' => 'La Direction'],
    'horaires'    => ['groupe' => 'entreprise', 'motif' => 'horloge', 'nom' => 'Changement d’horaires', 'titre' => 'Nos horaires changent', 'texte' => 'Chers clients, nos horaires d’ouverture évoluent. Contactez-nous avant de vous déplacer.', 'signature' => 'La Direction'],
    'evenement'   => ['groupe' => 'entreprise', 'motif' => 'calendrier', 'nom' => 'Invitation', 'titre' => 'Vous êtes invités', 'texte' => 'Nous serons heureux de vous accueillir et de partager ce moment avec vous.', 'signature' => 'La Direction et toute l’équipe'],
    'anniversaire' => ['groupe' => 'entreprise', 'motif' => 'gateau', 'nom' => 'Anniversaire d’un client', 'titre' => 'Joyeux anniversaire', 'texte' => 'Toute l’équipe vous souhaite une merveilleuse journée et une année pleine de réussites.', 'signature' => 'Votre équipe GTC'],
    'fidelite'    => ['groupe' => 'entreprise', 'motif' => 'coeur', 'nom' => 'Merci aux clients', 'titre' => 'Merci, chers clients', 'texte' => 'Votre confiance nous fait avancer chaque jour. Merci de faire partie de notre histoire.', 'signature' => 'La Direction et toute l’équipe'],
    'recrutement' => ['groupe' => 'entreprise', 'motif' => 'equipe', 'nom' => 'Recrutement', 'titre' => 'Rejoignez-nous', 'texte' => 'Notre équipe s’agrandit. Vous aimez les défis et le travail bien fait ? Envoyez-nous votre candidature.', 'signature' => 'La Direction'],
];

/** Groupes de messages, puis dessins proposés pour « Mon message » (tracés : assets/js/annonces-formes.js). */
const ANNONCE_GROUPES = ['voeux' => 'Nouvel an', 'fetes' => 'Fêtes de l’année', 'religion' => 'Fêtes religieuses', 'entreprise' => 'Vie de l’entreprise'];
const ANNONCE_MOTIFS = ['annee' => 'Nouvel an', 'feu' => 'Feu d’artifice', 'aucun' => 'Globe GTC seul', 'fleur' => 'Fleur', 'coeur' => 'Cœur', 'etoile' => 'Étoile', 'outil' => 'Outil', 'cravate' => 'Cravate',
                        'cameroun' => 'Drapeau du Cameroun', 'croissant' => 'Croissant', 'oeuf' => 'Œuf de Pâques', 'sapin' => 'Sapin', 'livre' => 'Livre', 'promo' => 'Pourcentage', 'colis' => 'Colis',
                        'annonce' => 'Mégaphone', 'horloge' => 'Horloge', 'calendrier' => 'Calendrier', 'gateau' => 'Gâteau', 'equipe' => 'Équipe'];

const ANNONCE_SOURCES    = ['valide', 'original', 'perso'];
const ANNONCE_RATIOS     = ['portrait', 'carre', 'banniere', 'large'];
const ANNONCE_FILIGRANES = ['aucun', 'interne', 'validation'];
const ANNONCE_IMAGE_MAX  = 8 * 1024 * 1024;

/** Contenu initial de la campagne : affiche validée et trois textes. */
function annonce_defaults(): array
{
    $tags = [['#BonneAnnee{{annee}}', true], ['#GlobalTradingCorporation', true], ['#Douala', true], ['#Cameroun', true], ['#ImportExport', false]];
    if (preg_match('#facebook\.com/([A-Za-z0-9.]+)/?$#', (string) (GTC_SOCIAL['facebook'] ?? ''), $m)) {
        $tags[] = ['@' . $m[1], false];
    }
    return [
        'vars'   => ['annee' => '2027', 'signature' => 'La Direction et toute l\'équipe'],
        'textes' => [
            'institutionnelle' => [
                'objet' => '{{entreprise}} vous présente ses meilleurs vœux pour {{annee}}',
                'corps' => "Chers clients, chers partenaires,\n\n"
                    . "La Direction de {{entreprise}} et l'ensemble de ses collaborateurs vous remercient sincèrement de la confiance que vous leur avez accordée tout au long de l'année écoulée.\n\n"
                    . "Cette confiance nous engage. En {{annee}}, nous poursuivrons notre travail avec la même exigence : rigueur dans le traitement de chaque opération, transparence des conditions appliquées et sécurité de vos transactions.\n\n"
                    . "Que cette nouvelle année vous apporte, à vous, à vos proches et à vos équipes, santé, réussite et prospérité.\n\n"
                    . "{{signature}}\n{{entreprise}}\n{{site}}",
            ],
            'courte' => [
                'corps' => "Bonne année {{annee}} !\n\nChers clients, merci pour votre confiance. Que cette nouvelle année vous apporte santé, réussite et prospérité.\n\n{{signature}}\n{{entreprise}}",
            ],
            'chaleureuse' => [
                'corps' => "Une nouvelle année commence, et nos premières pensées vont vers vous.\n\n"
                    . "Merci pour votre confiance, votre fidélité et tous ces échanges qui font avancer notre équipe.\n\n"
                    . "Que {{annee}} vous apporte, à vous et à vos proches, santé, réussite et prospérité.\n\n"
                    . "Et vous, quel est votre grand projet pour {{annee}} ? Racontez-nous en commentaire.\n\n{{signature}}",
                'tagsOn' => true,
                'tags'   => array_map(fn ($t) => ['t' => $t[0], 'on' => $t[1]], $tags),
            ],
        ],
        'visuel' => ['source' => 'valide', 'fichier' => '', 'nom' => '', 'ajust' => 'contain', 'marge' => 0, 'cadre' => false,
                     'ratio' => 'portrait', 'filigrane' => 'aucun',
                     'modele' => 'classique', 'message' => 'valide', 'titre' => 'Bonne année', 'texte' => '', 'signe' => 'La Direction et toute l’équipe', 'motif' => 'annee', 'sansAnnee' => false, 'annee' => '2027']
                     + array_fill_keys(array_keys(ANNONCE_DECORS), false),
    ];
}

/** Texte propre et borné (retours à la ligne unifiés, caractères de contrôle retirés). */
function annonce_text(mixed $v, int $max): string
{
    $s = is_string($v) && mb_check_encoding($v, 'UTF-8') ? $v : '';
    $s = str_replace(["\r\n", "\r"], "\n", $s);
    return mb_substr((string) preg_replace('/[\x00-\x09\x0B-\x1F\x7F]/u', ' ', $s), 0, $max);
}

/** Contenu reçu du navigateur : seuls les champs connus sont gardés, avec des valeurs autorisées. */
function annonce_clean(array $in): array
{
    $d    = annonce_defaults();
    $line = fn (mixed $v, int $max) => trim(str_replace("\n", ' ', annonce_text($v, $max)));
    $arr  = fn (mixed $v) => is_array($v) ? $v : [];
    $pick = fn (mixed $v, array $ok, string $def) => in_array($v, $ok, true) ? $v : $def;

    $vars = $arr($in['vars'] ?? null);
    $t    = $arr($in['textes'] ?? null);
    $inst = $arr($t['institutionnelle'] ?? null);
    $chal = $arr($t['chaleureuse'] ?? null);
    $vis  = $arr($in['visuel'] ?? null);

    $tags = [];
    foreach (array_slice($arr($chal['tags'] ?? null), 0, 30) as $tag) {
        $name = $line($arr($tag)['t'] ?? '', 60);
        if (preg_match('/^[#@][\p{L}\p{N}_.{}]+$/u', $name)) {
            $tags[$name] = ['t' => $name, 'on' => !empty($tag['on'])];
        }
    }
    $file   = (string) (is_string($vis['fichier'] ?? null) ? $vis['fichier'] : '');
    $file   = preg_match('/^visuel-[0-9a-f]{16}\.(png|jpg)$/', $file) && upload_path('annonces', $file) ? $file : '';
    $source = $pick($vis['source'] ?? '', ANNONCE_SOURCES, 'valide');

    return [
        'vars'   => ['annee' => preg_match('/^\d{4}$/', (string) ($vars['annee'] ?? '')) ? (string) $vars['annee'] : $d['vars']['annee'],
                     'signature' => $line($vars['signature'] ?? '', 120)],
        'textes' => [
            'institutionnelle' => ['objet' => $line($inst['objet'] ?? '', 200), 'corps' => annonce_text($inst['corps'] ?? '', 6000)],
            'courte'           => ['corps' => annonce_text($arr($t['courte'] ?? null)['corps'] ?? '', 4096)],
            'chaleureuse'      => ['corps' => annonce_text($chal['corps'] ?? '', 4000), 'tagsOn' => !empty($chal['tagsOn']), 'tags' => array_values($tags)],
        ],
        'visuel' => ['source' => $source === 'perso' && $file === '' ? 'valide' : $source, 'fichier' => $file, 'nom' => $line($vis['nom'] ?? '', 120),
                     'ajust' => $pick($vis['ajust'] ?? '', ['contain', 'cover'], 'contain'),
                     'marge' => max(0, min(15, (int) ($vis['marge'] ?? 0))), 'cadre' => !empty($vis['cadre']),
                     'ratio' => $pick($vis['ratio'] ?? '', ANNONCE_RATIOS, 'portrait'),
                     'filigrane' => $pick($vis['filigrane'] ?? '', ANNONCE_FILIGRANES, 'aucun'),
                     'modele' => $pick($vis['modele'] ?? '', array_keys(ANNONCE_MODELES), 'classique'),
                     'message' => $pick($vis['message'] ?? '', [...array_keys(ANNONCE_MESSAGES), 'perso'], 'valide'),
                     'titre' => $line($vis['titre'] ?? $d['visuel']['titre'], 40), 'texte' => trim(annonce_text($vis['texte'] ?? '', 260)),
                     'signe' => $line($vis['signe'] ?? $d['visuel']['signe'], 60),
                     'motif' => $pick($vis['motif'] ?? '', array_keys(ANNONCE_MOTIFS), 'annee'), 'sansAnnee' => !empty($vis['sansAnnee']),
                     'annee' => preg_match('/^20[2-9]\d$/D', (string) ($vis['annee'] ?? '')) ? (string) $vis['annee'] : '2027']
                     + array_map(fn ($k) => !empty($vis[$k]), array_combine(array_keys(ANNONCE_DECORS), array_keys(ANNONCE_DECORS))),
    ];
}

/** Ce que la Direction approuve : le contenu, sans les réglages d'affichage (format montré, filigrane). */
function annonce_substance(array $data): string
{
    unset($data['visuel']['ratio'], $data['visuel']['filigrane']);
    return (string) json_encode($data, JSON_UNESCAPED_UNICODE);
}

function annonce_json(array $v): string
{
    return (string) json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

/** Planification reçue : date et heure de Douala (« 2027-01-01T08:00 ») ou vide, contrôles cochés. */
function annonce_clean_plan(array $in): array
{
    $when = (string) (is_string($in['date'] ?? null) ? $in['date'] : '');
    $dt   = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $when, new DateTimeZone('Africa/Douala'));
    $checks = is_array($in['checks'] ?? null) ? $in['checks'] : [];
    return ['date' => $dt && $dt->format('Y-m-d\TH:i') === $when ? $when : '',
            'checks' => array_map(fn ($k) => !empty($checks[$k]), array_combine(array_keys(ANNONCE_CHECKLIST), array_keys(ANNONCE_CHECKLIST)))];
}

/** Campagne en base, créée avec son contenu initial au premier accès. */
function annonce_load(): array
{
    $row = db_one('SELECT * FROM annonces WHERE slug = ?', [ANNONCE_CAMPAGNE]);
    if (!$row) {
        try {
            db_query('INSERT INTO annonces (slug, titre, status, version, data, plan, updated_at) VALUES (?, ?, ?, 1, ?, ?, ?)',
                [ANNONCE_CAMPAGNE, 'Bonne année 2027', 'draft', annonce_json(annonce_defaults()),
                 annonce_json(annonce_clean_plan(['date' => '2027-01-01T08:00'])), db_now()]);
        } catch (PDOException) {
            // créée au même instant par une autre page (slug unique)
        }
        $row = db_one('SELECT * FROM annonces WHERE slug = ?', [ANNONCE_CAMPAGNE]);
    }
    $row['data'] = annonce_clean((array) json_decode((string) $row['data'], true));
    $row['plan'] = annonce_clean_plan((array) json_decode((string) $row['plan'], true));
    return $row;
}

/** Journal de la section ; $snapshot : contenu gardé pour l'historique des versions. */
function annonce_journal_add(int $id, array $user, string $action, string $details, ?array $snapshot = null): void
{
    db_query('INSERT INTO annonces_journal (annonce_id, created_at, user_id, user_name, action, details, snapshot) VALUES (?, ?, ?, ?, ?, ?, ?)',
        [$id, db_now(), (int) $user['id'], mb_substr((string) $user['name'], 0, 100), $action, mb_substr($details, 0, 255), $snapshot ? annonce_json($snapshot) : null]);
}

/** Dernier contenu approuvé par la Direction, ou null. */
function annonce_approved(int $id): ?array
{
    $s = db_value("SELECT snapshot FROM annonces_journal WHERE annonce_id = ? AND action = 'approved' AND snapshot IS NOT NULL ORDER BY id DESC LIMIT 1", [$id]);
    return $s ? annonce_clean((array) json_decode((string) $s, true)) : null;
}

/**
 * Contenu public de la carte de vœux (voeux.php) : dernière version approuvée, sinon texte d'origine.
 * Lecture seule ; base indisponible ou module jamais ouvert : texte d'origine.
 */
function annonce_card(): array
{
    $d = null;
    try {
        $id = (int) db_value('SELECT id FROM annonces WHERE slug = ?', [ANNONCE_CAMPAGNE]);
        $d  = $id ? annonce_approved($id) : null;
    } catch (Throwable) {
        // texte d'origine
    }
    $d ??= annonce_defaults();
    $vars = $d['vars'] + ['entreprise' => GTC_NAME, 'site' => GTC_WEBSITE, 'telephone' => GTC_PHONE];
    // Même règle que fill() dans annonces.js : une variable inconnue perd ses accolades
    $text = (string) preg_replace_callback('/\{\{\s*([^{}]*?)\s*\}\}/u', fn ($m) => $vars[mb_strtolower($m[1])] ?? $m[1], $d['textes']['institutionnelle']['corps']);
    $v    = $d['visuel'];
    $path = 'assets/img/annonces/';
    $own  = $v['source'] === 'perso' && $v['fichier'] !== '' ? 'image.php?d=annonces&f=' . rawurlencode($v['fichier']) : null;
    $orig = $v['source'] === 'original' ? $path . 'voeux-2027-original.jpg' : null;
    return [
        'vars'   => $vars,
        'text'   => trim($text),
        'image'  => site_root() . ($own ?? $orig ?? $path . 'voeux-2027-portrait.svg'),
        'share'  => seo_url($own ?? $orig ?? $path . 'voeux-2027-banniere.png'),   // aperçu du lien dans WhatsApp
        'banner' => !$own && !$orig,
    ];
}

/** Adresse d'une image envoyée, vue depuis le Dashboard ; '' si absente. */
function annonce_image_url(string $file): string
{
    return $file !== '' ? (string) upload_url('annonces', $file, site_root()) : '';
}

/** État complet envoyé à la page (assets/js/annonces.js). */
function annonce_public(?array $row = null): array
{
    $row ??= annonce_load();
    $id = (int) $row['id'];
    $approved = annonce_approved($id);
    $date = fn (?string $v) => $v ? (string) preg_replace('/^(\d{4}-\d\d-\d\d) (\d\d:\d\d).*$/', '$1T$2', $v) : '';
    return [
        'version'  => (int) $row['version'],
        'status'   => (string) $row['status'],
        'data'     => $row['data'],
        'plan'     => $row['plan'],
        'updated'  => ['by' => (string) $row['updated_by_name'], 'at' => $date($row['updated_at'])],
        'image'    => annonce_image_url($row['data']['visuel']['fichier']),
        'defaults' => $approved ?? annonce_defaults(),
        'defaultsApproved' => $approved !== null,
        'journal'  => array_map(fn ($j) => ['at' => $date($j['created_at']), 'by' => (string) $j['user_name'], 'action' => $j['action'], 'details' => (string) $j['details']],
            db_all('SELECT created_at, user_name, action, details FROM annonces_journal WHERE annonce_id = ? ORDER BY id DESC LIMIT 40', [$id])),
        'versions' => array_map(fn ($j) => ['id' => (int) $j['id'], 'at' => $date($j['created_at']), 'by' => (string) $j['user_name'], 'label' => (string) $j['details']],
            db_all('SELECT id, created_at, user_name, details FROM annonces_journal WHERE annonce_id = ? AND snapshot IS NOT NULL ORDER BY id DESC LIMIT 15', [$id])),
    ];
}

/** Image reçue (JPG ou PNG) : contrôlée sur son contenu, enregistrée sans perte de qualité. [nom, erreur]. */
function annonce_store_image(array $file): array
{
    $error = $file['error'] ?? UPLOAD_ERR_NO_FILE;
    if (in_array($error, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) || ($file['size'] ?? 0) > ANNONCE_IMAGE_MAX) {
        return [null, 'L\'image est trop lourde (8 Mo au maximum).'];
    }
    if ($error !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'] ?? '')) {
        return [null, 'L\'envoi de l\'image a échoué. Réessayez.'];
    }
    $info = @getimagesize($file['tmp_name']);
    if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG], true)) {
        return [null, 'Format non accepté : choisissez une image JPG ou PNG.'];
    }
    if (min($info[0], $info[1]) < 400 || max($info[0], $info[1]) > 8000) {
        return [null, 'Dimensions non acceptées : entre 400 et 8000 pixels de côté.'];
    }
    $dir  = upload_store_dir('annonces');
    $name = 'visuel-' . bin2hex(random_bytes(8)) . ($info[2] === IMAGETYPE_PNG ? '.png' : '.jpg');
    if ($dir === null || !move_uploaded_file($file['tmp_name'], $dir . '/' . $name)) {
        return [null, 'L\'image n\'a pas pu être enregistrée sur le serveur.'];
    }
    @chmod($dir . '/' . $name, 0644);
    return [$name, null];
}
