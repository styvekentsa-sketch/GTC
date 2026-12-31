<?php
/**
 * Messages personnels aux clients (dashboard/client-messages.php) : modèles, composition, file d'envoi.
 *
 * Un message = salutation + nom du client, texte, lien facultatif, signature — comme l'invitation à donner son avis
 * (review_invite_message, includes/reviews.php). Chaque client reçoit son propre message ; avec le lien « avis »,
 * chacun a aussi son lien personnel, suivi dans Avis clients → Invitations.
 *
 * WhatsApp n'autorise pas l'envoi automatique depuis un site : l'employé ouvre chaque conversation et appuie sur
 * « envoyer ». Un message est donc noté « envoyé » quand sa conversation a été ouverte ; il peut être remis à envoyer.
 */
require_once __DIR__ . '/reviews.php';

const CM_NAME_MAX   = 120;
const CM_BODY_MAX   = 1200;
const CM_BATCH_MAX  = 1000;   // clients par préparation
const CM_REPEAT_DAYS = 60;    // « déjà reçu » : même message, même client

const CM_LINKS    = ['aucun' => 'Aucun lien', 'site' => 'Site GTC', 'avis' => 'Lien personnel pour donner son avis'];
const CM_HELLOS   = ['Bonjour', 'Bonsoir', 'Hello'];
const CM_CHANNELS = ['whatsapp' => 'WhatsApp', 'gmail' => 'Gmail', 'email' => 'E-mail', 'sms' => 'SMS', 'copie' => 'Copie', 'statut' => 'Statut WhatsApp'];
const CM_GROUPES  = ['voeux' => 'Vœux', 'fetes' => 'Fêtes de l’année', 'religion' => 'Fêtes religieuses', 'relation' => 'Relation client', 'anglais' => 'En anglais'];

const CM_STATUS_MAX = 700;                                   // longueur maximale d'un statut WhatsApp écrit
const CM_STATUS_SKIP = ['anniversaire', 'relance'];          // modèles qui s'adressent à une seule personne

/** Modèles : texte sans salutation, lien ni signature. {GTC} et {annee} sont remplacés par cm_templates(). */
const CM_TEMPLATES = [
    'avis'      => ['relation', 'Merci et demande d’avis', 'avis', 'Votre avis compte pour {GTC}',
        "Merci pour votre confiance envers {GTC}.\nNous vous invitons à découvrir notre site en quelques clics, puis à nous laisser votre avis : cela ne prend qu'une minute et nous aide à mieux vous servir."],
    'merci'     => ['relation', 'Merci pour votre confiance', 'aucun', 'Merci pour votre confiance',
        "Merci pour votre confiance envers {GTC}.\nCe fut un plaisir de vous accompagner. Notre équipe reste à votre disposition pour vos prochaines opérations."],
    'anniversaire' => ['relation', 'Anniversaire du client', 'aucun', 'Joyeux anniversaire',
        "Toute l'équipe de {GTC} vous souhaite un joyeux anniversaire.\nQue cette nouvelle année de vie vous apporte la santé, la joie et la réussite dans tous vos projets."],
    'site'      => ['relation', 'Découvrir notre site', 'site', 'Découvrez le site de {GTC}',
        "Merci pour votre confiance envers {GTC}.\nRetrouvez sur notre site tous nos services et nos coordonnées. Notre équipe vous répond avec plaisir."],
    'relance'   => ['relation', 'Reprendre contact', 'site', 'Toujours à votre service',
        "Cela fait quelque temps que nous n'avons pas eu le plaisir de vous servir.\nSi vous avez un projet ou une question, répondez simplement à ce message : notre équipe s'en occupe."],
    'offre'     => ['relation', 'Offre spéciale (à compléter)', 'site', 'Une offre pour vous',
        "En remerciement de votre fidélité, {GTC} vous réserve une offre spéciale.\nRépondez à ce message pour en profiter ou pour en savoir plus."],
    'service'   => ['relation', 'Nouveau service (à compléter)', 'site', 'Du nouveau chez {GTC}',
        "Un nouveau service est disponible chez {GTC} pour mieux vous accompagner.\nRépondez à ce message : nous vous expliquerons tout avec plaisir."],
    'horaires'  => ['relation', 'Changement d’horaires (à compléter)', 'aucun', 'Nos horaires changent',
        "Nos horaires d'ouverture évoluent.\nMerci de nous écrire avant de vous déplacer : nous vous confirmerons l'heure qui vous convient."],
    'nouvel_an' => ['voeux', 'Bonne année', 'aucun', 'Nos meilleurs vœux pour {annee}',
        "Toute l'équipe de {GTC} vous souhaite une très bonne année {annee}.\nQue cette nouvelle année vous apporte, à vous et à vos proches, la santé, la paix et la réussite. Merci pour votre confiance."],
    'voeux_affaires' => ['voeux', 'Bonne année, partenaires et entreprises', 'aucun', 'Nos meilleurs vœux pour {annee}',
        "{GTC} vous présente ses meilleurs vœux pour {annee}.\nMerci pour cette belle collaboration. Que cette nouvelle année fasse grandir vos projets et vos affaires."],
    'fin_annee' => ['voeux', 'Joyeuses fêtes de fin d’année', 'aucun', 'Joyeuses fêtes',
        "Toute l'équipe de {GTC} vous souhaite de joyeuses fêtes de fin d'année.\nMerci pour votre confiance. Profitez de beaux moments avec ceux que vous aimez."],
    'jeunesse'  => ['fetes', 'Fête de la Jeunesse (11 février)', 'aucun', 'Bonne fête de la Jeunesse',
        "À l'occasion de la fête de la Jeunesse, {GTC} salue tous les jeunes qui apprennent, entreprennent et construisent demain.\nBonne fête à vous et à vos enfants."],
    'femme'     => ['fetes', 'Droits des femmes (8 mars)', 'aucun', 'Journée internationale des droits des femmes',
        "En cette Journée internationale des droits des femmes, {GTC} vous rend hommage.\nMerci pour votre talent, votre force et votre confiance."],
    'travail'   => ['fetes', 'Fête du Travail (1er mai)', 'aucun', 'Bonne fête du Travail',
        "Toute l'équipe de {GTC} vous souhaite une bonne fête du Travail.\nRespect et reconnaissance à toutes celles et à tous ceux qui font avancer les choses chaque jour."],
    'nationale' => ['fetes', 'Fête nationale (20 mai)', 'aucun', 'Bonne fête nationale',
        "{GTC} vous souhaite une bonne fête de l'Unité.\nCélébrons ensemble le Cameroun, dans la paix et la fraternité."],
    'meres'     => ['fetes', 'Fête des Mères', 'aucun', 'Bonne fête des Mères',
        "Toute l'équipe de {GTC} vous souhaite une très belle fête des Mères.\nMerci pour votre amour, votre patience et votre courage de chaque jour."],
    'peres'     => ['fetes', 'Fête des Pères', 'aucun', 'Bonne fête des Pères',
        "Toute l'équipe de {GTC} vous souhaite une très belle fête des Pères.\nMerci pour vos conseils, votre présence et votre soutien de chaque jour."],
    'rentree'   => ['fetes', 'Rentrée scolaire', 'aucun', 'Bonne rentrée',
        "{GTC} souhaite une très bonne rentrée à vous et à vos enfants.\nQue cette année scolaire soit pleine de réussite."],
    'noel'      => ['religion', 'Noël', 'aucun', 'Joyeux Noël',
        "Toute l'équipe de {GTC} vous souhaite un joyeux Noël.\nQue cette fête remplisse votre maison de joie, de paix et de chaleur."],
    'paques'    => ['religion', 'Pâques', 'aucun', 'Joyeuses Pâques',
        "Toute l'équipe de {GTC} vous souhaite de joyeuses Pâques.\nQue cette fête vous apporte la paix, l'espérance et de beaux moments en famille."],
    'ramadan'   => ['religion', 'Début du Ramadan', 'aucun', 'Ramadan Moubarak',
        "Ramadan Moubarak de la part de toute l'équipe de {GTC}.\nQue ce mois béni soit pour vous et vos proches un temps de paix, de partage et de sérénité."],
    'aid'       => ['religion', 'Fin du Ramadan', 'aucun', 'Aïd Moubarak',
        "Aïd Moubarak de la part de toute l'équipe de {GTC}.\nNous vous souhaitons une très belle fête, dans la joie et le partage."],
    'tabaski'   => ['religion', 'Tabaski', 'aucun', 'Bonne fête de Tabaski',
        "Toute l'équipe de {GTC} vous souhaite une bonne fête de Tabaski.\nQue cette fête apporte la paix, la santé et l'abondance dans votre foyer."],
    'en_annee'  => ['anglais', 'Happy New Year', 'aucun', 'Happy New Year {annee}',
        "The whole team at {GTC} wishes you a happy New Year {annee}.\nMay it bring health, peace and success to you and your loved ones. Thank you for your trust."],
    'en_merci'  => ['anglais', 'Thank you and review', 'avis', 'Your opinion matters to {GTC}',
        "Thank you for trusting {GTC}.\nWe invite you to discover our website in a few clicks, then leave us a review: it only takes a minute and helps us serve you better."],
];

/** Texte saisi : caractères de contrôle et espaces en trop retirés (échappé à l'affichage). */
function cm_text(string $s, int $max, bool $multiline = false): string
{
    $s = mb_scrub(str_replace(["\r\n", "\r"], "\n", $s), 'UTF-8');
    $s = (string) preg_replace('/[\x00-\x09\x0B-\x1F\x7F]/u', ' ', $s);
    $s = $multiline ? (string) preg_replace(['/ {2,}/u', "/\n{3,}/"], [' ', "\n\n"], $s) : (string) preg_replace('/\s+/u', ' ', $s);
    return trim(mb_substr(trim($s), 0, $max));
}

/** Année des vœux : l'année suivante dès octobre. */
function cm_year(): int
{
    return (int) date('Y') + ((int) date('n') >= 10 ? 1 : 0);
}

/** Modèles prêts à l'emploi : clé => groupe, nom, lien, objet, texte, bonjour, signature. */
function cm_templates(): array
{
    $vars = ['{GTC}' => GTC_NAME, '{annee}' => (string) cm_year()];
    $out = [];
    foreach (CM_TEMPLATES as $key => [$group, $name, $link, $subject, $text]) {
        $en = $group === 'anglais';
        $out[$key] = ['groupe' => $group, 'nom' => $name, 'lien' => $link, 'objet' => strtr($subject, $vars), 'texte' => strtr($text, $vars),
                      'bonjour' => $en ? 'Hello' : 'Bonjour', 'signature' => $en ? 'The GTC team — Douala' : "L'équipe GTC — Douala"];
    }
    return $out;
}

/** Modèle proposé à l'ouverture : les vœux autour du nouvel an, sinon la demande d'avis. */
function cm_default_template(): string
{
    $d = (int) date('nd');
    return $d >= 1226 || $d <= 131 ? 'nouvel_an' : ($d >= 1215 ? 'noel' : 'avis');
}

/** Message complet d'un client. Même assemblage dans assets/js/client-messages.js (aperçu). */
function cm_compose(string $hello, string $name, string $body, string $link, string $signature): string
{
    return implode("\n\n", array_filter([$hello . ($name !== '' ? ' ' . $name : '') . ',', $body, $link, $signature], fn ($s) => $s !== ''));
}

/** Premier numéro d'un champ téléphone (« 677… / 699… »), au format international ; '' s'il est inutilisable. */
function cm_phone(string $phone): string
{
    $first = preg_split('#[/;,|]|\s(?:ou|et)\s#u', trim($phone))[0] ?? '';
    $intl = review_phone_intl($first);
    return preg_match('/^[1-9]\d{7,14}$/', $intl) ? $intl : '';
}

/** Nettoie les destinataires reçus du navigateur et retire les doublons (même téléphone, sinon même e-mail). */
function cm_recipients(array $in): array
{
    $out = [];
    foreach ($in as $r) {
        if (!is_array($r)) {
            continue;
        }
        $get   = fn (string $k) => is_scalar($r[$k] ?? null) ? cm_text((string) $r[$k], 200) : '';
        $phone = cm_phone($get('phone'));
        $email = mb_strtolower(mb_substr($get('email'), 0, 150));
        $email = filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : '';
        $key   = $phone !== '' ? $phone : $email;
        if ($key !== '' && !isset($out[$key])) {
            $out[$key] = ['name' => mb_substr($get('name'), 0, CM_NAME_MAX), 'phone' => $phone, 'email' => $email];
        }
    }
    return array_values($out);
}

/** Clés (téléphone ou e-mail) des clients qui ont déjà ce message, envoyé ou en attente, depuis CM_REPEAT_DAYS jours. */
function cm_already(string $occasion): array
{
    $since = date('Y-m-d H:i:s', strtotime('-' . CM_REPEAT_DAYS . ' days'));
    $keys = [];
    foreach (db_all('SELECT client_phone, client_email FROM client_messages WHERE occasion = ? AND created_at >= ?', [$occasion, $since]) as $r) {
        foreach ([$r['client_phone'], $r['client_email']] as $k) {
            if ((string) $k !== '') {
                $keys[(string) $k] = true;
            }
        }
    }
    return $keys;
}

/** Prépare un message par client. $m : occasion, bonjour, texte, lien, signature, objet. Renvoie le nombre créé. */
function cm_prepare(array $m, array $recipients, array $user): int
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        foreach ($recipients as $r) {
            $inviteId = null;
            $link = $m['lien'] === 'site' ? rtrim(GTC_SITE_URL, '/') : '';
            if ($m['lien'] === 'avis') {
                $inviteId = review_invite_create(mb_substr($r['name'], 0, REVIEW_NAME_MAX), $r['phone'] !== '' ? '+' . $r['phone'] : '', mb_substr($r['email'], 0, 120), $user);
                $link = review_invite_link((string) db_value('SELECT token FROM review_invites WHERE id = ?', [$inviteId]));
            }
            db_query('INSERT INTO client_messages (client_name, client_phone, client_email, occasion, subject, message, invite_id, status, created_by, created_by_name, created_at)
                      VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$r['name'], $r['phone'], $r['email'], $m['occasion'], $m['objet'], cm_compose($m['bonjour'], $r['name'], $m['texte'], $link, $m['signature']),
                 $inviteId, 'prepared', (int) $user['id'], (string) $user['name'], db_now()]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    return count($recipients);
}

/** Statut WhatsApp publié (ouvert dans WhatsApp) : noté dans l'historique. Un second clic sur le même texte ne compte pas. */
function cm_status_log(string $occasion, string $text, array $user): void
{
    $last = db_one("SELECT message, sent_at FROM client_messages WHERE created_by = ? AND channel = 'statut' ORDER BY id DESC LIMIT 1", [(int) $user['id']]);
    if ($last && $last['message'] === $text && strtotime((string) $last['sent_at']) > time() - 600) {
        return;
    }
    db_query('INSERT INTO client_messages (client_name, client_phone, client_email, occasion, subject, message, status, channel, created_by, created_by_name, created_at, sent_at)
              VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
        ['Statut WhatsApp', '', '', $occasion, '', $text, 'sent', 'statut', (int) $user['id'], (string) $user['name'], db_now(), db_now()]);
}

/** Supprime des messages ; le lien d'avis d'un message jamais envoyé ni ouvert disparaît avec lui. */
function cm_delete(array $rows): void
{
    foreach ($rows as $r) {
        if ($r['invite_id'] && $r['status'] === 'prepared' && !$r['sent_at']) {
            db_query('DELETE FROM review_invites WHERE id = ? AND opened_at IS NULL AND review_id IS NULL', [(int) $r['invite_id']]);
        }
        db_query('DELETE FROM client_messages WHERE id = ?', [(int) $r['id']]);
    }
}

/** Adresses d'envoi d'un message : canal => lien (seulement celles qui ont un destinataire). */
function cm_links(array $r): array
{
    $msg = rawurlencode((string) $r['message']);
    $out = [];
    if ((string) $r['client_phone'] !== '') {
        $out['whatsapp'] = 'https://wa.me/' . $r['client_phone'] . '?text=' . $msg;
        $out['sms'] = 'sms:+' . $r['client_phone'] . '?body=' . $msg;
    }
    if ((string) $r['client_email'] !== '') {
        $out['gmail'] = 'https://mail.google.com/mail/?view=cm&fs=1&to=' . rawurlencode($r['client_email']) . '&su=' . rawurlencode((string) $r['subject']) . '&body=' . $msg;
        $out['email'] = 'mailto:' . rawurlencode($r['client_email']) . '?subject=' . rawurlencode((string) $r['subject']) . '&body=' . $msg;
    }
    return $out;
}

/** Numéro lisible : +237 6 77 88 99 00 */
function cm_phone_label(string $intl): string
{
    if (preg_match('/^237(\d)(\d\d)(\d\d)(\d\d)(\d\d)$/', $intl, $m)) {
        return '+237 ' . implode(' ', array_slice($m, 1));
    }
    return $intl === '' ? '' : '+' . $intl;
}

/** Clients du répertoire (GTC-Vault, hors archives) : nom, téléphone, e-mail seulement. */
function cm_directory(string $q = ''): array
{
    if ($q !== '') {
        require_once __DIR__ . '/kyc_link.php';
        $rows = array_map(fn ($r) => ['name' => $r['name'], 'phone' => $r['phone'], 'email' => $r['email']], kyc_client_search($q, 20));
    } else {
        $rows = db_all('SELECT nom_complet AS name, telephone AS phone, email FROM clients WHERE archived_at IS NULL ORDER BY nom_complet');
    }
    $out = [];
    foreach ($rows as $r) {
        $phone = cm_phone((string) $r['phone']);
        if ($phone !== '' || (string) $r['email'] !== '') {
            $out[] = ['name' => (string) $r['name'], 'phone' => $phone, 'label' => cm_phone_label($phone), 'email' => (string) $r['email']];
        }
    }
    return $out;
}
