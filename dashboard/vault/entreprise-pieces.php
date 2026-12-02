<?php
/**
 * GTC-Vault — Enregistrer une entreprise à partir de ses factures et reçus
 *
 * Cas d'usage : la direction transmet des factures / reçus d'entreprises à inscrire dans GTC-Vault, sans RCCM ni pièce
 * d'identité du représentant. Le dossier ne peut donc pas être « vérifié » d'emblée :
 *   - il est créé PROVISOIRE (review_status = 'pending', review_source = 'pieces_commerciales') : il apparaît dans
 *     l'onglet « À vérifier » du répertoire, avec la liste des pièces manquantes (RCCM, représentant légal) ;
 *   - les factures / reçus sont archivés comme pièces du dossier (type « autre », libellé « Facture », « Reçu »…) ;
 *   - seule la raison sociale est obligatoire ; téléphone, N° RCCM / NIU, e-mail et adresse sont repris des pièces
 *     quand ils y figurent (lecture des PDF dans le navigateur avec PDF.js, rien n'est envoyé ailleurs) ;
 *   - entreprise déjà connue (même nom, téléphone ou N°) : les pièces sont AJOUTÉES à son dossier au lieu d'en créer
 *     un second, et ses champs vides sont complétés (jamais écrasés) ;
 *   - « Enregistrer et saisir la suivante » : le formulaire revient vide pour enchaîner les entreprises.
 *
 * Contrôle en direct des doublons : GET ?check=1&nom=…&tel=…&ident=… (JSON, lecture seule).
 * Sécurité : connexion + rôle VAULT_ROLES, jeton CSRF, type réel des fichiers (finfo), stockage hors web,
 * transaction (fichiers effacés si l'enregistrement échoue), journal d'activité + journal de sécurité KYC.
 */
declare(strict_types=1);

require_once __DIR__ . '/../../includes/vault.php';
require_once __DIR__ . '/../../includes/kyc_link.php';
require_once __DIR__ . '/../../includes/settings.php';   // identifiants de GTC, écartés des valeurs repérées

const BIZ_MAX_FILES = 8;
const BIZ_MAX_TOTAL = 20 * 1024 * 1024;   // 20 Mo par envoi (8 pièces de 2,5 Mo en moyenne)
/** Nature d'une pièce commerciale → libellé enregistré (client_documents.libelle, type_document = 'autre'). */
const BIZ_KINDS = [
    'facture'  => 'Facture',
    'recu'     => 'Reçu',
    'devis'    => 'Devis / bon de commande',
    'autre'    => 'Pièce commerciale',
];
const BIZ_SOURCE = 'pieces_commerciales';

$isCheck = ($_GET['check'] ?? '') === '1';
$user    = vault_guard($isCheck ? 'json' : false);
$userId  = (int) $user['id'];
$csrf    = vault_csrf();

/** Raison sociale ramenée à l'essentiel : majuscules sans accents, formes juridiques et ponctuation retirées. */
function biz_norm_name(string $name): string
{
    $s = mb_strtoupper(trim($name));
    $s = strtr($s, ['À' => 'A', 'Â' => 'A', 'Ä' => 'A', 'É' => 'E', 'È' => 'E', 'Ê' => 'E', 'Ë' => 'E', 'Î' => 'I', 'Ï' => 'I',
                    'Ô' => 'O', 'Ö' => 'O', 'Ù' => 'U', 'Û' => 'U', 'Ü' => 'U', 'Ç' => 'C', '&' => ' ET ']);
    $s = (string) preg_replace('/[^A-Z0-9]+/', ' ', $s);
    $s = (string) preg_replace('/\b(SARLU|SARL|SUARL|SAS|SASU|SA|SNC|SCS|GIE|SCI|ETS|ETABLISSEMENTS?|STE|SOCIETE|LTD|LIMITED|INC|PLC|CO|CIE)\b/', ' ', $s);
    return trim((string) preg_replace('/\s+/', ' ', $s));
}

/** Identifiant (RCCM / NIU) comparable : lettres et chiffres seuls. */
function biz_norm_id(string $id): string
{
    return (string) preg_replace('/[^A-Z0-9]/', '', strtoupper($id));
}

/**
 * Dossiers existants qui ressemblent à l'entreprise saisie : même N° (RCCM / NIU), même téléphone ou même raison sociale.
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
            $add($r, 'même N° RCCM / NIU');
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
                $add($r, 'même raison sociale');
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
$old     = ['indicatif' => '+237', 'next' => '1'];
$matches = [];
$flash   = $_SESSION['biz_flash'] ?? null;
unset($_SESSION['biz_flash']);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (empty($_POST) && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        $errors['_form'] = 'L\'envoi est trop volumineux : 20 Mo au total et 5 Mo par fichier au maximum.';
    }
    $in = [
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

    if (isset($errors['_form'])) {
        // envoi trop volumineux : rien d'autre à contrôler
    } elseif (!hash_equals($csrf, (string) ($_POST['csrf_token'] ?? ''))) {
        $errors['_form'] = 'Votre session a expiré. Vérifiez la saisie, sélectionnez à nouveau les pièces puis renvoyez le formulaire.';
    } else {
        // Dossier existant choisi (pièces ajoutées) ou nouveau dossier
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
            $errors['nom_complet'] = 'Indiquez la raison sociale de l\'entreprise.';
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

        // Pièces commerciales : 1 à BIZ_MAX_FILES fichiers JPG / PNG / PDF
        $uploads = biz_uploaded('pieces');
        $kinds   = (array) ($_POST['pieces_kind'] ?? []);
        $files   = [];
        $total   = 0;
        if (!$uploads) {
            $errors['pieces'] = 'Ajoutez au moins une facture ou un reçu de l\'entreprise.';
        } elseif (count($uploads) > BIZ_MAX_FILES) {
            $errors['pieces'] = BIZ_MAX_FILES . ' pièces au maximum par envoi.';
        } else {
            foreach ($uploads as $i => $f) {
                $check = kyc_check_file($f);
                if (is_string($check)) {
                    $errors['pieces'] = '« ' . mb_substr(basename((string) $f['name']), 0, 60) . ' » : ' . $check;
                    break;
                }
                $kind = (string) ($kinds[$i] ?? 'facture');
                $files[] = $f + ['ext' => $check[0], 'mime' => $check[1], 'libelle' => BIZ_KINDS[$kind] ?? BIZ_KINDS['autre']];
                $total += (int) $f['size'];
            }
            if (!isset($errors['pieces']) && $total > BIZ_MAX_TOTAL) {
                $errors['pieces'] = 'Les pièces dépassent 20 Mo au total : envoyez-les en deux fois (la seconde fois, ajoutez-les au dossier existant).';
            }
        }

        $phone = biz_phone($in['indicatif'], $in['telephone']);

        // Doublon : proposé avant toute création (sauf « Créer quand même »)
        if (!$errors && !$target && !$in['force_new']) {
            $matches = array_values(array_filter(biz_matches($in['nom_complet'], $phone, $in['numero_identifiant']), fn ($m) => !$m['archived']));
            if ($matches) {
                $errors['_form'] = count($matches) > 1
                    ? 'Des dossiers GTC-Vault ressemblent à cette entreprise : ajoutez les pièces à l\'un d\'eux, ou confirmez qu\'il s\'agit d\'une autre entreprise.'
                    : 'Un dossier GTC-Vault existe déjà pour ' . $matches[0]['name'] . ' (' . $matches[0]['reason'] . ') : ajoutez-y les pièces, ou confirmez qu\'il s\'agit d\'une autre entreprise.';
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
                    $set = [];
                    $params = [];
                    foreach (['telephone' => $phone, 'email' => $in['email'], 'adresse' => $in['adresse'], 'numero_identifiant' => $in['numero_identifiant']] as $col => $value) {
                        if ($value !== '' && trim((string) ($target[$col] ?? '')) === '') {
                            $set[] = "{$col} = ?";
                            $params[] = $value;
                            $filled[] = ['telephone' => 'téléphone', 'email' => 'e-mail', 'adresse' => 'adresse', 'numero_identifiant' => 'N° RCCM / NIU'][$col];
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
                                   VALUES (?, \'entreprise\', ?, ?, ?, ?, ?, ?, ?, ?, \'pending\', ?)')
                        ->execute([$uuid, $name, $phone, $in['email'] ?: null, $in['adresse'] ?: null, $in['numero_identifiant'] ?: null, $now, $now, $userId, BIZ_SOURCE]);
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
                $pieces = $n . ' pièce' . ($n > 1 ? 's' : '') . ' commerciale' . ($n > 1 ? 's' : '') . ' (' . $detail . ')';
                if ($target) {
                    activity_log('update', 'kyc_client', $clientId, $name, ['pieces' => $detail, 'origine' => 'factures / reçus'] + ($filled ? ['complété' => implode(', ', $filled)] : []), $user);
                    vault_audit('document_add', ['uuid' => $uuid, 'nom_complet' => $name], null,
                        $user['name'] . ' a ajouté ' . $pieces . ' au dossier de ' . $name . ($filled ? ' et complété : ' . implode(', ', $filled) : ''));
                } else {
                    activity_log('create', 'kyc_client', $clientId, $name, ['type' => 'entreprise', 'pieces' => $detail,
                        'origine' => 'factures / reçus', 'statut' => 'provisoire, à vérifier'], $user);
                    vault_audit('client_create', ['uuid' => $uuid, 'nom_complet' => $name], null,
                        $user['name'] . ' a créé le dossier KYC PROVISOIRE de l\'entreprise ' . $name . ' à partir de ' . $pieces
                        . ' ; RCCM et pièce du représentant légal à obtenir, puis validation par la conformité');
                }

                $_SESSION['biz_flash'] = ['name' => $name, 'uuid' => $uuid, 'docs' => $n, 'added' => (bool) $target, 'filled' => $filled];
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

// Identifiants propres à GTC (en-tête des factures émises par GTC) : jamais proposés comme ceux de l'entreprise
$own = [];
foreach (settings_all() + ['company_niu' => company_niu()] as $key => $value) {
    if (preg_match('/^company_.*(phone|tel|mail|niu|rccm|whatsapp)/i', (string) $key) && trim((string) $value) !== '') {
        foreach (preg_split('/[,;\/]|\s{2,}/', (string) $value) ?: [] as $part) {
            $part = strtoupper((string) preg_replace('/[^A-Za-z0-9@.]/', '', $part));
            if (strlen($part) >= 6) {
                $own[] = str_contains($part, '@') ? $part : (string) preg_replace('/^(00)?237(?=\d{9}$)/', '', $part);
            }
        }
    }
}
$ownName = biz_norm_name(setting('company_name', 'Global Trading Corporation'));

$errField = fn (string $name) => '<p class="field__error" id="' . h($name) . '-error" data-error-for="' . h($name) . '"'
    . (isset($errors[$name]) ? '>' . h($errors[$name]) : ' hidden>') . '</p>';
$invalid = fn (string $name) => isset($errors[$name]) ? ' aria-invalid="true"' : '';

vault_header('GTC-Vault · Entreprise sur factures');
?>

<div class="toolbar">
    <a href="vault/clients.php" class="btn btn--ghost"><?= icon('arrow-left') ?> Répertoire KYC</a>
    <p class="page-intro">Inscrire une entreprise à partir de ses <strong>factures et reçus</strong> : déposez les pièces, reprenez les informations repérées, enregistrez. Le dossier est créé <strong>provisoire</strong> (RCCM et représentant légal à obtenir plus tard).</p>
</div>

<?php if ($flash && isset($_GET['ok'])): ?>
    <div class="alert alert--success" role="status" data-biz-flash>
        <?= icon('check') ?>
        <div>
            <p><strong><?= $flash['added']
                ? (int) $flash['docs'] . ' pièce' . ($flash['docs'] > 1 ? 's' : '') . ' ajoutée' . ($flash['docs'] > 1 ? 's' : '') . ' au dossier de ' . h($flash['name'])
                : 'Entreprise ' . h($flash['name']) . ' enregistrée' ?></strong>
                — <?= $flash['added'] ? ($flash['filled'] ? 'complété : ' . h(implode(', ', $flash['filled'])) . '.' : 'aucun champ modifié.') : (int) $flash['docs'] . ' pièce' . ($flash['docs'] > 1 ? 's' : '') . ' archivée' . ($flash['docs'] > 1 ? 's' : '') . ', dossier à vérifier.' ?>
                Saisissez l'entreprise suivante.</p>
            <p class="vault-flash-links"><a href="vault/client.php?uuid=<?= h($flash['uuid']) ?>">Ouvrir la fiche</a> · <a href="vault/clients.php?etat=provisoires">Dossiers à vérifier</a></p>
        </div>
    </div>
<?php endif; ?>

<?php if ($errors): ?>
    <div class="alert alert--error" role="alert" id="error-summary" tabindex="-1">
        <?= icon('alert') ?>
        <div>
            <p><strong><?= h($errors['_form'] ?? 'L\'entreprise n\'a pas été enregistrée : corrigez les points signalés.') ?></strong></p>
            <p>Pour votre sécurité, les fichiers ne sont pas conservés après une erreur : sélectionnez-les à nouveau.</p>
        </div>
    </div>
<?php endif; ?>

<form method="post" enctype="multipart/form-data" novalidate id="biz-form" class="dash-grid dash-grid--aside"
      data-max-bytes="<?= KYC_MAX_BYTES ?>" data-max-files="<?= BIZ_MAX_FILES ?>" data-max-total="<?= BIZ_MAX_TOTAL ?>">
    <input type="hidden" name="csrf_token" value="<?= h($csrf) ?>">
    <input type="hidden" name="attach_to" value="" data-attach>
    <input type="hidden" name="force_new" value="" data-force>

    <div class="vault-stack">
        <!-- ==================== 1. FACTURES ET REÇUS ==================== -->
        <section class="panel" aria-labelledby="s-pieces">
            <header class="panel__head">
                <h2 class="panel__title" id="s-pieces"><span class="vault-step">1</span> Factures et reçus de l'entreprise</h2>
                <span class="cell-sub">JPG, PNG ou PDF · <?= BIZ_MAX_FILES ?> fichiers · 5 Mo par fichier</span>
            </header>

            <label for="pieces" data-drop class="kyc-drop biz-drop<?= isset($errors['pieces']) ? ' is-invalid' : '' ?>">
                <input type="file" id="pieces" name="pieces[]" multiple class="visually-hidden"
                       accept=".jpg,.jpeg,.png,.pdf,image/jpeg,image/png,application/pdf" aria-describedby="pieces-hint pieces-error">
                <span class="kyc-drop__icon"><?= vault_icon('upload') ?></span>
                <span class="kyc-drop__text"><strong>Choisir les factures / reçus</strong> ou glissez-les ici</span>
                <span class="kyc-drop__hint" id="pieces-hint">Plusieurs fichiers à la fois. Les PDF sont lus automatiquement pour repérer nom, téléphone, RCCM, NIU et e-mail.</span>
            </label>
            <p class="field__error" id="pieces-error" data-error-for="pieces" role="alert"><?= h($errors['pieces'] ?? '') ?></p>

            <ul class="biz-files" id="biz-files" aria-label="Pièces sélectionnées"></ul>

            <!-- Aperçu de la pièce choisie : on saisit en la regardant -->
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

        <!-- ==================== 2. ENTREPRISE ==================== -->
        <section class="panel" aria-labelledby="s-biz">
            <header class="panel__head">
                <h2 class="panel__title" id="s-biz"><span class="vault-step">2</span> L'entreprise</h2>
            </header>

            <!-- Informations repérées dans les PDF : un clic les place dans le champ -->
            <div class="biz-found" id="biz-found" hidden>
                <p class="biz-found__title"><?= icon('search') ?> Repéré dans les pièces <small>— cliquez pour reprendre une valeur (vérifiez qu'elle concerne bien l'entreprise et non l'émetteur de la facture)</small></p>
                <div class="biz-found__groups" data-found-groups></div>
            </div>

            <div class="form-grid vault-form-grid">
                <div class="field field--full">
                    <label for="nom_complet">Raison sociale <span class="text-danger">*</span></label>
                    <input type="text" id="nom_complet" name="nom_complet" required minlength="2" maxlength="255" autocomplete="off"
                           value="<?= h($old['nom_complet'] ?? '') ?>"<?= $invalid('nom_complet') ?>
                           placeholder="Ex. : SOCIÉTÉ AFRICAINE DE NÉGOCE SARL" aria-describedby="nom_complet-error">
                    <?= $errField('nom_complet') ?>
                </div>

                <div class="field">
                    <label for="telephone">Téléphone <span class="field__hint">(si indiqué sur la pièce)</span></label>
                    <div class="vault-phone">
                        <label for="indicatif" class="visually-hidden">Indicatif du pays</label>
                        <select id="indicatif" name="indicatif" data-native>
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
                    <label for="email">E-mail <span class="field__hint">(facultatif)</span></label>
                    <input type="email" id="email" name="email" maxlength="150" autocomplete="off" inputmode="email"
                           value="<?= h($old['email'] ?? '') ?>" placeholder="contact@entreprise.cm"<?= $invalid('email') ?> aria-describedby="email-error">
                    <?= $errField('email') ?>
                </div>

                <div class="field field--full">
                    <label for="numero_identifiant">N° RCCM ou NIU <span class="field__hint">(si indiqué sur la pièce)</span></label>
                    <input type="text" id="numero_identifiant" name="numero_identifiant" maxlength="100" autocomplete="off" class="vault-uppercase vault-mono"
                           value="<?= h($old['numero_identifiant'] ?? '') ?>"<?= $invalid('numero_identifiant') ?>
                           placeholder="Ex. : RC/DLA/2019/B/2990 ou M051712345678Z" aria-describedby="numero_identifiant-error">
                    <?= $errField('numero_identifiant') ?>
                </div>

                <div class="field field--full">
                    <label for="adresse">Adresse <span class="field__hint">(facultatif)</span></label>
                    <textarea id="adresse" name="adresse" rows="2" maxlength="2000" autocomplete="off" placeholder="Quartier, rue, ville, pays"<?= $invalid('adresse') ?> aria-describedby="adresse-error"><?= h($old['adresse'] ?? '') ?></textarea>
                    <?= $errField('adresse') ?>
                </div>
            </div>
        </section>
    </div>

    <!-- ==================== DOUBLONS, RÉCAPITULATIF ET ENVOI ==================== -->
    <aside class="vault-aside">
        <section class="panel biz-dup" id="biz-dup"<?= $matches ? '' : ' hidden' ?> aria-live="polite">
            <h2 class="panel__title"><?= icon('alert') ?> Déjà dans GTC-Vault ?</h2>
            <p class="biz-dup__lead">Ces dossiers ressemblent à l'entreprise saisie. Choisissez où ranger les pièces :</p>
            <div class="biz-dup__list" data-dup-list>
                <?php foreach ($matches as $m): ?>
                    <label class="biz-dup__item">
                        <input type="radio" name="dup_choice" value="<?= h($m['uuid']) ?>">
                        <span><strong><?= h($m['name']) ?></strong><small><?= h($m['reason'] . ($m['phone'] ? ' · ' . $m['phone'] : '') . ($m['idNumber'] ? ' · ' . $m['idNumber'] : '')) ?></small>
                            <em>Ajouter les pièces à ce dossier</em></span>
                    </label>
                <?php endforeach; ?>
            </div>
            <label class="biz-dup__item biz-dup__item--new">
                <input type="radio" name="dup_choice" value="new">
                <span><strong>C'est une autre entreprise</strong><small>Créer un nouveau dossier</small></span>
            </label>
        </section>

        <section class="panel">
            <h2 class="panel__title">Récapitulatif</h2>
            <ul class="kyc-checklist" id="biz-checklist" aria-live="polite"></ul>
            <p class="kyc-total"><span>Pièces sélectionnées</span><strong id="biz-total">0 · 0 Ko</strong></p>
            <label class="check biz-next">
                <input type="checkbox" name="next" value="1" <?= ($old['next'] ?? '') === '1' ? 'checked' : '' ?>>
                <span>Saisir une autre entreprise après l'enregistrement</span>
            </label>
            <button type="submit" id="biz-submit" class="btn btn--primary btn--block kyc-submit">
                <span data-icon><?= icon('shield') ?></span>
                <span class="vault-spin" data-spinner hidden aria-hidden="true"></span>
                <span data-label>Enregistrer l'entreprise</span>
            </button>
            <p class="vault-note"><?= icon('clock') ?> Dossier provisoire : il apparaît dans « À vérifier ». Ajoutez le RCCM et la pièce du représentant légal dès que possible, puis faites-le valider.</p>
        </section>
    </aside>
</form>

<script src="vault/assets/pdfjs/pdf.min.js"></script>
<script>
(function () {
  'use strict';

  var form = document.getElementById('biz-form');
  var MAX = +form.getAttribute('data-max-bytes'), MAX_FILES = +form.getAttribute('data-max-files'), MAX_TOTAL = +form.getAttribute('data-max-total');
  var OWN = <?= json_encode(array_values(array_unique($own)), JSON_HEX_TAG | JSON_HEX_AMP) ?>, OWN_NAME = <?= json_encode($ownName, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?>;
  var KINDS = <?= json_encode(BIZ_KINDS, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?>;
  var TYPES = { 'image/jpeg': 'JPG', 'image/png': 'PNG', 'application/pdf': 'PDF' };
  var EXT = /\.(jpe?g|png|pdf)$/i;
  var input = document.getElementById('pieces'), drop = form.querySelector('[data-drop]'), list = document.getElementById('biz-files');
  var SVG = function (p) { return '<svg class="icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' + p + '</svg>'; };
  var I = {
    ok: SVG('<path d="m5 12 5 5 9-10"/>'), x: SVG('<path d="M18 6 6 18M6 6l12 12"/>'), eye: SVG('<path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/>'),
    pdf: SVG('<path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8l-5-5Z"/><path d="M14 3v5h5"/>')
  };
  if (window.pdfjsLib) pdfjsLib.GlobalWorkerOptions.workerSrc = 'vault/assets/pdfjs/pdf.worker.min.js';

  function esc(t) { return String(t).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
  function fmtSize(b) { return b < 1048576 ? Math.max(1, Math.round(b / 1024)) + ' Ko' : (b / 1048576).toFixed(1).replace('.', ',') + ' Mo'; }

  // ---------- Pièces : liste, nature (facture / reçu…), lecture des PDF ----------
  var items = [];   // { file, kind, url, text, pdf, status }
  var seq = 0;

  function sync() {
    // Les fichiers retenus sont recopiés dans le champ (envoi classique du formulaire, ordre = ordre de la liste)
    try { var dt = new DataTransfer(); items.forEach(function (it) { dt.items.add(it.file); }); input.files = dt.files; } catch (e) { /* navigateur ancien : sélection telle quelle */ }
  }
  function setPiecesError(msg) {
    var box = form.querySelector('[data-error-for="pieces"]');
    box.textContent = msg; drop.classList.toggle('is-invalid', !!msg);
  }
  function guessKind(name, text) {
    var s = (name + ' ' + (text || '').slice(0, 600)).toLowerCase();
    if (/re[çc]u|receipt|quittance/.test(s)) return 'recu';
    if (/devis|proforma|pro-forma|bon de commande|quotation/.test(s)) return 'devis';
    return 'facture';
  }

  function addFiles(fileList) {
    var refused = [];
    Array.prototype.forEach.call(fileList, function (file) {
      if (items.length >= MAX_FILES) { refused.push(file.name + ' : ' + MAX_FILES + ' pièces au maximum'); return; }
      if (!(file.type in TYPES) || !EXT.test(file.name)) { refused.push(file.name + ' : format refusé (JPG, PNG ou PDF)'); return; }
      if (file.size > MAX) { refused.push(file.name + ' : trop lourd (' + fmtSize(file.size) + ', 5 Mo au maximum)'); return; }
      if (!file.size) { refused.push(file.name + ' : fichier vide'); return; }
      if (items.some(function (it) { return it.file.name === file.name && it.file.size === file.size; })) return;   // même fichier déposé deux fois
      var it = { id: ++seq, file: file, kind: guessKind(file.name), url: URL.createObjectURL(file), text: '', status: file.type === 'application/pdf' ? 'reading' : 'image' };
      items.push(it);
      if (it.status === 'reading') readPdf(it);
    });
    setPiecesError(refused.length ? refused.join(' · ') : '');
    sync(); render(); found();
    if (items.length && !preview.item) showPreview(items[0]);
  }

  function readPdf(it) {
    if (!window.pdfjsLib) { it.status = 'noread'; render(); return; }
    it.file.arrayBuffer()
      .then(function (buf) { return pdfjsLib.getDocument({ data: new Uint8Array(buf), isEvalSupported: false, enableXfa: false, disableAutoFetch: true }).promise; })
      .then(function (pdf) {
        it.pdf = pdf;
        var pages = [];
        for (var p = 1; p <= Math.min(pdf.numPages, 3); p++) pages.push(pdf.getPage(p).then(function (page) { return page.getTextContent(); }));
        return Promise.all(pages);
      })
      .then(function (contents) {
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
        it.status = it.text.replace(/\s/g, '').length > 20 ? 'read' : 'scan';
        if (it.kind === 'facture') it.kind = guessKind(it.file.name, it.text);
        render(); found();
        if (preview.item === it) showPreview(it);
      })
      .catch(function () { it.status = 'noread'; render(); });
  }

  function removeItem(id) {
    items = items.filter(function (it) { if (it.id === id) { URL.revokeObjectURL(it.url); if (preview.item === it) preview.item = null; return false; } return true; });
    sync(); render(); found();
    if (!preview.item) items.length ? showPreview(items[0]) : hidePreview();
  }

  var STATUS = { reading: 'Lecture du PDF…', read: 'Texte lu', scan: 'PDF scanné : à lire à l\'œil', noread: 'Lecture impossible', image: 'Photo : à lire à l\'œil' };
  function render() {
    list.innerHTML = items.map(function (it, i) {
      var thumb = /^image\//.test(it.file.type) ? '<img src="' + it.url + '" alt="">' : I.pdf + '<span>PDF</span>';
      var opts = Object.keys(KINDS).map(function (k) { return '<option value="' + k + '"' + (k === it.kind ? ' selected' : '') + '>' + esc(KINDS[k]) + '</option>'; }).join('');
      return '<li class="biz-file' + (preview.item === it ? ' is-active' : '') + '" data-id="' + it.id + '">'
        + '<button type="button" class="biz-file__thumb kyc-file__thumb' + (/pdf/.test(it.file.type) ? ' kyc-file__thumb--pdf' : '') + '" data-show title="Afficher">' + thumb + '</button>'
        + '<div class="biz-file__body"><p class="kyc-file__name" title="' + esc(it.file.name) + '">' + esc(it.file.name) + '</p>'
        + '<p class="kyc-file__meta">' + (TYPES[it.file.type] || '') + ' · ' + fmtSize(it.file.size) + ' · <span class="biz-file__status biz-file__status--' + it.status + '">' + STATUS[it.status] + '</span></p></div>'
        + '<label class="visually-hidden" for="kind-' + it.id + '">Nature de la pièce ' + (i + 1) + '</label>'
        + '<select id="kind-' + it.id + '" name="pieces_kind[]" class="biz-file__kind" data-native data-kind>' + opts + '</select>'
        + '<button type="button" class="icon-btn" data-show aria-label="Afficher la pièce" title="Afficher">' + I.eye + '</button>'
        + '<button type="button" class="icon-btn icon-btn--danger" data-del aria-label="Retirer la pièce" title="Retirer">' + I.x + '</button></li>';
    }).join('');
    var bytes = items.reduce(function (s, it) { return s + it.file.size; }, 0);
    document.getElementById('biz-total').textContent = items.length + ' · ' + (bytes ? fmtSize(bytes) : '0 Ko');
    if (bytes > MAX_TOTAL) setPiecesError('Les pièces dépassent 20 Mo au total : envoyez-les en deux fois (la seconde fois, ajoutez-les au dossier existant).');
    checklist();
  }
  list.addEventListener('click', function (e) {
    var li = e.target.closest('.biz-file'); if (!li) return;
    var it = items.filter(function (x) { return x.id === +li.getAttribute('data-id'); })[0];
    if (e.target.closest('[data-del]')) removeItem(it.id);
    else if (e.target.closest('[data-show]')) showPreview(it);
  });
  list.addEventListener('change', function (e) {
    if (!e.target.matches('[data-kind]')) return;
    var it = items.filter(function (x) { return x.id === +e.target.closest('.biz-file').getAttribute('data-id'); })[0];
    if (it) it.kind = e.target.value;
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

  // ---------- Informations repérées dans le texte des PDF ----------
  var foundBox = document.getElementById('biz-found');
  var LEGAL = /\b(S\.?A\.?R\.?L\.?U?|SUARL|S\.?A\.?S\.?U?|S\.?A\.?|SNC|SCS|GIE|SCI|ETS|[ÉE]TABLISSEMENTS?|SOCI[ÉE]T[ÉE]|STE|GROUP[E]?|COMPANY|CORPORATION|LTD|LIMITED|ENTREPRISE|INTERNATIONAL|HOLDING|TRADING|SERVICES?)\b/i;
  function normId(s) { return s.toUpperCase().replace(/[^A-Z0-9@.]/g, ''); }
  function isOwn(v) {
    var n = normId(v).replace(/^(00)?237(?=\d{9}$)/, '');
    return OWN.some(function (o) { return o && (n === o || (n.length >= 9 && o.indexOf(n) !== -1)); });
  }
  function normName(s) {
    return s.toUpperCase().normalize('NFD').replace(/[̀-ͯ]/g, '').replace(/[^A-Z0-9]+/g, ' ')
      .replace(/\b(SARLU|SARL|SUARL|SAS|SASU|SA|SNC|SCS|GIE|SCI|ETS|ETABLISSEMENTS?|STE|SOCIETE|LTD|LIMITED|INC|PLC|CO|CIE)\b/g, ' ').replace(/\s+/g, ' ').trim();
  }
  function extract(text) {
    var out = { nom: [], tel: [], ident: [], email: [] }, seen = {};
    function push(k, v, label) {
      v = v.trim().replace(/\s+/g, ' ');
      var key = k + ':' + (k === 'nom' ? normName(v) : normId(v));
      if (!v || seen[key] || (k !== 'nom' && isOwn(v))) return;
      seen[key] = 1; out[k].push({ value: v, label: label || v });
    }
    // RCCM : ancien format « RC/DLA/2019/B/2990 », format OHADA « CM-DLA-01-2019-B12-00123 » ; NIU : « M051712345678Z »
    (text.match(/\bRC\s*\/\s*[A-Z]{2,4}\s*\/\s*\d{4}\s*\/\s*[A-Z]\s*\/\s*\d{1,6}\b/gi) || []).forEach(function (m) { push('ident', m.replace(/\s+/g, '').toUpperCase()); });
    (text.match(/\bCM[-\s]?[A-Z]{3}[-\s]?\d{2}[-\s]?\d{4}[-\s]?[A-Z]\d{0,2}[-\s]?\d{3,6}\b/gi) || []).forEach(function (m) { push('ident', m.toUpperCase()); });
    (text.match(/\b[MP]\s?\d{12}\s?[A-Z]\b/g) || []).forEach(function (m) { push('ident', m.replace(/\s/g, ''), 'NIU ' + m.replace(/\s/g, '')); });
    (text.match(/(?:N\.?I\.?U\.?|contribuable)\s*(?:N[°o]?)?\s*[:\-]?\s*([A-Z0-9]{9,16})/gi) || []).forEach(function (m) {
      var v = m.replace(/^.*?[:\-]\s*|^(?:N\.?I\.?U\.?|contribuable)\s*(?:N[°o]?)?\s*/i, '').trim();
      if (/\d{6}/.test(v)) push('ident', v.toUpperCase(), 'NIU ' + v.toUpperCase());
    });
    (text.match(/(?:\+|00)?\s?237[\s.\-]?[26]\d{2}[\s.\-]?\d{2}[\s.\-]?\d{2}[\s.\-]?\d{2}|\b[26]\d{2}[\s.\-]?\d{2}[\s.\-]?\d{2}[\s.\-]?\d{2}\b/g) || []).forEach(function (m) {
      var d = m.replace(/\D/g, '').replace(/^(00)?237/, '');
      if (d.length === 9) push('tel', d, d.replace(/^(\d)(\d{2})(\d{2})(\d{2})(\d{2})$/, '$1 $2 $3 $4 $5'));
    });
    (text.match(/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/gi) || []).forEach(function (m) { push('email', m.toLowerCase()); });
    text.split('\n').forEach(function (line) {
      line = line.replace(/^\s*(client|clients|doit|destinataire|factur[ée] [àa]|bill to|sold to|customer|soci[ée]t[ée]|raison sociale|nom)\s*[:\-]\s*/i, '').trim();
      if (line.length < 4 || line.length > 70 || !LEGAL.test(line) || /\d{5,}|@|www\.|https?:|\bt[ée]l\b|capital|rccm|\bniu\b|\bb\.?p\.?\s*\d/i.test(line)) return;
      if (OWN_NAME && normName(line).indexOf(OWN_NAME) !== -1) return;   // GTC elle-même (factures émises par GTC)
      push('nom', line.replace(/[,;:.]+$/, ''));
    });
    return out;
  }
  var GROUPS = [['nom', 'Raison sociale', 'nom_complet'], ['tel', 'Téléphone', 'telephone'], ['ident', 'RCCM / NIU', 'numero_identifiant'], ['email', 'E-mail', 'email']];
  function found() {
    var all = { nom: [], tel: [], ident: [], email: [] }, seen = {};
    items.forEach(function (it) {
      if (!it.text) return;
      var r = extract(it.text);
      Object.keys(r).forEach(function (k) { r[k].forEach(function (c) { var key = k + c.value; if (!seen[key]) { seen[key] = 1; all[k].push(c); } }); });
    });
    var html = GROUPS.map(function (g) {
      var c = all[g[0]].slice(0, 6);
      if (!c.length) return '';
      return '<div class="biz-found__group"><span class="biz-found__label">' + g[1] + '</span><div class="biz-found__chips">'
        + c.map(function (x) { return '<button type="button" class="chip biz-chip" data-fill="' + g[2] + '" data-value="' + esc(x.value) + '">' + esc(x.label) + '</button>'; }).join('')
        + '</div></div>';
    }).join('');
    foundBox.hidden = !html;
    foundBox.querySelector('[data-found-groups]').innerHTML = html;
    markChips();
  }
  function markChips() {
    foundBox.querySelectorAll('[data-fill]').forEach(function (b) {
      var f = form.elements[b.getAttribute('data-fill')];
      var on = f && f.value.trim() !== '' && (b.getAttribute('data-fill') === 'telephone' ? f.value.replace(/\D/g, '') === b.getAttribute('data-value') : f.value.trim().toUpperCase() === b.getAttribute('data-value').toUpperCase());
      b.classList.toggle('is-active', !!on);
      b.setAttribute('aria-pressed', on ? 'true' : 'false');
    });
  }
  foundBox.addEventListener('click', function (e) {
    var b = e.target.closest('[data-fill]'); if (!b) return;
    var name = b.getAttribute('data-fill'), f = form.elements[name], v = b.getAttribute('data-value');
    if (name === 'telephone') form.elements.indicatif.value = '+237';
    f.value = name === 'numero_identifiant' ? v.toUpperCase() : v;
    f.dispatchEvent(new Event('input', { bubbles: true }));
    setFieldError(name, '');
    f.focus();
  });

  // ---------- Champs ----------
  var checks = {
    nom_complet: function (v) { return v.trim().length >= 2 ? '' : 'Indiquez la raison sociale de l\'entreprise.'; },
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
        + '<span><strong>' + esc(m.name) + '</strong><small>' + esc(m.reason + (m.phone ? ' · ' + m.phone : '') + (m.idNumber ? ' · ' + m.idNumber : '') + (m.type !== 'Entreprise' ? ' · ' + m.type : '') + (m.pending ? ' · à vérifier' : '')) + '</small>'
        + '<em>Ajouter les pièces à ce dossier</em></span></label>';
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
    var rows = [
      [items.length > 0, items.length ? items.length + ' pièce' + (items.length > 1 ? 's' : '') + ' commerciale' + (items.length > 1 ? 's' : '') : 'Factures / reçus', true],
      [attach.value ? true : form.elements.nom_complet.value.trim().length >= 2, attach.value ? 'Dossier existant choisi' : 'Raison sociale', true],
      [form.elements.telephone.value.replace(/\D/g, '').length >= 6, 'Téléphone', false],
      [form.elements.numero_identifiant.value.trim().length >= 3, 'N° RCCM / NIU', false]
    ];
    if (!dup.box.hidden) rows.splice(2, 0, [!dupPending(), 'Doublon possible : choix fait', true]);
    document.getElementById('biz-checklist').innerHTML = rows.map(function (r) {
      return '<li class="' + (r[0] ? 'is-done' : '') + (r[2] ? '' : ' is-optional') + '"><span class="kyc-check">' + (r[0] ? I.ok : '') + '</span>'
        + '<span class="kyc-checklist__label">' + esc(r[1]) + '</span>' + (r[2] ? '' : '<small>si connu</small>') + '</li>';
    }).join('');
    submitBtn.querySelector('[data-label]').textContent = attach.value ? 'Ajouter les pièces au dossier' : 'Enregistrer l\'entreprise';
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
    if (!items.length) { setPiecesError('Ajoutez au moins une facture ou un reçu de l\'entreprise.'); first = first || drop; }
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

  render();
  if (form.elements.nom_complet.value || form.elements.telephone.value || form.elements.numero_identifiant.value) dupCheck();
  var summary = document.getElementById('error-summary');
  if (summary) summary.focus();
})();
</script>

<?php dash_footer(); ?>
