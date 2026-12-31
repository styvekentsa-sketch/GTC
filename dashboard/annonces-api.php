<?php
/**
 * API de la section « Annonces & Vœux Clients » (assets/js/annonces.js). Règles : includes/annonces.php.
 *
 *   GET  ?version=12                         contenu d'une version enregistrée
 *   POST op=save    data, version            enregistre les textes et le visuel (409 si quelqu'un a enregistré entre-temps)
 *   POST op=plan    plan                     date prévue et contrôles avant publication
 *   POST op=status  to, version              soumettre, approuver (administrateur), publier, remettre en brouillon
 *   POST op=log     action, details          copie, export ou partage noté dans le journal
 *   POST op=upload  image                    remplace le visuel (JPG / PNG)
 * Réponse : { state: {…} } (état à jour) ou { error: "…" }.
 */
require_once __DIR__ . '/../includes/dashboard.php';
require_once __DIR__ . '/../includes/annonces.php';

auth_session_start();
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex, nofollow');

$reply = function (int $code, array $data): never {
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
};

$user = current_user();
if (!$user) {
    $reply(401, ['error' => 'Session expirée : reconnectez-vous. Vos textes restent gardés sur cet appareil.']);
}
if (!in_array($user['role'], MESSAGE_ROLES, true)) {
    $reply(403, ['error' => 'Accès refusé.']);
}

$row = annonce_load();
$id  = (int) $row['id'];

if (!is_post()) {
    $snap = db_value('SELECT snapshot FROM annonces_journal WHERE id = ? AND annonce_id = ?', [(int) query('version'), $id]);
    if (!$snap) {
        $reply(404, ['error' => 'Version introuvable.']);
    }
    $data = annonce_clean((array) json_decode((string) $snap, true));
    $reply(200, ['data' => $data, 'image' => annonce_image_url($data['visuel']['fichier'])]);
}

if (empty($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], (string) ($_POST['csrf_token'] ?? ''))) {
    $reply(419, ['error' => 'La page a expiré : rechargez-la. Vos textes restent gardés sur cet appareil.']);
}

$conflict = fn () => $reply(409, ['error' => 'Cette annonce a été modifiée par une autre personne. Rechargez la page pour voir sa version.']);

switch (post('op')) {
    case 'save':
        $in = json_decode((string) ($_POST['data'] ?? ''), true);
        if (!is_array($in)) {
            $reply(400, ['error' => 'Contenu illisible.']);
        }
        $data = annonce_clean($in);
        if ((int) post('version') !== (int) $row['version']) {
            $conflict();
        }
        if ($data === $row['data']) {
            $reply(200, ['state' => annonce_public($row)]);
        }
        $changed = annonce_substance($data) !== annonce_substance($row['data']);
        $status  = $changed ? 'draft' : $row['status'];
        $plan    = $row['plan'];
        if ($changed) {   // texte ou visuel modifié : les relectures sont à refaire
            $plan['checks']['textes'] = $plan['checks']['visuel'] = $plan['checks']['coordonnees'] = false;
        }
        $st = db_query('UPDATE annonces SET data = ?, plan = ?, status = ?, version = version + 1, updated_at = ?, updated_by = ?, updated_by_name = ? WHERE id = ? AND version = ?',
            [annonce_json($data), annonce_json($plan), $status, db_now(), (int) $user['id'], (string) $user['name'], $id, (int) $row['version']]);
        if ($st->rowCount() !== 1) {
            $conflict();
        }
        if ($changed) {
            $parts = [];
            foreach (['institutionnelle' => 'texte institutionnel', 'courte' => 'texte court', 'chaleureuse' => 'texte chaleureux'] as $k => $label) {
                if ($data['textes'][$k] !== $row['data']['textes'][$k]) {
                    $parts[] = $label;
                }
            }
            if ($data['vars'] !== $row['data']['vars']) {
                $parts[] = 'variables';
            }
            if ($data['visuel'] !== $row['data']['visuel']) {
                $parts[] = 'visuel';
            }
            annonce_journal_add($id, $user, 'save', 'Modifié : ' . implode(', ', $parts)
                . ($row['status'] !== 'draft' ? ' (retour en brouillon, à valider de nouveau)' : ''), $data);
        }
        $reply(200, ['state' => annonce_public()]);

    case 'plan':
        $in = json_decode((string) ($_POST['plan'] ?? ''), true);
        $plan = annonce_clean_plan(is_array($in) ? $in : []);
        if ($plan !== $row['plan']) {
            db_query('UPDATE annonces SET plan = ? WHERE id = ?', [annonce_json($plan), $id]);
            if ($plan['date'] !== $row['plan']['date']) {
                annonce_journal_add($id, $user, 'plan', $plan['date'] !== ''
                    ? 'Publication prévue le ' . fdate($plan['date'], true) . ' (heure de Douala)' : 'Date de publication retirée');
            }
        }
        $reply(200, ['state' => annonce_public()]);

    case 'status':
        $to = post('to');
        $from = (string) $row['status'];
        if (!isset(ANNONCE_TRANSITIONS[$from][$to])) {
            $reply(409, ['error' => 'Ce changement de statut n\'est plus possible. Rechargez la page.']);
        }
        if (ANNONCE_TRANSITIONS[$from][$to] && !is_admin()) {
            $reply(403, ['error' => $to === 'approved' ? 'Seule la Direction (administrateur) peut approuver.' : 'Seul un administrateur peut faire ce changement.']);
        }
        if ((int) post('version') !== (int) $row['version']) {
            $conflict();   // la Direction n'approuve que ce qu'elle a sous les yeux
        }
        if ($to === 'published' && ($row['plan']['date'] === '' || in_array(false, $row['plan']['checks'], true))) {
            $reply(422, ['error' => 'Terminez la liste de contrôle avant de marquer l\'annonce comme publiée.']);
        }
        $st = db_query('UPDATE annonces SET status = ?, version = version + 1, updated_at = ?, updated_by = ?, updated_by_name = ? WHERE id = ? AND version = ?',
            [$to, db_now(), (int) $user['id'], (string) $user['name'], $id, (int) $row['version']]);
        if ($st->rowCount() !== 1) {
            $conflict();
        }
        annonce_journal_add($id, $user, $to, ANNONCE_STATUSES[$from]['label'] . ' → ' . ANNONCE_STATUSES[$to]['label'], $to === 'approved' ? $row['data'] : null);
        activity_log('status', 'annonce', $id, (string) $row['titre'], ['statut' => ANNONCE_STATUSES[$from]['label'] . ' → ' . ANNONCE_STATUSES[$to]['label']]);
        $reply(200, ['state' => annonce_public()]);

    case 'log':
        $action = post('action');
        if (!isset(ANNONCE_LOGGABLE[$action])) {
            $reply(400, ['error' => 'Action inconnue.']);
        }
        annonce_journal_add($id, $user, $action, trim(str_replace("\n", ' ', annonce_text(post('details'), 160))));
        $reply(200, ['state' => annonce_public($row)]);

    case 'upload':
        [$name, $error] = annonce_store_image($_FILES['image'] ?? []);
        if ($error !== null) {
            $reply(422, ['error' => $error]);
        }
        $reply(200, ['file' => $name, 'image' => annonce_image_url($name)]);

    default:
        $reply(400, ['error' => 'Action inconnue.']);
}
