<?php
declare(strict_types=1);
require __DIR__ . '/../lib/bootstrap.php';
start_session();

$email = '';
$sent = false;
$errors = [];

if (is_post()) {
    require_csrf();
    $email = mb_strtolower(post('email'));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors['email'] = 'Adresse email invalide.';
    } else {
        $user = q('SELECT * FROM users WHERE email = ?', [$email])->fetch();
        // Max 5 demandes par heure et par IP, 3 par compte : évite d'inonder une boîte mail
        $allowed = throttle('reset-ip:' . client_ip(), 5, 3600) && throttle('reset-mail:' . $email, 3, 3600);
        if ($allowed && $user && !$user['disabled']) {
            send_reset_link($user);
        }
        $sent = true;   // même message si le compte n'existe pas : on ne révèle pas qui est inscrit
    }
}

auth_header('Mot de passe oublié');
?>
<h1>Mot de passe oublié</h1>
<?php if ($sent): ?>
  <div class="alert alert-success" role="status"><?= icon('check') ?><span>Si un compte existe avec cette adresse, vous allez recevoir un email avec un lien. Pensez à regarder dans vos spams.</span></div>
  <p class="auth-links"><a href="<?= BASE_PATH ?>/compte/connexion.php">Retour à la connexion</a></p>
<?php else: ?>
  <p class="sub">Indiquez votre email : on vous envoie un lien pour choisir un nouveau mot de passe.</p>
  <form method="post" novalidate data-loading>
    <?= csrf_field() ?>
    <?= field('email', 'Email', $email, $errors, ['type' => 'email', 'autocomplete' => 'email', 'required' => true]) ?>
    <button class="btn btn-primary btn-full" type="submit"><span class="spinner" aria-hidden="true"></span>Envoyer le lien</button>
  </form>
  <p class="auth-links"><a href="<?= BASE_PATH ?>/compte/connexion.php">Retour à la connexion</a></p>
<?php endif; ?>
<?php auth_footer();
