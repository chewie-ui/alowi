<?php
declare(strict_types=1);
require __DIR__ . '/../lib/bootstrap.php';
start_session();

// Formule choisie sur la page d'accueil (?plan=pro), gardée pour après l'inscription
if (isset($_GET['plan']) && isset(PLANS[$_GET['plan']])) {
    $_SESSION['chosen_plan'] = $_GET['plan'];
}
$planChosen = isset($_SESSION['chosen_plan']);   // formule cliquée sur la page d'accueil ?
$plan = $_SESSION['chosen_plan'] ?? 'pro';

if (current_user()) {
    redirect('/compte/abonnement.php');
}

// Retour de Google sans compte existant : on finit l'inscription (entreprise + GSM), sans mot de passe
$g = $_SESSION['google_pending'] ?? null;
$googleMode = isset($_GET['google']) && $g && $g['at'] > time() - 1800;

$v = ['name' => $googleMode ? $g['name'] : '', 'company' => '', 'email' => $googleMode ? $g['email'] : '', 'phone' => ''];
$errors = [];

if (is_post()) {
    require_csrf();
    foreach ($v as $k => $_) {
        $v[$k] = post($k);
    }
    $password = (string) ($_POST['password'] ?? '');
    if ($googleMode) {
        $v['email'] = $g['email'];               // l'email vient de Google, il ne se modifie pas ici
    }
    $email = mb_strtolower($v['email']);
    if (!throttle('signup-ip:' . client_ip(), 5, 3600)) {
        $errors['email'] = 'Trop de comptes créés depuis cette connexion. Réessayez dans une heure.';
    }

    if ($v['name'] === '')    { $errors['name'] = 'Indiquez votre nom.'; }
    if ($v['company'] === '') { $errors['company'] = 'Indiquez le nom de votre entreprise.'; }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) { $errors['email'] = 'Adresse email invalide.'; }
    $phone = normalize_phone($v['phone']);
    if ($phone === '') { $errors['phone'] = 'Numéro invalide, par exemple 0477 12 34 56.'; }
    if (!$googleMode && mb_strlen($password) < 8) { $errors['password'] = '8 caractères minimum.'; }
    if (!isset($errors['email']) && q('SELECT id FROM users WHERE email = ?', [$email])->fetch()) {
        $errors['email'] = 'Un compte existe déjà avec cet email. Connectez-vous plutôt.';
    }

    if (!$errors) {
        $uid = create_account($v['name'], $v['company'], $email, $phone,
            $googleMode ? null : password_hash($password, PASSWORD_DEFAULT), $googleMode ? $g['sub'] : null);
        unset($_SESSION['google_pending']);
        login_user($uid);
        redirect('/compte/abonnement.php?plan=' . urlencode($plan));
    }
}

auth_header('Créer un compte');
$p = PLANS[$plan];
?>
<h1>Créer votre compte</h1>
<?php if ($planChosen): ?>
<p class="sub">Offre de bienvenue : -<?= WELCOME_DISCOUNT ?> % sur votre 1er mois si vous choisissez votre formule dans les <?= WELCOME_HOURS ?> h. Vous pourrez encore changer de formule à l'étape suivante.</p>
<div class="plan-chip">
  <span>Formule <strong><?= e($p['name']) ?></strong> · <?= (int) $p['minutes'] ?> min/mois</span>
  <span><strong><?= welcome_price((int) $p['price']) ?> €</strong><span class="muted"> le 1er mois</span></span>
</div>
<?php else: ?>
<p class="sub">Offre de bienvenue : -<?= WELCOME_DISCOUNT ?> % sur votre 1er mois si vous choisissez votre formule dans les <?= WELCOME_HOURS ?> h. Sans engagement.</p>
<?php endif; ?>
<?php if ($googleMode): ?>
<div class="plan-chip"><span>Connecté avec Google</span><span><strong><?= e($g['email']) ?></strong></span></div>
<p class="sub" style="margin-top:-8px">Dernière étape : votre entreprise et votre GSM.</p>
<?php if (isset($errors['email'])): ?><div class="alert alert-error" role="alert"><?= icon('alert') ?><span><?= e($errors['email']) ?></span></div><?php endif; ?>
<?php else: ?>
<?= google_button('S\'inscrire avec Google') ?>
<?php endif; ?>
<form method="post" novalidate data-loading>
  <?= csrf_field() ?>
  <?= field('name', 'Votre nom', $v['name'], $errors, ['autocomplete' => 'name', 'required' => true]) ?>
  <?= field('company', 'Votre entreprise', $v['company'], $errors, ['autocomplete' => 'organization', 'required' => true]) ?>
  <?php if (!$googleMode): ?>
  <?= field('email', 'Email', $v['email'], $errors, ['type' => 'email', 'autocomplete' => 'email', 'required' => true]) ?>
  <?php endif; ?>
  <?= field('phone', 'GSM', $v['phone'], $errors, ['type' => 'tel', 'autocomplete' => 'tel', 'inputmode' => 'tel', 'placeholder' => '0477 12 34 56', 'required' => true, 'help' => 'Pour vous joindre (et pour l\'option SMS).']) ?>
  <?php if (!$googleMode): ?>
  <?= field('password', 'Mot de passe', '', $errors, ['type' => 'password', 'autocomplete' => 'new-password', 'minlength' => 8, 'required' => true, 'help' => '8 caractères minimum.']) ?>
  <?php endif; ?>
  <button class="btn btn-primary btn-full" type="submit"><span class="spinner" aria-hidden="true"></span>Créer mon compte</button>
</form>
<p class="auth-links">Déjà un compte ? <a href="<?= BASE_PATH ?>/compte/connexion.php">Se connecter</a></p>
<?php auth_footer();
