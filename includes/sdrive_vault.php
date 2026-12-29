<?php
/**
 * GTC-Vault → S-Drive : chaque dossier KYC est déposé dans une archive ZIP CHIFFRÉE (AES-256).
 *
 *   S-Drive (ses comptes, ses sauvegardes, son hébergement) ne voit que des archives illisibles sans le mot de passe.
 *   Mot de passe : 125 bits aléatoires, propre à ce site, stocké chiffré (cloud_encrypt()) ; affiché à un administrateur
 *   qui ressaisit son mot de passe (dashboard/sdrive.php). Ouverture : 7-Zip, WinRAR, Keka…
 *   Contenu : fiche d'identité (PDF) et pièces d'origine. Noms internes neutres (les noms d'un ZIP restent lisibles).
 *
 * Déclenchement : vault_audit() (création, pièce, photo, validation, archivage, restauration → envoi ; suppression →
 * retrait de S-Drive). Désactivé par défaut. Les consultations et impressions ne sont pas transmises.
 * Le retrait exige la permission « files:delete » : l'option ne s'active pas sans elle.
 */
require_once __DIR__ . '/sdrive.php';

const SDRIVE_VAULT_FOLDER  = 'GTC-Vault (KYC)';
const SDRIVE_VAULT_ACTIONS = ['client_create', 'document_add', 'avatar_set', 'avatar_delete', 'client_verify', 'client_archive', 'client_restore'];

function sdrive_vault_enabled(): bool
{
    return sdrive_setting('sdrive_vault', '0') === '1' && sdrive_secret('sdrive_vault_secret') !== '';
}

/** Motif empêchant l'activation, ou null. */
function sdrive_vault_blocker(): ?string
{
    if (!sdrive_active()) {
        return 'S-Drive n\'est pas connecté ou les envois sont suspendus.';
    }
    if (!class_exists('ZipArchive') || !ZipArchive::isEncryptionMethodSupported(ZipArchive::EM_AES_256)) {
        return 'Ce serveur ne sait pas créer d\'archive chiffrée (extension PHP « zip » avec AES-256).';
    }
    if (!in_array('files:delete', (array) (sdrive_state()['scopes'] ?? []), true)) {
        return 'La connexion n\'a pas le droit de supprimer ses fichiers : un dossier effacé dans GTC-Vault resterait dans S-Drive. '
            . 'Dans S-Drive → Tableau de bord → Intégrations, menu ⋯ de « ' . (sdrive_state()['name'] ?? 'Dashboard GTC') . ' » → Permissions, cochez « Supprimer ses fichiers ».';
    }
    return null;
}

/** Mot de passe des archives : 5 groupes de 5 caractères sans ambiguïté (125 bits). */
function sdrive_vault_new_password(): string
{
    $alphabet = 'abcdefghijkmnpqrstuvwxyz23456789';   // 32 caractères : ni l ni o, ni 0 ni 1
    $out = '';
    for ($i = 0; $i < 25; $i++) {
        $out .= ($i > 0 && $i % 5 === 0 ? '-' : '') . $alphabet[random_int(0, 31)];
    }
    return $out;
}

/** Active la transmission (mot de passe créé la première fois) et met tous les dossiers en file. @throws RuntimeException */
function sdrive_vault_enable(): int
{
    require_once __DIR__ . '/cloud_backup.php';
    // Permissions relues à l'instant (elles viennent peut-être d'être accordées)
    sdrive_state_save(['usage_at' => 0]);
    sdrive_refresh_usage();
    if ($why = sdrive_vault_blocker()) {
        throw new RuntimeException($why);
    }
    if (sdrive_secret('sdrive_vault_secret') === '') {
        settings_save(['sdrive_vault_secret' => cloud_encrypt(sdrive_vault_new_password())]);
    }
    settings_save(['sdrive_vault' => '1']);
    return sdrive_vault_queue_all(false);
}

/** Change le mot de passe et renvoie tous les dossiers avec le nouveau. */
function sdrive_vault_renew(): int
{
    require_once __DIR__ . '/cloud_backup.php';
    settings_save(['sdrive_vault_secret' => cloud_encrypt(sdrive_vault_new_password())]);
    return sdrive_vault_queue_all(true);
}

/** Met en file les dossiers absents de S-Drive ($all : tous). */
function sdrive_vault_queue_all(bool $all): int
{
    $n = 0;
    foreach (db_all("SELECT c.id FROM clients c LEFT JOIN sdrive_documents d ON d.entity = 'kyc_client' AND d.entity_id = c.id AND d.status = 'synced'"
        . ($all ? '' : ' WHERE d.id IS NULL') . ' ORDER BY c.id') as $r) {
        $n += (int) sdrive_queue_document('kyc_client', (int) $r['id']);
    }
    return $n;
}

/** Demande le retrait de S-Drive de tous les dossiers déposés. */
function sdrive_vault_remove_all(): int
{
    $ids = array_column(db_all("SELECT entity_id FROM sdrive_documents WHERE entity = 'kyc_client'"), 'entity_id');
    foreach ($ids as $id) {
        sdrive_queue_delete('kyc_client', (int) $id);
    }
    // Dossiers encore en attente d'envoi : abandonnés
    db_query("DELETE FROM sdrive_outbox WHERE kind = 'document' AND type = 'document.upload' AND entity = 'kyc_client' AND status IN ('pending', 'failed')");
    return count($ids);
}

/** Appelée par vault_audit(). Ne lève jamais d'exception. */
function sdrive_on_vault(string $action, ?array $client): void
{
    try {
        if (!$client || !sdrive_connected()) {
            return;
        }
        if ($action === 'client_delete') {
            // Même si l'option est désactivée ou les envois suspendus (retrait en attente) : rien de ce qui a été déposé ne doit survivre au dossier
            if (!empty($client['id']) && sdrive_queue_delete('kyc_client', (int) $client['id'])) {
                sdrive_flush_after_response();
            }
            return;
        }
        if (!in_array($action, SDRIVE_VAULT_ACTIONS, true) || !sdrive_active() || !sdrive_vault_enabled()) {
            return;
        }
        $id = (int) ($client['id'] ?? db_value('SELECT id FROM clients WHERE uuid = ?', [(string) ($client['uuid'] ?? '')]) ?? 0);
        if ($id > 0 && sdrive_queue_document('kyc_client', $id)) {
            sdrive_flush_after_response();
        }
    } catch (Throwable $e) {
        error_log('[GTC S-Drive] GTC-Vault : ' . $e->getMessage());
    }
}

/** Archive chiffrée d'un dossier : ['pdf' => octets, 'label', 'path'], ou null s'il n'existe plus. @throws RuntimeException */
function sdrive_vault_archive(int $clientId): ?array
{
    require_once __DIR__ . '/vault.php';
    require_once __DIR__ . '/settings.php';
    require_once __DIR__ . '/pdf_export.php';   // GtcPdf, pdf_export_name()
    $c = db_one('SELECT c.*, u.name AS created_by_name FROM clients c LEFT JOIN users u ON u.id = c.created_by WHERE c.id = ?', [$clientId]);
    if (!$c) {
        return null;
    }
    $password = sdrive_secret('sdrive_vault_secret');
    if ($password === '') {
        throw new RuntimeException('mot de passe des archives illisible');
    }
    $docs = db_all('SELECT * FROM client_documents WHERE client_id = ? ORDER BY created_at, id', [$clientId]);
    $ref  = substr((string) $c['uuid'], 0, 8);
    $base = realpath(KYC_STORAGE_DIR);
    // Dossier temporaire hors web, effacé dans tous les cas
    $tmp = tempnam(sys_get_temp_dir(), 'gtckyc');
    try {
        $zip = new ZipArchive();
        if ($tmp === false || $zip->open($tmp, ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('création de l\'archive impossible');
        }
        $add = static function (string $name, string $bytes) use ($zip, $password): void {
            // Jamais de fichier en clair dans l'archive : le moindre échec annule l'envoi
            if (!$zip->addFromString($name, $bytes) || !$zip->setCompressionName($name, ZipArchive::CM_STORE)
                || !$zip->setEncryptionName($name, ZipArchive::EM_AES_256, $password)) {
                throw new RuntimeException('chiffrement de l\'archive impossible');
            }
        };
        $add('00-fiche.pdf', sdrive_vault_sheet($c, $docs));
        $absent = [];
        foreach ($docs as $i => $d) {
            // Nom dans l'archive : libellé précis (« facture », « recu »…) pour une pièce commerciale, sinon le type
            $slug  = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower(strtr((string) ($d['libelle'] ?? ''), ['ç' => 'c', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'à' => 'a']))), '-') ?: $d['type_document'];
            $path  = realpath(KYC_STORAGE_DIR . '/' . $d['chemin_fichier']);
            $bytes = $base !== false && $path !== false && str_starts_with($path, $base . DIRECTORY_SEPARATOR) ? @file_get_contents($path) : false;
            if ($bytes === false) {
                $absent[] = sprintf('%02d-%s', $i + 1, $slug);   // le reste du dossier est transmis quand même
                continue;
            }
            $add(sprintf('%02d-%s.%s', $i + 1, $slug, KYC_MIME_TYPES[$d['mime_type']] ?? 'bin'), $bytes);
        }
        if ($absent) {
            $add('PIECES-ABSENTES.txt', "Fichiers introuvables sur le serveur GTC lors de l'envoi :
" . implode("
", $absent));
            error_log('[GTC S-Drive] dossier KYC ' . $ref . ' : pièces introuvables (' . implode(', ', $absent) . ')');
        }
        if (!empty($c['avatar_path']) && preg_match('/^[a-f0-9]{32}\.jpg$/D', (string) $c['avatar_path']) && is_file(avatar_dir() . '/' . $c['avatar_path'])) {
            $add('99-photo.jpg', (string) file_get_contents(avatar_dir() . '/' . $c['avatar_path']));
        }
        if (!$zip->close()) {
            throw new RuntimeException('écriture de l\'archive interrompue');
        }
        // Contrôle final : chaque entrée est réellement chiffrée
        $check = new ZipArchive();
        if ($check->open($tmp, ZipArchive::RDONLY) !== true) {
            throw new RuntimeException('archive illisible');
        }
        for ($i = 0; $i < $check->numFiles; $i++) {
            if (($check->statIndex($i)['encryption_method'] ?? 0) !== ZipArchive::EM_AES_256) {
                throw new RuntimeException('archive non chiffrée : envoi annulé');
            }
        }
        $check->close();
        $bytes = (string) file_get_contents($tmp);
    } finally {
        if ($tmp !== false) {
            @unlink($tmp);
        }
    }
    $name = 'KYC-' . $ref . '-' . trim(mb_substr((string) preg_replace('/[^\p{L}\p{N}]+/u', '-', (string) $c['nom_complet']), 0, 80), '-') . '.zip';   // accents conservés
    return ['pdf' => $bytes, 'label' => 'Dossier KYC ' . $ref, 'path' => SDRIVE_VAULT_FOLDER . '/' . $name];
}

/** Fiche d'identité du dossier (PDF A4). */
function sdrive_vault_sheet(array $c, array $docs): string
{
    require_once __DIR__ . '/kyc_link.php';   // kyc_missing()
    $company = $c['type_client'] === 'entreprise';
    $missing = kyc_missing((string) $c['type_client'], array_column($docs, 'type_document'));
    $rows = [
        [$company ? 'Raison sociale' : 'Nom complet', $c['nom_complet']],
        ['Type de client', $company ? 'Entreprise (personne morale)' : 'Particulier (personne physique)'],
        ['Téléphone', vault_phone((string) $c['telephone'])],
        ['E-mail', $c['email'] ?: 'Non renseigné'],
        [$company ? 'N° RCCM' : 'N° CNI / passeport', $c['numero_identifiant'] ?: '—'],
        ['Adresse', $c['adresse'] ?: 'Non renseignée'],
        ['Dossier créé le', fdate($c['created_at'], true) . ' par ' . ($c['created_by_name'] ?: 'compte supprimé')],
        ['Vérification', ($c['review_status'] ?? '') === 'pending' ? 'Provisoire, à valider' : ($missing ? 'Validé, pièces à compléter' : 'Vérifié')],
        ['État', !empty($c['archived_at']) ? 'Archivé le ' . fdate($c['archived_at'], true) : 'Actif'],
        ['Pièces', $missing ? 'Manque : ' . implode(', ', $missing) : 'Dossier complet'],
    ];
    foreach ($docs as $i => $d) {
        $rows[] = [sprintf('Pièce %02d', $i + 1), kyc_doc_label((string) $d['type_document'], $d['libelle'] ?? null) . ' — ajoutée le ' . fdate($d['created_at'], true)];
    }
    $blue = [0, 81, 165];
    $ink  = [31, 38, 48];
    $muted = [95, 108, 128];
    $pdf = new GtcPdf(210, 297);
    $pdf->rectColor(0, 0, 210, 3, $blue);
    $pdf->text(15, 18, settings_all()['company_name'] ?: GTC_NAME, 14, true, 'left', 0, $blue);
    $pdf->text(15, 25, 'Dossier KYC — réf. ' . substr((string) $c['uuid'], 0, 8), 11, true, 'left', 0, $ink);
    $pdf->text(195, 18, 'CONFIDENTIEL', 9, true, 'right', 0, [184, 0, 128]);
    $pdf->text(15, 31, 'Copie produite le ' . date('d/m/Y à H:i') . ' (heure de Douala) pour l\'archive chiffrée S-Drive', 8, false, 'left', 0, $muted);
    $y = 40;
    foreach ($rows as $i => [$k, $v]) {
        $lines = $pdf->wrap((string) $v, 10, true, 115, 4);
        $h = max(8, 3.5 + count($lines) * 4.8);
        if ($y + $h > 285) {
            $pdf->addPage();
            $y = 15;
        }
        if ($i % 2 === 0) {
            $pdf->rectColor(15, $y, 180, $h, [241, 245, 249]);
        }
        $pdf->text(18, $y + 5.4, $k, 10, false, 'left', 0, $muted);
        foreach ($lines as $j => $line) {
            $pdf->text(75, $y + 5.4 + $j * 4.8, $line, 10, true, 'left', 0, $ink);
        }
        $y += $h;
    }
    return $pdf->output('Dossier KYC ' . substr((string) $c['uuid'], 0, 8));
}
