<?php
/**
 * Connexion S-Drive — tâche planifiée, à lancer CHAQUE MINUTE : reprend les envois après une coupure.
 * En temps normal les envois partent déjà juste après chaque opération (includes/sdrive.php).
 *
 *   php tools/sdrive-sync.php            envoie ce qui attend (silencieux s'il n'y a rien)
 *   php tools/sdrive-sync.php --all      met aussi en file tous les documents absents de S-Drive
 *   php tools/sdrive-sync.php --status   état de la connexion
 *
 * Hostinger (hPanel → Avancé → Tâches cron) :
 *   * * * * *  /usr/bin/php /home/COMPTE/public_html/tools/sdrive-sync.php
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/includes/config.php';
require_once dirname(__DIR__) . '/includes/db.php';
require_once dirname(__DIR__) . '/includes/activity.php';
require_once dirname(__DIR__) . '/includes/sdrive.php';

try {
    if (in_array('--status', $argv, true)) {
        [, $label, $text] = sdrive_health();
        $n = sdrive_numbers();
        echo "{$label} — {$text}\nDocuments : {$n['synced']} · en attente : {$n['pending']} · en échec : {$n['failed']}\n";
        exit(0);
    }
    if (!sdrive_connected()) {
        exit(0);
    }
    sdrive_state_save(['heartbeat_at' => time()]);
    // Une seule tâche à la fois (verrou libéré à la fin du script, même en cas d'erreur)
    $lock = fopen(sys_get_temp_dir() . '/gtc-sdrive-' . md5(__DIR__) . '.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
        exit(0);
    }
    if (in_array('--all', $argv, true)) {
        echo sdrive_queue_missing() . " document(s) mis en file\n";
    }
    require_once dirname(__DIR__) . '/includes/sdrive_box.php';
    sdrive_box_seed();   // première fois : fichiers déjà rangés dans la Boîte à documents
    $r = sdrive_flush(50);
    if (random_int(1, 500) === 1) {
        sdrive_purge();
    }
    if ($r['sent'] || $r['failed']) {
        echo '[' . date('Y-m-d H:i:s') . "] envoyés : {$r['sent']}, échecs : {$r['failed']}\n";
    }
    exit($r['failed'] ? 1 : 0);
} catch (Throwable $e) {
    fwrite(STDERR, '[' . date('Y-m-d H:i:s') . '] ' . $e->getMessage() . "\n");
    exit(1);
}
