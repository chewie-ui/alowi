<?php
declare(strict_types=1);
require __DIR__ . '/../lib/bootstrap.php';
start_session();

if (current_user()) {
    redirect('/compte/');
}

$email = '';
$errors = [];

if (is_post()) {
    require_csrf();
    $email = mb_strtolower(post('email'));
    $password = (string) ($_POST['password'] ?? '');

    // Anti-force brute : 10 essais ratés par IP et 5 par compte toutes les 15 minutes
    $ipKey = 'login-ip:' . client_ip();
    $mailKey = 'login-mail:' . $email;
    $user = false;
    if (!throttle($ipKey, 10, 900, false) || !throttle($mailKey, 5, 900, false)) {
        $errors['password'] = 'Trop d\'essais. Réessayez dans 15 minutes, ou utilisez « Mot de passe oublié ».';
    } else {
        $user = q('SELECT * FROM users WHERE email = ?', [$email])->fetch();
    }
    if ($errors) {
        // bloqué : on ne vérifie même pas le mot de passe
    } elseif ($user && password_verify($password, $user['password_hash']) && $user['disabled']) {
        $errors['password'] = 'Ce compte est suspendu. Écrivez-nous à ' . CONTACT_EMAIL . '.';
    } elseif ($user && password_verify($password, $user['password_hash'])) {
        throttle_clear($mailKey);
        if (password_needs_rehash($user['password_hash'], PASSWORD_DEFAULT)) {
            q('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($password, PASSWORD_DEFAULT), $user['id']]);
        }
        $next = $_SESSION['after_login'] ?? '/compte/';
        unset($_SESSION['after_login']);
        login_user((int) $user['id']);
        redirect(str_starts_with($next, '/') && !str_starts_with($next, '//') ? $next : '/compte/');
    }
    if (!$errors) {
        throttle($ipKey, 10, 900);
        throttle($mailKey, 5, 900);
        usleep(random_int(200000, 500000));         // ralentit les robots
        $errors['password'] = 'Email ou mot de passe incorrect.';
    }
}

auth_header('Connexion');
?>
<h1>Connexion</h1>
<p class="sub">Accédez à votre espace client.</p>
<?= google_button() ?>
<form method="post" novalidate data-loading>
  <?= csrf_field() ?>
  <?= field('email', 'Email', $email, [], ['type' => 'email', 'autocomplete' => 'email', 'required' => true]) ?>
  <?= field('password', 'Mot de passe', '', $errors, ['type' => 'password', 'autocomplete' => 'current-password', 'required' => true]) ?>
  <button class="btn btn-primary btn-full" type="submit"><span class="spinner" aria-hidden="true"></span>Se connecter</button>
</form>
<p class="auth-links"><a href="<?= BASE_PATH ?>/compte/oubli.php">Mot de passe oublié ?</a></p>
<p class="auth-links">Pas encore de compte ? <a href="<?= BASE_PATH ?>/compte/inscription.php">Créer un compte</a></p>
<?php auth_footer();
