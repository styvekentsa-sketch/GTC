<?php
/**
 * GTC-Vault — Dossier sur documents : inscrire un client (entreprise ou particulier) à partir de ses documents
 *
 * Cas d'usage : la direction transmet des liasses scannées — factures, notes de débit, reçus, preuves de virement,
 * RIB, contrats / MOU — d'entreprises (camerounaises ou étrangères) ou de particuliers, sans RCCM ni pièce d'identité.
 * Le dossier ne peut donc pas être « vérifié » d'emblée :
 *   - il est créé PROVISOIRE (review_status = 'pending', review_source = 'pieces_commerciales') : il apparaît dans
 *     l'onglet « À vérifier » du répertoire, avec la liste des pièces manquantes ;
 *   - les documents sont archivés comme pièces du dossier (type « autre », libellé « Facture », « RIB »…) ;
 *   - seul le nom est obligatoire ; téléphone, N° d'identification (RCCM, RCS, SIRET, TVA, NIU…), e-mail et adresse
 *     sont repris des documents quand ils y figurent. Lecture DANS LE NAVIGATEUR : texte des PDF (PDF.js) et, pour les
 *     scans et photos, reconnaissance de caractères (Tesseract, hébergé dans assets/tesseract) — aucun document
 *     n'est envoyé à un service extérieur ;
 *   - client déjà connu (même nom, téléphone ou N°) : les documents sont AJOUTÉS à son dossier au lieu d'en créer un
 *     second, et ses champs vides sont complétés (jamais écrasés) ;
 *   - « Saisir un autre client après l'enregistrement » : le formulaire revient vide pour enchaîner.
 *
 * Taille : jusqu'à BIZ_FILE_CAP par fichier et BIZ_TOTAL_CAP par envoi, dans la limite des réglages PHP du serveur
 * (dashboard/vault/.user.ini les relève pour les liasses scannées).
 * Contrôle en direct des doublons : GET ?check=1&nom=…&tel=…&ident=… (JSON, lecture seule).
 * Sécurité : connexion + rôle VAULT_ROLES, jeton CSRF, type réel des fichiers (finfo), stockage hors web,
 * transaction (fichiers effacés si l'enregistrement échoue), journal d'activité + journal de sécurité KYC.
 */
declare(strict_types=1);

require_once __DIR__ . '/../../includes/vault.php';
require_once __DIR__ . '/../../includes/kyc_link.php';
require_once __DIR__ . '/../../includes/settings.php';   // identifiants de GTC, écartés des valeurs repérées

const BIZ_FILE_CAP  = 20 * 1024 * 1024;   // liasse scannée de plusieurs pages
const BIZ_TOTAL_CAP = 60 * 1024 * 1024;
const BIZ_FILES_CAP = 15;
/** Nature d'un document → libellé enregistré (client_documents.libelle, type_document = 'autre'). */
const BIZ_KINDS = [
    'facture'    => 'Facture',
    'note_debit' => 'Note de débit',
    'recu'       => 'Reçu',
    'paiement'   => 'Preuve de paiement / virement',
    'rib'        => 'RIB (relevé d\'identité bancaire)',
    'contrat'    => 'Contrat / MOU',
    'devis'      => 'Devis / bon de commande',
    'lot'        => 'Lot de documents (factures, paiements…)',
    'autre'      => 'Autre document',
];
const BIZ_SOURCE = 'pieces_commerciales';
const BIZ_TYPES  = ['entreprise' => 'Entreprise', 'particulier' => 'Particulier'];

/** Valeur d'un réglage PHP de taille (« 25M », « 1G »…) en octets ; 0 = illimité. */
function biz_ini_bytes(string $key): int
{
    $v = trim((string) ini_get($key));
    $n = (int) $v;
    return match (strtoupper(substr($v, -1))) { 'G' => $n << 30, 'M' => $n << 20, 'K' => $n << 10, default => $n };
}
// Limites réelles : plafond de la page, ramené aux réglages du serveur
$postMax  = biz_ini_bytes('post_max_size');
$maxFile  = min(BIZ_FILE_CAP, biz_ini_bytes('upload_max_filesize') ?: BIZ_FILE_CAP);
$maxTotal = min(BIZ_TOTAL_CAP, $postMax ? $postMax - 256 * 1024 : BIZ_TOTAL_CAP);
$maxFiles = min(BIZ_FILES_CAP, (int) ini_get('max_file_uploads') ?: BIZ_FILES_CAP);
$mb = fn (int $b) => str_replace('.', ',', (string) round($b / 1048576, $b < 10485760 ? 1 : 0)) . ' Mo';

$isCheck = ($_GET['check'] ?? '') === '1';
$user    = vault_guard($isCheck ? 'json' : false, 'create');   // droit « Créer et compléter des dossiers »
$userId  = (int) $user['id'];
$csrf    = vault_csrf();

/**
 * Nom ramené à l'essentiel, pour comparer : majuscules sans accents, mots seuls ; lettres isolées regroupées
 * (« S.A. » → « SA »), formes juridiques et civilités retirées. « PRINTPAK S.A. » = « Printpak.SA » = « PRINTPAK SA ».
 */
function biz_norm_name(string $name): string
{
    $s = mb_strtoupper(trim($name));
    $s = strtr($s, ['À' => 'A', 'Â' => 'A', 'Ä' => 'A', 'É' => 'E', 'È' => 'E', 'Ê' => 'E', 'Ë' => 'E', 'Î' => 'I', 'Ï' => 'I',
                    'Ô' => 'O', 'Ö' => 'O', 'Ù' => 'U', 'Û' => 'U', 'Ü' => 'U', 'Ç' => 'C', '&' => ' ET ']);
    $out = [];
    $letters = '';
    foreach (preg_split('/[^A-Z0-9]+/', $s, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $t) {
        if (strlen($t) === 1 && ctype_alpha($t)) {
            $letters .= $t;
            continue;
        }
        if ($letters !== '') {
            $out[] = $letters;
            $letters = '';
        }
        $out[] = $t;
    }
    if ($letters !== '') {
        $out[] = $letters;
    }
    $drop = ['SARLU', 'SARL', 'SUARL', 'SAS', 'SASU', 'SA', 'SNC', 'SCS', 'GIE', 'SCI', 'ETS', 'ETABLISSEMENT', 'ETABLISSEMENTS', 'STE',
             'SOCIETE', 'LTD', 'LIMITED', 'INC', 'PLC', 'CO', 'CIE', 'GMBH', 'AG', 'LLC', 'BV', 'SPA', 'SRL', 'M', 'MR', 'MME', 'MLLE', 'MONSIEUR', 'MADAME'];
    return implode(' ', array_diff($out, $drop));
}

/** Identifiant (RCCM / NIU / SIRET…) comparable : lettres et chiffres seuls. */
function biz_norm_id(string $id): string
{
    return (string) preg_replace('/[^A-Z0-9]/', '', strtoupper($id));
}

/**
 * Dossiers existants qui ressemblent au client saisi : même N° d'identification, même téléphone ou même nom.
 * @return list<array{uuid:string,name:string,phone:string,idNumber:string,type:string,archived:bool,pending:bool,reason:string}>
 */
function biz_matches(string $name, string $phone, string $ident): array
{
    $found = [];
    $add = function (array $r, string $reason) use (&$found): void {
        $found[$r['uuid']] ??= [
            'uuid'     => (string) $r['uuid'],
            'name'     => (string) $r['nom_complet'],
            'phone'    => $r['telephone'] !== '' ? vault_phone((string) $r['telephone']) : '',
            'idNumber' => (string) ($r['numero_identifiant'] ?? ''),
            'type'     => $r['type_client'] === 'entreprise' ? 'Entreprise' : 'Particulier',
            'archived' => !empty($r['archived_at']),
            'pending'  => ($r['review_status'] ?? '') === 'pending',
            'reason'   => $reason,
        ];
    };
    $cols = 'uuid, type_client, nom_complet, telephone, numero_identifiant, archived_at, review_status';
    $id = biz_norm_id($ident);
    if (strlen($id) >= 4) {
        foreach (db_all("SELECT {$cols} FROM clients WHERE numero_identifiant IS NOT NULL AND numero_identifiant <> ''
                         AND UPPER(REPLACE(REPLACE(REPLACE(REPLACE(numero_identifiant, ' ', ''), '/', ''), '-', ''), '.', '')) = ? LIMIT 3", [$id]) as $r) {
            $add($r, 'même N° d\'identification');
        }
    }
    if (strlen($phone) >= 8) {
        foreach (db_all("SELECT {$cols} FROM clients WHERE telephone <> '' AND REPLACE(REPLACE(REPLACE(telephone, ' ', ''), '-', ''), '.', '') = ? LIMIT 3", [$phone]) as $r) {
            $add($r, 'même téléphone');
        }
    }
    $norm = biz_norm_name($name);
    if (mb_strlen($norm) >= 3) {
        // Présélection SQL sur le mot le plus long, comparaison exacte du nom ramené à l'essentiel en PHP
        $words = explode(' ', $norm);
        usort($words, fn ($a, $b) => strlen($b) <=> strlen($a));
        $like = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $words[0]) . '%';
        foreach (db_all("SELECT {$cols} FROM clients WHERE UPPER(nom_complet) LIKE ? ESCAPE '!' ORDER BY created_at DESC LIMIT 200", [$like]) as $r) {
            if (biz_norm_name((string) $r['nom_complet']) === $norm) {
                $add($r, 'même nom');
            }
        }
    }
    return array_slice(array_values($found), 0, 5);
}

/** Téléphone saisi → format enregistré (indicatif + chiffres), '' si absent. */
function biz_phone(string $dial, string $digits): string
{
    if ($digits === '') {
        return '';
    }
    $code = ltrim($dial, '+');
    if (str_starts_with($digits, $code) && strlen($digits) > strlen($code) + 6) {
        $digits = substr($digits, strlen($code));   // « 237 6xx… » collé dans le champ : indicatif déjà présent
    }
    if ($code !== '237' && str_starts_with($digits, '0') && strlen($digits) >= 9) {
        $digits = substr($digits, 1);                // « (0)5 56… » : zéro national retiré derrière l'indicatif
    }
    return $dial . $digits;
}

// ---------- Contrôle des doublons en direct (JSON) ----------
if ($isCheck) {
    session_write_close();
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    $dial  = isset(KYC_DIAL_CODES[$_GET['indicatif'] ?? '']) ? (string) $_GET['indicatif'] : '+237';
    $phone = biz_phone($dial, (string) preg_replace('/\D/', '', mb_substr((string) ($_GET['tel'] ?? ''), 0, 30)));
    echo json_encode(['matches' => biz_matches(mb_substr((string) ($_GET['nom'] ?? ''), 0, 255), $phone, mb_substr((string) ($_GET['ident'] ?? ''), 0, 100))],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/** Fichiers d'un champ multiple (pieces[]) remis sous la forme d'un fichier unique de $_FILES. */
function biz_uploaded(string $field): array
{
    $f = $_FILES[$field] ?? null;
    if (!$f || !is_array($f['name'] ?? null)) {
        return [];
    }
    $out = [];
    foreach (array_keys($f['name']) as $i) {
        if (($f['error'][$i] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            continue;
        }
        $out[(int) $i] = ['name' => $f['name'][$i], 'type' => $f['type'][$i], 'tmp_name' => $f['tmp_name'][$i], 'error' => $f['error'][$i], 'size' => $f['size'][$i]];
    }
    return $out;
}

// ---------- Traitement ----------
$errors  = [];
$old     = ['indicatif' => '+237', 'next' => '1', 'type_client' => 'entreprise'];
$matches = [];
$flash   = $_SESSION['biz_flash'] ?? null;
unset($_SESSION['biz_flash']);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (empty($_POST) && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        $errors['_form'] = 'L\'envoi est trop volumineux : ' . $mb($maxTotal) . ' au total et ' . $mb($maxFile) . ' par fichier au maximum. Envoyez les documents en plusieurs fois.';
    }
    $in = [
        'type_client'        => isset(BIZ_TYPES[$_POST['type_client'] ?? '']) ? (string) $_POST['type_client'] : 'entreprise',
        'nom_complet'        => trim((string) preg_replace('/\s+/u', ' ', (string) ($_POST['nom_complet'] ?? ''))),
        'indicatif'          => (string) ($_POST['indicatif'] ?? '+237'),
        'telephone'          => (string) preg_replace('/\D/', '', (string) ($_POST['telephone'] ?? '')),
        'email'              => trim((string) ($_POST['email'] ?? '')),
        'adresse'            => trim((string) ($_POST['adresse'] ?? '')),
        'numero_identifiant' => strtoupper(trim((string) preg_replace('/\s+/', ' ', (string) ($_POST['numero_identifiant'] ?? '')))),
        'attach_to'          => strtolower(trim((string) ($_POST['attach_to'] ?? ''))),
        'force_new'          => ($_POST['force_new'] ?? '') === '1' ? '1' : '',
        'next'               => ($_POST['next'] ?? '') === '1' ? '1' : '',
    ];
    $old = array_filter($in, fn ($v) => $v !== '') + ['indicatif' => '+237'];
    $old['next'] = $in['next'];
    $company = $in['type_client'] === 'entreprise';

    if (isset($errors['_form'])) {
        // envoi trop volumineux : rien d'autre à contrôler
    } elseif (!hash_equals($csrf, (string) ($_POST['csrf_token'] ?? ''))) {
        $errors['_form'] = 'Votre session a expiré. Vérifiez la saisie, sélectionnez à nouveau les documents puis renvoyez le formulaire.';
    } else {
        // Dossier existant choisi (documents ajoutés) ou nouveau dossier
        $target = null;
        if ($in['attach_to'] !== '') {
            $target = preg_match('/^[0-9a-f-]{36}$/', $in['attach_to'])
                ? db_one('SELECT id, uuid, type_client, nom_complet, telephone, email, adresse, numero_identifiant, archived_at FROM clients WHERE uuid = ?', [$in['attach_to']])
                : null;
            if (!$target) {
                $errors['_form'] = 'Le dossier choisi est introuvable. Rechargez la page.';
            } elseif ($target['archived_at']) {
                $errors['_form'] = 'Le dossier de ' . $target['nom_complet'] . ' est archivé : restaurez-le d\'abord depuis le répertoire.';
            }
        }

        $len = mb_strlen($in['nom_complet']);
        if (!$target && ($len < 2 || $len > 255)) {
            $errors['nom_complet'] = $company ? 'Indiquez la raison sociale de l\'entreprise.' : 'Indiquez le nom complet du client.';
        }
        if (!isset(KYC_DIAL_CODES[$in['indicatif']])) {
            $errors['telephone'] = 'Indicatif inconnu.';
        } elseif ($in['telephone'] !== '' && (strlen($in['telephone']) < 6 || strlen($in['telephone']) > 15)) {
            $errors['telephone'] = 'Numéro invalide (6 à 15 chiffres, sans l\'indicatif) — ou laissez le champ vide.';
        }
        if ($in['email'] !== '' && (strlen($in['email']) > 150 || !filter_var($in['email'], FILTER_VALIDATE_EMAIL))) {
            $errors['email'] = 'Adresse e-mail invalide.';
        }
        if (mb_strlen($in['adresse']) > 2000) {
            $errors['adresse'] = 'Adresse trop longue (2 000 caractères au maximum).';
        } elseif (preg_match('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/iu', $in['adresse'])) {
            $errors['adresse'] = 'L\'adresse ne doit pas contenir d\'e-mail : indiquez-le dans le champ « E-mail ».';
        }
        if ($in['numero_identifiant'] !== '' && !preg_match('~^[A-Z0-9][A-Z0-9 ./\-]{2,99}$~', $in['numero_identifiant'])) {
            $errors['numero_identifiant'] = 'Numéro invalide : lettres, chiffres, espaces, « / », « - » ou « . » (3 caractères minimum).';
        }

        // Documents : 1 à $maxFiles fichiers JPG / PNG / PDF
        $uploads = biz_uploaded('pieces');
        $kinds   = (array) ($_POST['pieces_kind'] ?? []);
        $files   = [];
        $total   = 0;
        if (!$uploads) {
            $errors['pieces'] = 'Ajoutez au moins un document du client (facture, reçu, virement, RIB, contrat…).';
        } elseif (count($uploads) > $maxFiles) {
            $errors['pieces'] = $maxFiles . ' documents au maximum par envoi.';
        } else {
            foreach ($uploads as $i => $f) {
                $check = kyc_check_file($f, $maxFile);
                if (is_string($check)) {
                    $errors['pieces'] = '« ' . mb_substr(basename((string) $f['name']), 0, 60) . ' » : ' . $check;
                    break;
                }
                $kind = (string) ($kinds[$i] ?? 'autre');
                $files[] = $f + ['ext' => $check[0], 'mime' => $check[1], 'libelle' => BIZ_KINDS[$kind] ?? BIZ_KINDS['autre']];
                $total += (int) $f['size'];
            }
            if (!isset($errors['pieces']) && $total > $maxTotal) {
                $errors['pieces'] = 'Les documents dépassent ' . $mb($maxTotal) . ' au total : envoyez-les en plusieurs fois (ensuite, ajoutez-les au dossier existant).';
            }
        }

        $phone = biz_phone($in['indicatif'], $in['telephone']);

        // Doublon : proposé avant toute création (sauf « C'est un autre client »)
        if (!$errors && !$target && !$in['force_new']) {
            $matches = array_values(array_filter(biz_matches($in['nom_complet'], $phone, $in['numero_identifiant']), fn ($m) => !$m['archived']));
            if ($matches) {
                $errors['_form'] = count($matches) > 1
                    ? 'Des dossiers GTC-Vault ressemblent à ce client : ajoutez les documents à l\'un d\'eux, ou confirmez qu\'il s\'agit d\'un autre client.'
                    : 'Un dossier GTC-Vault existe déjà pour ' . $matches[0]['name'] . ' (' . $matches[0]['reason'] . ') : ajoutez-y les documents, ou confirmez qu\'il s\'agit d\'un autre client.';
            }
        }

        if (!$errors) {
            $saved = [];
            $pdo   = null;
            try {
                $pdo = vault_db();
                $now = date('Y-m-d H:i:s');
                $pdo->beginTransaction();
                $filled = [];
                if ($target) {
                    // Dossier existant : champs vides complétés avec la saisie, jamais écrasés
                    $clientId = (int) $target['id'];
                    $uuid     = (string) $target['uuid'];
                    $name     = (string) $target['nom_complet'];
                    $company  = $target['type_client'] === 'entreprise';
                    $set = [];
                    $params = [];
                    foreach (['telephone' => $phone, 'email' => $in['email'], 'adresse' => $in['adresse'], 'numero_identifiant' => $in['numero_identifiant']] as $col => $value) {
                        if ($value !== '' && trim((string) ($target[$col] ?? '')) === '') {
                            $set[] = "{$col} = ?";
                            $params[] = $value;
                            $filled[] = ['telephone' => 'téléphone', 'email' => 'e-mail', 'adresse' => 'adresse', 'numero_identifiant' => 'N° d\'identification'][$col];
                        }
                    }
                    $set[] = 'updated_at = ?';
                    $params[] = $now;
                    $params[] = $clientId;
                    $pdo->prepare('UPDATE clients SET ' . implode(', ', $set) . ' WHERE id = ?')->execute($params);
                } else {
                    $uuid = uuid_v4();
                    $name = $in['nom_complet'];
                    $pdo->prepare('INSERT INTO clients (uuid, type_client, nom_complet, telephone, email, adresse, numero_identifiant, created_at, updated_at, created_by, review_status, review_source)
                                   VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, \'pending\', ?)')
                        ->execute([$uuid, $in['type_client'], $name, $phone, $in['email'] ?: null, $in['adresse'] ?: null, $in['numero_identifiant'] ?: null, $now, $now, $userId, BIZ_SOURCE]);
                    $clientId = (int) $pdo->lastInsertId();
                }
                foreach ($files as $f) {
                    $saved[] = kyc_store_document($pdo, $clientId, 'autre', $f, $userId, $now, $f['libelle']);
                }
                $pdo->commit();

                // Traçabilité
                $n = count($files);
                $counts = array_count_values(array_column($files, 'libelle'));
                $detail = implode(', ', array_map(fn ($l, $c) => $c . ' × ' . $l, array_keys($counts), $counts));
                $pieces = $n . ' document' . ($n > 1 ? 's' : '') . ' (' . $detail . ')';
                if ($target) {
                    activity_log('update', 'kyc_client', $clientId, $name, ['pieces' => $detail, 'origine' => 'documents (factures, paiements…)'] + ($filled ? ['complété' => implode(', ', $filled)] : []), $user);
                    vault_audit('document_add', ['uuid' => $uuid, 'nom_complet' => $name], null,
                        $user['name'] . ' a ajouté ' . $pieces . ' au dossier de ' . $name . ($filled ? ' et complété : ' . implode(', ', $filled) : ''));
                } else {
                    activity_log('create', 'kyc_client', $clientId, $name, ['type' => $in['type_client'], 'pieces' => $detail,
                        'origine' => 'documents (factures, paiements…)', 'statut' => 'provisoire, à vérifier'], $user);
                    vault_audit('client_create', ['uuid' => $uuid, 'nom_complet' => $name], null,
                        $user['name'] . ' a créé le dossier KYC PROVISOIRE ' . ($company ? 'de l\'entreprise ' : 'du particulier ') . $name . ' à partir de ' . $pieces
                        . ($company ? ' ; RCCM et pièce du représentant légal à obtenir' : ' ; pièce d\'identité à obtenir') . ', puis validation par la conformité');
                }

                $_SESSION['biz_flash'] = ['name' => $name, 'uuid' => $uuid, 'docs' => $n, 'added' => (bool) $target, 'filled' => $filled, 'company' => $company];
                header('Location: ' . strtok($_SERVER['REQUEST_URI'] ?? '', '?') . '?ok=1' . ($in['next'] ? '' : '&done=1'), true, 303);
                exit;
            } catch (Throwable $e) {
                if ($pdo && $pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                foreach ($saved as $path) {
                    @unlink($path);
                }
                error_log('[GTC-Vault entreprise-pieces] ' . $e->getMessage());
                $errors['_form'] = 'Le dossier n\'a pas pu être enregistré. Réessayez ; si le problème persiste, contactez l\'administrateur.';
            }
        }
    }
}

// Après « Enregistrer » (sans enchaîner) : direction la fiche
if ($flash && isset($_GET['done'])) {
    header('Location: ' . dirname((string) strtok($_SERVER['REQUEST_URI'] ?? '/', '?')) . '/client.php?uuid=' . rawurlencode($flash['uuid']), true, 303);
    exit;
}

// Coordonnées de GTC (en-tête des factures émises par GTC, cachet) : jamais proposées comme celles du client
$own = [];
$ownAddr = [];
foreach (settings_all() + ['company_niu' => company_niu()] as $key => $value) {
    $value = trim((string) $value);
    if ($value === '' || !str_starts_with((string) $key, 'company_')) {
        continue;
    }
    if (preg_match('/(phone|tel|mail|niu|rccm|whatsapp)/i', (string) $key)) {
        foreach (preg_split('/[,;\/]|\s{2,}/', $value) ?: [] as $part) {
            $part = strtoupper((string) preg_replace('/[^A-Za-z0-9@.]/', '', $part));
            if (strlen($part) >= 6) {
                $own[] = str_contains($part, '@') ? $part : (string) preg_replace('/^(00)?237(?=\d{9}$)/', '', $part);
            }
        }
    } elseif (preg_match('/(address|adresse)/i', (string) $key)) {
        $ownAddr[] = biz_norm_name($value);
    }
}
$ownName = biz_norm_name(setting('company_name', 'Global Trading Corporation'));
$dialCodes = array_map(fn ($c) => ltrim($c, '+'), array_keys(KYC_DIAL_CODES));
$isCompany = ($old['type_client'] ?? 'entreprise') === 'entreprise';

$errField = fn (string $name) => '<p class="field__error" id="' . h($name) . '-error" data-error-for="' . h($name) . '"'
    . (isset($errors[$name]) ? '>' . h($errors[$name]) : ' hidden>') . '</p>';
$invalid = fn (string $name) => isset($errors[$name]) ? ' aria-invalid="true"' : '';

vault_header('GTC-Vault · Dossier sur documents');
?>

<div class="toolbar">
    <a href="vault/clients.php" class="btn btn--ghost"><?= icon('arrow-left') ?> Répertoire KYC</a>
    <p class="page-intro">Inscrire un client à partir de ses <strong>documents</strong> — factures, notes de débit, reçus, virements, RIB, contrats — même <strong>scannés</strong> :
        déposez-les, reprenez les informations repérées, enregistrez. Le dossier est créé <strong>provisoire</strong> (pièces officielles à obtenir plus tard).</p>
</div>

<!-- Simples archives : la Boîte à documents évite de créer un dossier client (vault/boite.php) -->
<p class="alert alert--info box-hint" data-box-hint>
    <?= icon('archive') ?>
    <span>Vous rangez seulement <strong>d'anciens reçus ou factures</strong>, sans vouloir créer de dossier client ?
        Utilisez la <a href="vault/boite.php?ajouter=1" class="link-strong">Boîte à documents</a> : glissez les fichiers, aucune information n'est demandée.</span>
</p>

<?php if ($flash && isset($_GET['ok'])): ?>
    <div class="alert alert--success" role="status" data-biz-flash>
        <?= icon('check') ?>
        <div>
            <p><strong><?= $flash['added']
                ? (int) $flash['docs'] . ' document' . ($flash['docs'] > 1 ? 's' : '') . ' ajouté' . ($flash['docs'] > 1 ? 's' : '') . ' au dossier de ' . h($flash['name'])
                : (($flash['company'] ?? true) ? 'Entreprise ' : 'Client ') . h($flash['name']) . ' enregistré' . (($flash['company'] ?? true) ? 'e' : '') ?></strong>
                — <?= $flash['added'] ? ($flash['filled'] ? 'complété : ' . h(implode(', ', $flash['filled'])) . '.' : 'aucun champ modifié.') : (int) $flash['docs'] . ' document' . ($flash['docs'] > 1 ? 's' : '') . ' archivé' . ($flash['docs'] > 1 ? 's' : '') . ', dossier à vérifier.' ?>
                Saisissez le client suivant.</p>
            <p class="vault-flash-links"><a href="vault/client.php?uuid=<?= h($flash['uuid']) ?>">Ouvrir la fiche</a> · <a href="vault/clients.php?etat=provisoires">Dossiers à vérifier</a></p>
        </div>
    </div>
<?php endif; ?>

<?php if ($errors): ?>
    <div class="alert alert--error" role="alert" id="error-summary" tabindex="-1">
        <?= icon('alert') ?>
        <div>
            <p><strong><?= h($errors['_form'] ?? 'Le dossier n\'a pas été enregistré : corrigez les points signalés.') ?></strong></p>
            <p>Pour votre sécurité, les fichiers ne sont pas conservés après une erreur : sélectionnez-les à nouveau.</p>
        </div>
    </div>
<?php endif; ?>

<form method="post" enctype="multipart/form-data" novalidate id="biz-form" class="dash-grid dash-grid--aside"
      data-max-bytes="<?= $maxFile ?>" data-max-files="<?= $maxFiles ?>" data-max-total="<?= $maxTotal ?>">
    <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
    <input type="hidden" name="attach_to" value="" data-attach>
    <input type="hidden" name="force_new" value="" data-force>

    <div class="vault-stack">
        <!-- ==================== 1. DOCUMENTS ==================== -->
        <section class="panel" aria-labelledby="s-pieces">
            <header class="panel__head">
                <h2 class="panel__title" id="s-pieces"><span class="vault-step">1</span> Documents du client</h2>
                <span class="cell-sub">JPG, PNG ou PDF · <?= $maxFiles ?> fichiers · <?= h($mb($maxFile)) ?> par fichier</span>
            </header>

            <label for="pieces" data-drop class="kyc-drop biz-drop<?= isset($errors['pieces']) ? ' is-invalid' : '' ?>">
                <input type="file" id="pieces" name="pieces[]" multiple class="visually-hidden"
                       accept=".jpg,.jpeg,.png,.pdf,image/jpeg,image/png,application/pdf" aria-describedby="pieces-hint pieces-error">
                <span class="kyc-drop__icon"><?= vault_icon('upload') ?></span>
                <span class="kyc-drop__text"><strong>Choisir les documents</strong> ou glissez-les ici</span>
                <span class="kyc-drop__hint" id="pieces-hint">Plusieurs fichiers à la fois, PDF de plusieurs pages compris. Les documents, même scannés, sont lus sur ce poste
                    pour repérer nom, téléphone, N° d'identification, e-mail et adresse.</span>
            </label>
            <p class="field__error" id="pieces-error" data-error-for="pieces" role="alert"><?= h($errors['pieces'] ?? '') ?></p>

            <ul class="biz-files" id="biz-files" aria-label="Documents sélectionnés"></ul>

            <!-- Aperçu du document choisi : on saisit en le regardant -->
            <div class="biz-preview" id="biz-preview" hidden>
                <div class="biz-preview__head">
                    <strong data-preview-name></strong>
                    <span class="biz-preview__nav">
                        <button type="button" class="icon-btn" data-page="-1" aria-label="Page précédente"><?= vault_icon('chev-l') ?></button>
                        <span data-page-label></span>
                        <button type="button" class="icon-btn" data-page="1" aria-label="Page suivante"><?= vault_icon('chev-r') ?></button>
                    </span>
                </div>
                <div class="biz-preview__body" data-preview-body></div>
            </div>
        </section>

        <!-- ==================== 2. LE CLIENT ==================== -->
        <section class="panel" aria-labelledby="s-biz">
            <header class="panel__head">
                <h2 class="panel__title" id="s-biz"><span class="vault-step">2</span> Le client</h2>
            </header>

            <fieldset class="field">
                <legend class="field__legend">Type de client <span class="text-danger">*</span></legend>
                <div class="choice-grid vault-types">
                    <?php foreach (['entreprise' => ['Entreprise', 'Société, établissement', 'building'], 'particulier' => ['Particulier', 'Personne physique', 'user']] as $val => [$t, $sub, $ic]): ?>
                        <label class="choice">
                            <input type="radio" name="type_client" value="<?= $val ?>" <?= ($old['type_client'] ?? 'entreprise') === $val ? 'checked' : '' ?>>
                            <span><?= vault_icon($ic) ?><span><strong><?= $t ?></strong><small><?= $sub ?></small></span></span>
                        </label>
                    <?php endforeach; ?>
                </div>
            </fieldset>

            <!-- Informations repérées dans les documents : un clic les place dans le champ -->
            <div class="biz-found" id="biz-found" hidden>
                <p class="biz-found__title"><?= icon('search') ?> Repéré dans les documents <small>— cliquez pour reprendre une valeur. Vérifiez qu'elle concerne bien le client
                    (et non sa banque, son fournisseur ou l'émetteur du document).</small></p>
                <div class="biz-found__groups" data-found-groups></div>
            </div>

            <div class="form-grid vault-form-grid">
                <div class="field field--full">
                    <label for="nom_complet"><span data-company-text="Raison sociale" data-person-text="Nom complet"><?= $isCompany ? 'Raison sociale' : 'Nom complet' ?></span> <span class="text-danger">*</span></label>
                    <input type="text" id="nom_complet" name="nom_complet" required minlength="2" maxlength="255" autocomplete="off"
                           value="<?= h($old['nom_complet'] ?? '') ?>"<?= $invalid('nom_complet') ?>
                           data-company-placeholder="Ex. : PRINTPAK S.A." data-person-placeholder="Ex. : NANA SANDJO Jean Paul"
                           placeholder="<?= $isCompany ? 'Ex. : PRINTPAK S.A.' : 'Ex. : NANA SANDJO Jean Paul' ?>" aria-describedby="nom_complet-error">
                    <?= $errField('nom_complet') ?>
                </div>

                <div class="field">
                    <label for="telephone">Téléphone <span class="field__hint">(si indiqué)</span></label>
                    <div class="vault-phone">
                        <label for="indicatif" class="visually-hidden">Indicatif du pays</label>
                        <select id="indicatif" name="indicatif">
                            <?php foreach (KYC_DIAL_CODES as $code => [$iso, $country]): ?>
                                <option value="<?= h($code) ?>" title="<?= h($country) ?>" <?= ($old['indicatif'] ?? '') === $code ? 'selected' : '' ?>><?= h($code) ?> <?= h($iso) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <input type="tel" id="telephone" name="telephone" inputmode="tel" autocomplete="off" maxlength="20"
                               value="<?= h($old['telephone'] ?? '') ?>" placeholder="6 70 00 00 00"<?= $invalid('telephone') ?> aria-describedby="telephone-error">
                    </div>
                    <?= $errField('telephone') ?>
                </div>

                <div class="field">
                    <label for="email">E-mail <span class="field__hint">(si indiqué)</span></label>
                    <input type="email" id="email" name="email" maxlength="150" autocomplete="off" inputmode="email"
                           value="<?= h($old['email'] ?? '') ?>" placeholder="contact@entreprise.com"<?= $invalid('email') ?> aria-describedby="email-error">
                    <?= $errField('email') ?>
                </div>

                <div class="field field--full">
                    <label for="numero_identifiant"><span data-company-text="N° d'identification (RCCM, RCS, SIRET, TVA, NIU…)" data-person-text="N° CNI ou passeport"><?= $isCompany ? 'N° d\'identification (RCCM, RCS, SIRET, TVA, NIU…)' : 'N° CNI ou passeport' ?></span>
                        <span class="field__hint">(si indiqué)</span></label>
                    <input type="text" id="numero_identifiant" name="numero_identifiant" maxlength="100" autocomplete="off" class="vault-uppercase vault-mono"
                           value="<?= h($old['numero_identifiant'] ?? '') ?>"<?= $invalid('numero_identifiant') ?>
                           data-company-placeholder="Ex. : RC/DLA/2019/B/2990 · RCS B398086082 · TVA FR78398086082" data-person-placeholder="Ex. : 112233445"
                           placeholder="<?= $isCompany ? 'Ex. : RC/DLA/2019/B/2990 · RCS B398086082 · TVA FR78398086082' : 'Ex. : 112233445' ?>" aria-describedby="numero_identifiant-error">
                    <?= $errField('numero_identifiant') ?>
                </div>

                <div class="field field--full">
                    <label for="adresse">Adresse <span class="field__hint">(si indiquée)</span></label>
                    <textarea id="adresse" name="adresse" rows="2" maxlength="2000" autocomplete="off" placeholder="Rue, code postal, ville, pays"<?= $invalid('adresse') ?> aria-describedby="adresse-error"><?= h($old['adresse'] ?? '') ?></textarea>
                    <?= $errField('adresse') ?>
                </div>
            </div>
        </section>
    </div>

    <!-- ==================== DOUBLONS, RÉCAPITULATIF ET ENVOI ==================== -->
    <aside class="vault-aside">
        <section class="panel biz-dup" id="biz-dup"<?= $matches ? '' : ' hidden' ?> aria-live="polite">
            <h2 class="panel__title"><?= icon('alert') ?> Déjà dans GTC-Vault ?</h2>
            <p class="biz-dup__lead">Ces dossiers ressemblent au client saisi. Choisissez où ranger les documents :</p>
            <div class="biz-dup__list" data-dup-list>
                <?php foreach ($matches as $m): ?>
                    <label class="biz-dup__item">
                        <input type="radio" name="dup_choice" value="<?= h($m['uuid']) ?>">
                        <span><strong><?= h($m['name']) ?></strong><small><?= h($m['reason'] . ($m['phone'] ? ' · ' . $m['phone'] : '') . ($m['idNumber'] ? ' · ' . $m['idNumber'] : '')) ?></small>
                            <em>Ajouter les documents à ce dossier</em></span>
                    </label>
                <?php endforeach; ?>
            </div>
            <label class="biz-dup__item biz-dup__item--new">
                <input type="radio" name="dup_choice" value="new">
                <span><strong>C'est un autre client</strong><small>Créer un nouveau dossier</small></span>
            </label>
        </section>

        <section class="panel">
            <h2 class="panel__title">Récapitulatif</h2>
            <ul class="kyc-checklist" id="biz-checklist" aria-live="polite"></ul>
            <p class="kyc-total"><span>Documents sélectionnés</span><strong id="biz-total">0 · 0 Ko</strong></p>
            <label class="check biz-next">
                <input type="checkbox" name="next" value="1" <?= ($old['next'] ?? '') === '1' ? 'checked' : '' ?>>
                <span>Saisir un autre client après l'enregistrement</span>
            </label>
            <button type="submit" id="biz-submit" class="btn btn--primary btn--block kyc-submit">
                <span data-icon><?= icon('shield') ?></span>
                <span class="vault-spin" data-spinner hidden aria-hidden="true"></span>
                <span data-label>Enregistrer le dossier</span>
            </button>
            <p class="vault-note"><?= icon('clock') ?> Dossier provisoire : il apparaît dans « À vérifier ». Ajoutez les pièces officielles (RCCM, pièce d'identité) dès que possible, puis faites-le valider.</p>
        </section>
    </aside>
</form>

<script src="vault/assets/pdfjs/pdf.min.js"></script>
<script src="vault/assets/tesseract/tesseract.min.js"></script>
<script>
(function () {
  'use strict';

  var form = document.getElementById('biz-form');
  var MAX = +form.getAttribute('data-max-bytes'), MAX_FILES = +form.getAttribute('data-max-files'), MAX_TOTAL = +form.getAttribute('data-max-total');
  var OWN = <?= json_encode(array_values(array_unique($own)), JSON_HEX_TAG | JSON_HEX_AMP) ?>, OWN_NAME = <?= json_encode($ownName, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?>;
  var OWN_ADDR = <?= json_encode(array_values(array_filter($ownAddr)), JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?>;
  var DIALS = <?= json_encode($dialCodes) ?>;
  var KINDS = <?= json_encode(BIZ_KINDS, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?>;
  var TYPES = { 'image/jpeg': 'JPG', 'image/png': 'PNG', 'application/pdf': 'PDF' };
  var EXT = /\.(jpe?g|png|pdf)$/i;
  var OCR_PAGES = 3;   // pages lues d'office dans un PDF scanné ; les suivantes à la demande
  var input = document.getElementById('pieces'), drop = form.querySelector('[data-drop]'), list = document.getElementById('biz-files');
  var SVG = function (p) { return '<svg class="icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' + p + '</svg>'; };
  var I = {
    ok: SVG('<path d="m5 12 5 5 9-10"/>'), x: SVG('<path d="M18 6 6 18M6 6l12 12"/>'), eye: SVG('<path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/>'),
    pdf: SVG('<path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8l-5-5Z"/><path d="M14 3v5h5"/>')
  };
  if (window.pdfjsLib) pdfjsLib.GlobalWorkerOptions.workerSrc = 'vault/assets/pdfjs/pdf.worker.min.js';

  function esc(t) { return String(t).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
  function fmtSize(b) { return b < 1048576 ? Math.max(1, Math.round(b / 1024)) + ' Ko' : (b / 1048576).toFixed(1).replace('.', ',') + ' Mo'; }
  function val(name) { var el = form.querySelector('[name="' + name + '"]:checked') || form.elements[name]; return el ? el.value : ''; }
  function isCompany() { return val('type_client') !== 'particulier'; }

  // ---------- Documents : liste, nature, lecture (texte des PDF ou reconnaissance de caractères) ----------
  var items = [];   // { id, file, kind, kindSet, url, text, pdf, pages, read, status, progress }
  var seq = 0;

  function sync() {
    // Les fichiers retenus sont recopiés dans le champ (envoi classique du formulaire, ordre = ordre de la liste)
    try { var dt = new DataTransfer(); items.forEach(function (it) { dt.items.add(it.file); }); input.files = dt.files; } catch (e) { /* navigateur ancien : sélection telle quelle */ }
  }
  function setPiecesError(msg) {
    var box = form.querySelector('[data-error-for="pieces"]');
    box.textContent = msg; drop.classList.toggle('is-invalid', !!msg);
  }

  /** Nature devinée d'après le nom du fichier et le texte lu ; plusieurs natures dans un PDF de plusieurs pages = lot. */
  var KIND_RULES = [
    ['rib', /relev[ée] d.identit[ée] bancaire|\bR\.?I\.?B\b|\bBIC\b.*\bIBAN\b|code banque/i],
    ['note_debit', /debit note|note de d[ée]bit/i],
    ['contrat', /memorandum|\bMOU\b|contrat|agreement|convention/i],
    ['paiement', /virement|[üu]berweisung|transfer|payment|paiement|zahlung|ordre de paiement|transaktion|gesendet|sent you|auftrag/i],
    ['devis', /devis|pro-?forma|bon de commande|quotation|purchase order/i],
    ['recu', /re[çc]u\b|receipt|quittance/i],
    ['facture', /facture|invoice|rechnung/i]
  ];
  function guessKind(it) {
    var s = it.file.name + '\n' + it.text, hits = KIND_RULES.filter(function (r) { return r[1].test(s); }).map(function (r) { return r[0]; });
    if ((it.pages || 1) > 2 && hits.length > 1) return 'lot';
    return hits[0] || 'autre';
  }
  function setKind(it) { if (!it.kindSet) it.kind = guessKind(it); }

  function addFiles(fileList) {
    var refused = [];
    Array.prototype.forEach.call(fileList, function (file) {
      if (items.length >= MAX_FILES) { refused.push(file.name + ' : ' + MAX_FILES + ' documents au maximum'); return; }
      if (!(file.type in TYPES) || !EXT.test(file.name)) { refused.push(file.name + ' : format refusé (JPG, PNG ou PDF)'); return; }
      if (file.size > MAX) { refused.push(file.name + ' : trop lourd (' + fmtSize(file.size) + ', ' + fmtSize(MAX) + ' au maximum)'); return; }
      if (!file.size) { refused.push(file.name + ' : fichier vide'); return; }
      if (items.some(function (it) { return it.file.name === file.name && it.file.size === file.size; })) return;   // même fichier déposé deux fois
      var it = { id: ++seq, file: file, kind: 'autre', kindSet: false, url: URL.createObjectURL(file), text: '', pages: 0, read: 0, status: 'reading', progress: 0 };
      setKind(it);
      items.push(it);
      if (file.type === 'application/pdf') readPdf(it); else ocrQueue(it, [0]);
    });
    setPiecesError(refused.length ? refused.join(' · ') : '');
    sync(); render(); found();
    if (items.length && !preview.item) showPreview(items[0]);
  }
  function alive(it) { return items.indexOf(it) !== -1; }

  function readPdf(it) {
    if (!window.pdfjsLib) { it.status = 'noread'; render(); return; }
    it.file.arrayBuffer()
      .then(function (buf) { return pdfjsLib.getDocument({ data: new Uint8Array(buf), isEvalSupported: false, enableXfa: false, disableAutoFetch: true }).promise; })
      .then(function (pdf) {
        it.pdf = pdf; it.pages = pdf.numPages;
        var pages = [];
        for (var p = 1; p <= pdf.numPages; p++) pages.push(pdf.getPage(p).then(function (page) { return page.getTextContent(); }));
        return Promise.all(pages);
      })
      .then(function (contents) {
        if (!alive(it)) return;
        // Texte remis en lignes (les fragments d'une même ligne partagent la même ordonnée)
        it.text = contents.map(function (c) {
          var lines = [], last = null;
          c.items.forEach(function (t) {
            var y = Math.round(t.transform[5]);
            if (last === null || Math.abs(y - last) > 2) lines.push(''); last = y;
            lines[lines.length - 1] += (lines[lines.length - 1] && !/\s$/.test(lines[lines.length - 1]) ? ' ' : '') + t.str;
          });
          return lines.join('\n');
        }).join('\n');
        if (it.text.replace(/\s/g, '').length > 20 * it.pages) { it.status = 'read'; it.read = it.pages; setKind(it); render(); found(); }
        else {
          // PDF scanné (images) : reconnaissance de caractères des premières pages
          it.text = '';
          var first = []; for (var p = 1; p <= Math.min(OCR_PAGES, it.pages); p++) first.push(p);
          ocrQueue(it, first);
        }
        if (preview.item === it) showPreview(it);
      })
      .catch(function () { if (alive(it)) { it.status = 'noread'; render(); } });
  }

  // ---------- Reconnaissance de caractères (Tesseract, sur ce poste) : une page à la fois ----------
  var ocr = { ready: null, queue: [], busy: false, current: null, failed: false };
  function abs(p) { return new URL(p, document.baseURI).href; }
  function ocrWorker() {
    if (!ocr.ready) {
      if (!window.Tesseract) return Promise.reject(new Error('absent'));
      ocr.ready = Tesseract.createWorker(['fra', 'eng'], 1, {
        workerPath: abs('vault/assets/tesseract/worker.min.js'), corePath: abs('vault/assets/tesseract/core'),
        langPath: abs('vault/assets/tesseract/lang'), gzip: true, workerBlobURL: false,
        logger: function (m) {
          var it = ocr.current; if (!it) return;
          it.progress = Math.round((m.progress || 0) * 100);
          it.phase = /recognizing/.test(m.status) ? 'ocr' : 'prep';
          renderStatus(it);
        }
      });
      ocr.ready.catch(function () { ocr.failed = true; });
    }
    return ocr.ready;
  }
  function ocrQueue(it, pages) {
    it.status = 'ocr'; it.progress = 0; it.phase = 'wait';
    pages.forEach(function (p) { ocr.queue.push([it, p]); });
    render(); ocrNext();
  }
  /** Image à lire : page du PDF dessinée à ~200 ppp, ou photo ramenée à 2 500 px au plus. */
  function ocrImage(it, page) {
    if (page) {
      return it.pdf.getPage(page).then(function (pg) {
        var vp1 = pg.getViewport({ scale: 1 }), vp = pg.getViewport({ scale: Math.min(3, 2000 / vp1.width) });
        var c = document.createElement('canvas'); c.width = vp.width; c.height = vp.height;
        var ctx = c.getContext('2d'); ctx.fillStyle = '#fff'; ctx.fillRect(0, 0, c.width, c.height);
        return pg.render({ canvasContext: ctx, viewport: vp }).promise.then(function () { return c; });
      });
    }
    return new Promise(function (ok, ko) {
      var img = new Image();
      img.onload = function () {
        var k = Math.min(1, 2500 / Math.max(img.naturalWidth, img.naturalHeight));
        var c = document.createElement('canvas'); c.width = Math.round(img.naturalWidth * k); c.height = Math.round(img.naturalHeight * k);
        c.getContext('2d').drawImage(img, 0, 0, c.width, c.height); ok(c);
      };
      img.onerror = ko; img.src = it.url;
    });
  }
  /** Texte reconnu, ligne par ligne ; deux colonnes côte à côte (RIB, pied de page) séparées par « | ». */
  function ocrText(data) {
    if (!data.lines || !data.lines.length) return data.text || '';
    return data.lines.map(function (l) {
      var h = Math.max(8, l.bbox.y1 - l.bbox.y0), out = '', prev = null;
      (l.words || []).forEach(function (w) {
        if (prev) out += w.bbox.x0 - prev.bbox.x1 > 2.2 * h ? ' | ' : ' ';
        out += w.text; prev = w;
      });
      return out || l.text;
    }).join('\n');
  }
  function ocrNext() {
    if (ocr.busy) return;
    var job; while ((job = ocr.queue.shift()) && !alive(job[0])) { /* document retiré entre-temps */ }
    if (!job) return;
    var it = job[0], page = job[1];
    ocr.busy = true; ocr.current = it; it.phase = 'prep'; renderStatus(it);
    ocrWorker()
      .then(function (w) { return ocrImage(it, page).then(function (img) { return w.recognize(img); }); })
      .then(function (res) {
        if (!alive(it)) return;
        it.text += '\n' + ocrText(res.data); it.read++;
        if (!it.pages) it.pages = 1;
        if (!ocr.queue.some(function (j) { return j[0] === it; })) it.status = 'ocrdone';
        setKind(it); render(); found();
      })
      .catch(function () { if (alive(it)) { ocr.queue = ocr.queue.filter(function (j) { return j[0] !== it; }); it.status = 'noread'; render(); } })
      .then(function () { ocr.busy = false; ocr.current = null; ocrNext(); });
  }

  function removeItem(id) {
    items = items.filter(function (it) { if (it.id === id) { URL.revokeObjectURL(it.url); if (preview.item === it) preview.item = null; return false; } return true; });
    sync(); render(); found(); checklist();
    if (!preview.item) items.length ? showPreview(items[0]) : hidePreview();
  }

  function statusText(it) {
    switch (it.status) {
      case 'reading': return 'Lecture…';
      case 'read': return 'Texte lu';
      case 'ocr':
        if (it.phase === 'wait') return 'En attente de lecture';
        if (it.phase === 'prep') return ocr.ready ? 'Lecture du scan…' : 'Préparation de la lecture (1re fois)… ' + it.progress + ' %';
        return 'Lecture du scan' + (it.pages > 1 ? ' — page ' + (it.read + 1) + '/' + Math.min(it.pages, it.read + 1 + ocr.queue.filter(function (j) { return j[0] === it; }).length) : '') + ' — ' + it.progress + ' %';
      case 'ocrdone': return 'Scan lu' + (it.pages > 1 ? ' (' + it.read + '/' + it.pages + ' pages)' : '');
      default: return ocr.failed ? 'Lecture automatique indisponible : à lire à l\'œil' : 'Lecture impossible : à lire à l\'œil';
    }
  }
  function renderStatus(it) {
    var el = list.querySelector('.biz-file[data-id="' + it.id + '"] .biz-file__status');
    if (el) { el.textContent = statusText(it); el.className = 'biz-file__status biz-file__status--' + it.status; }
  }
  function render() {
    list.innerHTML = items.map(function (it, i) {
      var thumb = /^image\//.test(it.file.type) ? '<img src="' + it.url + '" alt="">' : I.pdf + '<span>PDF</span>';
      var opts = Object.keys(KINDS).map(function (k) { return '<option value="' + k + '"' + (k === it.kind ? ' selected' : '') + '>' + esc(KINDS[k]) + '</option>'; }).join('');
      var more = it.status === 'ocrdone' && it.pdf && it.read < it.pages ? ' · <button type="button" class="link-btn" data-more>' + (it.pages - it.read > 1 ? 'Lire les ' + (it.pages - it.read) + ' autres pages' : 'Lire la dernière page') + '</button>' : '';
      return '<li class="biz-file' + (preview.item === it ? ' is-active' : '') + '" data-id="' + it.id + '">'
        + '<button type="button" class="biz-file__thumb kyc-file__thumb' + (/pdf/.test(it.file.type) ? ' kyc-file__thumb--pdf' : '') + '" data-show title="Afficher">' + thumb + '</button>'
        + '<div class="biz-file__body"><p class="kyc-file__name" title="' + esc(it.file.name) + '">' + esc(it.file.name) + '</p>'
        + '<p class="kyc-file__meta">' + (TYPES[it.file.type] || '') + (it.pages > 1 ? ' · ' + it.pages + ' pages' : '') + ' · ' + fmtSize(it.file.size)
        + ' · <span class="biz-file__status biz-file__status--' + it.status + '">' + esc(statusText(it)) + '</span>' + more + '</p></div>'
        + '<label class="visually-hidden" for="kind-' + it.id + '">Nature du document ' + (i + 1) + '</label>'
        + '<select id="kind-' + it.id + '" name="pieces_kind[]" class="biz-file__kind" data-kind>' + opts + '</select>'
        + '<button type="button" class="icon-btn" data-show aria-label="Afficher le document" title="Afficher">' + I.eye + '</button>'
        + '<button type="button" class="icon-btn icon-btn--danger" data-del aria-label="Retirer le document" title="Retirer">' + I.x + '</button></li>';
    }).join('');
    var bytes = items.reduce(function (s, it) { return s + it.file.size; }, 0);
    document.getElementById('biz-total').textContent = items.length + ' · ' + (bytes ? fmtSize(bytes) : '0 Ko');
    if (bytes > MAX_TOTAL) setPiecesError('Les documents dépassent ' + fmtSize(MAX_TOTAL) + ' au total : envoyez-les en plusieurs fois (ensuite, ajoutez-les au dossier existant).');
    checklist();
  }
  function itemOf(el) { var li = el.closest('.biz-file'); return li && items.filter(function (x) { return x.id === +li.getAttribute('data-id'); })[0]; }
  list.addEventListener('click', function (e) {
    var it = itemOf(e.target); if (!it) return;
    if (e.target.closest('[data-del]')) removeItem(it.id);
    else if (e.target.closest('[data-more]')) { var rest = []; for (var p = it.read + 1; p <= it.pages; p++) rest.push(p); ocrQueue(it, rest); }
    else if (e.target.closest('[data-show]')) showPreview(it);
  });
  list.addEventListener('change', function (e) {
    if (!e.target.matches('[data-kind]')) return;
    var it = itemOf(e.target); if (it) { it.kind = e.target.value; it.kindSet = true; }
  });

  input.addEventListener('change', function () {
    // Le champ est réécrit par sync() : on ne lit que les nouveaux fichiers choisis dans la boîte de dialogue
    var chosen = Array.prototype.slice.call(input.files).filter(function (f) { return !items.some(function (it) { return it.file === f; }); });
    addFiles(chosen);
  });
  ['dragenter', 'dragover'].forEach(function (t) { drop.addEventListener(t, function (e) { e.preventDefault(); drop.classList.add('is-dragover'); }); });
  ['dragleave', 'dragend', 'drop'].forEach(function (t) { drop.addEventListener(t, function () { drop.classList.remove('is-dragover'); }); });
  drop.addEventListener('drop', function (e) { e.preventDefault(); addFiles(e.dataTransfer.files); });
  ['dragover', 'drop'].forEach(function (t) { window.addEventListener(t, function (e) { if (!e.target.closest || !e.target.closest('[data-drop]')) e.preventDefault(); }); });

  // ---------- Aperçu ----------
  var preview = { el: document.getElementById('biz-preview'), item: null, page: 1, run: 0 };
  var pBody = preview.el.querySelector('[data-preview-body]');
  function hidePreview() { preview.el.hidden = true; pBody.innerHTML = ''; preview.item = null; render(); }
  function showPreview(it, page) {
    preview.item = it; preview.page = page || 1;
    var run = ++preview.run;
    preview.el.hidden = false;
    preview.el.querySelector('[data-preview-name]').textContent = it.file.name;
    var nav = preview.el.querySelector('.biz-preview__nav');
    if (/^image\//.test(it.file.type)) {
      nav.hidden = true;
      pBody.innerHTML = '<img src="' + it.url + '" alt="Aperçu de ' + esc(it.file.name) + '">';
    } else if (it.pdf) {
      var n = it.pdf.numPages;
      nav.hidden = n < 2;
      preview.el.querySelector('[data-page-label]').textContent = 'Page ' + preview.page + ' / ' + n;
      it.pdf.getPage(preview.page).then(function (pg) {
        if (run !== preview.run) return;
        var w = Math.max(320, pBody.clientWidth || 640), vp1 = pg.getViewport({ scale: 1 }), ratio = window.devicePixelRatio || 1;
        var vp = pg.getViewport({ scale: (w / vp1.width) * ratio });
        var c = document.createElement('canvas'); c.width = vp.width; c.height = vp.height; c.style.width = '100%';
        pg.render({ canvasContext: c.getContext('2d'), viewport: vp }).promise.then(function () { if (run === preview.run) { pBody.innerHTML = ''; pBody.appendChild(c); } });
      });
    } else {
      nav.hidden = true;
      pBody.innerHTML = '<p class="biz-preview__wait">' + (it.status === 'noread' ? 'Aperçu impossible pour ce PDF : il sera tout de même archivé.' : 'Ouverture du PDF…') + '</p>';
    }
    render();
  }
  preview.el.querySelectorAll('[data-page]').forEach(function (b) {
    b.addEventListener('click', function () {
      var it = preview.item; if (!it || !it.pdf) return;
      var p = preview.page + +b.getAttribute('data-page');
      if (p >= 1 && p <= it.pdf.numPages) showPreview(it, p);
    });
  });

  // ---------- Informations repérées dans le texte des documents ----------
  var foundBox = document.getElementById('biz-found');
  var LEGAL = ['SARLU', 'SARL', 'SUARL', 'SAS', 'SASU', 'SA', 'SNC', 'SCS', 'GIE', 'SCI', 'ETS', 'ETABLISSEMENT', 'ETABLISSEMENTS', 'STE', 'SOCIETE',
               'LTD', 'LIMITED', 'INC', 'PLC', 'CIE', 'GMBH', 'AG', 'LLC', 'BV', 'SPA', 'SRL', 'CORPORATION', 'COMPANY'];
  var TITLES = ['M', 'MR', 'MME', 'MLLE', 'MONSIEUR', 'MADAME'];
  var BANKS = /\b(bank|banque|bancaire|sparkasse|credit suisse|lcl|cr[ée]dit lyonnais|targo|ecobank|afriland|soci[ée]t[ée] g[ée]n[ée]rale|bnp|ubs|paypal|wise|revolut)\b/i;
  /** Mots d'un nom (lettres isolées regroupées : « S.A. » → « SA »). */
  function tokens(s) {
    var out = [], letters = '';
    s.toUpperCase().normalize('NFD').replace(/[̀-ͯ]/g, '').replace(/&/g, ' ET ').split(/[^A-Z0-9]+/).forEach(function (t) {
      if (!t) return;
      if (t.length === 1 && /[A-Z]/.test(t)) { letters += t; return; }
      if (letters) { out.push(letters); letters = ''; }
      out.push(t);
    });
    if (letters) out.push(letters);
    return out;
  }
  function normName(s) { return tokens(s).filter(function (t) { return LEGAL.slice(0, 26).indexOf(t) === -1 && TITLES.indexOf(t) === -1; }).join(' '); }
  function normId(s) { return s.toUpperCase().replace(/[^A-Z0-9@.]/g, ''); }
  function isOwn(v) {
    var n = normId(v).replace(/^(00)?237(?=\d{9}$)/, '');
    return OWN.some(function (o) { return o && (n === o || (n.length >= 9 && (o.indexOf(n) !== -1 || n.indexOf(o) !== -1))); });
  }
  function isOwnName(s) { var n = normName(s); return !!OWN_NAME && (n.indexOf(OWN_NAME) !== -1 || /\bGTC\b/.test(n) && n.length < 12); }
  function cleanLabel(s) {
    return s.replace(/^\s*(client|clients|doit|destinataire|factur[ée] [àa]|bill to|sold to|customer|soci[ée]t[ée]|raison sociale|nom|payable to|account holder|titulaire du compte|b[ée]n[ée]ficiaire( \/ liste \/ pseudonyme)?|beguenstigter|empf[äa]nger|name des empf[äa]ngers|auftraggeber[^:]*)\s*[:\-]?\s*/i, '').trim();
  }
  function extract(text, fileName) {
    var out = { nom: [], tel: [], ident: [], email: [], adresse: [] }, seen = {};
    function push(k, v, label, extra) {
      v = v.trim().replace(/\s+/g, ' ');
      var key = k + ':' + (k === 'nom' || k === 'adresse' ? normName(v) : normId(v));
      if (!v || seen[key] || (k !== 'nom' && k !== 'adresse' && isOwn(v))) return;
      seen[key] = 1; out[k].push({ value: v, label: label || v, extra: extra || '' });
    }
    var lines = text.split('\n').map(function (l) { return l.replace(/\s+/g, ' ').trim(); }).filter(Boolean);
    // Segments : une ligne d'en-tête « NOM • ADRESSE • VILLE » est découpée
    var segs = [];
    lines.forEach(function (l, li) { l.split(/\s[•·|*]\s|\s{3,}/).forEach(function (s, ci) { s = s.trim(); if (s) segs.push({ s: s, line: li, col: ci }); }); });
    function below(sg) { return segs.filter(function (x) { return x.line === sg.line + 1 && x.col === sg.col; })[0] || segs.filter(function (x) { return x.line === sg.line + 1 && x.col === 0; })[0]; }
    function above(sg) { return segs.filter(function (x) { return x.line === sg.line - 1 && x.col === sg.col; })[0]; }

    // Identifiants : RCCM (CEMAC / OHADA), NIU, RCS, SIRET, TVA / VAT, UID suisse
    (text.match(/\bRC\s*\/\s*[A-Z]{2,4}\s*\/\s*\d{4}\s*\/\s*[A-Z]\s*\/\s*\d{1,6}\b/gi) || []).forEach(function (m) { push('ident', m.replace(/\s+/g, '').toUpperCase()); });
    (text.match(/\bCM[-\s]?[A-Z]{3}[-\s]?\d{2}[-\s]?\d{4}[-\s]?[A-Z]\d{0,2}[-\s]?\d{3,6}\b/gi) || []).forEach(function (m) { push('ident', m.toUpperCase()); });
    (text.match(/\b[MP]\s?\d{12}\s?[A-Z]\b/g) || []).forEach(function (m) { push('ident', m.replace(/\s/g, ''), 'NIU ' + m.replace(/\s/g, '')); });
    (text.match(/\bR\.?C\.?S?\.?\s+(?:[A-Z][A-Za-z\-]{1,20}\s+)?[AB]\s?\d{3}\s?\d{3}\s?\d{3}\b/g) || []).forEach(function (m) {
      var v = 'RCS ' + m.replace(/^R\.?C\.?S?\.?\s+/, '').replace(/\s+(?=\d)/g, '').toUpperCase(); push('ident', v);
    });
    (text.match(/SIRE[TN]\s*(?:N[°o]\s*)?:?\s*\d{3}\s?\d{3}\s?\d{3}(?:\s?\d{5})?/gi) || []).forEach(function (m) { push('ident', 'SIRET ' + m.replace(/\D/g, '')); });
    (text.match(/\b(?:FR|BE|LU|DE|IT|ES|NL|AT|PT)\s?[0-9A-Z]{2}\s?\d{3}\s?\d{3}\s?\d{3}\b/g) || []).forEach(function (m) {
      if (/(T\.?V\.?A|VAT|USt)[^\n]{0,30}$/i.test(text.slice(Math.max(0, text.indexOf(m) - 40), text.indexOf(m)))) push('ident', 'TVA ' + m.replace(/\s/g, ''));
    });
    (text.match(/(?:VAT|T\.?V\.?A\.?)\s*(?:Registration Number\s*-?\s*VAT\s*)?(?:No\.?|N[°o]|Nr\.?)?\s*[:\-]?\s*\d[\d .]{3,14}\d/gi) || []).forEach(function (m) {
      var v = m.replace(/^.*?(\d[\d .]+\d)$/, '$1').replace(/\s/g, ''); if (v.replace(/\D/g, '').length >= 5) push('ident', 'TVA ' + v);
    });
    (text.match(/\bCHE[-\s]?\d{3}\.?\d{3}\.?\d{3}\b/g) || []).forEach(function (m) { push('ident', m.toUpperCase().replace(/\s/g, '-')); });
    (text.match(/(?:N\.?I\.?U\.?|contribuable)\s*(?:N[°o]?)?\s*[:\-]?\s*([A-Z0-9]{9,16})/gi) || []).forEach(function (m) {
      var v = m.replace(/^.*?[:\-]\s*|^(?:N\.?I\.?U\.?|contribuable)\s*(?:N[°o]?)?\s*/i, '').trim();
      if (/\d{6}/.test(v)) push('ident', v.toUpperCase(), 'NIU ' + v.toUpperCase());
    });

    // Téléphones : internationaux (+41…, 0033…), camerounais à 9 chiffres ; les fax sont écartés
    function isFax(idx) { return /fax|t[ée]l[ée]copie/i.test(text.slice(Math.max(0, idx - 14), idx)); }
    var re = /(?:\+|\b00) ?(\d{1,3})[ .\-]?(?:\( ?[0O] ?\) ?)?(\d[\d .\-]{6,14}\d)/g, m;
    while ((m = re.exec(text))) {
      if (isFax(m.index)) continue;
      var all = (m[1] + m[2]).replace(/\D/g, ''), code = null;
      for (var n = 3; n >= 1; n--) if (DIALS.indexOf(all.slice(0, n)) !== -1) { code = all.slice(0, n); break; }
      if (!code) continue;
      var rest = all.slice(code.length).replace(/^0(?=\d{8,})/, '');
      if (rest.length < 6 || rest.length > 12 || /^(\d)\1+$/.test(rest)) continue;
      var printed = (m[1] + ' ' + m[2]).slice(code.length).replace(/^[ .\-]+/, '').replace(/^0(?=\d)/, '').trim();
      push('tel', '+' + code + '|' + rest, '+' + code + ' ' + (printed.replace(/\D/g, '') === rest ? printed : rest));
    }
    var re2 = /\b[26]\d{2}[\s.\-]?\d{2}[\s.\-]?\d{2}[\s.\-]?\d{2}\b/g;
    while ((m = re2.exec(text))) {
      if (isFax(m.index) || /\+|00\s?$/.test(text.slice(Math.max(0, m.index - 6), m.index))) continue;
      var d = m[0].replace(/\D/g, '');
      if (d.length === 9 && /(t[ée]l|phone|mobile|cel|gsm|contact|whatsapp)/i.test(text.slice(Math.max(0, m.index - 30), m.index))) push('tel', '+237|' + d, '+237 ' + d.replace(/^(\d)(\d{2})(\d{2})(\d{2})(\d{2})$/, '$1 $2 $3 $4 $5'));
    }
    (text.match(/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/gi) || []).forEach(function (e) { push('email', e.toLowerCase()); });

    // Noms : entreprises (forme juridique dans le segment) et personnes (civilité en tête) ; banques écartées
    segs.forEach(function (sg) {
      var s = cleanLabel(sg.s).replace(/[,;:]+$/, '');
      if (s.length < 3 || s.length > 70 || /\d{5,}|@|www\.|https?:|\b(t[ée]l|fax|iban|bic|swift|capital|rccm|siret|siren|naf|tva|vat|code|cs \d)\b/i.test(s) || BANKS.test(s)) return;
      var tk = tokens(s);
      if (tk.some(function (t) { return LEGAL.indexOf(t) !== -1; })) {
        if (!isOwnName(s)) push('nom', s, s, 'company');
      }
    });
    // Personnes : civilité suivie du nom en capitales (« M. NANA SANDJO JEAN PAUL »)
    segs.forEach(function (sg) {
      var pm = /(?:^|\s)(?:M\.|MR\.?|MME\.?|MLLE\.?|MONSIEUR|MADAME)\s+([A-ZÀ-Ü][A-ZÀ-Ü'\-]+(?:\s+[A-ZÀ-Ü][A-ZÀ-Ü'\-]+){1,4})\b/.exec(sg.s);
      if (pm && !BANKS.test(pm[1]) && !isOwnName(pm[1])) push('nom', pm[1], pm[1], 'person');
    });

    // Adresses : segment avec voie (rue, route, avenue, allée, BP, zone…), complété par la ligne « code postal + ville »
    segs.forEach(function (sg, i) {
      var s = cleanLabel(sg.s);
      if (!/\b(rue|route|avenue|av\.|all[ée]e|boulevard|bd|chemin|place|quai|impasse|zone industrielle|quartier|r\.? du|apt|b\.?\s?p\.?\s?\d|cs \d)/i.test(s)) return;
      // Suite d'une adresse déjà prise (ligne précédente = voie) : pas de doublon
      var up = above(sg);
      if (up && /\b(rue|route|avenue|all[ée]e|zone|r\.? du|apt|b[âa]t|cs \d+)\b/i.test(up.s)) return;
      if (s.length > 90 || /@|iban|bic|www\./i.test(s)) return;
      if (/\b(code naf|naf|t[ée]l|fax|capital|siret|siren|rcs|iban|e-?mail)\b/i.test(s)) return;
      // Adresse de la banque (« LCL / Agence Entreprises / 20 Allée… », « Domiciliation ») : écartée
      var before = '', up3 = sg;
      for (var u = 0; u < 2 && (up3 = above(up3)); u++) before += ' ' + up3.s;
      if (BANKS.test(before) || /agence|domiciliation|bank des|bankverbindung/i.test(before)) return;
      var addr = s, cur = sg;
      for (var k = 0; k < 3; k++) {
        var right = segs.filter(function (x) { return x.line === cur.line && x.col === cur.col + 1; })[0];
        cur = right && /^\d{4,5}\s+[A-Z]/i.test(right.s) ? right : below(cur); if (!cur) break;
        var nx = cur.s;
        if (nx.length > 60 || !/(\b(rue|route|avenue|all[ée]e|boulevard|chemin|place|quai|zone|r\.? du|r\.? de|bp|cs|apt|b[âa]t)\b|^\d{4,5}\s+[A-Z])/i.test(nx) || /\b(t[ée]l|fax|capital|naf|siret|iban|bic)\b/i.test(nx)) break;
        addr += ', ' + nx;
        if (/^\d{4,5}\s+[A-Z]/i.test(nx)) break;   // code postal + ville : fin de l'adresse
      }
      var n = normName(addr);
      if (OWN_ADDR.some(function (o) { return o && (n.indexOf(o) !== -1 || o.indexOf(n) !== -1); }) || /bonapriso/i.test(addr) && /douala/i.test(addr) && /12\.17|1\.229|1229/.test(addr)) return;
      push('adresse', addr);
    });

    // Nom du fichier (« M NANA SANDJO.pdf », « NEXT GENERATION & GTC.pdf ») : souvent le nom du client
    if (fileName) {
      var f = fileName.replace(/\.[a-z0-9]+$/i, '').replace(/[_]+/g, ' ').replace(/\s*(&|\bET\b|\band\b)\s*GTC\b.*$/i, '').replace(/^(M|MR|MME|MLLE)\.?\s+/i, '').replace(/[\s\-]*\(?\d+\)?$/, '').trim();
      if (f.length >= 3 && !/^(scan|img|image|doc|document|pdf|photo|whatsapp|facture|invoice|re[çc]u|receipt|rib|devis|virement|paiement|payment|contrat|releve|relevé)/i.test(f) && !isOwnName(f)) push('nom', f, f + ' (nom du fichier)', 'file');
    }
    return out;
  }
  var GROUPS = [['nom', 'Nom', 'nom_complet'], ['tel', 'Téléphone', 'telephone'], ['ident', 'N° d\'identification', 'numero_identifiant'], ['email', 'E-mail', 'email'], ['adresse', 'Adresse', 'adresse']];
  function found() {
    var all = { nom: [], tel: [], ident: [], email: [], adresse: [] }, seen = {};
    items.forEach(function (it) {
      var r = extract(it.text || '', it.file.name);
      Object.keys(r).forEach(function (k) { r[k].forEach(function (c) { var key = k + (k === 'nom' ? normName(c.value) : c.value.toUpperCase()); if (!seen[key]) { seen[key] = 1; all[k].push(c); } }); });
    });
    // Noms : entreprises et personnes d'abord, nom du fichier ensuite
    all.nom.sort(function (a, b) { return (a.extra === 'file') - (b.extra === 'file'); });
    var html = GROUPS.map(function (g) {
      var c = all[g[0]].slice(0, g[0] === 'nom' ? 8 : 6);
      if (!c.length) return '';
      return '<div class="biz-found__group"><span class="biz-found__label">' + g[1] + '</span><div class="biz-found__chips">'
        + c.map(function (x) {
          return '<button type="button" class="chip biz-chip' + (x.extra === 'person' ? ' biz-chip--person' : '') + '" data-fill="' + g[2] + '" data-value="' + esc(x.value) + '"'
            + (x.extra && x.extra !== 'file' ? ' data-type="' + (x.extra === 'person' ? 'particulier' : 'entreprise') + '"' : '')
            + (x.extra === 'person' ? ' title="Personne : le type « Particulier » sera choisi"' : '') + '>' + esc(x.label) + '</button>';
        }).join('')
        + '</div></div>';
    }).join('');
    foundBox.hidden = !html;
    foundBox.querySelector('[data-found-groups]').innerHTML = html;
    markChips();
  }
  function chipValue(b) { var v = b.getAttribute('data-value'); return b.getAttribute('data-fill') === 'telephone' ? v.split('|')[1] : v; }
  function markChips() {
    foundBox.querySelectorAll('[data-fill]').forEach(function (b) {
      var name = b.getAttribute('data-fill'), f = form.elements[name], v = chipValue(b);
      var on = f && f.value.trim() !== '' && (name === 'telephone'
        ? f.value.replace(/\D/g, '') === v && form.elements.indicatif.value === b.getAttribute('data-value').split('|')[0]
        : f.value.trim().toUpperCase() === v.toUpperCase());
      b.classList.toggle('is-active', !!on);
      b.setAttribute('aria-pressed', on ? 'true' : 'false');
    });
  }
  foundBox.addEventListener('click', function (e) {
    var b = e.target.closest('[data-fill]'); if (!b) return;
    var name = b.getAttribute('data-fill'), f = form.elements[name], v = chipValue(b);
    if (name === 'telephone') form.elements.indicatif.value = b.getAttribute('data-value').split('|')[0];
    if (b.getAttribute('data-type')) { var r = form.querySelector('[name="type_client"][value="' + b.getAttribute('data-type') + '"]'); if (r && !r.checked) { r.checked = true; applyType(); } }
    f.value = name === 'numero_identifiant' ? v.toUpperCase() : v;
    f.dispatchEvent(new Event('input', { bubbles: true }));
    setFieldError(name, '');
    f.focus();
  });

  // ---------- Entreprise / particulier ----------
  function applyType() {
    var company = isCompany();
    form.querySelectorAll('[data-company-text]').forEach(function (n) { n.textContent = n.getAttribute(company ? 'data-company-text' : 'data-person-text'); });
    form.querySelectorAll('[data-company-placeholder]').forEach(function (n) { n.placeholder = n.getAttribute(company ? 'data-company-placeholder' : 'data-person-placeholder'); });
    checklist();
  }
  form.querySelectorAll('[name="type_client"]').forEach(function (n) { n.addEventListener('change', applyType); });

  // ---------- Champs ----------
  var checks = {
    nom_complet: function (v) { return v.trim().length >= 2 ? '' : (isCompany() ? 'Indiquez la raison sociale de l\'entreprise.' : 'Indiquez le nom complet du client.'); },
    telephone: function (v) { var d = v.replace(/\D/g, ''); return !d || (d.length >= 6 && d.length <= 15) ? '' : 'Numéro invalide (6 à 15 chiffres, sans l\'indicatif) — ou laissez le champ vide.'; },
    email: function (v) { v = v.trim(); return !v || /^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test(v) ? '' : 'Adresse e-mail invalide.'; },
    adresse: function (v) { return /[^\s@]+@[^\s@]+\.[^\s@]{2,}/.test(v) ? 'L\'adresse ne doit pas contenir d\'e-mail : indiquez-le dans le champ « E-mail ».' : ''; },
    numero_identifiant: function (v) { v = v.trim(); return !v || /^[A-Z0-9][A-Z0-9 .\/\-]{2,99}$/i.test(v) ? '' : 'Numéro invalide : lettres, chiffres, espaces, « / », « - » ou « . ».'; }
  };
  function setFieldError(name, msg) {
    var f = form.elements[name], box = form.querySelector('[data-error-for="' + name + '"]');
    if (!f || !box) return;
    box.textContent = msg; box.hidden = !msg;
    if (msg) f.setAttribute('aria-invalid', 'true'); else f.removeAttribute('aria-invalid');
  }
  Object.keys(checks).forEach(function (name) {
    var f = form.elements[name];
    f.addEventListener('blur', function () { if (f.value.trim()) setFieldError(name, checks[name](f.value)); });
    f.addEventListener('input', function () { if (f.getAttribute('aria-invalid') === 'true') setFieldError(name, checks[name](f.value)); checklist(); markChips(); });
  });
  form.elements.indicatif.addEventListener('change', markChips);

  // ---------- Doublons : contrôle en direct pendant la saisie ----------
  var dup = { box: document.getElementById('biz-dup'), timer: null, run: 0, key: '' };
  var attach = form.querySelector('[data-attach]'), force = form.querySelector('[data-force]');
  function dupCheck() {
    clearTimeout(dup.timer);
    dup.timer = setTimeout(function () {
      var p = { nom: form.elements.nom_complet.value.trim(), tel: form.elements.telephone.value, ident: form.elements.numero_identifiant.value.trim(), indicatif: form.elements.indicatif.value };
      var key = JSON.stringify(p);
      if (key === dup.key) return; dup.key = key;
      if (p.nom.length < 3 && p.tel.replace(/\D/g, '').length < 6 && p.ident.length < 4) { dupShow([]); return; }
      var run = ++dup.run;
      fetch('vault/entreprise-pieces.php?check=1&' + new URLSearchParams(p).toString(), { cache: 'no-store', credentials: 'same-origin' })
        .then(function (r) { return r.ok ? r.json() : { matches: [] }; })
        .then(function (d) { if (run === dup.run) dupShow((d.matches || []).filter(function (m) { return !m.archived; })); })
        .catch(function () {});
    }, 400);
  }
  function dupShow(matches) {
    var keep = attach.value;
    dup.box.querySelector('[data-dup-list]').innerHTML = matches.map(function (m) {
      return '<label class="biz-dup__item"><input type="radio" name="dup_choice" value="' + esc(m.uuid) + '"' + (keep === m.uuid ? ' checked' : '') + '>'
        + '<span><strong>' + esc(m.name) + '</strong><small>' + esc(m.reason + ' · ' + m.type + (m.phone ? ' · ' + m.phone : '') + (m.idNumber ? ' · ' + m.idNumber : '') + (m.pending ? ' · à vérifier' : '')) + '</small>'
        + '<em>Ajouter les documents à ce dossier</em></span></label>';
    }).join('');
    if (keep && !matches.some(function (m) { return m.uuid === keep; })) attach.value = '';
    var newRadio = dup.box.querySelector('input[value="new"]');
    if (!matches.length) { newRadio.checked = false; force.value = ''; }
    dup.box.hidden = !matches.length;
    checklist();
  }
  dup.box.addEventListener('change', function (e) {
    if (e.target.name !== 'dup_choice') return;
    attach.value = e.target.value === 'new' ? '' : e.target.value;
    force.value = e.target.value === 'new' ? '1' : '';
    checklist();
  });
  ['nom_complet', 'telephone', 'numero_identifiant'].forEach(function (n) { form.elements[n].addEventListener('input', dupCheck); });
  form.elements.indicatif.addEventListener('change', dupCheck);

  // ---------- Récapitulatif ----------
  function dupPending() { return !dup.box.hidden && !attach.value && !force.value; }
  function checklist() {
    var reading = items.filter(function (it) { return it.status === 'reading' || it.status === 'ocr'; }).length;
    var rows = [
      [items.length > 0, items.length ? items.length + ' document' + (items.length > 1 ? 's' : '') + (reading ? ' — lecture en cours (' + reading + ')' : '') : 'Documents', true],
      [attach.value ? true : form.elements.nom_complet.value.trim().length >= 2, attach.value ? 'Dossier existant choisi' : (isCompany() ? 'Raison sociale' : 'Nom complet'), true],
      [form.elements.telephone.value.replace(/\D/g, '').length >= 6, 'Téléphone', false],
      [form.elements.numero_identifiant.value.trim().length >= 3, 'N° d\'identification', false]
    ];
    if (!dup.box.hidden) rows.splice(2, 0, [!dupPending(), 'Doublon possible : choix fait', true]);
    document.getElementById('biz-checklist').innerHTML = rows.map(function (r) {
      return '<li class="' + (r[0] ? 'is-done' : '') + (r[2] ? '' : ' is-optional') + '"><span class="kyc-check">' + (r[0] ? I.ok : '') + '</span>'
        + '<span class="kyc-checklist__label">' + esc(r[1]) + '</span>' + (r[2] ? '' : '<small>si connu</small>') + '</li>';
    }).join('');
    if (!submitBtn.disabled) submitBtn.querySelector('[data-label]').textContent = attach.value ? 'Ajouter les documents au dossier' : 'Enregistrer le dossier';
  }

  // ---------- Envoi ----------
  var submitBtn = document.getElementById('biz-submit');
  function submitting(on) {
    submitBtn.disabled = on;
    submitBtn.querySelector('[data-icon]').hidden = on;
    submitBtn.querySelector('[data-spinner]').hidden = !on;
    if (on) submitBtn.querySelector('[data-label]').textContent = 'Enregistrement en cours…'; else checklist();
  }
  form.addEventListener('submit', function (e) {
    var first = null;
    Object.keys(checks).forEach(function (name) {
      if (name === 'nom_complet' && attach.value) return;
      var msg = checks[name](form.elements[name].value);
      setFieldError(name, msg);
      if (msg && !first) first = form.elements[name];
    });
    if (!items.length) { setPiecesError('Ajoutez au moins un document du client (facture, reçu, virement, RIB, contrat…).'); first = first || drop; }
    else if (items.reduce(function (s, it) { return s + it.file.size; }, 0) > MAX_TOTAL) first = first || drop;
    if (!first && dupPending()) { first = dup.box; dup.box.classList.add('is-attention'); setTimeout(function () { dup.box.classList.remove('is-attention'); }, 1600); }
    if (first) {
      e.preventDefault();
      first.scrollIntoView({ behavior: 'smooth', block: 'center' });
      (first.focus ? first : form.elements.nom_complet).focus({ preventScroll: true });
      return;
    }
    sync();
    submitting(true);
  });
  window.addEventListener('pageshow', function () { submitting(false); });

  applyType();
  render();
  if (form.elements.nom_complet.value || form.elements.telephone.value || form.elements.numero_identifiant.value) dupCheck();
  var summary = document.getElementById('error-summary');
  if (summary) summary.focus();
})();
</script>

<?php dash_footer(); ?>
