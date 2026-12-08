<?php
declare(strict_types=1);
require __DIR__ . '/../lib/bootstrap.php';
start_session();

// Fin du « se connecter en tant que » : l'admin retrouve son compte et la fiche du client
if (!is_post()) {
    redirect('/compte/');
}
require_csrf();
$back = stop_impersonation();
if ($back === 0 && !current_user()) {
    redirect('/compte/connexion.php');
}
flash('success', 'Vous êtes de retour sur votre compte admin.');
redirect($back ? '/admin/client.php?id=' . $back : '/admin/');
