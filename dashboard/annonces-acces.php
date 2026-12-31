<?php
/**
 * Accès des employés à « Annonces & Vœux » (administrateurs uniquement).
 * Une ligne par compte actif, une case par droit (ANNONCES_PERMS, includes/annonces_access.php).
 * Un changement s'applique dès la page suivante de l'employé et il est inscrit au Journal d'activité.
 */
require_once __DIR__ . '/../includes/dashboard.php';

$user = require_login();
require_roles(['admin']);

$users = db_all("SELECT id, name, email, role FROM users WHERE status = 'actif' ORDER BY CASE WHEN role = 'admin' THEN 0 ELSE 1 END, name");

if (is_post()) {
    csrf_verify();
    $in = is_array($_POST['perm'] ?? null) ? $_POST['perm'] : [];
    // Seuls les comptes affichés dans le formulaire sont modifiés (un compte créé entre-temps garde ses droits)
    $shown = is_array($_POST['shown'] ?? null) ? array_map('intval', array_filter($_POST['shown'], 'is_scalar')) : [];
    $changes = annonces_access_save(array_filter($users, fn ($u) => in_array((int) $u['id'], $shown, true)), $in);
    if ($changes) {
        activity_log('security', 'annonces_access', null, 'Accès Annonces & Vœux modifiés', $changes);
        flash('success', 'Accès enregistrés pour ' . implode(', ', array_keys($changes)) . '. Ils s\'appliquent tout de suite.');
    } else {
        flash('info', 'Aucun changement à enregistrer.');
    }
    redirect('annonces-acces.php');
}

$others = array_filter($users, fn ($u) => $u['role'] !== 'admin');
dash_header('Accès des employés', 'annonces', ['assets/css/annonces.css']);
?>
<script>try { if (localStorage.getItem('gtc.annonces.theme') === 'dark') document.documentElement.classList.add('an-dark'); } catch (e) { /* stockage indisponible */ }</script>
<?= annonces_tabs('acces') ?>
<form method="post" class="panel" id="acces-form">
    <?= csrf_field() ?>
    <div class="panel__head"><h2 class="panel__title">Qui peut utiliser Annonces &amp; Vœux</h2>
        <a href="users.php" class="btn btn--ghost btn--sm"><?= icon('users') ?> Comptes utilisateurs</a></div>
    <p class="cell-sub">Cochez ce que chaque employé peut faire, puis enregistrez.</p>
    <?php if (!$others): ?>
        <p class="empty">Aucun employé actif. Créez d'abord son compte dans Utilisateurs.</p>
    <?php else: ?>
    <div class="table-wrap"><table class="table table--stack cm-access">
        <thead><tr><th>Employé</th><?php foreach (ANNONCES_PERMS as $p): ?><th><?= e($p['label']) ?></th><?php endforeach; ?></tr></thead>
        <tbody>
        <?php foreach ($users as $u): $id = (int) $u['id']; $perms = annonces_perms($u); $admin = $u['role'] === 'admin'; ?>
            <tr>
                <td data-label="Employé"><span class="cell-stack"><strong><?= e($u['name']) ?></strong><small class="cell-sub"><?= e(role_label($u['role'])) ?></small></span>
                    <?php if (!$admin): ?><input type="hidden" name="shown[]" value="<?= $id ?>"><?php endif; ?></td>
                <?php foreach (ANNONCES_PERMS as $key => $p): ?>
                    <td data-label="<?= e($p['label']) ?>"><label class="check"><input type="checkbox" <?= $admin ? 'disabled' : 'name="perm[' . $id . '][]"' ?> value="<?= e($key) ?>"<?= $p['needs'] ? ' data-needs="' . e($p['needs']) . '"' : '' ?><?= in_array($key, $perms, true) ? ' checked' : '' ?>>
                        <span class="visually-hidden"><?= e($p['label'] . ' pour ' . $u['name']) ?></span></label></td>
                <?php endforeach; ?>
            </tr>
        <?php endforeach; ?>
        </tbody></table></div>
    <div class="form-actions"><button type="submit" class="btn btn--primary"><?= icon('save') ?> Enregistrer les accès</button></div>
    <?php endif; ?>
    <dl class="cm-legend">
        <?php foreach (ANNONCES_PERMS as $p): ?><dt><?= e($p['label']) ?></dt><dd><?= e($p['hint']) ?></dd><?php endforeach; ?>
    </dl>
</form>
<script>
/* « Répertoire des clients » demande « Messages aux clients » (vérifié aussi par le serveur) */
document.getElementById('acces-form').addEventListener('change', function (e) {
  var box = e.target, row = box.closest('tr');
  if (!row || box.type !== 'checkbox') return;
  if (box.checked && box.dataset.needs) row.querySelector('[value="' + box.dataset.needs + '"]').checked = true;
  if (!box.checked) row.querySelectorAll('[data-needs="' + box.value + '"]').forEach(function (b) { b.checked = false; });
});
</script>
<?php dash_footer(); ?>
