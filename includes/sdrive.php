<?php
/**
 * Connexion temps réel GTC ↔ S-Drive (API REST + webhooks signés).
 *
 *   GTC → S-Drive   activity_log() place chaque opération (et le PDF concerné) dans une file (sdrive_outbox) ; la file est
 *                   envoyée juste après la réponse au navigateur : la page n'est jamais ralentie. S-Drive indisponible ?
 *                   Rien n'est perdu, nouvel essai de plus en plus espacé (tools/sdrive-sync.php, cron chaque minute).
 *   S-Drive → GTC   api-sdrive.php reçoit les webhooks (signature HMAC vérifiée, doublons écartés : sdrive_inbox).
 *
 * Réglages : Dashboard → S-Drive (dashboard/sdrive.php). La connexion se fait avec un « code de connexion » créé dans
 * S-Drive → Tableau de bord → Intégrations ; il contient l'adresse, la clé d'API et le secret des webhooks, stockés chiffrés
 * (AES-256-GCM, clé hors base : cloud_encrypt(), includes/cloud_backup.php).
 *
 * GTC-Vault : dossiers KYC déposés en archives chiffrées, seulement si l'option est activée (includes/sdrive_vault.php).
 * Boîte à documents : chaque fichier rangé est copié tel quel, même arborescence (includes/sdrive_box.php, option activée par défaut).
 * Jamais transmis : comptes, sessions, messages du site, adresses IP.
 * Documentation de l'API : S-Drive, docs/API-INTEGRATIONS.md.
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/settings.php';

/** Éléments transmis : entité du journal d'activité => réglage qui l'active. */
const SDRIVE_ENTITIES = [
    'invoice'    => 'sdrive_stream_documents',
    'commercial' => 'sdrive_stream_documents',
    'courrier'   => 'sdrive_stream_documents',
    'shipment'   => 'sdrive_stream_shipments',
    'rates'      => 'sdrive_stream_finance',
    'cash'       => 'sdrive_stream_finance',
];
/** Opérations transmises => suffixe du type d'événement (« invoice.created »). */
const SDRIVE_ACTIONS = ['create' => 'created', 'update' => 'updated', 'status' => 'status_changed', 'delete' => 'deleted', 'closing' => 'closed'];
/** Entités dont le PDF est déposé dans S-Drive => dossier. */
const SDRIVE_DOCUMENTS = ['invoice' => 'Reçus de caisse', 'commercial' => 'Factures', 'courrier' => 'Courriers'];
/** Détails du journal qui ne quittent jamais le site. */
const SDRIVE_PRIVATE_DETAILS = ['GTC-Vault', 'e-mail', 'adresse', 'ip', 'téléphone', 'pièce'];

const SDRIVE_MAX_ATTEMPTS = 20;        // ≈ 2 jours et demi d'essais
const SDRIVE_HISTORY_DAYS = 30;
const SDRIVE_SIGNATURE_TOLERANCE = 300; // secondes

/** Erreur d'appel à S-Drive. $status : code HTTP (0 = réseau). */
final class SdriveException extends RuntimeException
{
    public function __construct(string $message, public readonly int $status = 0, public readonly string $error = '')
    {
        parent::__construct($message, $status);
    }

    /** Inutile de réessayer tel quel (requête refusée pour son contenu). */
    public function permanent(): bool
    {
        return in_array($this->status, [400, 404, 409, 411, 413, 415], true) || $this->error === 'scope';
    }
}

/* ==========================================================================
   Réglages et état
   ========================================================================== */

/** Lecture directe (settings_all() garde un cache pour toute la requête). */
function sdrive_setting(string $key, string $default = ''): string
{
    $v = (string) (db_value('SELECT setting_value FROM company_settings WHERE setting_key = ?', [$key]) ?? '');
    return $v !== '' ? $v : $default;
}

function sdrive_state(): array
{
    $j = json_decode(sdrive_setting('sdrive_state'), true);
    return is_array($j) ? $j : [];
}

function sdrive_state_save(array $patch): void
{
    settings_save(['sdrive_state' => json_encode(array_merge(sdrive_state(), $patch), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
}

function sdrive_connected(): bool
{
    return sdrive_setting('sdrive_key') !== '';
}

/** Connexion établie et envois non suspendus par l'administrateur. */
function sdrive_active(): bool
{
    return sdrive_connected() && sdrive_setting('sdrive_enabled', '1') === '1';
}

/** Secret déchiffré ('' si absent ou illisible). */
function sdrive_secret(string $key): string
{
    require_once __DIR__ . '/cloud_backup.php';
    $stored = sdrive_setting($key);
    return $stored === '' ? '' : cloud_decrypt($stored);
}

/** Décode le code de connexion S-Drive. @throws InvalidArgumentException */
function sdrive_parse_code(string $code): array
{
    $code = preg_replace('/\s+/', '', $code) ?? '';
    if (!str_starts_with($code, 'sdc1.')) {
        throw new InvalidArgumentException('ce code n\'est pas un code de connexion S-Drive (il commence par « sdc1. »)');
    }
    $json = json_decode((string) base64_decode(strtr(substr($code, 5), '-_', '+/'), true), true);
    if (!is_array($json) || !is_string($json['url'] ?? null) || !is_string($json['key'] ?? null) || !is_string($json['secret'] ?? null)) {
        throw new InvalidArgumentException('code de connexion incomplet : recopiez-le en entier');
    }
    $p     = parse_url($json['url']) ?: [];
    $host  = strtolower((string) ($p['host'] ?? ''));
    $local = in_array($host, ['localhost', '127.0.0.1'], true);
    if ($host === '' || (($p['scheme'] ?? '') !== 'https' && !$local)) {
        throw new InvalidArgumentException('l\'adresse de S-Drive doit être en https://');
    }
    if (!preg_match('/^sdk_[A-Za-z0-9_-]{43}$/', $json['key']) || !preg_match('/^whsec_[A-Za-z0-9_-]{43}$/', $json['secret'])) {
        throw new InvalidArgumentException('code de connexion invalide : recopiez-le en entier');
    }
    return [
        'url'    => strtolower((string) $p['scheme']) . '://' . $host . (isset($p['port']) ? ':' . (int) $p['port'] : ''),
        'key'    => $json['key'],
        'secret' => $json['secret'],
    ];
}

/** Adresse publique qui reçoit les webhooks (db.local.php : GTC_SDRIVE_WEBHOOK_URL pour un essai local ; '' = aucune). */
function sdrive_webhook_url(): string
{
    return defined('GTC_SDRIVE_WEBHOOK_URL') ? (string) GTC_SDRIVE_WEBHOOK_URL : rtrim((string) GTC_SITE_URL, '/') . '/api-sdrive.php';
}

/* ==========================================================================
   Client de l'API
   ========================================================================== */

/**
 * Appel de l'API S-Drive. $o : json (tableau), body (octets d'un fichier), timeout, cfg (url, key).
 * Retourne la réponse décodée. @throws SdriveException
 */
function sdrive_api(string $method, string $path, array $o = []): array
{
    if (!function_exists('curl_init')) {
        throw new SdriveException('extension PHP « curl » non activée');
    }
    $url = $o['cfg']['url'] ?? sdrive_setting('sdrive_url');
    $key = $o['cfg']['key'] ?? sdrive_secret('sdrive_key');
    if ($url === '' || $key === '') {
        throw new SdriveException('S-Drive n\'est pas connecté (ou clé illisible : reconnectez-le)');
    }
    $headers = ['Accept: application/json', 'Authorization: Bearer ' . $key, 'Expect:'];
    $opts = [
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT        => $o['timeout'] ?? 20,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_USERAGENT      => 'GTC-Dashboard/1.0',
    ];
    if (isset($o['json'])) {
        $headers[] = 'Content-Type: application/json';
        $opts[CURLOPT_POSTFIELDS] = json_encode($o['json'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    } elseif (isset($o['body'])) {
        $headers[] = 'Content-Type: application/octet-stream';
        $headers[] = 'X-Content-SHA256: ' . hash('sha256', $o['body']);
        $opts[CURLOPT_POSTFIELDS] = $o['body'];
    }
    $opts[CURLOPT_HTTPHEADER] = $headers;
    // PHP local sous Windows : magasin de certificats fourni par db.local.php
    if (defined('GTC_AI_CA_BUNDLE') && is_file((string) GTC_AI_CA_BUNDLE)) {
        $opts[CURLOPT_CAINFO] = GTC_AI_CA_BUNDLE;
    }
    $ch = curl_init($url . '/api/v1' . $path);
    curl_setopt_array($ch, $opts);
    $raw    = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    if ($raw === false) {
        throw new SdriveException('S-Drive injoignable (' . (curl_error($ch) ?: 'erreur réseau') . ')');
    }
    $data = json_decode((string) $raw, true);
    if ($status < 200 || $status >= 300) {
        throw new SdriveException(is_array($data) && isset($data['message']) ? (string) $data['message'] : "S-Drive répond HTTP {$status}",
            $status, is_array($data) ? (string) ($data['error'] ?? '') : '');
    }
    if (!is_array($data)) {
        throw new SdriveException('réponse illisible de S-Drive (adresse incorrecte ?)', 502);
    }
    return $data;
}

/** Relie le site à S-Drive. Retourne la réponse (nom, dossier, permissions). @throws SdriveException|InvalidArgumentException */
function sdrive_connect(string $code): array
{
    require_once __DIR__ . '/cloud_backup.php';
    $cfg = sdrive_parse_code($code);
    $keys = ['sdrive_url', 'sdrive_key', 'sdrive_secret'];
    $old  = array_combine($keys, array_map('sdrive_setting', $keys));
    // Enregistré AVANT l'appel : S-Drive envoie aussitôt un webhook de test, signé avec ce secret
    settings_save(['sdrive_url' => $cfg['url'], 'sdrive_key' => cloud_encrypt($cfg['key']), 'sdrive_secret' => cloud_encrypt($cfg['secret']), 'sdrive_enabled' => '1']);
    try {
        $r = sdrive_api('POST', '/connect', ['cfg' => $cfg, 'json' => ['webhookUrl' => sdrive_webhook_url() ?: null, 'site' => (string) parse_url((string) GTC_SITE_URL, PHP_URL_HOST)]]);
    } catch (SdriveException $e) {
        settings_save($old);
        throw $e;
    }
    sdrive_state_save([
        'connected_at' => time(), 'name' => (string) ($r['name'] ?? ''), 'folder' => (string) ($r['folder'] ?? ''),
        'scopes' => $r['scopes'] ?? [], 'usage' => $r['usage'] ?? null, 'usage_at' => time(),
        'last_ok_at' => time(), 'last_error' => '', 'paused_until' => 0, 'remote_paused' => false,
    ]);
    return $r;
}

/** Coupe la connexion (S-Drive est prévenu si possible) ; les fichiers déjà déposés restent dans S-Drive. */
function sdrive_disconnect(): void
{
    try {
        sdrive_api('DELETE', '/connect', ['timeout' => 8]);
    } catch (Throwable) {
        // injoignable ou clé déjà révoquée : déconnexion locale quand même
    }
    settings_save(['sdrive_url' => '', 'sdrive_key' => '', 'sdrive_secret' => '', 'sdrive_state' => '']);
    db_query("DELETE FROM sdrive_outbox WHERE status <> 'sent'");
    settings_save(['sdrive_vault' => '0']);   // à réactiver explicitement après une nouvelle connexion
}

/* ==========================================================================
   File d'envoi (GTC → S-Drive)
   ========================================================================== */

/** Appelée par activity_log() : met l'opération (et son PDF) en file. Ne lève jamais d'exception. */
function sdrive_on_activity(string $action, string $entity, ?int $entityId, string $label, array $details, ?array $user): void
{
    if (!isset(SDRIVE_ENTITIES[$entity], SDRIVE_ACTIONS[$action])) {
        return;
    }
    try {
        if (!sdrive_active()) {
            return;
        }
        if (sdrive_setting(SDRIVE_ENTITIES[$entity], '1') === '1') {
            $public = [];
            foreach ($details as $k => $v) {
                if (in_array((string) $k, SDRIVE_PRIVATE_DETAILS, true)) {
                    continue;
                }
                $public[(string) $k] = mb_substr(is_array($v) ? implode(', ', array_map('strval', $v)) : (string) $v, 0, 300);
            }
            sdrive_enqueue('event', $entity . '.' . SDRIVE_ACTIONS[$action], $entity, $entityId, [
                'title'    => (ACTIVITY_ENTITIES[$entity] ?? $entity) . ' · ' . $label . ' · ' . (ACTIVITY_ACTIONS[$action]['label'] ?? $action),
                'entity'   => $entity,
                'entityId' => $entityId,
                'label'    => $label,
                'by'       => (string) ($user['name'] ?? ''),
                'details'  => (object) $public,
            ]);
        }
        if ($entityId !== null && $action !== 'delete') {
            sdrive_queue_document($entity, $entityId);
        }
        sdrive_flush_after_response();
    } catch (Throwable $e) {
        error_log('[GTC S-Drive] ' . $e->getMessage());
    }
}

function sdrive_enqueue(string $kind, string $type, string $entity, ?int $entityId, array $payload): void
{
    db_query(
        "INSERT INTO sdrive_outbox (event_id, kind, type, entity, entity_id, payload, status, attempts, next_attempt_at, created_at)
         VALUES (?, ?, ?, ?, ?, ?, 'pending', 0, ?, ?)",
        [bin2hex(random_bytes(16)), $kind, $type, $entity, $entityId,
         json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), db_now(), db_now()]
    );
}

/** Met le PDF d'un document en file (une seule fois : le PDF est produit au moment de l'envoi, donc à jour). */
function sdrive_queue_document(string $entity, int $id): bool
{
    if ($entity === 'kyc_client') {
        require_once __DIR__ . '/sdrive_vault.php';
        if (!sdrive_vault_enabled()) {
            return false;
        }
    } elseif ($entity === 'box_file') {
        require_once __DIR__ . '/sdrive_box.php';
        if (!sdrive_box_enabled()) {
            return false;
        }
    } elseif (!isset(SDRIVE_DOCUMENTS[$entity]) || sdrive_setting('sdrive_documents', '1') !== '1') {
        return false;
    }
    if (db_value("SELECT 1 FROM sdrive_outbox WHERE kind = 'document' AND type = 'document.upload' AND entity = ? AND entity_id = ? AND status = 'pending'", [$entity, $id])) {
        return false;
    }
    sdrive_enqueue('document', 'document.upload', $entity, $id, []);
    return true;
}

/** Demande le retrait d'un document déposé. false = il n'a jamais été déposé. */
function sdrive_queue_delete(string $entity, int $id): bool
{
    db_query("DELETE FROM sdrive_outbox WHERE kind = 'document' AND type = 'document.upload' AND entity = ? AND entity_id = ? AND status IN ('pending', 'failed')", [$entity, $id]);
    $doc = db_one('SELECT * FROM sdrive_documents WHERE entity = ? AND entity_id = ?', [$entity, $id]);
    if (!$doc || db_value("SELECT 1 FROM sdrive_outbox WHERE kind = 'document' AND type = 'document.delete' AND entity = ? AND entity_id = ? AND status <> 'sent'", [$entity, $id])) {
        return false;
    }
    sdrive_enqueue('document', 'document.delete', $entity, $id, ['title' => (string) $doc['label']]);
    return true;
}

/** Met en file tous les documents qui ne sont pas (ou plus) dans S-Drive. Retourne leur nombre. */
function sdrive_queue_missing(): int
{
    $n = 0;
    foreach (['invoice' => 'invoices', 'commercial' => 'commercial_invoices', 'courrier' => 'courriers'] as $entity => $table) {
        $ids = db_all(
            "SELECT t.id FROM {$table} t LEFT JOIN sdrive_documents d ON d.entity = ? AND d.entity_id = t.id AND d.status = 'synced'
              WHERE d.id IS NULL ORDER BY t.id", [$entity]);
        foreach ($ids as $r) {
            $n += (int) sdrive_queue_document($entity, (int) $r['id']);
        }
    }
    require_once __DIR__ . '/sdrive_vault.php';
    if (sdrive_vault_enabled()) {
        $n += sdrive_vault_queue_all(false);
    }
    require_once __DIR__ . '/sdrive_box.php';
    $n += sdrive_box_queue_all();   // fichiers de la Boîte à documents (si l'option est cochée)
    return $n;
}

/** Vide la file une fois la réponse envoyée au navigateur. */
function sdrive_flush_after_response(): void
{
    static $registered = false;
    if ($registered || PHP_SAPI === 'cli') {
        return;   // en ligne de commande, tools/sdrive-sync.php s'en charge
    }
    $registered = true;
    register_shutdown_function(static function (): void {
        ignore_user_abort(true);
        @set_time_limit(60);
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();   // la page suivante n'attend pas la fin de l'envoi
        }
        $detached = true;
        if (function_exists('fastcgi_finish_request')) {
            @fastcgi_finish_request();
        } elseif (function_exists('litespeed_finish_request')) {
            @litespeed_finish_request();
        } else {
            $detached = false;   // serveur de développement : le navigateur attend, on reste bref
        }
        try {
            sdrive_flush($detached ? 20 : 5);
        } catch (Throwable $e) {
            error_log('[GTC S-Drive] ' . $e->getMessage());
        }
    });
}

/** Heure SQL dans N secondes (fuseau de l'application). */
function sdrive_at(int $seconds): string
{
    return (new DateTimeImmutable('now', new DateTimeZone('Africa/Douala')))->modify(($seconds >= 0 ? '+' : '') . $seconds . ' seconds')->format('Y-m-d H:i:s');
}

/**
 * Envoie ce qui est dû, dans la limite de $seconds. Plusieurs processus peuvent s'exécuter ensemble sans doublon :
 * chaque ligne est réservée avant l'envoi (une réservation abandonnée redevient disponible après 5 minutes).
 * Retourne ['sent' => n, 'failed' => n].
 */
function sdrive_flush(int $seconds = 20, bool $force = false): array
{
    $r = ['sent' => 0, 'failed' => 0];
    if (!sdrive_active() || (!$force && (sdrive_state()['paused_until'] ?? 0) > time())) {
        return $r;
    }
    $end = microtime(true) + $seconds;
    do {
        $rows = sdrive_claim('event', 50);
        if ($rows && !sdrive_send_events($rows, $r)) {
            return $r;
        }
    } while ($rows && microtime(true) < $end);
    while (microtime(true) < $end && ($rows = sdrive_claim('document', 1))) {
        if (!sdrive_send_document($rows[0], $r)) {
            return $r;
        }
    }
    return $r;
}

/** Réserve des lignes dues. */
function sdrive_claim(string $kind, int $limit): array
{
    $mine = [];
    $now  = db_now();
    foreach (db_all("SELECT * FROM sdrive_outbox WHERE kind = ? AND status IN ('pending', 'sending') AND next_attempt_at <= ? ORDER BY id LIMIT " . $limit, [$kind, $now]) as $row) {
        $ok = db_query("UPDATE sdrive_outbox SET status = 'sending', next_attempt_at = ?, attempts = attempts + 1 WHERE id = ? AND status = ? AND attempts = ?",
            [sdrive_at(300), $row['id'], $row['status'], $row['attempts']])->rowCount();
        if ($ok === 1) {
            $row['attempts']++;
            $mine[] = $row;
        }
    }
    return $mine;
}

function sdrive_mark_sent(array $rows, ?string $note = null): void
{
    foreach ($rows as $row) {
        db_query("UPDATE sdrive_outbox SET status = 'sent', sent_at = ?, last_error = ? WHERE id = ?", [db_now(), $note, $row['id']]);
    }
    sdrive_state_save(['last_ok_at' => time(), 'last_error' => '', 'paused_until' => 0, 'remote_paused' => false]);
}

/** Échec : reprogramme (ou abandonne), et suspend brièvement les envois si S-Drive lui-même est en cause. */
function sdrive_mark_failed(array $rows, SdriveException $e): void
{
    foreach ($rows as $row) {
        $giveUp = $e->permanent() || $row['attempts'] >= SDRIVE_MAX_ATTEMPTS;
        $delay  = $e->status === 507 ? 3600 : min(6 * 3600, 15 * 2 ** min(12, (int) $row['attempts'] - 1));
        db_query('UPDATE sdrive_outbox SET status = ?, next_attempt_at = ?, last_error = ? WHERE id = ?',
            [$giveUp ? 'failed' : 'pending', sdrive_at($delay), mb_substr($e->getMessage(), 0, 255), $row['id']]);
    }
    if (!$e->permanent()) {
        sdrive_state_save([
            'last_error' => $e->getMessage(), 'last_error_at' => time(), 'remote_paused' => $e->error === 'paused',
            'paused_until' => time() + (in_array($e->status, [401, 403], true) ? 300 : 20),
        ]);
    }
}

/** Envoie un lot d'événements. false = S-Drive indisponible, inutile de continuer. */
function sdrive_send_events(array $rows, array &$r): bool
{
    $events = array_map(static fn (array $row): array => [
        'id'         => $row['event_id'],
        'type'       => $row['type'],
        'occurredAt' => (new DateTimeImmutable($row['created_at'], new DateTimeZone('Africa/Douala')))->format(DATE_ATOM),
        'data'       => json_decode((string) $row['payload'], false) ?? new stdClass(),
    ], $rows);
    try {
        sdrive_api('POST', '/events', ['json' => ['events' => $events], 'timeout' => 15]);
        sdrive_mark_sent($rows);
        $r['sent'] += count($rows);
        return true;
    } catch (SdriveException $e) {
        // Un événement refusé ne doit pas bloquer les autres : envoi un par un
        if ($e->permanent() && count($rows) > 1) {
            foreach ($rows as $row) {
                if (!sdrive_send_events([$row], $r)) {
                    return false;
                }
            }
            return true;
        }
        sdrive_mark_failed($rows, $e);
        $r['failed'] += count($rows);
        return $e->permanent();
    }
}

/** Dépose le PDF d'un document. false = S-Drive indisponible, inutile de continuer. */
function sdrive_send_document(array $row, array &$r): bool
{
    if ($row['type'] === 'document.delete') {
        return sdrive_send_delete($row, $r);
    }
    $kyc = $row['entity'] === 'kyc_client';
    $box = $row['entity'] === 'box_file';
    try {
        if ($box) {
            require_once __DIR__ . '/sdrive_box.php';
            if (!sdrive_box_enabled()) {   // option décochée entre-temps
                sdrive_mark_sent([$row], 'copie de la Boîte à documents désactivée');
                return true;
            }
            $doc = sdrive_box_file((int) $row['entity_id']);
        } elseif ($kyc) {
            require_once __DIR__ . '/sdrive_vault.php';
            if (!sdrive_vault_enabled()) {   // option désactivée entre-temps
                sdrive_mark_sent([$row], 'transmission de GTC-Vault désactivée');
                return true;
            }
            $doc = sdrive_vault_archive((int) $row['entity_id']);
        } else {
            $doc = sdrive_document_pdf((string) $row['entity'], (int) $row['entity_id']);
        }
    } catch (Throwable $e) {
        sdrive_mark_failed([$row], new SdriveException(($kyc ? 'archive impossible à produire : ' : ($box ? 'fichier de la boîte : ' : 'PDF impossible à produire : ')) . $e->getMessage(), 400));
        $r['failed']++;
        return true;
    }
    if ($doc === null) {
        sdrive_mark_sent([$row], 'document supprimé avant l\'envoi');
        return true;
    }
    $known = db_one('SELECT * FROM sdrive_documents WHERE entity = ? AND entity_id = ?', [$row['entity'], $row['entity_id']]);
    // Un document déjà déposé garde son emplacement (même renommé ou rangé ailleurs dans S-Drive) ;
    // sauf un fichier de la Boîte : son emplacement suit la boîte (renommé ou déplacé dans GTC-Vault)
    $path = $box ? $doc['path'] : ($known['remote_path'] ?? $doc['path']);
    try {
        $f = sdrive_api('PUT', '/files?path=' . rawurlencode($path), ['body' => $doc['pdf'], 'timeout' => 120]);
        if (($f['size'] ?? -1) !== strlen($doc['pdf'])) {
            throw new SdriveException('taille reçue différente', 502);
        }
        $values = [$path, (string) ($f['id'] ?? ''), strlen($doc['pdf']), $doc['label'], db_now()];
        if ($known) {
            db_query("UPDATE sdrive_documents SET remote_path = ?, remote_id = ?, size = ?, label = ?, synced_at = ?, status = 'synced', gone_item = NULL WHERE id = ?", [...$values, $known['id']]);
        } else {
            db_query("INSERT INTO sdrive_documents (remote_path, remote_id, size, label, synced_at, entity, entity_id, status) VALUES (?, ?, ?, ?, ?, ?, ?, 'synced')",
                [...$values, $row['entity'], $row['entity_id']]);
        }
        db_query('UPDATE sdrive_outbox SET payload = ? WHERE id = ?', [json_encode(['title' => $doc['label'], 'path' => $path], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $row['id']]);
        sdrive_mark_sent([$row]);
        $r['sent']++;
        // Dossier KYC supprimé pendant l'envoi : il ne doit pas rester dans S-Drive
        if ($kyc && !db_value('SELECT 1 FROM clients WHERE id = ?', [$row['entity_id']])) {
            sdrive_queue_delete('kyc_client', (int) $row['entity_id']);
        }
        if ($box) {
            // Fichier renommé ou déplacé dans la boîte : l'ancienne copie part à la corbeille de S-Drive
            if ($known && $known['remote_path'] !== $path) {
                try {
                    sdrive_api('DELETE', '/files?path=' . rawurlencode((string) $known['remote_path']), ['timeout' => 20]);
                } catch (SdriveException $e) {
                    if ($e->status !== 404) {
                        error_log('[GTC S-Drive] ancienne copie non retirée (' . $known['remote_path'] . ') : ' . $e->getMessage());
                    }
                }
            }
            // Fichier supprimé de la boîte pendant l'envoi : il ne doit pas rester dans S-Drive
            if (!db_value('SELECT 1 FROM box_files WHERE id = ?', [$row['entity_id']])) {
                sdrive_queue_delete('box_file', (int) $row['entity_id']);
            }
        }
        return true;
    } catch (SdriveException $e) {
        sdrive_mark_failed([$row], $e);
        $r['failed']++;
        return $e->permanent();
    }
}

/** Retire un document de S-Drive (corbeille S-Drive, 30 jours). Déjà absent = réussi. */
function sdrive_send_delete(array $row, array &$r): bool
{
    $doc = db_one('SELECT * FROM sdrive_documents WHERE entity = ? AND entity_id = ?', [$row['entity'], $row['entity_id']]);
    try {
        if ($doc) {
            try {
                sdrive_api('DELETE', '/files?path=' . rawurlencode((string) $doc['remote_path']), ['timeout' => 20]);
            } catch (SdriveException $e) {
                if ($e->status !== 404) {
                    throw $e;
                }
            }
            db_query('DELETE FROM sdrive_documents WHERE id = ?', [$doc['id']]);
        }
        sdrive_mark_sent([$row]);
        $r['sent']++;
        return true;
    } catch (SdriveException $e) {
        sdrive_mark_failed([$row], $e);
        $r['failed']++;
        return $e->permanent();
    }
}

/** PDF et emplacement d'un document, ou null s'il n'existe plus. */
function sdrive_document_pdf(string $entity, int $id): ?array
{
    require_once __DIR__ . '/dashboard.php';
    require_once __DIR__ . '/pdf_export.php';   // générateurs PDF, pdf_export_name()
    $agent = ['id' => 0, 'name' => 'S-Drive', 'role' => 'admin'];
    switch ($entity) {
        case 'invoice':
            $inv = db_one('SELECT * FROM invoices WHERE id = ?', [$id]);
            if (!$inv) {
                return null;
            }
            $date  = (string) ($inv['created_at'] ?: $inv['issue_date']);
            $label = 'Reçu ' . $inv['invoice_number'];
            $name  = pdf_export_name('Recu', (string) $inv['invoice_number']);
            $pdf   = invoice_pdf(print_invoice_data($inv, $agent), 'a4');
            break;
        case 'commercial':
            $inv = cinv_find($id);
            if (!$inv) {
                return null;
            }
            $type  = ['invoice' => 'Facture', 'proforma' => 'Proforma', 'quote' => 'Devis'][$inv['doc_type']] ?? 'Facture';
            $date  = (string) $inv['issue_date'];
            $label = $type . ' ' . $inv['invoice_number'];
            $name  = pdf_export_name($type, (string) $inv['invoice_number']);
            $pdf   = cinv_pdf($inv, $agent['name']);
            break;
        case 'courrier':
            $c = courrier_find($id);
            if (!$c) {
                return null;
            }
            $date  = (string) $c['letter_date'];
            $label = 'Courrier ' . $c['reference'];
            $name  = pdf_export_name('Courrier', (string) $c['reference']);
            $pdf   = courrier_pdf($c, settings_all()['company_name'] ?: GTC_NAME);
            break;
        default:
            return null;
    }
    $t = strtotime($date) ?: time();
    return ['pdf' => $pdf, 'label' => $label, 'path' => SDRIVE_DOCUMENTS[$entity] . '/' . date('Y', $t) . '/' . date('m', $t) . '/' . $name];
}

/** Remet en file les envois abandonnés ou en attente d'un nouvel essai. */
function sdrive_retry_all(): int
{
    sdrive_state_save(['paused_until' => 0]);
    return db_query("UPDATE sdrive_outbox SET status = 'pending', attempts = 0, next_attempt_at = ? WHERE status IN ('failed', 'pending')", [db_now()])->rowCount();
}

/** Espace utilisé dans S-Drive, relu au plus une fois par minute. */
function sdrive_refresh_usage(): void
{
    if (!sdrive_active() || (sdrive_state()['usage_at'] ?? 0) > time() - 60) {
        return;
    }
    sdrive_state_save(['usage_at' => time()]);   // avant l'appel : pas de rafale si S-Drive ne répond pas
    try {
        $s = sdrive_api('GET', '/status', ['timeout' => 8]);
        sdrive_state_save(['usage' => $s['usage'] ?? null, 'name' => (string) ($s['name'] ?? ''), 'folder' => (string) ($s['folder'] ?? ''),
            'scopes' => $s['scopes'] ?? [], 'last_ok_at' => time(), 'last_error' => '', 'remote_paused' => false]);
    } catch (SdriveException $e) {
        sdrive_state_save(['last_error' => $e->getMessage(), 'last_error_at' => time(), 'remote_paused' => $e->error === 'paused']);
    }
}

function sdrive_purge(): void
{
    $limit = sdrive_at(-SDRIVE_HISTORY_DAYS * 86400);
    db_query("DELETE FROM sdrive_outbox WHERE status = 'sent' AND created_at < ?", [$limit]);
    db_query('DELETE FROM sdrive_inbox WHERE received_at < ?', [$limit]);
}

/* ==========================================================================
   Webhooks reçus (S-Drive → GTC)
   ========================================================================== */

/** Signature « t=…,v1=… » valide et récente ? (comparaison en temps constant) */
function sdrive_verify_signature(string $secret, string $body, string $header, ?int $now = null): bool
{
    if ($secret === '' || !preg_match('/^t=(\d{1,12}),v1=([0-9a-f]{64})$/D', $header, $m)) {
        return false;
    }
    if (abs(($now ?? time()) - (int) $m[1]) > SDRIVE_SIGNATURE_TOLERANCE) {
        return false;
    }
    return hash_equals(hash_hmac('sha256', $m[1] . '.' . $body, $secret), $m[2]);
}

/** Traite un webhook vérifié. Retourne false s'il avait déjà été reçu. */
function sdrive_receive(array $msg): bool
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        if (db_value('SELECT 1 FROM sdrive_inbox WHERE delivery_id = ?', [$msg['id']])) {
            $pdo->rollBack();
            return false;
        }
        db_query('INSERT INTO sdrive_inbox (delivery_id, type, payload, received_at) VALUES (?, ?, ?, ?)',
            [$msg['id'], $msg['type'], json_encode($msg['data'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), db_now()]);
        sdrive_apply($msg['type'], $msg['data']);
        $pdo->commit();
    } catch (PDOException $e) {
        $pdo->rollBack();
        if (in_array($e->getCode(), ['23000', 23000], true)) {
            return false;   // reçu deux fois au même instant
        }
        throw $e;
    }
    return true;
}

/** Répercute un changement de S-Drive sur le suivi des documents. */
function sdrive_apply(string $type, array $data): void
{
    $patch = ['webhook_at' => time()];
    if ($type === 'integration.paused') {
        $patch['remote_paused'] = true;
    } elseif ($type === 'integration.resumed') {
        $patch += ['remote_paused' => false, 'paused_until' => 0, 'last_error' => ''];
    }
    sdrive_state_save($patch);

    $item = is_array($data['item'] ?? null) ? $data['item'] : [];
    $id   = (string) ($item['id'] ?? '');
    if (!str_starts_with($type, 'file.') || $id === '') {
        return;
    }
    $isFolder = ($item['kind'] ?? '') === 'folder';
    $path     = isset($item['path']) && is_string($item['path']) ? $item['path'] : null;
    $previous = isset($data['previousPath']) && is_string($data['previousPath']) ? $data['previousPath'] : null;

    // Documents concernés : le fichier lui-même, ou tout ce que contient le dossier (« » = dossier racine de la connexion)
    $where = function (?string $base) use ($isFolder, $id): array {
        if (!$isFolder) {
            return ['remote_id = ?', [$id]];
        }
        $prefix = $base === null || $base === '' ? '' : $base . '/';
        return ['SUBSTR(remote_path, 1, ' . mb_strlen($prefix) . ') = ?', [$prefix]];
    };

    switch ($type) {
        case 'file.trashed':
        case 'file.deleted':
            [$w, $p] = $where($path);
            db_query("UPDATE sdrive_documents SET status = 'missing', gone_item = ? WHERE {$w} AND status = 'synced'", [$id, ...$p]);
            break;
        case 'file.restored':
            // Seulement ce qui avait disparu avec CET élément (pas un fichier jeté séparément)
            db_query("UPDATE sdrive_documents SET status = 'synced', gone_item = NULL WHERE gone_item = ?", [$id]);
            if (!$isFolder && $path !== null && $path !== '') {
                db_query('UPDATE sdrive_documents SET remote_path = ? WHERE remote_id = ?', [$path, $id]);
            }
            break;
        case 'file.moved':
            if ($path === null) {   // sorti du dossier de la connexion
                [$w, $p] = $where($previous);
                db_query("UPDATE sdrive_documents SET status = 'missing', gone_item = ? WHERE {$w} AND status = 'synced'", [$id, ...$p]);
            } elseif (!$isFolder) {
                db_query("UPDATE sdrive_documents SET remote_path = ?, status = 'synced', gone_item = NULL WHERE remote_id = ?", [$path, $id]);
            } elseif ($previous !== null && $previous !== '' && $path !== '') {
                [$w, $p] = $where($previous);
                foreach (db_all("SELECT id, remote_path FROM sdrive_documents WHERE {$w}", $p) as $d) {
                    db_query('UPDATE sdrive_documents SET remote_path = ? WHERE id = ?', [$path . mb_substr($d['remote_path'], mb_strlen($previous)), $d['id']]);
                }
            }
            break;
    }
}

/* ==========================================================================
   Affichage (dashboard/sdrive.php, dashboard/sdrive-api.php)
   ========================================================================== */

const SDRIVE_INBOX_LABELS = [
    'ping'                => 'Test de connexion reçu',
    'file.created'        => 'Fichier ajouté dans S-Drive',
    'file.updated'        => 'Fichier remplacé dans S-Drive',
    'file.moved'          => 'Fichier déplacé ou renommé',
    'file.trashed'        => 'Mis à la corbeille dans S-Drive',
    'file.restored'       => 'Restauré dans S-Drive',
    'file.deleted'        => 'Supprimé définitivement de S-Drive',
    'integration.paused'  => 'Connexion mise en pause par S-Drive',
    'integration.resumed' => 'Connexion reprise par S-Drive',
];

/** [ton du badge, libellé, explication] de la connexion. */
function sdrive_health(): array
{
    $s = sdrive_state();
    if (!sdrive_connected()) {
        return ['muted', 'Non connecté', 'Collez un code de connexion pour relier le Dashboard à S-Drive.'];
    }
    if (sdrive_setting('sdrive_enabled', '1') !== '1') {
        return ['muted', 'Envois suspendus', 'Les opérations ne sont plus transmises tant que les envois sont suspendus.'];
    }
    if (!empty($s['remote_paused'])) {
        return ['warning', 'En pause', 'La connexion a été mise en pause dans S-Drive ; les envois reprendront ensuite.'];
    }
    if (($s['last_error'] ?? '') !== '') {
        return ['danger', 'Erreur', (string) $s['last_error']];
    }
    if (empty($s['webhook_at'])) {
        return ['warning', 'Connecté, retour non vérifié', 'Les envois fonctionnent, mais aucun webhook de S-Drive n\'est encore arrivé.'];
    }
    return ['success', 'Connecté', 'Les deux sens fonctionnent.'];
}

/** Taille lisible (Ko, Mo, Go). */
function sdrive_size(int $bytes): string
{
    foreach ([['Go', 1073741824], ['Mo', 1048576]] as [$unit, $n]) {
        if ($bytes >= $n) {
            return number_format($bytes / $n, 1, ',', ' ') . ' ' . $unit;
        }
    }
    return number_format($bytes / 1024, 0, ',', ' ') . ' Ko';
}

/** Chiffres de la page. */
function sdrive_numbers(): array
{
    $q = array_column(db_all('SELECT status, COUNT(*) AS n FROM sdrive_outbox GROUP BY status'), 'n', 'status');
    $d = array_column(db_all('SELECT status, COUNT(*) AS n FROM sdrive_documents GROUP BY status'), 'n', 'status');
    $u = sdrive_state()['usage'] ?? null;
    return [
        'pending' => (int) ($q['pending'] ?? 0) + (int) ($q['sending'] ?? 0),
        'failed'  => (int) ($q['failed'] ?? 0),
        'synced'  => (int) ($d['synced'] ?? 0),
        'missing' => (int) ($d['missing'] ?? 0),
        'used'    => isset($u['used']) ? (int) $u['used'] : null,
        'quota'   => isset($u['quota']) ? (int) $u['quota'] : null,
    ];
}

/** Derniers échanges, dans les deux sens, du plus récent au plus ancien. */
function sdrive_feed(int $limit = 40): array
{
    $out = [];
    foreach (db_all('SELECT * FROM sdrive_outbox ORDER BY id DESC LIMIT ' . $limit) as $r) {
        $p = json_decode((string) $r['payload'], true) ?: [];
        $title = (string) ($p['title'] ?? '');
        if ($r['kind'] === 'document') {
            $title = $title !== '' ? $title : (ACTIVITY_ENTITIES[$r['entity']] ?? $r['entity']) . ' n° ' . $r['entity_id'];
            $what  = match ($r['entity']) { 'kyc_client' => 'Archive chiffrée', 'box_file' => 'Fichier', default => 'PDF' };
            if ($r['entity'] === 'box_file' && ($p['title'] ?? '') === '') {
                $title = 'Boîte : ' . (string) (db_value('SELECT nom FROM box_files WHERE id = ?', [$r['entity_id']]) ?? 'fichier n° ' . $r['entity_id']);
            }
            $title = ($r['type'] === 'document.delete' ? ($r['status'] === 'sent' ? 'Retiré de S-Drive' : 'À retirer de S-Drive')
                : $what . ($r['status'] === 'sent' ? ($what === 'Archive chiffrée' ? ' déposée' : ' déposé') : ' à déposer')) . ' · ' . $title;
        }
        $out[] = [
            'id' => 'o' . $r['id'], 'dir' => 'out', 'at' => $r['sent_at'] ?: $r['created_at'], 'title' => $title ?: $r['type'],
            'detail' => $r['last_error'] ?: (string) ($p['path'] ?? ''),
            'icon' => $r['kind'] === 'document' ? 'file' : 'send',
            'badge' => match ($r['status']) {
                'sent' => ['success', 'Envoyé'], 'failed' => ['danger', 'Échec'],
                default => ['warning', (int) $r['attempts'] > 0 ? 'Essai ' . $r['attempts'] : 'En attente'],
            },
        ];
    }
    foreach (db_all('SELECT * FROM sdrive_inbox ORDER BY id DESC LIMIT ' . $limit) as $r) {
        $p = json_decode((string) $r['payload'], true) ?: [];
        $out[] = [
            'id' => 'i' . $r['id'], 'dir' => 'in', 'at' => $r['received_at'], 'title' => SDRIVE_INBOX_LABELS[$r['type']] ?? $r['type'],
            'detail' => (string) (($p['item']['path'] ?? '') ?: ($p['item']['name'] ?? '')),
            'icon' => 'inbox', 'badge' => ['info', 'Reçu'],
        ];
    }
    usort($out, static fn (array $a, array $b): int => [$b['at'], $b['id']] <=> [$a['at'], $a['id']]);
    return array_slice($out, 0, $limit);
}

function sdrive_feed_html(): string
{
    $html = '';
    foreach (sdrive_feed() as $l) {
        $html .= '<li class="sdrive-feed__item"><span class="sdrive-feed__icon sdrive-feed__icon--' . $l['dir'] . '">' . icon($l['icon']) . '</span>'
            . '<div class="sdrive-feed__text"><strong>' . e($l['title']) . '</strong>' . ($l['detail'] !== '' ? '<small>' . e($l['detail']) . '</small>' : '') . '</div>'
            . '<time class="sdrive-feed__time">' . e(fdate($l['at'], true)) . '</time>'
            . '<span class="badge badge--' . $l['badge'][0] . '">' . e($l['badge'][1]) . '</span></li>';
    }
    return $html !== '' ? $html : '<li class="empty">Aucun échange pour l\'instant.</li>';
}
