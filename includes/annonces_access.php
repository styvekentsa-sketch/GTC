<?php
/**
 * Annonces & Vœux Clients — droits d'accès par employé, réglés par l'administrateur (dashboard/annonces-acces.php).
 *
 *   annonces_can('messages')        le compte connecté a-t-il ce droit ?
 *   annonces_perms($user)           tous les droits d'un compte
 *   annonces_access_save($map)      enregistre {id du compte: [droits]} et renvoie les changements lisibles
 *
 * Règles :
 *   - l'administrateur a toujours tous les droits ; lui seul règle les accès et approuve une annonce ;
 *   - un compte jamais réglé garde le fonctionnement d'origine de son rôle (ANNONCES_ACCESS_DEFAULTS) ;
 *   - « Répertoire des clients » n'a de sens qu'avec « Statuts et messages » ;
 *   - un réglage s'applique dès la page suivante, sans reconnexion.
 * Stockage : paramètre « annonces_access » (JSON {id: [droits]}) de company_settings.
 */
require_once __DIR__ . '/settings.php';

const ANNONCES_PERMS = [
    'flyers'     => ['label' => 'Flyers',                 'hint' => 'Préparer et partager les flyers. L\'approbation reste à l\'administrateur.', 'needs' => null],
    'messages'   => ['label' => 'Statuts et messages',    'hint' => 'Publier des statuts WhatsApp et envoyer des messages personnels aux clients. Chacun ne voit que les siens.', 'needs' => null],
    'repertoire' => ['label' => 'Répertoire des clients', 'hint' => 'Rechercher les noms, téléphones et e-mails des clients enregistrés, et voir les messages de toute l\'équipe.', 'needs' => 'messages'],
];

/** Droits d'origine : la secrétaire avait déjà accès à la section. */
const ANNONCES_ACCESS_DEFAULTS = ['secretaire' => ['flyers', 'messages']];

/** Retire les droits inconnus et ceux dont la dépendance manque (ordre du catalogue). */
function annonces_access_normalize(array $perms): array
{
    return array_values(array_filter(array_keys(ANNONCES_PERMS), fn ($p) => in_array($p, $perms, true)
        && (ANNONCES_PERMS[$p]['needs'] === null || in_array(ANNONCES_PERMS[$p]['needs'], $perms, true))));
}

/** Réglages enregistrés : {id du compte: [droits]}. */
function annonces_access_map(): array
{
    $saved = json_decode(setting('annonces_access'), true);
    return is_array($saved) ? array_filter($saved, 'is_array') : [];
}

function annonces_perms(?array $user): array
{
    if (!$user) {
        return [];
    }
    $role = (string) ($user['role'] ?? '');
    if ($role === 'admin') {
        return array_keys(ANNONCES_PERMS);
    }
    return annonces_access_normalize(annonces_access_map()[(string) (int) $user['id']] ?? ANNONCES_ACCESS_DEFAULTS[$role] ?? []);
}

function annonces_can(string $perm, ?array $user = null): bool
{
    return in_array($perm, annonces_perms($user ?? current_user()), true);
}

/** Bloque la page si le compte connecté n'a pas ce droit. */
function annonces_require(string $perm): void
{
    if (!annonces_can($perm)) {
        flash('error', 'Vous n\'avez pas accès à cette page. Demandez l\'accès à un administrateur.');
        redirect(role_home());
    }
}

/**
 * Enregistre les droits des comptes de $users ($map : {id: [droits]}). Les autres comptes gardent leur réglage.
 * Seuls les comptes réellement modifiés sont inscrits. Renvoie [nom => « + Flyers, − Messages aux clients »].
 */
function annonces_access_save(array $users, array $map): array
{
    $saved = annonces_access_map();
    $changes = [];
    foreach ($users as $u) {
        if ($u['role'] === 'admin') {
            continue;
        }
        $old = annonces_perms($u);
        $new = annonces_access_normalize((array) ($map[(int) $u['id']] ?? []));
        if ($old === $new) {
            continue;
        }
        $saved[(string) (int) $u['id']] = $new;
        $changes[(string) $u['name']] = implode(', ', array_merge(
            array_map(fn ($p) => '+ ' . ANNONCES_PERMS[$p]['label'], array_values(array_diff($new, $old))),
            array_map(fn ($p) => '− ' . ANNONCES_PERMS[$p]['label'], array_values(array_diff($old, $new)))
        ));
    }
    if ($changes) {
        settings_save(['annonces_access' => json_encode((object) $saved)]);
    }
    return $changes;
}

/** Onglets communs de la section (seulement ceux que le compte peut ouvrir). */
function annonces_tabs(string $active): string
{
    $tabs = array_filter([
        'flyers'   => annonces_can('flyers') ? ['annonces.php', 'image', 'Flyers'] : null,
        'messages' => annonces_can('messages') ? ['client-messages.php', 'send', 'Statuts et messages'] : null,
        'acces'    => is_admin() ? ['annonces-acces.php', 'lock', 'Accès des employés'] : null,
    ]);
    if (count($tabs) < 2) {
        return '';
    }
    $html = '<nav class="chips an-tabs" aria-label="Annonces et vœux">';
    foreach ($tabs as $key => [$href, $ic, $label]) {
        $html .= '<a href="' . e($href) . '" class="chip' . ($key === $active ? ' is-active" aria-current="page' : '') . '">' . icon($ic) . ' ' . e($label) . '</a>';
    }
    return $html . '</nav>';
}
