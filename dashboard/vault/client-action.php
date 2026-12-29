<?php
/**
 * GTC-Vault — Archivage, restauration et suppression d'un dossier client (POST uniquement, jeton CSRF).
 *
 *   Chaque action exige un droit du rôle, réglé par l'administration (vault/acces.php, includes/vault_access.php) :
 *   archive / restore → « archive », delete → « delete », add_document → « create », verify → « verify »,
 *   to_box → « box_edit ». Refus journalisé.
 *
 *   op=archive   dossier masqué du répertoire et de la recherche de la facturation ; conservé intact, restaurable ;
 *   op=restore   dossier archivé remis dans le répertoire (mêmes rôles) ;
 *   op=add_document  pièce ajoutée au dossier (compléter un dossier provisoire créé depuis la caisse) ;
 *   op=verify    dossier provisoire vérifié et validé : pièces complètes, jamais par la personne qui l'a créé
 *                (double contrôle), sauf un administrateur, qui peut aussi valider SANS toutes les pièces : le dossier
 *                sort de « À vérifier » mais reste signalé « incomplet » jusqu'à l'ajout des pièces ;
 *   op=to_box    dossier provisoire « sur documents » rangé dans la Boîte à documents (vault/boite.php) : ses documents
 *                passent dans un dossier à son nom, la fiche client est retirée (includes/vault_box.php) ;
 *   op=delete    suppression DÉFINITIVE du dossier, de ses pièces (fichiers) et de sa photo de profil —
 *                droit « Supprimer définitivement », et refusée si des reçus ou factures sont rattachés au dossier :
 *                la preuve d'identification d'une opération doit être conservée (obligation KYC / LBC-FT) ;
 *                on archive alors le dossier.
 * Chaque action est inscrite au journal de sécurité (audit_logs), avec l'agent, la date et l'adresse IP.
 */
declare(strict_types=1);

require_once __DIR__ . '/../../includes/vault.php';

$user = vault_guard();   // connexion du Dashboard + droit « Ouvrir le GTC-Vault »

/** Retour vers la page d'origine (liste filtrée ou fiche) — jamais vers une autre page ni un autre site. */
function action_back(string $fallback): string
{
    $back = (string) ($_POST['back'] ?? '');
    return preg_match('#^vault/client(s)?\.php(\?[a-zA-Z0-9_=&%+.,:\-]*)?$#', $back) ? $back : $fallback;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    redirect('clients.php');
}
$token = (string) ($_POST['csrf_token'] ?? '');
if (empty($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $token)) {
    flash('error', 'Le formulaire a expiré. Merci de réessayer.');
    redirect('clients.php');
}

$op   = (string) ($_POST['op'] ?? '');
$uuid = strtolower((string) ($_POST['uuid'] ?? ''));
$pdo  = vault_db();
$st   = $pdo->prepare('SELECT id, uuid, nom_complet, type_client, archived_at, avatar_path, created_by, review_status, review_source FROM clients WHERE uuid = ?');
$st->execute([$uuid]);
$client = $st->fetch();
if (!$client) {
    flash('error', 'Ce dossier n\'existe plus (déjà supprimé ?).');
    redirect('clients.php');
}
$name = $client['nom_complet'];
$back = action_back('vault/clients.php');
// Depuis la fiche d'un dossier supprimé : retour au répertoire (la fiche n'existe plus)
$toList = fn () => str_starts_with($back, 'vault/client.php') ? 'vault/clients.php' : $back;

// Droit exigé par l'action (vault/acces.php)
$need = ['archive' => 'archive', 'restore' => 'archive', 'delete' => 'delete', 'to_box' => 'box_edit', 'add_document' => 'create', 'verify' => 'verify'][$op] ?? null;
if ($need !== null && !vault_can($need, $user)) {
    vault_audit('access_denied', $client, null, 'Action « ' . $op . ' » refusée (rôle « ' . ($user['role'] ?? '?') . ' », droit requis : ' . VAULT_PERMS[$need]['label'] . ') sur le dossier de ' . $name);
    flash('error', 'Vous n\'avez pas le droit « ' . VAULT_PERMS[$need]['label'] . ' ». Demandez-le à un administrateur.');
    redirect('../' . $back);
}

switch ($op) {
    case 'archive':
        if ($client['archived_at'] === null) {
            $pdo->prepare('UPDATE clients SET archived_at = ?, archived_by = ? WHERE id = ?')->execute([date('Y-m-d H:i:s'), (int) $user['id'], (int) $client['id']]);
            vault_audit('client_archive', $client, null, $user['name'] . ' a archivé le dossier de ' . $name);
        }
        flash('success', 'Dossier de ' . $name . ' archivé. Il reste consultable dans l\'onglet « Archivés ».');
        redirect('../' . $back);

    case 'restore':
        if ($client['archived_at'] !== null) {
            $pdo->prepare('UPDATE clients SET archived_at = NULL, archived_by = NULL WHERE id = ?')->execute([(int) $client['id']]);
            vault_audit('client_restore', $client, null, $user['name'] . ' a restauré le dossier de ' . $name);
        }
        flash('success', 'Dossier de ' . $name . ' restauré dans le répertoire.');
        redirect('../' . $back);

    case 'delete':
        // Dossier lié à des reçus ou factures : suppression refusée, archivage proposé
        $linked = (int) db_value('SELECT COUNT(*) FROM invoices WHERE vault_client_id = ?', [(int) $client['id']])
                + (int) db_value('SELECT COUNT(*) FROM commercial_invoices WHERE vault_client_id = ?', [(int) $client['id']]);
        if ($linked > 0) {
            flash('error', 'Le dossier de ' . $name . ' est rattaché à ' . $linked . ' document' . ($linked > 1 ? 's' : '')
                . ' financier' . ($linked > 1 ? 's' : '') . ' (reçus, factures) : il doit être conservé comme preuve d\'identification. Archivez-le plutôt.');
            redirect('../' . $back);
        }
        $docs = $pdo->prepare('SELECT chemin_fichier FROM client_documents WHERE client_id = ?');
        $docs->execute([(int) $client['id']]);
        $files = $docs->fetchAll(PDO::FETCH_COLUMN);

        $pdo->beginTransaction();
        try {
            $pdo->prepare('DELETE FROM client_documents WHERE client_id = ?')->execute([(int) $client['id']]);
            $pdo->prepare('DELETE FROM clients WHERE id = ?')->execute([(int) $client['id']]);
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            error_log('[GTC-Vault suppression] ' . $e->getMessage());
            flash('error', 'La suppression a échoué : le dossier est intact. Réessayez.');
            redirect('../' . $back);
        }
        // Fichiers effacés après la base (un fichier orphelin vaut mieux qu'une fiche sans pièce)
        $base = realpath(KYC_STORAGE_DIR);
        $removed = 0;
        foreach ($files as $rel) {
            $path = realpath(KYC_STORAGE_DIR . '/' . $rel);
            if ($base !== false && $path !== false && str_starts_with($path, $base . DIRECTORY_SEPARATOR) && is_file($path) && @unlink($path)) {
                $removed++;
            }
        }
        avatar_delete_file($client['avatar_path']);
        vault_audit('client_delete', $client, null, $user['name'] . ' a supprimé définitivement le dossier de ' . $name
            . ' (' . count($files) . ' pièce' . (count($files) > 1 ? 's' : '') . ', ' . $removed . ' fichier' . ($removed > 1 ? 's' : '') . ' effacé' . ($removed > 1 ? 's' : '') . ')');
        flash('success', 'Dossier de ' . $name . ' supprimé définitivement, avec ses pièces.');
        redirect('../' . $toList());

    // Dossier « sur documents » qui n'était qu'une archive : rangé dans la Boîte à documents
    case 'to_box':
        require_once __DIR__ . '/../../includes/vault_box.php';
        if ($why = box_import_refusal($client)) {
            flash('error', $why);
            redirect('../' . $back);
        }
        $pdo->beginTransaction();
        try {
            $res = box_import_client($pdo, $client, (int) $user['id']);
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            error_log('[GTC-Vault rangement dans la boîte] ' . $e->getMessage());
            flash('error', 'Le rangement a échoué : le dossier est intact. Réessayez.');
            redirect('../' . $back);
        }
        avatar_delete_file($client['avatar_path']);
        vault_audit('client_to_box', $client, null, $user['name'] . ' a rangé le dossier « ' . $name . ' » dans la Boîte à documents ('
            . $res['files'] . ' document' . ($res['files'] > 1 ? 's' : '') . ', fiche client retirée du répertoire)');
        try {
            require_once __DIR__ . '/../../includes/sdrive_vault.php';
            sdrive_on_vault('client_delete', $client);   // copie chiffrée éventuelle dans S-Drive : retirée avec la fiche
        } catch (Throwable $e) {
            error_log('[GTC-Vault] S-Drive : ' . $e->getMessage());
        }
        flash('success', '« ' . $name . ' » est rangé dans la Boîte à documents (' . $res['files'] . ' document' . ($res['files'] > 1 ? 's' : '') . ').');
        redirect('boite.php?f=' . rawurlencode((string) $res['folder']['uuid']));

    // Pièce ajoutée à un dossier existant (compléter un dossier provisoire créé depuis la caisse, renouveler une CNI…)
    case 'add_document':
        $type = (string) ($_POST['type_document'] ?? '');
        $f = $_FILES['document'] ?? null;
        if (!isset(KYC_DOC_LABELS[$type])) {
            flash('error', 'Choisissez le type de la pièce.');
            redirect('../' . $back);
        }
        if (!$f || $f['error'] === UPLOAD_ERR_NO_FILE) {
            flash('error', 'Choisissez le fichier de la pièce (JPG, PNG ou PDF, 5 Mo au maximum).');
            redirect('../' . $back);
        }
        $check = kyc_check_file($f);
        if (is_string($check)) {
            flash('error', $check);
            redirect('../' . $back);
        }
        $path = null;
        try {
            $pdo->beginTransaction();
            $path = kyc_store_document($pdo, (int) $client['id'], $type, $f + ['ext' => $check[0], 'mime' => $check[1]], (int) $user['id'], date('Y-m-d H:i:s'));
            $pdo->prepare('UPDATE clients SET updated_at = ? WHERE id = ?')->execute([date('Y-m-d H:i:s'), (int) $client['id']]);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($path) {
                @unlink($path);
            }
            error_log('[GTC-Vault ajout de pièce] ' . $e->getMessage());
            flash('error', 'La pièce n\'a pas pu être enregistrée. Réessayez.');
            redirect('../' . $back);
        }
        vault_audit('document_add', $client, (int) $pdo->lastInsertId() ?: null,
            $user['name'] . ' a ajouté la pièce « ' . KYC_DOC_LABELS[$type] . ' » au dossier de ' . $name);
        flash('success', 'Pièce « ' . KYC_DOC_LABELS[$type] . ' » ajoutée au dossier de ' . $name . '.');
        redirect('../' . $back);

    // Validation d'un dossier provisoire par la conformité : pièces complètes, et jamais par l'auteur du dossier
    // (double contrôle : la personne qui a enregistré le client à la caisse ne valide pas son propre dossier).
    // Un administrateur peut valider en attendant les pièces : elles restent signalées manquantes partout (kyc_missing)
    case 'verify':
        if ($client['review_status'] !== 'pending') {
            flash('success', 'Ce dossier est déjà validé.');
            redirect('../' . $back);
        }
        require_once __DIR__ . '/../../includes/kyc_link.php';
        $types = array_column($pdo->query('SELECT type_document FROM client_documents WHERE client_id = ' . (int) $client['id'])->fetchAll(), 'type_document');
        $missing = kyc_missing((string) $client['type_client'], $types);
        if ($missing && ($user['role'] ?? '') !== 'admin') {
            flash('error', 'Dossier incomplet : ajoutez d\'abord ' . implode(', ', $missing) . ', puis validez. Seul un administrateur peut valider en attendant les pièces.');
            redirect('../' . $back);
        }
        if ((int) $client['created_by'] === (int) $user['id'] && ($user['role'] ?? '') !== 'admin') {
            vault_audit('access_denied', $client, null, 'Validation refusée : ' . $user['name'] . ' est l\'auteur du dossier provisoire de ' . $name);
            flash('error', 'Vous avez créé ce dossier : sa validation doit être faite par une autre personne (conformité ou administration).');
            redirect('../' . $back);
        }
        $pdo->prepare("UPDATE clients SET review_status = 'verified', reviewed_by = ?, reviewed_at = ?, updated_at = ? WHERE id = ?")
            ->execute([(int) $user['id'], date('Y-m-d H:i:s'), date('Y-m-d H:i:s'), (int) $client['id']]);
        vault_audit('client_verify', $client, null, $user['name'] . ($missing ? ' a validé sans toutes les pièces le dossier KYC de ' : ' a vérifié et validé le dossier KYC de ') . $name
            . ' (dossier provisoire, ' . count($types) . ' pièce' . (count($types) > 1 ? 's' : '') . ($missing ? ' ; à compléter : ' . implode(', ', $missing) : '') . ')');
        flash('success', $missing
            ? 'Dossier de ' . $name . ' validé : le client est utilisable. Pièces à ajouter plus tard : ' . implode(', ', $missing) . '.'
            : 'Dossier de ' . $name . ' vérifié et validé.');
        redirect('../' . $back);

    default:
        redirect('clients.php');
}
