<?php
/**
 * GTC-Vault — droits d'accès par rôle, réglés par l'administration (dashboard/vault/acces.php).
 *
 *   vault_can('box_download')             le compte connecté a-t-il ce droit ?
 *   vault_can('delete', $user)            même question pour un compte donné
 *   vault_access_matrix()                 droits de chaque rôle (réglages enregistrés, sinon valeurs par défaut)
 *
 * Règles :
 *   - l'administrateur a TOUS les droits, toujours (impossible de s'enfermer dehors) ;
 *   - un droit n'a de sens qu'avec le droit dont il dépend (VAULT_PERMS[…]['needs']) : sans « Consulter », aucun
 *     autre droit du coffre-fort ; sans « Boîte : consulter », ni dépôt ni téléchargement dans la Boîte ;
 *     le serveur applique ces dépendances, quel que soit le réglage enregistré ;
 *   - « cashdesk » (client enregistré depuis la caisse) est indépendant : il ne donne accès à aucune pièce ;
 *   - un réglage s'applique dès la requête suivante (contrôle à chaque page, pas de reconnexion nécessaire).
 * Stockage : paramètre « vault_access » (JSON {rôle: [droits]}) de company_settings.
 * Valeurs par défaut = fonctionnement d'origine du coffre-fort (rien ne change tant qu'on n'enregistre rien).
 */

require_once __DIR__ . '/settings.php';

/** Catalogue des droits : groupe, libellé, explication, dépendance, sensibilité. Ordre d'affichage. */
const VAULT_PERMS = [
    'access'       => ['group' => 'kyc',  'label' => 'Ouvrir le GTC-Vault',             'hint' => 'Voir le répertoire KYC, les fiches clients et les pièces d\'identité (aperçus filigranés).', 'needs' => null],
    'create'       => ['group' => 'kyc',  'label' => 'Créer et compléter des dossiers', 'hint' => 'Nouveau client, dossier sur documents, ajout de pièces, photo du client, scan avec un mobile.', 'needs' => 'access'],
    'verify'       => ['group' => 'kyc',  'label' => 'Valider les dossiers provisoires', 'hint' => 'Contrôle de conformité : pièces complètes, et jamais sur un dossier qu\'on a soi-même créé (sauf administrateur).', 'needs' => 'access'],
    'print'        => ['group' => 'kyc',  'label' => 'Imprimer le dossier complet',      'hint' => 'Dossier imprimé avec les pièces filigranées. Chaque impression est enregistrée.', 'needs' => 'access'],
    'archive'      => ['group' => 'kyc',  'label' => 'Archiver et restaurer',            'hint' => 'Retirer un dossier du répertoire sans rien effacer, puis le remettre en service.', 'needs' => 'access'],
    'delete'       => ['group' => 'kyc',  'label' => 'Supprimer définitivement',         'hint' => 'Efface un dossier et ses pièces, et n\'importe quel document de la Boîte. Irréversible.', 'needs' => 'access', 'danger' => true],
    'box'          => ['group' => 'box',  'label' => 'Consulter la Boîte à documents',   'hint' => 'Parcourir et prévisualiser les anciens reçus, factures et documents rangés.', 'needs' => 'access'],
    'box_edit'     => ['group' => 'box',  'label' => 'Déposer et classer',               'hint' => 'Ajouter des fichiers, créer des dossiers, renommer, déplacer. Supprimer ses propres dépôts pendant 24 h.', 'needs' => 'box'],
    'box_download' => ['group' => 'box',  'label' => 'Télécharger les originaux',        'hint' => 'Récupérer le fichier d\'origine, sans filigrane. Chaque téléchargement est enregistré.', 'needs' => 'box', 'danger' => true],
    'box_compress' => ['group' => 'box',  'label' => 'Compresser les documents rangés',  'hint' => 'Alléger les fichiers déjà dans la Boîte : la version compressée remplace l\'original (irréversible). Chaque compression est enregistrée.', 'needs' => 'box_edit', 'danger' => true],
    'cashdesk'     => ['group' => 'cash', 'label' => 'Enregistrer un client depuis la caisse', 'hint' => 'Créer le dossier d\'un client pendant la saisie d\'un reçu ou d\'une facture, sans accès aux autres dossiers.', 'needs' => null],
];

/** Groupes de droits (titre, description). */
const VAULT_PERM_GROUPS = [
    'kyc'  => ['Dossiers clients (KYC)', 'Répertoire, fiches clients et pièces d\'identité.'],
    'box'  => ['Boîte à documents',      'Anciens reçus, factures et documents rangés sans dossier client.'],
    'cash' => ['Caisse',                 'Lien entre les reçus / factures et le coffre-fort.'],
];

/**
 * Droits par défaut (fonctionnement d'origine). « conformite » n'existe pas encore dans USER_ROLES : ses droits
 * s'appliqueront dès la création de ce rôle.
 */
const VAULT_ACCESS_DEFAULTS = [
    'agent'      => ['access', 'create', 'verify', 'print', 'archive', 'box', 'box_edit'],
    'conformite' => ['access', 'create', 'verify', 'print', 'archive', 'box', 'box_edit', 'box_download'],
    'caissier'   => ['cashdesk'],
    'secretaire' => [],
];

/** Rôles réglables (tous sauf l'administrateur) : libellé => clé. */
function vault_access_roles(): array
{
    return array_diff_key(USER_ROLES, ['admin' => true]);
}

/** Applique les dépendances et retire les droits inconnus. */
function vault_access_normalize(array $perms): array
{
    $perms = array_values(array_intersect(array_keys(VAULT_PERMS), $perms));   // ordre du catalogue
    do {
        $before = count($perms);
        $perms = array_values(array_filter($perms, fn ($p) => VAULT_PERMS[$p]['needs'] === null || in_array(VAULT_PERMS[$p]['needs'], $perms, true)));
    } while (count($perms) !== $before);
    return $perms;
}

/** Droits de chaque rôle : réglage enregistré (vault/acces.php), sinon valeurs par défaut. */
function vault_access_matrix(): array
{
    static $matrix = null;
    if ($matrix !== null) {
        return $matrix;
    }
    $saved = json_decode(setting('vault_access'), true);
    $matrix = [];
    foreach (array_keys(VAULT_ACCESS_DEFAULTS + USER_ROLES) as $role) {
        if ($role === 'admin') {
            continue;
        }
        $list = is_array($saved) && isset($saved[$role]) && is_array($saved[$role]) ? $saved[$role] : (VAULT_ACCESS_DEFAULTS[$role] ?? []);
        $matrix[$role] = vault_access_normalize(array_map('strval', $list));
    }
    return $matrix;
}

/** Les droits ont-ils été modifiés par rapport aux valeurs par défaut ? */
function vault_access_customized(): bool
{
    return setting('vault_access') !== '';
}

/** Droits d'un rôle (administrateur : tous). */
function vault_role_perms(string $role): array
{
    return $role === 'admin' ? array_keys(VAULT_PERMS) : (vault_access_matrix()[$role] ?? []);
}

/** Le compte ($user, par défaut le compte connecté) a-t-il ce droit du GTC-Vault ? */
function vault_can(string $perm, ?array $user = null): bool
{
    $user ??= function_exists('current_user') ? current_user() : null;
    $role = (string) ($user['role'] ?? '');
    return $role !== '' && in_array($perm, vault_role_perms($role), true);
}

/** Rôles qui ont ce droit (administrateur compris) : pour les anciennes listes de rôles. */
function vault_roles_with(string $perm): array
{
    return array_values(array_merge(['admin'], array_keys(array_filter(vault_access_matrix(), fn ($p) => in_array($perm, $p, true)))));
}

/**
 * Enregistre les droits ($matrix : {rôle: [droits]}) et renvoie les changements lisibles
 * (« Agent : + Télécharger les originaux, − Supprimer définitivement ») pour le journal.
 */
function vault_access_save(array $matrix): array
{
    $old = vault_access_matrix();
    $new = [];
    $changes = [];
    foreach (array_keys($old) as $role) {
        $new[$role] = vault_access_normalize(array_map('strval', (array) ($matrix[$role] ?? [])));
        $added   = array_diff($new[$role], $old[$role]);
        $removed = array_diff($old[$role], $new[$role]);
        if ($added || $removed) {
            $label = USER_ROLES[$role] ?? ucfirst($role);
            $changes[$label] = implode(', ', array_merge(
                array_map(fn ($p) => '+ ' . VAULT_PERMS[$p]['label'], $added),
                array_map(fn ($p) => '− ' . VAULT_PERMS[$p]['label'], $removed)
            ));
        }
    }
    settings_save(['vault_access' => json_encode($new, JSON_UNESCAPED_UNICODE)]);
    return $changes;
}

/** Revient aux droits d'origine ; renvoie les changements (même format que vault_access_save). */
function vault_access_reset(): array
{
    $defaults = [];
    foreach (array_keys(vault_access_matrix()) as $role) {
        $defaults[$role] = VAULT_ACCESS_DEFAULTS[$role] ?? [];
    }
    $changes = vault_access_save($defaults);
    settings_save(['vault_access' => '']);
    return $changes;
}
