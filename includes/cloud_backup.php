<?php
/**
 * Sauvegarde hebdomadaire vers S-Drive (cloud privé de l'entreprise, protocole WebDAV).
 *
 * Chaque semaine (jour et heure réglables dans Dashboard → Sauvegardes), le serveur du site envoie dans S-Drive
 * un dossier daté « AAAA-MM-JJ HHhMM (semaine NN) » contenant :
 *   - base-de-donnees_….sql.gz   la base complète, vérifiée (même fichier que « Créer une sauvegarde ») ;
 *   - documents-pdf_….zip        tous les reçus de caisse, factures / proformas / devis et courriers en PDF ;
 *   - fichiers_….zip / .tar.gz   pièces KYC des clients, images envoyées (équipe, partenaires, logo), réglages ;
 *   - LISEZMOI.txt               contenu, tailles, empreintes SHA-256 et marche à suivre pour restaurer.
 * Chaque fichier est relu côté S-Drive (taille) après l'envoi. Les dossiers au-delà de la durée de conservation
 * sont retirés (ils passent par la corbeille de S-Drive, récupérables 30 jours).
 *
 * Déclenchement : tools/cloud-backup.php, appelé chaque heure par une tâche cron (hPanel → Avancé → Tâches cron) ;
 * il ne fait rien tant que l'heure prévue n'est pas passée. Bouton « Sauvegarder maintenant » dans le Dashboard.
 *
 * Sécurité : connexion HTTPS uniquement, avec un « mot de passe d'application » S-Drive (révocable dans S-Drive →
 * Paramètres personnels → Appareils et applications), stocké chiffré (AES-256-GCM) ; la clé est dans un fichier à part
 * (data/.cloud-backup.key, jamais inclus dans les sauvegardes ni servi par le web).
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/activity.php';
require_once __DIR__ . '/backup.php';
require_once __DIR__ . '/settings.php';
require_once __DIR__ . '/uploads.php';

const CLOUD_DEFAULTS = [
    'cloud_enabled' => '0',
    'cloud_url'     => '',
    'cloud_user'    => '',
    'cloud_secret'  => '',
    'cloud_folder'  => 'Sauvegardes GTC',
    'cloud_day'     => '6',     // 1 = lundi … 7 = dimanche (ISO-8601) ; 6 = samedi
    'cloud_hour'    => '22',
    'cloud_keep'    => '12',    // nombre de sauvegardes hebdomadaires conservées dans S-Drive
];
const CLOUD_DAYS = [1 => 'lundi', 2 => 'mardi', 3 => 'mercredi', 4 => 'jeudi', 5 => 'vendredi', 6 => 'samedi', 7 => 'dimanche'];
const CLOUD_RETRY_SECONDS = 2 * 3600;   // après un échec, nouvel essai 2 h plus tard (jusqu'à réussite)

/* ==========================================================================
   Réglages (table company_settings) et secret chiffré
   ========================================================================== */

/** Réglages complets, valeurs par défaut comprises. */
function cloud_settings(): array
{
    $all = settings_all();
    $s = [];
    foreach (CLOUD_DEFAULTS as $k => $default) {
        $s[$k] = isset($all[$k]) && $all[$k] !== '' ? (string) $all[$k] : $default;
    }
    return $s;
}

/** Lecture fraîche d'un réglage (settings_all() garde un cache pour toute la requête). */
function cloud_setting_fresh(string $key): string
{
    try {
        return (string) (db_value('SELECT setting_value FROM company_settings WHERE setting_key = ?', [$key]) ?? '');
    } catch (Throwable) {
        return '';
    }
}

function cloud_state(): array
{
    $j = json_decode(cloud_setting_fresh('cloud_state'), true);
    return is_array($j) ? $j : [];
}

function cloud_state_save(array $patch): void
{
    settings_save(['cloud_state' => json_encode(array_merge(cloud_state(), $patch), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
}

/** Clé de chiffrement du mot de passe d'application : fichier hors base, créé au premier besoin. */
function cloud_key(): string
{
    $file = dirname(__DIR__) . '/data/.cloud-backup.key';
    if (is_file($file)) {
        $raw = base64_decode(trim((string) file_get_contents($file)), true);
        if ($raw !== false && strlen($raw) === 32) {
            return $raw;
        }
    }
    $raw = random_bytes(32);
    if (@file_put_contents($file, base64_encode($raw), LOCK_EX) === false) {
        throw new RuntimeException('impossible d\'écrire la clé de chiffrement (data/ non accessible en écriture)');
    }
    @chmod($file, 0600);
    return $raw;
}

function cloud_encrypt(string $plain): string
{
    $iv = random_bytes(12);
    $tag = '';
    $c = openssl_encrypt($plain, 'aes-256-gcm', cloud_key(), OPENSSL_RAW_DATA, $iv, $tag);
    if ($c === false) {
        throw new RuntimeException('chiffrement indisponible (extension openssl)');
    }
    return 'v1:' . base64_encode($iv . $tag . $c);
}

function cloud_decrypt(string $stored): string
{
    if (!str_starts_with($stored, 'v1:')) {
        return '';
    }
    $raw = base64_decode(substr($stored, 3), true);
    if ($raw === false || strlen($raw) < 29) {
        return '';
    }
    $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', cloud_key(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
    return $plain === false ? '' : $plain;
}

/** Adresse WebDAV normalisée : https obligatoire (sauf localhost pour les essais), « /dav/ » ajouté si absent. */
function cloud_normalize_url(string $url): string
{
    $url = trim($url);
    if ($url === '') {
        return '';
    }
    if (!preg_match('~^https?://~i', $url)) {
        $url = 'https://' . $url;
    }
    $p = parse_url($url);
    if (!$p || empty($p['host'])) {
        throw new InvalidArgumentException('adresse S-Drive invalide');
    }
    $local = in_array($p['host'], ['localhost', '127.0.0.1'], true);
    if (strtolower($p['scheme']) !== 'https' && !$local) {
        throw new InvalidArgumentException('l\'adresse doit commencer par https:// (connexion chiffrée obligatoire)');
    }
    $path = rtrim($p['path'] ?? '', '/');
    if (!preg_match('~/dav$~', $path)) {
        $path .= '/dav';
    }
    return strtolower($p['scheme']) . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '') . $path . '/';
}

/* ==========================================================================
   Client WebDAV (cURL)
   ========================================================================== */

/** URL d'un chemin « Dossier/Sous-dossier/fichier » (chaque segment encodé). */
function cloud_url(array $cfg, string $path = ''): string
{
    $segments = array_filter(explode('/', $path), fn ($s) => $s !== '');
    return $cfg['url'] . implode('/', array_map('rawurlencode', $segments));
}

/**
 * Requête WebDAV. $o : headers (liste), body (chaîne), file (chemin à envoyer en PUT), timeout.
 * Retourne ['status' => int, 'body' => string]. @throws RuntimeException (réseau, certificat…)
 */
function cloud_request(array $cfg, string $method, string $path, array $o = []): array
{
    $ch = curl_init(cloud_url($cfg, $path) . (!empty($o['dir']) ? '/' : ''));
    $fh = null;
    $opts = [
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_USERPWD        => $cfg['user'] . ':' . $cfg['password'],
        CURLOPT_HTTPAUTH       => CURLAUTH_BASIC,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 20,
        CURLOPT_TIMEOUT        => $o['timeout'] ?? 120,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_USERAGENT      => 'GTC-Dashboard-Backup/1.0',
        CURLOPT_HTTPHEADER     => $o['headers'] ?? [],
    ];
    // PHP local sous Windows : magasin de certificats fourni par db.local.php
    if (defined('GTC_AI_CA_BUNDLE') && is_file((string) GTC_AI_CA_BUNDLE)) {
        $opts[CURLOPT_CAINFO] = GTC_AI_CA_BUNDLE;
    }
    if (isset($o['file'])) {
        $fh = fopen($o['file'], 'rb');
        if (!$fh) {
            throw new RuntimeException('lecture impossible : ' . basename($o['file']));
        }
        $opts[CURLOPT_UPLOAD] = true;
        $opts[CURLOPT_INFILE] = $fh;
        $opts[CURLOPT_INFILESIZE] = filesize($o['file']);
        $opts[CURLOPT_HTTPHEADER][] = 'Content-Type: application/octet-stream';
        $opts[CURLOPT_TIMEOUT] = $o['timeout'] ?? 3600;
    } elseif (isset($o['body'])) {
        $opts[CURLOPT_POSTFIELDS] = $o['body'];
    }
    curl_setopt_array($ch, $opts);
    $body = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = curl_error($ch);
    if ($fh) {
        fclose($fh);
    }
    if ($body === false) {
        throw new RuntimeException('S-Drive injoignable (' . ($err ?: 'erreur réseau') . ')');
    }
    if ($status === 401) {
        throw new RuntimeException('S-Drive refuse l\'identifiant ou le mot de passe d\'application (révoqué ?)');
    }
    if ($status === 429) {
        throw new RuntimeException('S-Drive bloque temporairement les connexions (trop d\'essais) : réessayez dans quelques minutes');
    }
    if ($status === 503) {
        throw new RuntimeException('S-Drive est en maintenance');
    }
    return ['status' => $status, 'body' => (string) $body];
}

/** Contenu d'un dossier : [['name', 'folder' (bool), 'size'], …] ; null si le dossier n'existe pas. */
function cloud_list(array $cfg, string $path): ?array
{
    $r = cloud_request($cfg, 'PROPFIND', $path, ['headers' => ['Depth: 1', 'Content-Type: application/xml'], 'dir' => true]);
    if ($r['status'] === 404) {
        return null;
    }
    if ($r['status'] !== 207) {
        throw new RuntimeException("lecture du dossier « {$path} » impossible (HTTP {$r['status']})");
    }
    $xml = @simplexml_load_string($r['body']);
    if ($xml === false) {   // (un document dont tous les éléments sont « d: » est « vide » pour un test booléen)
        throw new RuntimeException('réponse illisible de S-Drive');
    }
    $xml->registerXPathNamespace('d', 'DAV:');
    $out = [];
    foreach ($xml->xpath('//d:response') as $i => $resp) {
        if ($i === 0) {
            continue;   // le dossier lui-même
        }
        $resp->registerXPathNamespace('d', 'DAV:');
        $name = (string) ($resp->xpath('.//d:displayname')[0] ?? '');
        if ($name === '') {
            $name = rawurldecode(basename(rtrim((string) ($resp->xpath('d:href')[0] ?? ''), '/')));
        }
        $out[] = [
            'name'   => $name,
            'folder' => (bool) $resp->xpath('.//d:resourcetype/d:collection'),
            'size'   => (int) ($resp->xpath('.//d:getcontentlength')[0] ?? 0),
        ];
    }
    return $out;
}

/** Taille d'un fichier dans S-Drive (null s'il n'existe pas). */
function cloud_size(array $cfg, string $path): ?int
{
    $r = cloud_request($cfg, 'PROPFIND', $path, ['headers' => ['Depth: 0', 'Content-Type: application/xml']]);
    if ($r['status'] !== 207) {
        return null;
    }
    return preg_match('~<d:getcontentlength>(\d+)</d:getcontentlength>~', $r['body'], $m) ? (int) $m[1] : null;
}

/** Crée le dossier et ses parents (un dossier déjà existant n'est pas une erreur). */
function cloud_mkdirs(array $cfg, string $path): void
{
    $acc = '';
    foreach (array_filter(explode('/', $path), fn ($s) => $s !== '') as $seg) {
        $acc .= ($acc === '' ? '' : '/') . $seg;
        $r = cloud_request($cfg, 'MKCOL', $acc);
        if (!in_array($r['status'], [201, 405], true)) {
            throw new RuntimeException("création du dossier « {$acc} » impossible (HTTP {$r['status']})");
        }
    }
}

/** Envoie un fichier puis vérifie sa taille dans S-Drive ; 3 essais en cas de coupure. */
function cloud_upload(array $cfg, string $local, string $remote): void
{
    $size = filesize($local);
    $last = '';
    for ($try = 1; $try <= 3; $try++) {
        try {
            $r = cloud_request($cfg, 'PUT', $remote, ['file' => $local]);
            if ($r['status'] === 507 || $r['status'] === 413) {
                throw new RuntimeException('espace insuffisant dans S-Drive (quota ou taille maximale) pour ' . basename($remote));
            }
            if (!in_array($r['status'], [200, 201, 204], true)) {
                throw new RuntimeException('envoi de ' . basename($remote) . " refusé (HTTP {$r['status']})");
            }
            if (cloud_size($cfg, $remote) !== $size) {
                throw new RuntimeException('vérification échouée pour ' . basename($remote) . ' (taille différente dans S-Drive)');
            }
            return;
        } catch (RuntimeException $e) {
            $last = $e->getMessage();
            if (str_contains($last, 'espace insuffisant') || str_contains($last, 'mot de passe')) {
                throw $e;   // inutile de réessayer
            }
            sleep(5 * $try);
        }
    }
    throw new RuntimeException($last);
}

/** Connexion complète prête à l'emploi, ou exception si la configuration est incomplète. */
function cloud_config(?array $s = null): array
{
    $s ??= cloud_settings();
    $password = cloud_decrypt($s['cloud_secret']);
    if ($s['cloud_url'] === '' || $s['cloud_user'] === '' || $password === '') {
        throw new RuntimeException('connexion à S-Drive non configurée (adresse, identifiant et mot de passe d\'application)');
    }
    return ['url' => $s['cloud_url'], 'user' => $s['cloud_user'], 'password' => $password, 'folder' => trim($s['cloud_folder'], '/ ') ?: 'Sauvegardes GTC'];
}

/** Test de connexion : authentification, dossier de destination, écriture. Retourne un message lisible. */
function cloud_test(?array $cfg = null): string
{
    $cfg ??= cloud_config();
    $root = cloud_list($cfg, '');
    if ($root === null) {
        throw new RuntimeException('adresse WebDAV introuvable (vérifiez qu\'elle se termine par /dav/)');
    }
    cloud_mkdirs($cfg, $cfg['folder']);
    $probe = tempnam(sys_get_temp_dir(), 'gtcprobe');
    file_put_contents($probe, 'Test de connexion du Dashboard GTC — ' . date('c'));
    try {
        cloud_upload($cfg, $probe, $cfg['folder'] . '/.test-connexion.txt');
        cloud_request($cfg, 'DELETE', $cfg['folder'] . '/.test-connexion.txt');
    } finally {
        @unlink($probe);
    }
    $existing = array_filter(cloud_list($cfg, $cfg['folder']) ?? [], fn ($e) => $e['folder'] && cloud_is_backup_folder($e['name']));
    return 'Connexion réussie : lecture et écriture autorisées dans « ' . $cfg['folder'] . ' » ('
        . count($existing) . ' sauvegarde' . (count($existing) > 1 ? 's' : '') . ' déjà présente' . (count($existing) > 1 ? 's' : '') . ').';
}

/* ==========================================================================
   Planification
   ========================================================================== */

/** Dernière échéance passée (jour + heure réglés), en timestamp. */
function cloud_last_slot(array $s, ?int $now = null): int
{
    $now ??= time();
    $tz = new DateTimeZone(date_default_timezone_get());
    $d = (new DateTimeImmutable('@' . $now))->setTimezone($tz);
    $slot = $d->setISODate((int) $d->format('o'), (int) $d->format('W'), (int) $s['cloud_day'])->setTime((int) $s['cloud_hour'], 0);
    if ($slot->getTimestamp() > $now) {
        $slot = $slot->modify('-7 days');
    }
    return $slot->getTimestamp();
}

function cloud_next_slot(array $s, ?int $now = null): int
{
    return (new DateTimeImmutable('@' . cloud_last_slot($s, $now)))->modify('+7 days')->getTimestamp();
}

/** Une sauvegarde est-elle due maintenant ? (échéance passée, pas encore réussie, pas d'essai récent) */
function cloud_due(array $s, array $state, ?int $now = null): bool
{
    $now ??= time();
    if ($s['cloud_enabled'] !== '1') {
        return false;
    }
    $slot = cloud_last_slot($s, $now);
    if (($state['last_success_at'] ?? 0) >= $slot) {
        return false;
    }
    return ($state['last_attempt_at'] ?? 0) < $slot || $now - ($state['last_attempt_at'] ?? 0) >= CLOUD_RETRY_SECONDS;
}

function cloud_is_backup_folder(string $name): bool
{
    return (bool) preg_match('/^\d{4}-\d{2}-\d{2} \d{2}h\d{2}/', $name);
}

/* ==========================================================================
   Sauvegarde
   ========================================================================== */

/** Archive des fichiers envoyés (KYC, images, réglages JSON) : .zip, ou .tar.gz si l'extension zip manque. */
function cloud_files_archive(string $workdir, string $stamp): array
{
    require_once __DIR__ . '/vault.php';   // kyc_storage_dir()
    $site = dirname(__DIR__);
    $sources = array_filter([
        'pieces-kyc-clients' => kyc_storage_dir(),
        'images-envoyees'    => uploads_root(),
        'logo-et-marque'     => is_dir($site . '/assets/img/brand') ? $site . '/assets/img/brand' : null,
    ], fn ($d) => $d && is_dir($d));
    $files = [];
    foreach ($sources as $label => $dir) {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if ($f->isFile() && !in_array($f->getFilename(), ['.htaccess', 'index.html'], true)) {
                $files[$label . '/' . str_replace('\\', '/', substr($f->getPathname(), strlen($dir) + 1))] = $f->getPathname();
            }
        }
    }
    foreach (glob($site . '/data/*.json') ?: [] as $json) {
        $files['reglages/' . basename($json)] = $json;
    }

    if (class_exists('ZipArchive')) {
        $path = "{$workdir}/fichiers_{$stamp}.zip";
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('création de l\'archive des fichiers impossible');
        }
        foreach ($files as $name => $src) {
            $zip->addFile($src, $name);
        }
        if (!$files) {
            $zip->addFromString('VIDE.txt', 'Aucun fichier envoyé pour le moment.');
        }
        if (!$zip->close()) {
            throw new RuntimeException('écriture de l\'archive des fichiers échouée');
        }
    } else {
        $tar = "{$workdir}/fichiers_{$stamp}.tar";
        $phar = new PharData($tar);
        foreach ($files as $name => $src) {
            $phar->addFile($src, $name);
        }
        if (!$files) {
            $phar->addFromString('VIDE.txt', 'Aucun fichier envoyé pour le moment.');
        }
        $phar->compress(Phar::GZ);
        unset($phar);
        @unlink($tar);
        $path = $tar . '.gz';
    }
    return [$path, count($files)];
}

function cloud_rrmdir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) {
        $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    }
    @rmdir($dir);
}

/**
 * Lance une sauvegarde complète vers S-Drive. $trigger : 'auto' (tâche planifiée) ou 'manuel'.
 * Retourne le compte rendu (aussi enregistré dans cloud_state). @throws RuntimeException en cas d'échec.
 */
function cloud_backup_run(string $trigger, ?array $user = null): array
{
    @set_time_limit(0);
    @ignore_user_abort(true);
    $dir = backup_dir();
    if ($dir === null) {
        throw new RuntimeException('dossier des sauvegardes indisponible (GTC_BACKUP_DIR)');
    }
    $lock = fopen($dir . '/.cloud-backup.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
        throw new RuntimeException('une sauvegarde vers S-Drive est déjà en cours');
    }
    $started = time();
    cloud_state_save(['running_since' => $started, 'last_attempt_at' => $started]);
    $who = $user['name'] ?? ($trigger === 'auto' ? 'sauvegarde automatique (S-Drive)' : 'sauvegarde S-Drive');
    $workdir = sys_get_temp_dir() . '/gtc-cloud-' . bin2hex(random_bytes(6));
    $report = ['trigger' => $trigger, 'started_at' => $started, 'files' => [], 'notes' => []];

    try {
        $cfg = cloud_config();
        if (!@mkdir($workdir, 0700, true)) {
            throw new RuntimeException('dossier temporaire impossible à créer');
        }
        $stamp  = date('Y-m-d_Hi', $started);
        $folder = $cfg['folder'] . '/' . date('Y-m-d H\hi', $started) . ' (semaine ' . (int) date('W', $started) . ')';
        $report['folder'] = $folder;
        $parts = [];

        // 1. Base de données (vérifiée par backup_create), aussi gardée dans l'historique local
        $db = backup_create(BACKUP_AUTO_PREFIX, $who);
        $parts[] = ['local' => $db, 'name' => "base-de-donnees_{$stamp}.sql.gz", 'label' => 'Base de données complète'];

        // 2. Documents PDF (générés depuis la base)
        if (class_exists('ZipArchive')) {
            require_once __DIR__ . '/pdf_export.php';
            [$pdfZip, $counts] = pdf_export_zip(null, null, $user ?? ['id' => 0, 'name' => $who, 'role' => 'admin']);
            $moved = "{$workdir}/documents-pdf_{$stamp}.zip";
            rename($pdfZip, $moved) || (copy($pdfZip, $moved) && @unlink($pdfZip));
            $parts[] = ['local' => $moved, 'name' => basename($moved),
                'label' => sprintf('Documents PDF : %d reçus, %d factures/proformas/devis, %d courriers',
                    $counts['recus-de-caisse'] ?? 0, $counts['factures'] ?? 0, $counts['courriers'] ?? 0)];
        } else {
            $report['notes'][] = 'Documents PDF non archivés : extension PHP « zip » absente (ils restent reconstructibles depuis la base).';
        }

        // 3. Fichiers envoyés : pièces KYC, images, réglages
        [$filesArchive, $n] = cloud_files_archive($workdir, $stamp);
        $parts[] = ['local' => $filesArchive, 'name' => basename($filesArchive), 'label' => "Fichiers : {$n} (pièces KYC, images, réglages)"];

        // 4. LISEZMOI avec empreintes
        $lines = [
            'SAUVEGARDE ' . strtoupper(setting('company_name', GTC_NAME)),
            'Créée le ' . date('d/m/Y à H:i', $started) . ' (' . date_default_timezone_get() . ') par le Dashboard GTC — ' . ($trigger === 'auto' ? 'sauvegarde hebdomadaire automatique' : 'lancée manuellement' . (isset($user['name']) ? ' par ' . $user['name'] : '')),
            'Base : ' . (DB_DRIVER === 'mysql' ? 'MySQL' : 'SQLite'),
            '',
            'CONTENU',
        ];
        foreach ($parts as $p) {
            $lines[] = sprintf('- %s  (%s octets)', $p['name'], number_format((float) filesize($p['local']), 0, ',', ' '));
            $lines[] = '    ' . $p['label'];
            $lines[] = '    SHA-256 : ' . hash_file('sha256', $p['local']);
        }
        $lines = array_merge($lines, array_map(fn ($n) => 'Note : ' . $n, $report['notes']), [
            '',
            'RESTAURER',
            '- Base : Dashboard → Sauvegardes, ou décompresser le .sql.gz puis l\'importer (phpMyAdmin, ou sqlite3 data/gtc.sqlite < fichier.sql).',
            '- Fichiers : extraire l\'archive ; « pieces-kyc-clients » va dans le dossier gtc-kyc, « images-envoyees » dans gtc-uploads.',
            '- Vérifier un fichier : comparer son SHA-256 (Windows : certutil -hashfile FICHIER SHA256).',
            '',
            'Documents confidentiels (données clients, pièces d\'identité) : ne pas partager ce dossier.',
        ]);
        $readme = "{$workdir}/LISEZMOI.txt";
        file_put_contents($readme, implode("\r\n", $lines) . "\r\n");
        $parts[] = ['local' => $readme, 'name' => 'LISEZMOI.txt', 'label' => 'Contenu et empreintes'];

        // 5. Envoi + vérification (deux sauvegardes dans la même minute : dossiers distincts)
        $existing = array_column(cloud_list($cfg, $cfg['folder']) ?? [], 'name');
        for ($i = 2, $base = $folder; in_array(basename($folder), $existing, true); $i++) {
            $folder = $base . " ({$i})";
        }
        $report['folder'] = $folder;
        cloud_mkdirs($cfg, $folder);
        foreach ($parts as $p) {
            cloud_upload($cfg, $p['local'], $folder . '/' . $p['name']);
            $report['files'][] = ['name' => $p['name'], 'size' => filesize($p['local']), 'label' => $p['label']];
        }

        // 6. Conservation : on garde les N plus récentes
        $removed = 0;
        $keep = max(1, (int) cloud_settings()['cloud_keep']);
        $all = array_values(array_filter(cloud_list($cfg, $cfg['folder']) ?? [], fn ($e) => $e['folder'] && cloud_is_backup_folder($e['name'])));
        usort($all, fn ($a, $b) => strcmp($b['name'], $a['name']));
        foreach (array_slice($all, $keep) as $old) {
            $r = cloud_request($cfg, 'DELETE', $cfg['folder'] . '/' . $old['name']);
            $removed += in_array($r['status'], [200, 204], true) ? 1 : 0;
        }
        $report['removed'] = $removed;
        $report['total_size'] = array_sum(array_column($report['files'], 'size'));
        $report['duration'] = time() - $started;
        $report['status'] = 'success';

        cloud_state_save(['running_since' => null, 'last_success_at' => time(), 'last' => $report, 'history' => cloud_history_push($report)]);
        activity_log('backup', 'database', null, 'Sauvegarde envoyée vers S-Drive', [
            'dossier' => $folder, 'fichiers' => count($report['files']), 'taille' => backup_size_label($report['total_size']),
            'déclenchement' => $trigger === 'auto' ? 'automatique' : 'manuel',
        ], $user ?? ['id' => null, 'name' => $who, 'role' => 'system']);
        return $report;
    } catch (Throwable $e) {
        $report['status'] = 'error';
        $report['error'] = $e->getMessage();
        $report['duration'] = time() - $started;
        cloud_state_save(['running_since' => null, 'last' => $report, 'history' => cloud_history_push($report)]);
        activity_log('backup', 'database', null, 'Échec de la sauvegarde vers S-Drive', ['erreur' => $e->getMessage()],
            $user ?? ['id' => null, 'name' => $who, 'role' => 'system']);
        cloud_alert($report);
        throw new RuntimeException($e->getMessage(), 0, $e);
    } finally {
        cloud_rrmdir($workdir);
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function cloud_history_push(array $report): array
{
    $h = cloud_state()['history'] ?? [];
    array_unshift($h, array_intersect_key($report, array_flip(['status', 'trigger', 'started_at', 'duration', 'folder', 'total_size', 'error', 'removed']))
        + ['count' => count($report['files'] ?? [])]);
    return array_slice($h, 0, 20);
}

function backup_size_label(int $bytes): string
{
    return $bytes >= 1048576 ? number_format($bytes / 1048576, 1, ',', ' ') . ' Mo' : number_format(max(1, $bytes) / 1024, 1, ',', ' ') . ' Ko';
}

/** Alerte par e-mail en cas d'échec (adresse des alertes de connexion, Paramètres). Jamais bloquant. */
function cloud_alert(array $report): void
{
    try {
        $to = trim(setting('login_alert_email'));
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return;
        }
        require_once __DIR__ . '/mailer.php';
        $when = date('d/m/Y à H:i', $report['started_at']);
        $text = "La sauvegarde vers S-Drive du {$when} a échoué :\n\n{$report['error']}\n\n"
            . "Elle sera retentée automatiquement dans 2 heures. Pour la relancer ou vérifier la connexion : Dashboard → Sauvegardes.";
        $html = '<p>La sauvegarde vers <strong>S-Drive</strong> du ' . htmlspecialchars($when) . ' a échoué :</p>'
            . '<p style="padding:12px;background:#FDECEC;color:#B42318;border-radius:8px">' . htmlspecialchars((string) $report['error']) . '</p>'
            . '<p>Elle sera retentée automatiquement dans 2 heures. Pour la relancer ou vérifier la connexion : Dashboard → Sauvegardes.</p>';
        mailer_send_html($to, 'Échec de la sauvegarde vers S-Drive', $text, $html, 'cloud-backup');
    } catch (Throwable $e) {
        error_log('[GTC] Alerte sauvegarde S-Drive : ' . $e->getMessage());
    }
}
