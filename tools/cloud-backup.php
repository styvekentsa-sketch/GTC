<?php
/**
 * Sauvegarde hebdomadaire vers S-Drive — à lancer CHAQUE HEURE par une tâche planifiée (cron).
 * Le script ne fait rien tant que l'échéance réglée (Dashboard → Sauvegardes → S-Drive, ex. samedi 22 h) n'est pas
 * passée ; après un échec, il réessaie toutes les 2 heures jusqu'à réussite. Moteur : includes/cloud_backup.php.
 *
 *   php tools/cloud-backup.php           sauvegarde si elle est due (usage normal, par cron)
 *   php tools/cloud-backup.php --force   sauvegarde immédiate
 *   php tools/cloud-backup.php --test    test de connexion à S-Drive
 *   php tools/cloud-backup.php --status  réglages, dernière et prochaine sauvegarde
 *
 * Tâche cron Hostinger (hPanel → Avancé → Tâches cron), toutes les heures :
 *   0 * * * *  /usr/bin/php /home/COMPTE/public_html/tools/cloud-backup.php >> /home/COMPTE/gtc-backups/cloud-backup.log 2>&1
 * Windows (Planificateur de tâches, toutes les heures) :  php.exe "D:\Site GTC\tools\cloud-backup.php"
 *
 * Code de sortie : 0 = rien à faire ou réussite, 1 = échec (détail dans le Dashboard et par e-mail).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__);
require $root . '/includes/config.php';
require_once $root . '/includes/db.php';
require_once $root . '/includes/activity.php';
require_once $root . '/includes/cloud_backup.php';

$log = function (string $message): void {
    echo '[' . date('Y-m-d H:i:s') . '] ' . $message . PHP_EOL;
};

$s = cloud_settings();
$state = cloud_state();
// Signal de vie : le Dashboard sait ainsi que la tâche planifiée tourne bien
cloud_state_save(['heartbeat_at' => time()]);

if (in_array('--status', $argv, true)) {
    $log('Activée : ' . ($s['cloud_enabled'] === '1' ? 'oui' : 'non') . ' · ' . ($s['cloud_url'] ?: 'adresse non réglée') . ' · compte ' . ($s['cloud_user'] ?: '—'));
    $log('Planning : chaque ' . CLOUD_DAYS[(int) $s['cloud_day']] . ' à ' . (int) $s['cloud_hour'] . ' h · conservation ' . (int) $s['cloud_keep'] . ' semaines');
    $log('Dernière réussite : ' . (!empty($state['last_success_at']) ? date('d/m/Y H:i', $state['last_success_at']) : 'jamais'));
    $log('Prochaine échéance : ' . date('d/m/Y H:i', cloud_next_slot($s)) . (cloud_due($s, $state) ? ' (une sauvegarde est due maintenant)' : ''));
    exit(0);
}

if (in_array('--test', $argv, true)) {
    try {
        $log(cloud_test());
        exit(0);
    } catch (Throwable $e) {
        $log('ÉCHEC : ' . $e->getMessage());
        exit(1);
    }
}

$force = in_array('--force', $argv, true);
if (!$force && !cloud_due($s, $state)) {
    exit(0);   // rien à faire : silence (la tâche tourne chaque heure)
}

$log('Sauvegarde vers S-Drive' . ($force ? ' (forcée)' : '') . '…');
try {
    $r = cloud_backup_run($force ? 'manuel' : 'auto');
    foreach ($r['files'] as $f) {
        $log(sprintf('  envoyé : %s (%s)', $f['name'], backup_size_label($f['size'])));
    }
    $log(sprintf('OK : %s — %d fichiers, %s, %d s%s', $r['folder'], count($r['files']), backup_size_label($r['total_size']), $r['duration'],
        $r['removed'] ? ", {$r['removed']} ancienne(s) sauvegarde(s) retirée(s)" : ''));
    foreach ($r['notes'] as $n) {
        $log('  note : ' . $n);
    }
    exit(0);
} catch (Throwable $e) {
    $log('ÉCHEC : ' . $e->getMessage());
    exit(1);
}
