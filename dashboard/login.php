<?php
/**
 * Connexion administrateur / staff.
 */
require_once __DIR__ . '/../includes/dashboard.php';

auth_session_start();
auth_send_headers();

// Première utilisation : aucun compte
if ((int) db_value('SELECT COUNT(*) FROM users') === 0) {
    redirect('setup.php');
}

// Déjà connecté
if (current_user()) {
    redirect('index.php');
}

/**
 * Destination après connexion : uniquement une page du dashboard (anti-redirection ouverte),
 * ou une page de GTC-Vault (vault/…, éventuellement la fiche d'un client : ?uuid=…).
 */
$next = query('next', 'index.php');
if (!preg_match('#^(?:[a-z0-9-]+\.php|vault/[a-z0-9-]+\.php(?:\?uuid=[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})?)$#', $next)
    || in_array($next, ['login.php', 'logout.php', 'setup.php', 'password.php', 'vault/viewer.php'], true)) {
    $next = 'index.php';
}

$error = null;
$email = '';

if (is_post()) {
    csrf_verify();
    $email = post('email');

    if ($until = auth_locked_until($email)) {
        // Seule cette adresse est verrouillée : les autres comptes peuvent se connecter normalement
        $minutes = max(1, (int) ceil(($until - time()) / 60));
        $error = 'Trop de tentatives échouées pour cette adresse e-mail. Réessayez dans ' . $minutes
               . ' minute' . ($minutes > 1 ? 's' : '') . ', ou demandez à un administrateur de débloquer le compte.';
    } elseif (auth_attempt($email, (string) ($_POST['password'] ?? ''), !empty($_POST['remember']))) {
        redirect($next);
    } elseif ($until = auth_locked_until($email)) {
        $error = 'Identifiants incorrects. Trop de tentatives pour cette adresse e-mail : elle est verrouillée pendant '
               . AUTH_LOCK_MINUTES . ' minutes (un administrateur peut la débloquer).';
    } else {
        $error = 'Identifiants incorrects.';
    }
}

auth_layout_open('Connexion', 'Connectez-vous à votre compte', 'Bonjour !');
?>

<?php if ($error): ?>
    <div class="alert alert--error" role="alert"><?= icon('alert') ?><p><?= e($error) ?></p></div>
<?php endif; ?>

<form method="post" action="login.php?next=<?= e(rawurlencode($next)) ?>" class="form auth-form" novalidate>
    <?= csrf_field() ?>
    <div class="field auth-input">
        <label for="email" class="visually-hidden">E-mail</label>
        <span class="auth-input__icon"><?= icon('mail') ?></span>
        <input id="email" name="email" type="email" required autocomplete="username" autofocus placeholder="Adresse e-mail" value="<?= e($email) ?>">
    </div>
    <div class="field auth-input">
        <label for="password" class="visually-hidden">Mot de passe</label>
        <span class="auth-input__icon"><?= icon('lock') ?></span>
        <input id="password" name="password" type="password" required autocomplete="current-password" placeholder="Mot de passe">
    </div>
    <div class="field auth-remember">
        <label class="check"><input type="checkbox" name="remember" value="1"<?= !empty($_POST['remember']) ? ' checked' : '' ?>> Se souvenir de moi</label>
        <small class="field__hint">Reste connecté <?= AUTH_REMEMBER_DAYS ?> jours sur cet appareil. À éviter sur un ordinateur partagé.</small>
    </div>
    <button type="submit" class="btn btn--primary auth-submit">Se connecter</button>
    <p class="auth-note">Accès interne réservé au personnel de <?= e(GTC_NAME) ?>.</p>
</form>

<?php auth_layout_close(); ?>
