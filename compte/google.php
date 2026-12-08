<?php
declare(strict_types=1);
require __DIR__ . '/../lib/bootstrap.php';
start_session();

/*
 * « Continuer avec Google » :
 *   ?start=1  → envoie la personne chez Google pour choisir son compte
 *   ?code=…   → retour de Google : connexion, ou fin d'inscription s'il n'a pas encore de compte
 */

if (!google_enabled()) {
    flash('error', 'La connexion avec Google n\'est pas encore disponible.');
    redirect('/compte/connexion.php');
}

if (isset($_GET['start'])) {
    $_SESSION['google_state'] = bin2hex(random_bytes(16));
    header('Location: ' . google_auth_url($_SESSION['google_state']), true, 303);
    exit;
}

$state = (string) ($_GET['state'] ?? '');
$expected = (string) ($_SESSION['google_state'] ?? '');
unset($_SESSION['google_state']);

if (isset($_GET['error']) || !isset($_GET['code'])) {
    flash('error', 'Connexion avec Google annulée.');
    redirect('/compte/connexion.php');
}
if ($expected === '' || !hash_equals($expected, $state)) {
    flash('error', 'La connexion avec Google a expiré. Merci de recommencer.');
    redirect('/compte/connexion.php');
}

try {
    $g = google_identity((string) $_GET['code']);
} catch (Throwable $e) {
    error_log('Google : ' . $e->getMessage());
    flash('error', 'La connexion avec Google n\'a pas fonctionné. Réessayez, ou connectez-vous avec votre email.');
    redirect('/compte/connexion.php');
}

// Compte déjà relié à ce Google, sinon compte existant avec le même email (vérifié par Google) : on les relie
$user = q('SELECT * FROM users WHERE google_sub = ?', [$g['sub']])->fetch()
     ?: q('SELECT * FROM users WHERE email = ?', [$g['email']])->fetch();

if ($user) {
    if ($user['disabled']) {
        flash('error', 'Ce compte est suspendu. Écrivez-nous à ' . CONTACT_EMAIL . '.');
        redirect('/compte/connexion.php');
    }
    if (!$user['google_sub']) {
        q('UPDATE users SET google_sub = ? WHERE id = ?', [$g['sub'], $user['id']]);
    }
    $next = $_SESSION['after_login'] ?? '/compte/';
    unset($_SESSION['after_login']);
    login_user((int) $user['id']);
    redirect(str_starts_with($next, '/') && !str_starts_with($next, '//') ? $next : '/compte/');
}

// Nouveau : il reste le nom de l'entreprise et le GSM à demander
$_SESSION['google_pending'] = $g + ['at' => time()];
redirect('/compte/inscription.php?google=1');
