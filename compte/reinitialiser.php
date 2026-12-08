<?php
declare(strict_types=1);
require __DIR__ . '/../lib/bootstrap.php';
start_session();

$token = (string) ($_GET['t'] ?? '');
$reset = null;
if (preg_match('/^[a-f0-9]{64}$/', $token)) {
    $reset = q('SELECT * FROM password_resets WHERE token_hash = ? AND used = 0 AND expires_at > NOW()', [hash('sha256', $token)])->fetch() ?: null;
}

$errors = [];
if ($reset && is_post()) {
    require_csrf();
    $password = (string) ($_POST['password'] ?? '');
    if (mb_strlen($password) < 8) {
        $errors['password'] = '8 caractères minimum.';
    } else {
        q('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($password, PASSWORD_DEFAULT), $reset['user_id']]);
        q('UPDATE password_resets SET used = 1 WHERE user_id = ?', [$reset['user_id']]);
        login_user((int) $reset['user_id']);
        flash('success', 'Votre mot de passe a été changé.');
        redirect('/compte/');
    }
}

auth_header('Nouveau mot de passe');
?>
<h1>Nouveau mot de passe</h1>
<?php if (!$reset): ?>
  <div class="alert alert-error" role="alert"><?= icon('alert') ?><span>Ce lien n'est plus valable (il expire après 1 heure ou a déjà servi).</span></div>
  <p class="auth-links"><a href="<?= BASE_PATH ?>/compte/oubli.php">Demander un nouveau lien</a></p>
<?php else: ?>
  <p class="sub">Choisissez votre nouveau mot de passe.</p>
  <form method="post" novalidate data-loading>
    <?= csrf_field() ?>
    <?= field('password', 'Nouveau mot de passe', '', $errors, ['type' => 'password', 'autocomplete' => 'new-password', 'minlength' => 8, 'required' => true, 'help' => '8 caractères minimum.']) ?>
    <button class="btn btn-primary btn-full" type="submit"><span class="spinner" aria-hidden="true"></span>Enregistrer</button>
  </form>
<?php endif; ?>
<?php auth_footer();
