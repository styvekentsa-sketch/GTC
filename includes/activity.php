<?php
/**
 * Journal d'activité — traçabilité des actions sensibles du Dashboard (table activity_log, includes/db.php).
 *
 *   activity_log('create', 'invoice', $id, 'GTC-20261026-0001', ['montant' => …])   enregistre une action
 *   dashboard/activity.php                                                           consultation (administrateurs)
 *
 * Complète impersonation_log (prises de contrôle) : pendant une prise de contrôle, l'action est attribuée au compte
 * utilisé ET l'administrateur réel est noté (acting_admin).
 * Un échec d'écriture du journal n'interrompt jamais l'action de l'utilisateur (simple entrée dans le journal PHP).
 */

/** Nature de l'action => [libellé, ton du badge]. */
const ACTIVITY_ACTIONS = [
    'create'       => ['label' => 'Création',          'tone' => 'success'],
    'update'       => ['label' => 'Modification',      'tone' => 'info'],
    'status'       => ['label' => 'Changement de statut', 'tone' => 'info'],
    'delete'       => ['label' => 'Suppression',       'tone' => 'danger'],
    'login'        => ['label' => 'Connexion',         'tone' => 'muted'],
    'login_failed' => ['label' => 'Échec de connexion', 'tone' => 'warning'],
    'logout'       => ['label' => 'Déconnexion',       'tone' => 'muted'],
    'export'       => ['label' => 'Export de données', 'tone' => 'warning'],
    'backup'       => ['label' => 'Sauvegarde BDD',    'tone' => 'warning'],
    'security'     => ['label' => 'Sécurité',          'tone' => 'warning'],
    'closing'      => ['label' => 'Clôture de caisse', 'tone' => 'success'],
];

/** Élément concerné => libellé. */
const ACTIVITY_ENTITIES = [
    'invoice'    => 'Reçu de caisse',
    'commercial' => 'Facture / devis',
    'courrier'   => 'Courrier',
    'shipment'   => 'Dossier de suivi',
    'message'    => 'Message du site',
    'review'     => 'Avis client',
    'review_invite' => 'Invitation à donner un avis',
    'annonce'    => 'Annonce aux clients',
    'client_message'  => 'Messages aux clients',
    'annonces_access' => 'Accès Annonces & Vœux',
    'kyc_client' => 'Dossier KYC (GTC-Vault)',
    'user'       => 'Compte utilisateur',
    'team'       => 'Membre de l\'équipe',
    'partner'    => 'Partenaire',
    'printer'    => 'Imprimante',
    'print_job'  => 'Travail d\'impression',
    'rates'      => 'Taux de change',
    'settings'   => 'Paramètres',
    'session'    => 'Session',
    'database'   => 'Base de données',
    'cash'       => 'Caisse',
    'sdrive'     => 'Connexion S-Drive',
    'vault_access' => 'Droits GTC-Vault',
];

const ACTIVITY_KEEP_DAYS = 730;   // historique conservé : 2 ans (purge automatique, voir activity_log())

/*
 * Bruit écarté du journal : il ne garde que ce qui engage l'entreprise (argent, documents, comptes, droits,
 * paramètres, données sorties, sécurité). Ne sont plus enregistrés :
 *   - connexions réussies et déconnexions : la dernière connexion reste dans Utilisateurs (users.last_login_at)
 *     et chaque connexion déclenche déjà l'alerte par e-mail ; les ÉCHECS de connexion restent journalisés ;
 *   - sauvegardes automatiques réussies vers S-Drive : leur historique est dans Sauvegardes ; un échec reste journalisé ;
 *   - photo de profil changée ou retirée par son titulaire ;
 *   - e-mail d'essai des alertes de connexion.
 * Les anciennes entrées de ce type sont masquées à l'affichage (ACTIVITY_NOISE_SQL), sans être effacées.
 */
const ACTIVITY_QUIET_ACTIONS = ['login', 'logout'];
const ACTIVITY_NOISE_SQL = "action NOT IN ('login', 'logout')
    AND NOT (action = 'backup' AND details LIKE '%\"déclenchement\":\"automatique\"%')
    AND NOT (entity = 'user' AND action = 'update' AND (details LIKE '%\"Photo de profil modifiée\"%' OR details LIKE '%\"Photo de profil retirée\"%'))
    AND NOT (entity = 'settings' AND label = 'Alertes de connexion' AND details LIKE '{\"test\":%')";

/** Vrai si l'action relève du bruit (voir ci-dessus) : elle n'est alors ni journalisée, ni envoyée par e-mail. */
function activity_is_noise(string $action, string $entity, string $label, array $details): bool
{
    return in_array($action, ACTIVITY_QUIET_ACTIONS, true)
        || ($action === 'backup' && ($details['déclenchement'] ?? '') === 'automatique')
        || ($entity === 'user' && $action === 'update' && in_array($details['action'] ?? '', ['Photo de profil modifiée', 'Photo de profil retirée'], true))
        || ($entity === 'settings' && $label === 'Alertes de connexion' && isset($details['test']));
}

/**
 * Enregistre une action. $details : informations utiles (montants, ancien → nouveau statut…), stockées en JSON.
 * $user : auteur explicite (connexion, échec de connexion) ; par défaut le compte connecté.
 */
function activity_log(string $action, string $entity, ?int $entityId = null, string $label = '', array $details = [], ?array $user = null): void
{
    if (activity_is_noise($action, $entity, $label, $details)) {
        return;
    }
    try {
        $user ??= function_exists('current_user') ? current_user() : null;
        $admin = function_exists('impersonation_admin') ? impersonation_admin() : null;
        db_query(
            'INSERT INTO activity_log (created_at, user_id, user_name, user_role, acting_admin, action, entity, entity_id, label, details, ip)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [db_now(), $user['id'] ?? null, isset($user['name']) ? mb_substr((string) $user['name'], 0, 100) : null, $user['role'] ?? null,
             $admin ? mb_substr((string) $admin['name'], 0, 100) : null,
             $action, $entity, $entityId, mb_substr($label, 0, 255),
             $details ? json_encode($details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
             function_exists('client_ip') ? client_ip() : null]
        );
        // Purge occasionnelle (1 écriture sur 200) des entrées de plus de ACTIVITY_KEEP_DAYS jours
        if (random_int(1, 200) === 1) {
            db_query('DELETE FROM activity_log WHERE created_at < ?',
                [(new DateTimeImmutable('now', new DateTimeZone('Africa/Douala')))->modify('-' . ACTIVITY_KEEP_DAYS . ' days')->format('Y-m-d H:i:s')]);
        }
    } catch (Throwable $e) {
        error_log('[GTC] Journal d\'activité : ' . $e->getMessage());
    }
    // Connexion temps réel avec S-Drive (includes/sdrive.php) : mise en file, envoi après la réponse
    try {
        require_once __DIR__ . '/sdrive.php';
        sdrive_on_activity($action, $entity, $entityId, $label, $details, $user);
    } catch (Throwable $e) {
        error_log('[GTC S-Drive] ' . $e->getMessage());
    }
    // Rapport d'activité par e-mail au propriétaire (includes/activity_mail.php) : n'interrompt jamais l'action
    try {
        require_once __DIR__ . '/activity_mail.php';
        activity_mail_queue([
            'src'     => 'dashboard',
            'code'    => $action,
            'action'  => ACTIVITY_ACTIONS[$action]['label'] ?? ucfirst($action),
            'tone'    => ACTIVITY_ACTIONS[$action]['tone'] ?? 'info',
            'entity'  => ACTIVITY_ENTITIES[$entity] ?? $entity,
            'label'   => $label,
            'details' => $details ? activity_details_text(json_encode($details, JSON_UNESCAPED_UNICODE)) : '',
            'user'    => (string) ($user['name'] ?? ''),
            'role'    => isset($user['role']) && function_exists('role_label') ? role_label($user['role']) : '',
            'admin'   => $admin ? (string) $admin['name'] : '',
            'link'    => '',
        ]);
    } catch (Throwable $e) {
        error_log('[GTC] Rapport d\'activité par e-mail : ' . $e->getMessage());
    }
}

/** Détails lisibles d'une entrée (« Statut : Brouillon → Envoyé · Montant : 5 000 EUR »). */
function activity_details_text(?string $json): string
{
    $data = $json ? json_decode($json, true) : null;
    if (!is_array($data)) {
        return '';
    }
    $parts = [];
    foreach ($data as $key => $value) {
        if (is_array($value)) {
            $value = implode(', ', array_map('strval', $value));
        }
        $parts[] = ucfirst(str_replace('_', ' ', (string) $key)) . ' : ' . $value;
    }
    return implode(' · ', $parts);
}
