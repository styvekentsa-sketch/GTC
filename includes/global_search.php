<?php
/**
 * Recherche globale du Dashboard (palette « Ctrl + K », barre du Hub) : une saisie, plusieurs tables.
 *
 *   Clients GTC-Vault     clients              nom, téléphone, N° CNI / passeport / RCCM   → vault/client.php?uuid=
 *   Reçus de caisse       invoices             N° de reçu, client, téléphone, N° de pièce, date → invoices.php?action=view&id=
 *   Factures              commercial_invoices  N° de facture, client, téléphone, N° pièce, date → invoices-list.php?action=edit&id=
 *   Suivi des colis       shipments            N° de suivi, réf. transporteur, client      → shipments.php?id=
 *   Boîte à documents     box_files, box_folders  nom, nom d'origine, tiers, nature, note, dossier, date
 *                                              → vault/boite.php?f=<dossier>&voir=<fichier> (aperçu ouvert directement)
 *   Modules               (liste du rôle)      nom du module                               → page du module
 *
 * Optimisations :
 *   - accents et majuscules ignorés (« recu » trouve « Reçu », « etienne » trouve « Étienne ») : collation utf8mb4_unicode_ci
 *     sous MySQL, fonction gtc_fold() sous SQLite (includes/db.php) ;
 *   - N° saisis sans tirets ni espaces (« GTC20240012 » trouve « GTC-2024-0012 »), téléphone saisi avec ou sans espaces ;
 *   - date saisie (« 12/05/2024 », « 2024-05-12 ») : reçus, factures et documents de ce jour ;
 *   - pertinence : N° exact, puis début du N° / du nom, puis le plus récent ; la catégorie qui contient le N° exact passe en tête.
 *
 * Chaque catégorie n'est interrogée que si le compte ouvre la page correspondante (un caissier ne voit jamais un dossier KYC
 * qu'il ne pourrait pas ouvrir ; la Boîte suit le droit « Consulter la Boîte à documents » de vault/acces.php).
 * Requêtes préparées, LIKE échappé, 5 résultats par catégorie (+ nombre total et lien « Voir tout » vers la page filtrée).
 * Appelé par dashboard/search-api.php (JSON) ; l'interface est dans assets/js/global-search.js.
 */
declare(strict_types=1);

require_once __DIR__ . '/commercial_invoices.php';   // CINV_TYPES, CINV_STATUSES (+ includes/kyc_link.php)
require_once __DIR__ . '/shipments.php';
require_once __DIR__ . '/vault_box.php';             // BOX_KINDS, box_trail(), vault_size()

const GS_PER_CATEGORY = 5;
const GS_MIN_LENGTH   = 2;
const GS_MAX_LENGTH   = 80;

/** Mots de la recherche (5 au plus, sans doublon). */
function gs_words(string $q): array
{
    return array_slice(array_values(array_unique(array_filter(preg_split('/\s+/u', trim($q)) ?: [], fn ($w) => $w !== ''))), 0, 5);
}

/** Motif LIKE échappé (« ! » comme caractère d'échappement), replié sans accents sous SQLite. */
function gs_like(string $word, string $before = '%', string $after = '%'): string
{
    $w = DB_DRIVER === 'mysql' ? $word : db_fold($word);
    return $before . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $w) . $after;
}

/** Colonne comparée sans accents ni majuscules (MySQL : la collation s'en charge déjà). */
function gs_col(string $col): string
{
    return DB_DRIVER === 'mysql' ? $col : "gtc_fold({$col})";
}

/** Date saisie seule (« 12/05/2024 », « 12-05-2024 », « 2024-05-12 ») → « 2024-05-12 », sinon null. */
function gs_date(string $q): ?string
{
    if (preg_match('#^(\d{1,2})[/.-](\d{1,2})[/.-](\d{4})$#', $q, $m)) {
        [$d, $mo, $y] = [(int) $m[1], (int) $m[2], (int) $m[3]];
    } elseif (preg_match('#^(\d{4})-(\d{1,2})-(\d{1,2})$#', $q, $m)) {
        [$y, $mo, $d] = [(int) $m[1], (int) $m[2], (int) $m[3]];
    } else {
        return null;
    }
    return checkdate($mo, $d, $y) ? sprintf('%04d-%02d-%02d', $y, $mo, $d) : null;
}

/** N° saisi d'un seul bloc, réduit à ses lettres et chiffres (« gtc-2024-0012 » → « GTC20240012 ») ; null sinon. */
function gs_compact(string $q): ?string
{
    if (preg_match('/\s/u', $q)) {
        return null;
    }
    $c = strtoupper((string) preg_replace('/[^A-Za-z0-9]+/', '', $q));
    return strlen($c) >= 4 && preg_match('/\d/', $c) ? $c : null;
}

/**
 * Condition de recherche. Retourne [sql, paramètres].
 *   - chaque mot apparaît dans au moins une des $columns ;
 *   - ou $opt['phone'] contient les chiffres saisis (4 au moins), espaces et tirets ignorés ;
 *   - ou $opt['code'] (N° de reçu, de suivi…) contient le N° saisi sans ses séparateurs ;
 *   - ou $opt['date'] est le jour saisi.
 */
function gs_where(array $words, array $columns, string $q, array $opt = []): array
{
    $and = [];
    $params = [];
    foreach ($words as $w) {
        $like = gs_like($w);
        $or = [];
        foreach ($columns as $col) {
            $or[] = gs_col($col) . " LIKE ? ESCAPE '!'";
            $params[] = $like;
        }
        $and[] = '(' . implode(' OR ', $or) . ')';
    }
    $sql = '(' . implode(' AND ', $and) . ')';
    $digits = preg_replace('/\D+/', '', $q);
    if (!empty($opt['phone']) && strlen($digits) >= 4 && !preg_match('/[A-Za-z]/', $q)) {
        $sql .= " OR REPLACE(REPLACE(REPLACE({$opt['phone']}, ' ', ''), '-', ''), '.', '') LIKE ?";
        $params[] = '%' . $digits . '%';
    }
    if (!empty($opt['code']) && ($c = gs_compact($q)) !== null) {
        $sql .= " OR REPLACE(REPLACE(REPLACE(UPPER({$opt['code']}), '-', ''), ' ', ''), '/', '') LIKE ?";
        $params[] = '%' . $c . '%';
    }
    if (!empty($opt['date']) && ($day = gs_date($q)) !== null) {
        $sql .= " OR {$opt['date']} = ?";
        $params[] = $day;
    }
    return ['(' . $sql . ')', $params];
}

/** Tri par pertinence : N° / nom égal à la saisie, puis qui commence par la saisie. Retourne [sql, paramètres]. */
function gs_rank(string $col, string $q): array
{
    return ['CASE WHEN ' . gs_col($col) . " LIKE ? ESCAPE '!' THEN 0 WHEN " . gs_col($col) . " LIKE ? ESCAPE '!' THEN 1 ELSE 2 END",
            [gs_like($q, '', ''), gs_like($q, '', '%')]];
}

/** Le N° trouvé est-il exactement celui saisi (avec ou sans séparateurs) ? */
function gs_is_exact(string $value, string $q): bool
{
    $norm = fn (string $s) => strtoupper((string) preg_replace('/[^A-Za-z0-9]+/', '', $s));
    return $value !== '' && (strcasecmp($value, $q) === 0 || ($norm($q) !== '' && $norm($value) === $norm($q) && preg_match('/\d/', $q)));
}

/** Résultats de la recherche, par catégorie, pour le compte connecté. */
function gs_search(string $q, array $user): array
{
    $q = trim((string) preg_replace('/\s+/u', ' ', mb_substr($q, 0, GS_MAX_LENGTH)));
    $words = gs_words($q);
    $role = (string) ($user['role'] ?? '');
    $ops  = in_array($role, OPERATION_ROLES, true);
    $scopes = gs_scopes($user);
    if (mb_strlen($q) < GS_MIN_LENGTH || !$words) {
        return ['query' => $q, 'total' => 0, 'categories' => [], 'scopes' => $scopes];
    }
    $categories = [];
    $n = GS_PER_CATEGORY;
    $enc = rawurlencode($q);
    $vault = vault_url() !== null;

    // ---------- Clients GTC-Vault (rôles du coffre-fort uniquement : la fiche montre les pièces d'identité) ----------
    if ($vault && vault_can('access', $user)) {
        [$where, $params] = gs_where($words, ['nom_complet', 'telephone', 'numero_identifiant', 'email'], $q, ['phone' => 'telephone', 'code' => 'numero_identifiant']);
        $count = (int) db_value("SELECT COUNT(*) FROM clients WHERE {$where}", $params);
        if ($count) {
            [$rank, $rp] = gs_rank('nom_complet', $q);
            // Dossiers archivés aussi trouvés (badge « Archivé »), après les dossiers actifs
            $rows = db_all("SELECT id, uuid, type_client, nom_complet, telephone, email, adresse, numero_identifiant, archived_at, review_status
                            FROM clients WHERE {$where}
                            ORDER BY CASE WHEN archived_at IS NULL THEN 0 ELSE 1 END, {$rank}, nom_complet LIMIT {$n}", array_merge($params, $rp));
            $docs = kyc_doc_types(array_column($rows, 'id'));
            $items = [];
            $exact = false;
            foreach ($rows as $r) {
                $c = kyc_client_public($r, $docs[(int) $r['id']] ?? []);
                $exact = $exact || gs_is_exact((string) $r['numero_identifiant'], $q);
                $items[] = [
                    'title' => $c['name'],
                    'sub'   => implode(' · ', array_filter([$c['typeLabel'], $c['phone'], $c['idNumber'] !== '' ? $c['idLabel'] . ' ' . $c['idNumber'] : ''])),
                    'badge' => $r['archived_at'] !== null ? ['label' => 'Archivé', 'tone' => 'muted']
                        : ['label' => ['complete' => 'KYC complet', 'incomplete' => 'KYC incomplet', 'pending' => 'KYC provisoire'][$c['status']], 'tone' => KYC_LINK_STATES[$c['status']]['tone']],
                    'url'   => 'vault/client.php?uuid=' . rawurlencode($c['uuid']),
                ];
            }
            $categories[] = ['key' => 'clients', 'label' => 'Clients GTC-Vault', 'icon' => icon('vault'), 'exact' => $exact,
                             'count' => $count, 'items' => $items, 'more' => 'vault/clients.php?q=' . $enc];
        }
    }

    if ($ops) {
        // ---------- Reçus de caisse ----------
        [$where, $params] = gs_where($words, ['invoice_number', 'client_name', 'client_phone', 'client_id_number'], $q,
                                     ['phone' => 'client_phone', 'code' => 'invoice_number', 'date' => 'issue_date']);
        $count = (int) db_value("SELECT COUNT(*) FROM invoices WHERE {$where}", $params);
        if ($count) {
            [$rank, $rp] = gs_rank('invoice_number', $q);
            $items = [];
            $exact = false;
            foreach (db_all("SELECT id, invoice_number, client_name, operation_type, receipt_mode, amount_given, source_currency, amount_received, target_currency, status, kyc_status, created_at, issue_date
                             FROM invoices WHERE {$where} ORDER BY {$rank}, id DESC LIMIT {$n}", array_merge($params, $rp)) as $r) {
                $exact = $exact || gs_is_exact((string) $r['invoice_number'], $q);
                $items[] = [
                    'title' => $r['invoice_number'],
                    'sub'   => $r['client_name'] . ' · ' . (OPERATION_TYPES[$r['operation_type']] ?? $r['operation_type']) . ' · ' . fdate($r['created_at'] ?: $r['issue_date']),
                    'meta'  => invoice_list_amount($r),
                    'badge' => isset(INVOICE_STATUSES[$r['status']]) ? INVOICE_STATUSES[$r['status']] : null,
                    'url'   => 'invoices.php?action=view&id=' . (int) $r['id'],
                ];
            }
            $categories[] = ['key' => 'receipts', 'label' => 'Reçus de caisse', 'icon' => icon('receipt'), 'exact' => $exact,
                             'count' => $count, 'items' => $items, 'more' => 'invoices.php?action=list&q=' . $enc];
        }

        // ---------- Factures commerciales, proformas, devis ----------
        [$where, $params] = gs_where($words, ['invoice_number', 'client_name', 'client_phone', 'client_id_number'], $q,
                                     ['phone' => 'client_phone', 'code' => 'invoice_number', 'date' => 'issue_date']);
        $count = (int) db_value("SELECT COUNT(*) FROM commercial_invoices WHERE {$where}", $params);
        if ($count) {
            [$rank, $rp] = gs_rank('invoice_number', $q);
            $items = [];
            $exact = false;
            foreach (db_all("SELECT id, invoice_number, doc_type, client_name, total, currency, status, issue_date
                             FROM commercial_invoices WHERE {$where} ORDER BY {$rank}, issue_date DESC, id DESC LIMIT {$n}", array_merge($params, $rp)) as $r) {
                $exact = $exact || gs_is_exact((string) $r['invoice_number'], $q);
                $items[] = [
                    'title' => $r['invoice_number'],
                    'sub'   => (CINV_TYPES[$r['doc_type']]['label'] ?? 'Facture') . ' · ' . $r['client_name'] . ' · ' . fdate($r['issue_date']),
                    'meta'  => money($r['total'], $r['currency']),
                    'badge' => CINV_STATUSES[$r['status']] ?? null,
                    'url'   => 'invoices-list.php?action=edit&id=' . (int) $r['id'],
                ];
            }
            $categories[] = ['key' => 'commercial', 'label' => 'Factures', 'icon' => icon('file'), 'exact' => $exact,
                             'count' => $count, 'items' => $items, 'more' => 'invoices-list.php?q=' . $enc];
        }

        // ---------- Suivi des colis ----------
        [$where, $params] = gs_where($words, ['tracking_number', 'carrier_reference', 'client_name', 'client_phone'], $q,
                                     ['phone' => 'client_phone', 'code' => 'tracking_number']);
        $count = (int) db_value("SELECT COUNT(*) FROM shipments WHERE {$where}", $params);
        if ($count) {
            [$rank, $rp] = gs_rank('tracking_number', $q);
            $items = [];
            $exact = false;
            foreach (db_all("SELECT id, tracking_number, carrier_reference, client_name, transport_mode, origin, destination, status
                             FROM shipments WHERE {$where} ORDER BY {$rank}, id DESC LIMIT {$n}", array_merge($params, $rp)) as $r) {
                $exact = $exact || gs_is_exact((string) $r['tracking_number'], $q) || gs_is_exact((string) $r['carrier_reference'], $q);
                $route = implode(' → ', array_filter([(string) $r['origin'], (string) $r['destination']]));
                $items[] = [
                    'title' => $r['tracking_number'],
                    'sub'   => implode(' · ', array_filter([$r['client_name'], SHIPMENT_MODES[$r['transport_mode']] ?? '', $route])),
                    'badge' => isset(SHIPMENT_STATUSES[$r['status']]) ? ['label' => SHIPMENT_STATUSES[$r['status']]['label'], 'tone' => SHIPMENT_STATUSES[$r['status']]['tone']] : null,
                    'url'   => 'shipments.php?id=' . (int) $r['id'],
                ];
            }
            $categories[] = ['key' => 'shipments', 'label' => 'Suivi des colis', 'icon' => icon('ship'), 'exact' => $exact,
                             'count' => $count, 'items' => $items, 'more' => 'shipments.php?q=' . $enc];
        }
    }

    // ---------- Boîte à documents (droit « Consulter la Boîte à documents ») ----------
    if ($vault && vault_can('box', $user)) {
        try {
            if ($box = gs_box($q, $words)) {
                $categories[] = $box;
            }
        } catch (Throwable $e) {   // tables de la boîte absentes ou illisibles : le reste de la recherche reste disponible
            error_log('[Recherche globale] Boîte à documents : ' . $e->getMessage());
        }
    }

    // ---------- Modules (navigation rapide) ----------
    $needle = db_fold($q);
    $items = [];
    foreach (dash_modules() as $m) {
        $hay = db_fold($m['label'] . ' ' . $m['title'] . ' ' . ($m['desc'] ?? '') . ' ' . ($m['tag'] ?? ''));
        if (str_contains($hay, $needle)) {
            $items[] = ['title' => $m['title'], 'sub' => $m['desc'] ?? '', 'url' => $m['href'], 'icon' => icon($m['icon'])];
        }
    }
    if ($items) {
        $categories[] = ['key' => 'modules', 'label' => 'Modules', 'icon' => icon('grid'), 'exact' => false,
                         'count' => count($items), 'items' => array_slice($items, 0, $n), 'more' => null];
    }

    // La catégorie qui contient le N° exact passe en tête (tri stable : l'ordre habituel est gardé pour les autres)
    usort($categories, fn ($a, $b) => (int) $b['exact'] <=> (int) $a['exact']);

    $total = array_sum(array_column($categories, 'count'));
    return ['query' => $q, 'total' => $total, 'categories' => $categories, 'scopes' => $scopes];
}

/** Catégorie « Boîte à documents » : dossiers (2 au plus) puis fichiers, 5 résultats en tout ; null si rien ne correspond. */
function gs_box(string $q, array $words): ?array
{
    $n = GS_PER_CATEGORY;
    $day = fn (?string $d) => $d && preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $d, $m) ? "{$m[3]}/{$m[2]}/{$m[1]}" : '';
    $path = fn (?int $id) => $id === null ? 'Racine de la boîte' : implode(' › ', array_column(box_trail($id), 'nom'));

    // Fichiers : nom, nom d'origine, tiers, note, nature (« facture », « reçu »…), dossier, date du document
    [$fWhere, $fParams] = gs_where($words, ['f.nom', 'f.nom_original', 'f.tiers', 'f.note', 'f.nature', 'd.nom', 'f.date_document'], $q, ['date' => 'f.date_document']);
    $from = 'FROM box_files f LEFT JOIN box_folders d ON d.id = f.folder_id WHERE ' . $fWhere;
    $fileCount = (int) db_value("SELECT COUNT(*) {$from}", $fParams);

    // Dossiers : nom, note
    [$dWhere, $dParams] = gs_where($words, ['nom', 'note'], $q);
    $folderCount = (int) db_value("SELECT COUNT(*) FROM box_folders WHERE {$dWhere}", $dParams);
    if (!$fileCount && !$folderCount) {
        return null;
    }

    $items = [];
    $folderRows = $folderCount ? db_all("SELECT id, uuid, parent_id, nom FROM box_folders WHERE {$dWhere} ORDER BY nom LIMIT " . ($fileCount ? 2 : $n), $dParams) : [];
    if ($folderRows) {
        // Nombre de fichiers de chaque dossier trouvé, sous-dossiers compris
        $perFolder = [];
        foreach (db_all('SELECT folder_id, COUNT(*) AS n FROM box_files WHERE folder_id IS NOT NULL GROUP BY folder_id') as $r) {
            $perFolder[(int) $r['folder_id']] = (int) $r['n'];
        }
        foreach ($folderRows as $r) {
            $files = array_sum(array_map(fn ($id) => $perFolder[$id] ?? 0, box_subtree((int) $r['id'])));
            $parent = $r['parent_id'] === null ? null : (int) $r['parent_id'];
            $items[] = [
                'title' => $r['nom'],
                'sub'   => 'Dossier · ' . $path($parent) . ' · ' . ($files ? $files . ' fichier' . ($files > 1 ? 's' : '') : 'vide'),
                'icon'  => gs_folder_icon(),
                'url'   => 'vault/boite.php?f=' . rawurlencode($r['uuid']),
            ];
        }
    }

    if ($fileCount) {
        [$rank, $rp] = gs_rank('f.nom', $q);
        $rows = db_all("SELECT f.uuid, f.folder_id, f.nom, f.nature, f.date_document, f.tiers, f.taille_fichier, f.mime_type, d.uuid AS folder_uuid
                        {$from} ORDER BY {$rank}, CASE WHEN f.date_document IS NULL THEN 1 ELSE 0 END, f.date_document DESC, f.id DESC
                        LIMIT " . ($n - count($items)), array_merge($fParams, $rp));
        foreach ($rows as $r) {
            $pdf = $r['mime_type'] === 'application/pdf';
            $items[] = [
                'title' => $r['nom'],
                'sub'   => implode(' · ', array_unique(array_filter([   // sans doublon (tiers = nom du dossier, fréquent)
                    $r['nature'] ? (BOX_KINDS[$r['nature']] ?? '') : 'À classer',
                    (string) $r['tiers'],
                    $day($r['date_document']),
                    $path($r['folder_id'] === null ? null : (int) $r['folder_id']),
                ]))),
                'meta'  => vault_size((int) $r['taille_fichier']),
                'badge' => ['label' => $pdf ? 'PDF' : 'Image', 'tone' => 'muted'],
                'icon'  => $pdf ? vault_icon('pdf') : icon('image'),
                'url'   => 'vault/boite.php?' . http_build_query(array_filter(['f' => $r['folder_uuid'], 'voir' => $r['uuid']])),
            ];
        }
    }

    return ['key' => 'box', 'label' => 'Boîte à documents', 'icon' => icon('archive'), 'exact' => false,
            'count' => $fileCount + $folderCount, 'items' => $items, 'more' => 'vault/boite.php?q=' . rawurlencode($q)];
}

/** Icône « dossier » (même trait que includes/icons.php). */
function gs_folder_icon(): string
{
    return '<svg class="icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M3 7.5A1.5 1.5 0 0 1 4.5 6h4.2l2 2h8.8A1.5 1.5 0 0 1 21 9.5v8a1.5 1.5 0 0 1-1.5 1.5h-15A1.5 1.5 0 0 1 3 17.5z"/></svg>';
}

/** Ce que le compte peut chercher (texte d'aide de la palette et message « aucun résultat »). */
function gs_scopes(array $user): array
{
    $role = (string) ($user['role'] ?? '');
    $vault = vault_url() !== null;
    $scopes = [];
    if ($vault && vault_can('access', $user)) {
        $scopes[] = 'clients GTC-Vault (nom, téléphone, N° CNI / RCCM)';
    }
    if (in_array($role, OPERATION_ROLES, true)) {
        array_push($scopes, 'reçus de caisse et factures (N°, client, téléphone ou date)', 'colis (N° de suivi)');
    }
    if ($vault && vault_can('box', $user)) {
        $scopes[] = 'Boîte à documents (nom, tiers, nature, dossier ou date)';
    }
    $scopes[] = 'modules';
    return $scopes;
}
