<?php
/**
 * Sauvegardes de la base de données (administrateurs uniquement).
 *
 *   - Créer une sauvegarde maintenant : fichier compressé et vérifié, ajouté à l'historique ;
 *   - Télécharger : sauvegarde immédiate ou fichier de l'historique, compressé (.sql.gz) ou non (.sql),
 *     nommé gtc_backup_AAAA-MM-JJ_HHMM ;
 *   - Historique : sauvegardes automatiques (tools/auto-backup.php, tâche cron), manuelles et de sécurité ;
 *   - Restaurer : mot de passe de l'administrateur exigé ; sauvegarde de sécurité de l'état actuel prise avant ;
 *     SQLite : tout ou rien ; MySQL : retour automatique à l'état précédent en cas d'erreur ;
 *   - Supprimer.
 * Toutes les actions : POST + jeton CSRF, inscrites au journal d'activité. Moteur et fichiers : includes/backup.php.
 * Fichiers conservés hors de la racine web (dossier « gtc-backups » à côté du site, ou GTC_BACKUP_DIR).
 */
require_once __DIR__ . '/../includes/dashboard.php';
require_once __DIR__ . '/../includes/backup.php';
require_once __DIR__ . '/../includes/cloud_backup.php';

$user = require_login();
require_role('admin');

/** Taille lisible : 18,4 Ko / 2,1 Mo. */
function backup_size(int $bytes): string
{
    return $bytes >= 1048576
        ? number_format($bytes / 1048576, 1, ',', "\u{202F}") . ' Mo'
        : number_format(max(1, $bytes) / 1024, 1, ',', "\u{202F}") . ' Ko';
}

/** Envoie un fichier de l'historique : tel quel (.sql.gz) ou décompressé à la volée (.sql). */
function backup_send(array $b, bool $gzip): never
{
    session_write_close();
    header('Content-Type: ' . ($gzip ? 'application/gzip' : 'application/sql; charset=UTF-8'));
    header('Content-Disposition: attachment; filename="' . backup_download_name($b['time'], $gzip) . '"');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    if ($gzip) {
        header('Content-Length: ' . $b['size']);
        readfile($b['path']);
    } else {
        $gz = gzopen($b['path'], 'rb');
        while (!gzeof($gz)) {
            echo gzread($gz, 65536);
        }
        gzclose($gz);
    }
    exit;
}

/* ==========================================================================
   Actions (POST + CSRF)
   ========================================================================== */

if (is_post()) {
    csrf_verify();
    $op   = post('op');
    $name = post('name');

    // Sauvegarde immédiate téléchargée (sans passer par l'historique)
    if ($op === 'download_now') {
        $gzip = post('format') !== 'sql';
        activity_log('backup', 'database', null, 'Téléchargement d\'une sauvegarde complète', ['format' => $gzip ? '.sql.gz' : '.sql']);
        session_write_close();
        header('Content-Type: ' . ($gzip ? 'application/gzip' : 'application/sql; charset=UTF-8'));
        header('Content-Disposition: attachment; filename="' . backup_download_name(time(), $gzip) . '"');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        if ($gzip) {
            // Compressé dans un fichier temporaire (supprimé aussitôt), puis envoyé
            $tmp = tempnam(sys_get_temp_dir(), 'gtcbk');
            $gz  = gzopen($tmp, 'wb6');
            backup_dump(function (string $chunk) use ($gz): void { gzwrite($gz, $chunk); }, $user['name']);
            gzclose($gz);
            header('Content-Length: ' . filesize($tmp));
            readfile($tmp);
            @unlink($tmp);
        } else {
            backup_dump(function (string $chunk): void { echo $chunk; }, $user['name']);
        }
        exit;
    }

    // Tous les documents PDF (reçus, factures, courriers) dans une archive : fichier temporaire, envoyé puis supprimé
    if ($op === 'pdfs') {
        require_once __DIR__ . '/../includes/pdf_export.php';
        $date = function (string $key): ?string {
            $v = post($key);
            $d = $v !== '' ? DateTimeImmutable::createFromFormat('!Y-m-d', $v) : false;
            return $d && $d->format('Y-m-d') === $v ? $v : null;
        };
        [$from, $to] = [$date('from'), $date('to')];
        if ($from !== null && $to !== null && $from > $to) {
            [$from, $to] = [$to, $from];
        }
        try {
            [$zip, $counts] = pdf_export_zip($from, $to, $user);
        } catch (Throwable $e) {
            error_log('[GTC] Export des PDF : ' . $e->getMessage());
            flash('error', 'Export des documents PDF impossible : ' . $e->getMessage() . '.');
            redirect('backups.php');
        }
        activity_log('export', 'database', null, 'Documents PDF exportés (.zip)', [
            'période' => ($from ?? 'début') . ' → ' . ($to ?? 'aujourd\'hui'),
            'reçus' => $counts['recus-de-caisse'], 'factures' => $counts['factures'], 'courriers' => $counts['courriers'],
        ]);
        session_write_close();
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="gtc_documents_pdf_' . ($from || $to ? ($from ?? 'debut') . '_' . ($to ?? date('Y-m-d')) : date('Y-m-d_Hi')) . '.zip"');
        header('Content-Length: ' . filesize($zip));
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        readfile($zip);
        @unlink($zip);
        exit;
    }

    // Rapport administratif PDF (includes/admin_report.php)
    if ($op === 'report') {
        require_once __DIR__ . '/../includes/admin_report.php';
        $pdf = admin_report_pdf($user);
        activity_log('export', 'database', null, 'Rapport administratif PDF');
        session_write_close();
        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="gtc_rapport_' . date('Y-m-d_Hi') . '.pdf"');
        header('Content-Length: ' . strlen($pdf));
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        echo $pdf;
        exit;
    }

    if ($op === 'create') {
        try {
            $path = backup_create('gtc-manuel-', $user['name']);
            activity_log('backup', 'database', null, 'Sauvegarde créée', ['fichier' => basename($path), 'taille' => backup_size((int) filesize($path))]);
            flash('success', 'Sauvegarde créée et vérifiée : ' . basename($path) . ' (' . backup_size((int) filesize($path)) . ').');
        } catch (Throwable $e) {
            error_log('[GTC] Sauvegarde manuelle : ' . $e->getMessage());
            flash('error', 'Sauvegarde impossible : ' . $e->getMessage() . '.');
        }
        redirect('backups.php');
    }

    /* ---------- Sauvegarde hebdomadaire vers S-Drive (includes/cloud_backup.php) ---------- */
    if (in_array($op, ['cloud_save', 'cloud_test', 'cloud_run'], true)) {
        $current = cloud_settings();
        if ($op === 'cloud_save' || $op === 'cloud_test') {
            try {
                $url = cloud_normalize_url(post('cloud_url'));
            } catch (InvalidArgumentException $e) {
                flash('error', 'S-Drive : ' . $e->getMessage() . '.');
                redirect('backups.php#s-drive');
            }
            $secret = trim((string) ($_POST['cloud_password'] ?? ''));
            $folder = trim((string) preg_replace('~[\\\\:*?"<>|]~', '', post('cloud_folder')), '/ ');
            $values = [
                'cloud_enabled' => isset($_POST['cloud_enabled']) ? '1' : '0',
                'cloud_url'     => $url,
                'cloud_user'    => mb_substr(trim(post('cloud_user')), 0, 100),
                'cloud_folder'  => mb_substr($folder !== '' ? $folder : CLOUD_DEFAULTS['cloud_folder'], 0, 120),
                'cloud_day'     => (string) min(7, max(1, (int) post('cloud_day'))),
                'cloud_hour'    => (string) min(23, max(0, (int) post('cloud_hour'))),
                'cloud_keep'    => (string) min(104, max(1, (int) post('cloud_keep'))),
                // Champ vide = garder le mot de passe déjà enregistré
                'cloud_secret'  => $secret !== '' ? cloud_encrypt($secret) : $current['cloud_secret'],
            ];
            if ($values['cloud_enabled'] === '1' && ($url === '' || $values['cloud_user'] === '' || $values['cloud_secret'] === '')) {
                flash('error', 'S-Drive : renseignez l\'adresse, l\'identifiant et le mot de passe d\'application avant d\'activer la sauvegarde.');
                redirect('backups.php#s-drive');
            }
            settings_save($values);
            if ($values['cloud_enabled'] === '1' && $current['cloud_enabled'] !== '1') {
                cloud_state_save(['enabled_since' => time()]);   // pas d'alerte « en retard » pour une échéance antérieure
            }
            if ($op === 'cloud_save') {
                activity_log('settings', 'database', null, 'Sauvegarde S-Drive : réglages enregistrés', [
                    'activée' => $values['cloud_enabled'] === '1' ? 'oui' : 'non', 'adresse' => $url, 'compte' => $values['cloud_user'],
                    'planning' => CLOUD_DAYS[(int) $values['cloud_day']] . ' ' . $values['cloud_hour'] . ' h', 'conservation' => $values['cloud_keep'] . ' semaines',
                    'mot de passe' => $secret !== '' ? 'modifié' : 'inchangé',
                ]);
                flash('success', $values['cloud_enabled'] === '1'
                    ? 'Sauvegarde S-Drive activée : chaque ' . CLOUD_DAYS[(int) $values['cloud_day']] . ' à ' . $values['cloud_hour'] . ' h.'
                    : 'Réglages S-Drive enregistrés (sauvegarde automatique désactivée).');
                redirect('backups.php#s-drive');
            }
            try {
                flash('success', 'S-Drive : ' . cloud_test(cloud_config(array_merge($current, $values))));
            } catch (Throwable $e) {
                flash('error', 'S-Drive : test échoué — ' . $e->getMessage() . '.');
            }
            redirect('backups.php#s-drive');
        }
        // Sauvegarde immédiate : la page attend la fin de l'envoi
        try {
            $r = cloud_backup_run('manuel', $user);
            flash('success', sprintf('Sauvegarde envoyée vers S-Drive : %d fichiers, %s, dans « %s ».',
                count($r['files']), backup_size_label($r['total_size']), $r['folder']));
        } catch (Throwable $e) {
            flash('error', 'Sauvegarde vers S-Drive échouée : ' . $e->getMessage() . '.');
        }
        redirect('backups.php#s-drive');
    }

    $backup = backup_find($name);
    if (!$backup && in_array($op, ['download', 'delete', 'restore'], true)) {
        flash('error', 'Sauvegarde introuvable (supprimée entre-temps ?).');
        redirect('backups.php');
    }

    if ($op === 'download') {
        $gzip = post('format') !== 'sql';
        activity_log('backup', 'database', null, 'Téléchargement d\'une sauvegarde de l\'historique', ['fichier' => $backup['name'], 'format' => $gzip ? '.sql.gz' : '.sql']);
        backup_send($backup, $gzip);
    }

    if ($op === 'delete') {
        if (backup_delete($backup['name'])) {
            activity_log('delete', 'database', null, 'Sauvegarde supprimée', ['fichier' => $backup['name'], 'du' => date('d/m/Y H:i', $backup['time'])]);
            flash('success', 'Sauvegarde du ' . date('d/m/Y à H:i', $backup['time']) . ' supprimée.');
        } else {
            flash('error', 'Suppression impossible (droits sur le fichier ?).');
        }
        redirect('backups.php');
    }

    if ($op === 'restore') {
        $hash = (string) db_value('SELECT password FROM users WHERE id = ?', [(int) $user['id']]);
        if (!password_verify((string) ($_POST['password'] ?? ''), $hash)) {
            activity_log('security', 'database', null, 'Restauration refusée : mot de passe incorrect', ['fichier' => $backup['name']]);
            flash('error', 'Mot de passe incorrect : la restauration n\'a pas été lancée.');
            redirect('backups.php');
        }
        if (post('confirm') !== '1') {
            flash('error', 'Cochez la case de confirmation pour lancer la restauration.');
            redirect('backups.php');
        }
        try {
            $result = backup_restore($backup['path'], $user['name']);
            // Journal : écrit dans la base restaurée (celui d'avant reste dans la sauvegarde de sécurité)
            activity_log('backup', 'database', null, 'Base restaurée', [
                'sauvegarde' => $backup['name'] . ' (' . date('d/m/Y H:i', $backup['time']) . ')',
                'sécurité'   => $result['safety'], 'instructions' => $result['statements'],
            ], $user);
            flash('success', 'Base restaurée à l\'état du ' . date('d/m/Y à H:i', $backup['time'])
                . '. L\'état précédent a été sauvegardé (« Avant restauration ») : vous pouvez revenir en arrière.');
        } catch (Throwable $e) {
            error_log('[GTC] Restauration : ' . $e->getMessage());
            flash('error', 'Restauration impossible : ' . $e->getMessage() . '.');
        }
        redirect('backups.php');
    }
}

/* ==========================================================================
   Vue
   ========================================================================== */

$dir      = backup_dir(false);
$history  = backup_list($dir, array_keys(BACKUP_KINDS));
$autos    = array_values(array_filter($history, fn ($b) => $b['kind'] === BACKUP_AUTO_PREFIX));
$lastAuto = $autos[0] ?? null;
$engine   = DB_DRIVER === 'mysql' ? 'MySQL' : 'SQLite';

dash_header('Sauvegardes', 'backups');
?>
<div class="dash-grid dash-grid--aside">
    <section class="panel">
        <header class="panel__head">
            <div>
                <h2 class="panel__title"><?= icon('archive') ?> Sauvegarder maintenant</h2>
                <span class="cell-sub">Structure et toutes les données : reçus, factures, dossiers de suivi, comptes, messages, paramètres.</span>
            </div>
        </header>
        <div class="backup-actions">
            <form method="post">
                <?= csrf_field() ?>
                <input type="hidden" name="op" value="create">
                <button type="submit" class="btn btn--primary"><?= icon('save') ?> Créer une sauvegarde maintenant</button>
                <small class="field__hint">Conservée sur le serveur, dans l'historique ci-dessous.</small>
            </form>
            <form method="post">
                <?= csrf_field() ?>
                <input type="hidden" name="op" value="download_now">
                <div class="backup-actions__row">
                    <button type="submit" name="format" value="gz" class="btn btn--ghost"><?= icon('download') ?> Télécharger (.sql.gz compressé)</button>
                    <button type="submit" name="format" value="sql" class="btn btn--ghost"><?= icon('download') ?> Télécharger (.sql)</button>
                </div>
                <small class="field__hint">Fichier <code><?= e(backup_download_name(time(), true)) ?></code> enregistré sur cet ordinateur.</small>
            </form>
            <div class="backup-actions__more">
                <form method="post" class="backup-pdfs">
                    <?= csrf_field() ?>
                    <input type="hidden" name="op" value="pdfs">
                    <div class="backup-pdfs__period">
                        <label>Du <input type="date" name="from" max="<?= e(date('Y-m-d')) ?>"></label>
                        <label>au <input type="date" name="to" max="<?= e(date('Y-m-d')) ?>"></label>
                    </div>
                    <?php if (backup_zip_available()): ?>
                        <button type="submit" class="btn btn--ghost"><?= icon('download') ?> Télécharger tous les fichiers PDF (.zip)</button>
                        <small class="field__hint">Tous les reçus de caisse, factures / proformas / devis et courriers en PDF, rangés par dossier. Dates vides : tous les documents.</small>
                    <?php else: ?>
                        <button type="button" class="btn btn--ghost" disabled><?= icon('download') ?> Télécharger tous les fichiers PDF (.zip)</button>
                        <small class="field__hint">Indisponible : extension PHP « zip » non activée sur ce serveur (php.ini : <code>extension=zip</code>).</small>
                    <?php endif; ?>
                </form>
                <form method="post">
                    <?= csrf_field() ?>
                    <input type="hidden" name="op" value="report">
                    <button type="submit" class="btn btn--ghost"><?= icon('file') ?> Générer un rapport PDF</button>
                    <small class="field__hint">Bilan horodaté : base, sauvegardes, transactions, montants par devise, utilisateurs, journal.</small>
                </form>
            </div>
        </div>
        <p class="help-text"><?= icon('alert') ?> Fichiers confidentiels (comptes, empreintes des mots de passe, montants) : gardez une copie hors du serveur, en lieu sûr.</p>
    </section>

    <aside class="panel">
        <h2 class="panel__title">État</h2>
        <dl class="detail-list">
            <div><dt>Base</dt><dd><?= e($engine) ?><?= DB_DRIVER === 'mysql' ? ' · ' . e((string) DB_NAME) : '' ?></dd></div>
            <div><dt>Sauvegardes automatiques</dt><dd>
                <?php if (!$lastAuto): ?>
                    <span class="badge badge--warning">Non programmées</span>
                <?php else: ?>
                    <?= $lastAuto['time'] < time() - 2 * 86400 ? '<span class="badge badge--danger">En retard</span>' : '<span class="badge badge--success">Actives</span>' ?>
                    <small class="cell-sub">dernière le <?= e(date('d/m/Y à H:i', $lastAuto['time'])) ?></small>
                <?php endif; ?>
            </dd></div>
            <div><dt>Historique</dt><dd><?= count($history) ?> fichier<?= count($history) > 1 ? 's' : '' ?> · <?= e(backup_size(array_sum(array_column($history, 'size')))) ?></dd></div>
            <div><dt>Conservation</dt><dd>automatiques : <?= (int) GTC_BACKUP_KEEP_DAYS ?> jours · autres : jusqu'à suppression</dd></div>
        </dl>
        <?php if (!$lastAuto): ?>
            <p class="backup-cron">Programmez une tâche quotidienne (hPanel → Avancé → Tâches cron) :
                <code>php <?= e(str_replace('\\', '/', (string) realpath(__DIR__ . '/../tools/auto-backup.php'))) ?></code></p>
        <?php endif; ?>
        <?php if ($dir): ?><p class="cell-sub backup-dir">Dossier : <code><?= e($dir) ?></code></p><?php endif; ?>
    </aside>
</div>

<?php
/* ---------- Sauvegarde hebdomadaire vers S-Drive ---------- */
$cloud   = cloud_settings();
$cstate  = cloud_state();
$clast   = $cstate['last'] ?? null;
$cOn     = $cloud['cloud_enabled'] === '1';
$cHasPwd = $cloud['cloud_secret'] !== '';
$cBeat   = (int) ($cstate['heartbeat_at'] ?? 0);
$cronOk  = $cBeat > time() - 3 * 3600;   // la tâche horaire est passée récemment
$cLate   = $cOn && ($cstate['last_success_at'] ?? 0) < cloud_last_slot($cloud) - 6 * 3600 && cloud_last_slot($cloud) > ($cstate['enabled_since'] ?? 0);
$cronCmd = 'php ' . str_replace('\\', '/', (string) realpath(__DIR__ . '/../tools/cloud-backup.php'));
?>
<section class="panel cloud-backup" id="s-drive">
    <header class="panel__head">
        <div>
            <h2 class="panel__title"><?= icon('share') ?> Sauvegarde automatique vers S-Drive</h2>
            <span class="cell-sub">Chaque semaine, la base de données, tous les documents PDF et les fichiers (pièces KYC, images) sont envoyés
                dans le cloud privé S-Drive : une copie à l'abri, hors de ce serveur.</span>
        </div>
        <?php if (!$cOn): ?>
            <span class="badge badge--muted">Désactivée</span>
        <?php elseif (!empty($cstate['running_since']) && $cstate['running_since'] > time() - 3600): ?>
            <span class="badge badge--info">En cours…</span>
        <?php elseif (($clast['status'] ?? '') === 'error'): ?>
            <span class="badge badge--danger">Dernier envoi en échec</span>
        <?php elseif ($cLate): ?>
            <span class="badge badge--warning">En retard</span>
        <?php else: ?>
            <span class="badge badge--success">Active</span>
        <?php endif; ?>
    </header>

    <div class="cloud-backup__grid">
        <form method="post" class="cloud-backup__form" autocomplete="off">
            <?= csrf_field() ?>
            <div class="form-grid form-grid--2">
                <div class="field">
                    <label for="cb-url">Adresse WebDAV de S-Drive</label>
                    <input id="cb-url" name="cloud_url" type="url" inputmode="url" maxlength="300" placeholder="https://…/dav/"
                           value="<?= e($cloud['cloud_url']) ?>">
                    <small class="field__hint">S-Drive → Paramètres personnels → « Appareils et applications ».</small>
                </div>
                <div class="field">
                    <label for="cb-user">Identifiant S-Drive</label>
                    <input id="cb-user" name="cloud_user" maxlength="100" autocomplete="off" value="<?= e($cloud['cloud_user']) ?>">
                </div>
                <div class="field">
                    <label for="cb-pwd">Mot de passe d'application</label>
                    <input id="cb-pwd" name="cloud_password" type="password" maxlength="200" autocomplete="new-password"
                           placeholder="<?= $cHasPwd ? '•••••••• (enregistré — laisser vide pour le garder)' : 'xxxxx-xxxxx-xxxxx-xxxxx-xxxxx' ?>">
                    <small class="field__hint">Créé dans S-Drive pour ce site uniquement ; stocké chiffré, révocable à tout moment.</small>
                </div>
                <div class="field">
                    <label for="cb-folder">Dossier dans S-Drive</label>
                    <input id="cb-folder" name="cloud_folder" maxlength="120" value="<?= e($cloud['cloud_folder']) ?>">
                </div>
                <div class="field">
                    <label for="cb-day">Quand</label>
                    <div class="cloud-backup__when">
                        <select id="cb-day" name="cloud_day">
                            <?php foreach (CLOUD_DAYS as $n => $d): ?>
                                <option value="<?= $n ?>" <?= (int) $cloud['cloud_day'] === $n ? 'selected' : '' ?>>chaque <?= e($d) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <select name="cloud_hour" aria-label="Heure">
                            <?php for ($h = 0; $h < 24; $h++): ?>
                                <option value="<?= $h ?>" <?= (int) $cloud['cloud_hour'] === $h ? 'selected' : '' ?>>à <?= $h ?> h</option>
                            <?php endfor; ?>
                        </select>
                    </div>
                </div>
                <div class="field">
                    <label for="cb-keep">Conserver dans S-Drive</label>
                    <select id="cb-keep" name="cloud_keep">
                        <?php foreach ([4 => '4 semaines (1 mois)', 8 => '8 semaines (2 mois)', 12 => '12 semaines (3 mois)', 26 => '26 semaines (6 mois)', 52 => '52 semaines (1 an)'] as $n => $l): ?>
                            <option value="<?= $n ?>" <?= (int) $cloud['cloud_keep'] === $n ? 'selected' : '' ?>><?= e($l) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <small class="field__hint">Les plus anciennes sont retirées (corbeille S-Drive, 30 jours).</small>
                </div>
            </div>
            <label class="check">
                <input type="checkbox" name="cloud_enabled" value="1" <?= $cOn ? 'checked' : '' ?>>
                <span>Activer la sauvegarde hebdomadaire automatique</span>
            </label>
            <div class="form-actions">
                <button type="submit" name="op" value="cloud_test" class="btn btn--ghost"><?= icon('wifi') ?> Tester la connexion</button>
                <button type="submit" name="op" value="cloud_save" class="btn btn--primary"><?= icon('check') ?> Enregistrer</button>
            </div>
        </form>

        <aside class="cloud-backup__status">
            <dl class="detail-list">
                <div><dt>Dernière sauvegarde</dt><dd>
                    <?php if (!empty($cstate['last_success_at'])): ?>
                        <?= e(date('d/m/Y à H:i', (int) $cstate['last_success_at'])) ?>
                        <?php if (($clast['status'] ?? '') === 'success'): ?><small class="cell-sub"><?= count($clast['files'] ?? []) ?> fichiers · <?= e(backup_size_label((int) ($clast['total_size'] ?? 0))) ?></small><?php endif; ?>
                    <?php else: ?>jamais<?php endif; ?>
                </dd></div>
                <div><dt>Prochaine</dt><dd><?= $cOn ? e(date('d/m/Y à H:i', cloud_next_slot($cloud))) : '—' ?></dd></div>
                <div><dt>Tâche planifiée</dt><dd>
                    <?php if ($cronOk): ?><span class="badge badge--success">Active</span><small class="cell-sub">passage <?= e(date('d/m H:i', $cBeat)) ?></small>
                    <?php else: ?><span class="badge badge--warning">À programmer</span><?php endif; ?>
                </dd></div>
            </dl>
            <?php if (($clast['status'] ?? '') === 'error'): ?>
                <p class="cloud-backup__error"><?= icon('alert') ?> <?= e(date('d/m H:i', (int) $clast['started_at'])) ?> : <?= e((string) $clast['error']) ?></p>
            <?php endif; ?>
            <form method="post">
                <?= csrf_field() ?>
                <input type="hidden" name="op" value="cloud_run">
                <button type="submit" class="btn btn--ghost" <?= $cHasPwd ? '' : 'disabled' ?>
                        data-confirm="Envoyer maintenant une sauvegarde complète vers S-Drive ? Cela peut prendre quelques minutes."><?= icon('share') ?> Sauvegarder maintenant</button>
            </form>
            <?php if (!$cronOk): ?>
                <p class="backup-cron">Pour l'envoi automatique, ajoutez une tâche <strong>toutes les heures</strong>
                    (hPanel → Avancé → Tâches cron) : <code><?= e($cronCmd) ?></code></p>
            <?php endif; ?>
        </aside>
    </div>

    <?php $hist = $cstate['history'] ?? []; if ($hist): ?>
        <div class="table-wrap">
            <table class="table table--stack cloud-backup__history">
                <thead><tr><th>Date</th><th>Résultat</th><th>Déclenchement</th><th class="num">Taille</th><th class="num">Durée</th></tr></thead>
                <tbody>
                <?php foreach (array_slice($hist, 0, 8) as $h): ?>
                    <tr>
                        <td data-label="Date"><?= e(date('d/m/Y H:i', (int) $h['started_at'])) ?></td>
                        <td data-label="Résultat"><?= $h['status'] === 'success'
                            ? '<span class="badge badge--success">Envoyée</span> <small class="cell-sub">' . e((string) ($h['folder'] ?? '')) . '</small>'
                            : '<span class="badge badge--danger">Échec</span> <small class="cell-sub">' . e((string) ($h['error'] ?? '')) . '</small>' ?></td>
                        <td data-label="Déclenchement"><?= ($h['trigger'] ?? '') === 'auto' ? 'Automatique' : 'Manuel' ?></td>
                        <td data-label="Taille" class="num"><?= !empty($h['total_size']) ? e(backup_size_label((int) $h['total_size'])) : '—' ?></td>
                        <td data-label="Durée" class="num"><?= (int) ($h['duration'] ?? 0) ?> s</td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>

<section class="panel">
    <header class="panel__head">
        <h2 class="panel__title"><?= icon('history') ?> Historique des sauvegardes</h2>
    </header>
    <?php if (!$history): ?>
        <p class="empty">Aucune sauvegarde sur le serveur pour le moment. « Créer une sauvegarde maintenant » ajoute la première.</p>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table table--hover table--stack">
                <thead><tr><th>Date</th><th>Type</th><th>Créée par</th><th class="num">Taille</th><th class="actions"><span class="visually-hidden">Actions</span></th></tr></thead>
                <tbody>
                <?php foreach ($history as $i => $b):
                    [$kindLabel, $tone] = BACKUP_KINDS[$b['kind']];
                    $head = backup_header($b['path']);
                    $when = date('d/m/Y à H:i', $b['time']);
                    ob_start(); ?>
                    <form method="post" class="backup-restore">
                        <?= csrf_field() ?>
                        <input type="hidden" name="op" value="restore">
                        <input type="hidden" name="name" value="<?= e($b['name']) ?>">
                        <p>Toute la base revient à l'état du <strong><?= e($when) ?></strong>. Les opérations enregistrées depuis seront retirées
                            (l'état actuel est d'abord sauvegardé).</p>
                        <label for="rp-<?= $i ?>">Votre mot de passe</label>
                        <input id="rp-<?= $i ?>" name="password" type="password" required autocomplete="current-password">
                        <label class="check"><input type="checkbox" name="confirm" value="1" required> Je confirme la restauration</label>
                        <button type="submit" class="btn btn--danger btn--sm" data-confirm="Restaurer toute la base à l'état du <?= e($when) ?> ?"><?= icon('refresh') ?> Restaurer</button>
                    </form>
                    <?php $restoreForm = (string) ob_get_clean(); ?>
                    <tr>
                        <td data-label="Date"><strong><?= e($when) ?></strong><?= $i === 0 ? ' <span class="badge badge--muted">la plus récente</span>' : '' ?></td>
                        <td data-label="Type"><span class="badge badge--<?= e($tone) ?>"><?= e($kindLabel) ?></span></td>
                        <td data-label="Créée par"><?= e($head['author'] !== '' ? $head['author'] : '—') ?></td>
                        <td data-label="Taille" class="num"><?= e(backup_size($b['size'])) ?></td>
                        <td class="actions">
                            <?= action_menu([
                                ['post', 'Télécharger (.sql.gz)', 'download', ['op' => 'download', 'name' => $b['name'], 'format' => 'gz']],
                                ['post', 'Télécharger (.sql)', 'download', ['op' => 'download', 'name' => $b['name'], 'format' => 'sql']],
                                ['sep'],
                                ['sub', 'Restaurer cette sauvegarde…', 'refresh', $restoreForm],
                                ['sep'],
                                ['post', 'Supprimer', 'trash', ['op' => 'delete', 'name' => $b['name']], 'Supprimer définitivement la sauvegarde du ' . $when . ' ?', 'danger' => true],
                            ], 'Actions de la sauvegarde du ' . $when) ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>

<?php dash_footer(); ?>
