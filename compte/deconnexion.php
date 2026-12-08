<?php
declare(strict_types=1);
require __DIR__ . '/../lib/bootstrap.php';
start_session();

if (is_post()) {
    require_csrf();
    $_SESSION = [];
    session_destroy();
}
redirect('/compte/connexion.php');
