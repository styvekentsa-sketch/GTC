<?php
/**
 * GTC-Vault — Droits d'accès par rôle (administrateurs uniquement).
 *
 *   GET   tableau des droits : une colonne par rôle, un interrupteur par droit (catalogue VAULT_PERMS)
 *   POST  op=save    enregistre les droits cochés (perm[rôle][] = droit) ;
 *         op=reset   rétablit les droits d'origine (VAULT_ACCESS_DEFAULTS).
 *
 * Règles (includes/vault_access.php) : l'administrateur a toujours tous les droits ; un droit dépendant
 * (ex. « Télécharger les originaux » → « Consulter la Boîte ») est retiré avec celui dont il dépend, côté
 * navigateur comme côté serveur. Les droits s'appliquent dès la requête suivante de chaque compte.
 * Chaque modification est inscrite au Journal d'activité (rubrique Sécurité), avec le détail rôle par rôle.
 */
declare(strict_types=1);

require_once __DIR__ . '/../../includes/vault.php';

$user = vault_guard();
if (!is_admin()) {
    log_audit('access_denied', null, null, 'Réglage des droits GTC-Vault refusé (rôle « ' . ($user['role'] ?? '?') . ' »)');
    vault_forbidden_page($user);
}

// ---------- Enregistrement ----------
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_verify();
    $reset = post('op') === 'reset';
    if ($reset) {
        $changes = vault_access_reset();
    } else {
        $in = is_array($_POST['perm'] ?? null) ? $_POST['perm'] : [];
        // Seuls les rôles affichés (comptes possibles) sont modifiés ; un rôle prévu mais pas encore créé
        // (« conformite ») garde ses droits
        $matrix = vault_access_matrix();
        foreach (array_keys(vault_access_roles()) as $role) {
            $matrix[$role] = is_array($in[$role] ?? null) ? array_filter($in[$role], 'is_string') : [];
        }
        $changes = vault_access_save($matrix);
    }
    if ($changes || $reset) {
        settings_save(['vault_access_meta' => json_encode(['by' => (string) $user['name'], 'at' => date('Y-m-d H:i:s'), 'reset' => $reset], JSON_UNESCAPED_UNICODE)]);
    }
    if ($changes) {
        activity_log('security', 'vault_access', null, $reset ? 'Droits GTC-Vault : retour aux réglages d\'origine' : 'Droits GTC-Vault modifiés', $changes);
        $n = count($changes);
        flash('success', ($reset ? 'Droits d\'origine rétablis' : 'Droits enregistrés') . ' : ' . $n . ' rôle' . ($n > 1 ? 's' : '') . ' modifié' . ($n > 1 ? 's' : '')
            . '. Ils s\'appliquent immédiatement, sans reconnexion.');
    } else {
        flash('success', $reset ? 'Les droits étaient déjà ceux d\'origine.' : 'Aucun changement à enregistrer.');
    }
    redirect('acces.php');
}

// ---------- Données ----------
$roles   = vault_access_roles();                       // rôle => libellé (sans l'administrateur)
$matrix  = vault_access_matrix();
$counts  = array_column(db_all("SELECT role, COUNT(*) AS n FROM users WHERE status = 'actif' GROUP BY role"), 'n', 'role');
$meta    = json_decode(setting('vault_access_meta'), true);
$total   = count(VAULT_PERMS);
$custom  = vault_access_customized();

/** Résumé de l'accès d'un rôle : [libellé, ton du badge]. */
function access_level(array $perms): array
{
    if (!$perms) {
        return ['Aucun accès', 'muted'];
    }
    if (!in_array('access', $perms, true)) {
        return ['Caisse seulement', 'info'];
    }
    if (count($perms) === count(VAULT_PERMS)) {
        return ['Accès complet', 'success'];
    }
    $writes = array_intersect($perms, ['create', 'verify', 'archive', 'delete', 'box_edit']);
    return $writes ? ['Accès partiel', 'warning'] : ['Consultation', 'info'];
}

/** « 3 comptes actifs » */
function accounts_label(int $n): string
{
    return $n === 0 ? 'Aucun compte actif' : $n . ' compte' . ($n > 1 ? 's' : '') . ' actif' . ($n > 1 ? 's' : '');
}

vault_header('GTC-Vault · Droits d\'accès');
?>

<div class="toolbar">
    <a href="vault/clients.php" class="btn btn--ghost"><?= icon('arrow-left') ?> Répertoire KYC</a>
    <div class="toolbar__actions">
        <a href="users.php" class="btn btn--ghost"><?= icon('users') ?> Comptes utilisateurs</a>
    </div>
</div>

<p class="page-intro">Choisissez ce que chaque rôle peut faire dans le GTC-Vault. Un changement s'applique <strong>immédiatement</strong> à tous les comptes du rôle,
    sans reconnexion. L'administrateur garde toujours tous les droits. Chaque modification est inscrite au <a href="activity.php?entity=vault_access">Journal d'activité</a>.</p>

<!-- ==================== RÉSUMÉ PAR RÔLE ==================== -->
<section class="access-roles" aria-label="Résumé par rôle">
    <article class="access-role access-role--admin">
        <div class="access-role__head">
            <span class="access-role__icon"><?= icon('shield') ?></span>
            <div><h2><?= h(USER_ROLES['admin']) ?></h2><p><?= h(accounts_label((int) ($counts['admin'] ?? 0))) ?></p></div>
        </div>
        <p class="access-role__foot"><span class="badge badge--success">Accès complet</span><small>Toujours, non modifiable</small></p>
    </article>
    <?php foreach ($roles as $role => $label): [$lvl, $tone] = access_level($matrix[$role] ?? []); ?>
        <article class="access-role" data-role-card="<?= h($role) ?>">
            <div class="access-role__head">
                <span class="access-role__icon"><?= vault_icon('user') ?></span>
                <div><h2><?= h($label) ?></h2><p><?= h(accounts_label((int) ($counts[$role] ?? 0))) ?></p></div>
            </div>
            <p class="access-role__foot"><span class="badge badge--<?= h($tone) ?>" data-level><?= h($lvl) ?></span>
                <small data-count><?= count($matrix[$role] ?? []) ?> droit<?= count($matrix[$role] ?? []) > 1 ? 's' : '' ?> sur <?= $total ?></small></p>
        </article>
    <?php endforeach; ?>
</section>

<!-- ==================== TABLEAU DES DROITS ==================== -->
<form method="post" action="vault/acces.php" class="panel access-panel" id="access-form" novalidate>
    <?= csrf_field() ?>
    <input type="hidden" name="op" value="save">
    <div class="access-scroll">
        <table class="access-table">
            <caption class="visually-hidden">Droits de chaque rôle dans le GTC-Vault</caption>
            <thead>
                <tr>
                    <th scope="col" class="access-table__perm">Droit</th>
                    <th scope="col" class="access-table__role"><?= h(USER_ROLES['admin']) ?></th>
                    <?php foreach ($roles as $role => $label): ?>
                        <th scope="col" class="access-table__role"><?= h($label) ?><small><?= h(accounts_label((int) ($counts[$role] ?? 0))) ?></small></th>
                    <?php endforeach; ?>
                </tr>
            </thead>
            <?php foreach (VAULT_PERM_GROUPS as $group => [$gTitle, $gDesc]): ?>
                <tbody>
                    <tr class="access-group">
                        <th scope="colgroup" colspan="<?= 2 + count($roles) ?>"><strong><?= h($gTitle) ?></strong> <span><?= h($gDesc) ?></span></th>
                    </tr>
                    <?php foreach (VAULT_PERMS as $perm => $p): if ($p['group'] !== $group) continue;
                        $needs = $p['needs']; ?>
                        <tr data-perm-row="<?= h($perm) ?>">
                            <th scope="row" class="access-table__perm">
                                <span class="access-perm">
                                    <span class="access-perm__label"><?= h($p['label']) ?><?php if (!empty($p['danger'])): ?> <span class="access-tag">Sensible</span><?php endif; ?></span>
                                    <small><?= h($p['hint']) ?></small>
                                    <?php if ($needs): ?><small class="access-perm__needs"><?= icon('lock') ?> Nécessite « <?= h(VAULT_PERMS[$needs]['label']) ?> »</small><?php endif; ?>
                                </span>
                            </th>
                            <td class="access-table__cell" data-label="<?= h(USER_ROLES['admin']) ?>">
                                <span class="access-always" title="L'administrateur a toujours tous les droits"><?= icon('check') ?><span class="visually-hidden">Toujours</span></span>
                            </td>
                            <?php foreach ($roles as $role => $label):
                                $on = in_array($perm, $matrix[$role] ?? [], true);
                                $def = in_array($perm, VAULT_ACCESS_DEFAULTS[$role] ?? [], true); ?>
                                <td class="access-table__cell" data-label="<?= h($label) ?>">
                                    <label class="vswitch<?= $on !== $def ? ' is-changed-default' : '' ?>" title="<?= h($label . ' : ' . $p['label']) ?>">
                                        <input type="checkbox" role="switch" name="perm[<?= h($role) ?>][]" value="<?= h($perm) ?>"
                                               data-role="<?= h($role) ?>" data-perm="<?= h($perm) ?>"<?= $needs ? ' data-needs="' . h($needs) . '"' : '' ?>
                                               data-initial="<?= $on ? '1' : '0' ?>"<?= $on ? ' checked' : '' ?><?= !empty($p['danger']) ? ' data-danger' : '' ?>>
                                        <span class="vswitch__track" aria-hidden="true"><span class="vswitch__thumb"></span></span>
                                        <span class="visually-hidden"><?= h($label . ' : ' . $p['label']) ?></span>
                                    </label>
                                </td>
                            <?php endforeach; ?>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            <?php endforeach; ?>
        </table>
    </div>

    <!-- Barre d'enregistrement (collée en bas tant qu'il y a des modifications) -->
    <div class="access-bar" data-bar>
        <p class="access-bar__status" data-status aria-live="polite">
            <?php if ($meta && !empty($meta['at'])): ?>
                Dernière modification le <?= h(implode(' à ', vault_date((string) $meta['at']))) ?> par <?= h((string) ($meta['by'] ?? '—')) ?><?= !empty($meta['reset']) ? ' (retour aux réglages d\'origine)' : '' ?>.
            <?php else: ?>
                Réglages d'origine du GTC-Vault.
            <?php endif; ?>
        </p>
        <span class="access-bar__actions">
            <button type="button" class="btn btn--ghost btn--sm" data-undo hidden>Annuler les modifications</button>
            <button type="submit" class="btn btn--primary btn--sm" data-save disabled><?= icon('save') ?> Enregistrer</button>
        </span>
    </div>
</form>

<?php if ($custom): ?>
    <form method="post" action="vault/acces.php" class="access-reset">
        <?= csrf_field() ?>
        <input type="hidden" name="op" value="reset">
        <button type="submit" class="vault-link-btn" data-confirm="Rétablir les droits d'origine du GTC-Vault ?&#10;&#10;Agents : consultation, création, validation, impression, archivage et Boîte (sans téléchargement des originaux). Caissiers : enregistrement d'un client depuis la caisse. Secrétariat : aucun accès."><?= icon('refresh') ?> Rétablir les droits d'origine</button>
    </form>
<?php endif; ?>

<!-- ==================== CONFIRMATION ==================== -->
<dialog id="access-confirm" class="vault-dialog" aria-labelledby="access-confirm-title">
    <div class="vault-dialog__head">
        <span class="vault-dialog__icon"><?= icon('lock') ?></span>
        <div>
            <h2 id="access-confirm-title">Confirmer les nouveaux droits</h2>
            <p>Ils s'appliquent tout de suite aux comptes concernés.</p>
        </div>
        <button type="button" class="icon-btn" data-dialog-close aria-label="Fermer"><?= vault_icon('x') ?></button>
    </div>
    <div class="access-changes" data-changes></div>
    <div class="vault-dialog__actions">
        <span class="vault-dialog__end">
            <button type="button" class="btn btn--ghost btn--sm" data-dialog-close>Revenir</button>
            <button type="button" class="btn btn--primary btn--sm" data-confirm-save><?= icon('check') ?> Enregistrer</button>
        </span>
    </div>
</dialog>

<script>
(function () {
  'use strict';

  var form = document.getElementById('access-form');
  var boxes = Array.prototype.slice.call(form.querySelectorAll('input[data-perm]'));
  var saveBtn = form.querySelector('[data-save]'), undoBtn = form.querySelector('[data-undo]');
  var bar = form.querySelector('[data-bar]'), status = form.querySelector('[data-status]'), statusHtml = status.innerHTML;
  var dlg = document.getElementById('access-confirm');
  var ROLES = <?= json_encode($roles, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
  var PERMS = <?= json_encode(array_map(fn ($p) => $p['label'], VAULT_PERMS), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
  var COUNTS = <?= json_encode(array_map('intval', $counts)) ?>;
  var TOTAL = <?= $total ?>;
  var submitting = false;

  function box(role, perm) { return form.querySelector('input[data-role="' + role + '"][data-perm="' + perm + '"]'); }
  function esc(s) { return String(s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }

  // Dépendances : un droit n'est possible qu'avec celui dont il dépend (même règle que le serveur)
  function applyDeps(role) {
    var changed = true;
    while (changed) {
      changed = false;
      boxes.forEach(function (b) {
        if (b.getAttribute('data-role') !== role || !b.hasAttribute('data-needs')) return;
        var parent = box(role, b.getAttribute('data-needs'));
        var ok = parent && parent.checked && !parent.disabled;
        if (!ok && b.checked) { b.checked = false; changed = true; }
        if (b.disabled === ok) changed = true;
        b.disabled = !ok;
        b.closest('.vswitch').classList.toggle('is-locked', !ok);
      });
    }
  }

  function diff() {
    var out = {};
    boxes.forEach(function (b) {
      var was = b.getAttribute('data-initial') === '1';
      if (b.checked === was) return;
      var role = b.getAttribute('data-role');
      (out[role] = out[role] || { add: [], remove: [] })[b.checked ? 'add' : 'remove'].push(b);
    });
    return out;
  }

  // Résumés par rôle (cartes du haut) et état de la barre d'enregistrement
  function levelOf(perms) {
    if (!perms.length) return ['Aucun accès', 'muted'];
    if (perms.indexOf('access') === -1) return ['Caisse seulement', 'info'];
    if (perms.length === TOTAL) return ['Accès complet', 'success'];
    var writes = ['create', 'verify', 'archive', 'delete', 'box_edit'].filter(function (p) { return perms.indexOf(p) !== -1; });
    return writes.length ? ['Accès partiel', 'warning'] : ['Consultation', 'info'];
  }
  function refresh() {
    Object.keys(ROLES).forEach(function (role) {
      var perms = boxes.filter(function (b) { return b.getAttribute('data-role') === role && b.checked; }).map(function (b) { return b.getAttribute('data-perm'); });
      var card = document.querySelector('[data-role-card="' + role + '"]'); if (!card) return;
      var lv = levelOf(perms), badge = card.querySelector('[data-level]');
      badge.textContent = lv[0]; badge.className = 'badge badge--' + lv[1];
      card.querySelector('[data-count]').textContent = perms.length + ' droit' + (perms.length > 1 ? 's' : '') + ' sur ' + TOTAL;
    });
    var d = diff(), n = 0;
    Object.keys(d).forEach(function (r) { n += d[r].add.length + d[r].remove.length; });
    boxes.forEach(function (b) { b.closest('td').classList.toggle('is-dirty', b.checked !== (b.getAttribute('data-initial') === '1')); });
    saveBtn.disabled = !n; undoBtn.hidden = !n;
    bar.classList.toggle('is-dirty', !!n);
    status.innerHTML = n ? '<strong>' + n + ' modification' + (n > 1 ? 's' : '') + ' non enregistrée' + (n > 1 ? 's' : '') + '</strong>' : statusHtml;
  }

  form.addEventListener('change', function (e) {
    if (!e.target.matches('input[data-perm]')) return;
    applyDeps(e.target.getAttribute('data-role'));
    refresh();
  });
  undoBtn.addEventListener('click', function () {
    boxes.forEach(function (b) { b.checked = b.getAttribute('data-initial') === '1'; });
    Object.keys(ROLES).forEach(applyDeps);
    refresh();
  });

  // Avant l'envoi : récapitulatif des changements, rôle par rôle
  form.addEventListener('submit', function (e) {
    if (submitting) return;
    e.preventDefault();
    var d = diff(), html = '';
    Object.keys(d).forEach(function (role) {
      var n = COUNTS[role] || 0, lost = d[role].remove.some(function (b) { return b.getAttribute('data-perm') === 'access'; });
      html += '<section class="access-change"><h3>' + esc(ROLES[role]) + ' <small>' + (n ? n + ' compte' + (n > 1 ? 's' : '') + ' concerné' + (n > 1 ? 's' : '') : 'aucun compte actif') + '</small></h3><ul>'
        + d[role].add.map(function (b) { return '<li class="is-add"><span aria-hidden="true">+</span> ' + esc(PERMS[b.getAttribute('data-perm')]) + (b.hasAttribute('data-danger') ? ' <span class="access-tag">Sensible</span>' : '') + '</li>'; }).join('')
        + d[role].remove.map(function (b) { return '<li class="is-remove"><span aria-hidden="true">−</span> ' + esc(PERMS[b.getAttribute('data-perm')]) + '</li>'; }).join('')
        + '</ul>' + (lost && n ? '<p class="access-change__warn">Ces comptes n\'auront plus accès au GTC-Vault : le menu disparaît et les pages leur sont refusées.</p>' : '') + '</section>';
    });
    if (!html) return;
    dlg.querySelector('[data-changes]').innerHTML = html;
    dlg.showModal();
    dlg.querySelector('[data-confirm-save]').focus();
  });
  dlg.querySelector('[data-confirm-save]').addEventListener('click', function () {
    submitting = true;
    this.disabled = true;
    boxes.forEach(function (b) { b.disabled = false; });   // les droits décochés restent décochés ; le serveur réapplique les dépendances
    form.submit();
  });
  dlg.addEventListener('click', function (e) { if (e.target === dlg || e.target.closest('[data-dialog-close]')) dlg.close(); });
  window.addEventListener('beforeunload', function (e) { if (!submitting && !saveBtn.disabled) { e.preventDefault(); e.returnValue = ''; } });

  Object.keys(ROLES).forEach(applyDeps);
  refresh();
})();
</script>

<?php dash_footer(); ?>
