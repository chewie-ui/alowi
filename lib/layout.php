<?php
declare(strict_types=1);

/* Icônes Lucide (trait 2px) partagées par les pages de l'application */
function icon(string $name, int $size = 20): string
{
    $p = [
        'phone'   => '<path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72 12.84 12.84 0 0 0 .7 2.81 2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45 12.84 12.84 0 0 0 2.81.7A2 2 0 0 1 22 16.92z"/>',
        'home'    => '<path d="M15 21v-8a1 1 0 0 0-1-1h-4a1 1 0 0 0-1 1v8"/><path d="M3 10a2 2 0 0 1 .709-1.528l7-5.999a2 2 0 0 1 2.582 0l7 5.999A2 2 0 0 1 21 10v9a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/>',
        'list'    => '<path d="M3 12h.01"/><path d="M3 18h.01"/><path d="M3 6h.01"/><path d="M8 12h13"/><path d="M8 18h13"/><path d="M8 6h13"/>',
        'building'=> '<rect width="16" height="20" x="4" y="2" rx="2"/><path d="M9 22v-4h6v4"/><path d="M8 6h.01"/><path d="M16 6h.01"/><path d="M12 6h.01"/><path d="M12 10h.01"/><path d="M12 14h.01"/><path d="M16 10h.01"/><path d="M16 14h.01"/><path d="M8 10h.01"/><path d="M8 14h.01"/>',
        'card'    => '<rect width="20" height="14" x="2" y="5" rx="2"/><line x1="2" x2="22" y1="10" y2="10"/>',
        'forward' => '<polyline points="18 2 22 6 18 10"/><line x1="14" x2="22" y1="6" y2="6"/><path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72 12.84 12.84 0 0 0 .7 2.81 2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45 12.84 12.84 0 0 0 2.81.7A2 2 0 0 1 22 16.92z"/>',
        'shield'  => '<path d="M20 13c0 5-3.5 7.5-7.66 8.95a1 1 0 0 1-.67-.01C7.5 20.5 4 18 4 13V6a1 1 0 0 1 1-1c2 0 4.5-1.2 6.24-2.72a1.17 1.17 0 0 1 1.52 0C14.51 3.81 17 5 19 5a1 1 0 0 1 1 1z"/>',
        'logout'  => '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" x2="9" y1="12" y2="12"/>',
        'check'   => '<path d="M20 6 9 17l-5-5"/>',
        'alert'   => '<circle cx="12" cy="12" r="10"/><line x1="12" x2="12" y1="8" y2="12"/><line x1="12" x2="12.01" y1="16" y2="16"/>',
        'clock'   => '<circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/>',
        'arrow'   => '<path d="M5 12h14"/><path d="m12 5 7 7-7 7"/>',
        'copy'    => '<rect width="14" height="14" x="8" y="8" rx="2"/><path d="M4 16c-1.1 0-2-.9-2-2V4c0-1.1.9-2 2-2h10c1.1 0 2 .9 2 2"/>',
        'menu'    => '<line x1="4" x2="20" y1="6" y2="6"/><line x1="4" x2="20" y1="12" y2="12"/><line x1="4" x2="20" y1="18" y2="18"/>',
        'x'       => '<path d="M18 6 6 18"/><path d="m6 6 12 12"/>',
        'bot'      => '<path d="M12 8V4H8"/><rect width="16" height="12" x="4" y="8" rx="2"/><path d="M2 14h2"/><path d="M20 14h2"/><path d="M15 13v2"/><path d="M9 13v2"/>',
        'headset'  => '<path d="M3 11h3a2 2 0 0 1 2 2v3a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-5Zm0 0a9 9 0 1 1 18 0m0 0v5a2 2 0 0 1-2 2h-1a2 2 0 0 1-2-2v-3a2 2 0 0 1 2-2h3Z"/><path d="M21 16v2a4 4 0 0 1-4 4h-5"/>',
        'calendar' => '<path d="M8 2v4"/><path d="M16 2v4"/><rect width="18" height="18" x="3" y="4" rx="2"/><path d="M3 10h18"/>',
        'plus'     => '<path d="M5 12h14"/><path d="M12 5v14"/>',
        'zap'     => '<path d="M4 14a1 1 0 0 1-.78-1.63l9.9-10.2a.5.5 0 0 1 .86.46l-1.92 6.02A1 1 0 0 0 13 10h7a1 1 0 0 1 .78 1.63l-9.9 10.2a.5.5 0 0 1-.86-.46l1.92-6.02A1 1 0 0 0 11 14z"/>',
    ];
    return '<svg class="icon" width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' . ($p[$name] ?? '') . '</svg>';
}

function page_head(string $title): void
{
    ?><!doctype html>
<html lang="fr-BE">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title><?= e($title) ?> · <?= e(BRAND) ?></title>
<meta name="theme-color" content="#FBFBFD">
<link rel="icon" href="<?= BASE_PATH ?>/assets/favicon.svg" type="image/svg+xml">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Geist:wght@400;500;600&family=Geist+Mono:wght@400;500&display=swap">
<link rel="stylesheet" href="<?= BASE_PATH ?>/assets/app.css?v=<?= @filemtime(__DIR__ . "/../assets/app.css") ?: 1 ?>">
</head>
<?php
}

function flashes_html(): string
{
    $out = '';
    foreach (take_flashes() as $f) {
        $cls = $f['type'] === 'error' ? 'alert-error' : 'alert-success';
        $ico = $f['type'] === 'error' ? 'alert' : 'check';
        $role = $f['type'] === 'error' ? 'alert' : 'status';
        $out .= '<div class="alert ' . $cls . '" role="' . $role . '">' . icon($ico) . '<span>' . e($f['msg']) . '</span></div>';
    }
    return $out;
}

/** En-tête des pages de l'espace client (et de l'admin). */
function app_header(string $title, string $active, array $user): void
{
    page_head($title);
    $links = [
        'dashboard'  => ['/compte/', 'Tableau de bord', 'home'],
        'appels'     => ['/compte/appels.php', 'Appels', 'list'],
        'entreprise' => ['/compte/entreprise.php', 'Mon entreprise', 'building'],
        'assistants' => ['/compte/assistants.php', 'Assistants', 'bot'],
        'abonnement' => ['/compte/abonnement.php', 'Abonnement', 'card'],
    ];
    if ($user['is_admin']) {
        $links['admin'] = ['/admin/', 'Admin', 'shield'];
    }
    ?>
<body class="app">
<a class="skip" href="#contenu">Aller au contenu</a>
<?php if (DEMO_MODE): ?><div class="demo-bar" role="status">Mode démo : paiements, agents et appels sont simulés. Rien n'est facturé.</div><?php endif; ?>
<?php if ($imp = impersonator()): ?>
<div class="imp-bar" role="status">
  <span><?= icon('shield', 18) ?>Vous êtes dans le compte de <strong><?= e($user['name']) ?></strong> (<?= e($user['email']) ?>). Tout ce que vous faites ici est fait en son nom.</span>
  <form method="post" action="<?= BASE_PATH ?>/admin/retour.php"><?= csrf_field() ?><button class="btn btn-sm btn-primary" type="submit">Revenir à l'admin</button></form>
</div>
<?php endif; ?>
<header class="topbar">
  <div class="topbar-inner">
    <a class="logo" href="<?= BASE_PATH ?>/compte/"><span class="logo-mark" aria-hidden="true"></span><span><?= e(BRAND) ?></span></a>
    <button class="nav-toggle" type="button" aria-expanded="false" aria-controls="app-nav" aria-label="Ouvrir le menu"><?= icon('menu', 22) ?></button>
    <nav class="app-nav" id="app-nav" aria-label="Espace client">
      <ul>
        <?php foreach ($links as $key => [$href, $label, $ico]): ?>
        <li><a href="<?= e(path($href)) ?>"<?= $key === $active ? ' aria-current="page"' : '' ?>><?= icon($ico, 18) ?><span><?= e($label) ?></span></a></li>
        <?php endforeach; ?>
      </ul>
      <form method="post" action="<?= BASE_PATH ?>/compte/deconnexion.php" class="logout">
        <?= csrf_field() ?>
        <button type="submit" class="nav-btn"><?= icon('logout', 18) ?><span>Déconnexion</span></button>
      </form>
    </nav>
  </div>
</header>
<main id="contenu" class="app-main">
  <div class="container">
    <?= flashes_html() ?>
<?php
}

/** Bandeau de l'offre de bienvenue (-50 % sur le 1er mois) avec son compte à rebours. */
function welcome_banner(int $end, string $text): string
{
    return '<section class="offer" aria-labelledby="offre">'
        . '<div><span class="offer-tag">' . icon('clock', 16) . 'Offre de bienvenue</span>'
        . '<h2 id="offre">-' . WELCOME_DISCOUNT . ' % sur votre 1er mois</h2>'
        . '<p>' . e($text) . '</p></div>'
        . countdown($end) . '</section>';
}

/** Compte à rebours (heures, minutes, secondes) jusqu'à $end. Mis à jour chaque seconde en JavaScript. */
function countdown(int $end): string
{
    $r = max(0, $end - time());
    $parts = [['h', intdiv($r, 3600), 'heures'], ['m', intdiv($r % 3600, 60), 'min'], ['s', $r % 60, 'sec']];
    $out = '<div class="countdown" data-remaining="' . $r . '" role="timer" aria-label="Temps restant pour profiter de l\'offre">';
    foreach ($parts as $i => [$k, $v, $label]) {
        if ($i > 0) {
            $out .= '<span class="sep" aria-hidden="true">:</span>';
        }
        $out .= '<span class="u"><b data-u="' . $k . '">' . str_pad((string) $v, 2, '0', STR_PAD_LEFT) . '</b><small>' . $label . '</small></span>';
    }
    return $out . '</div>';
}

function countdown_script(): void
{
    ?>
<script>
document.querySelectorAll('.countdown[data-remaining]').forEach(function (el) {
  var end = Date.now() + (+el.getAttribute('data-remaining')) * 1000;
  var pad = function (n) { return (n < 10 ? '0' : '') + n; };
  var tick = function () {
    var r = Math.max(0, Math.round((end - Date.now()) / 1000));
    el.querySelector('[data-u="h"]').textContent = pad(Math.floor(r / 3600));
    el.querySelector('[data-u="m"]').textContent = pad(Math.floor(r % 3600 / 60));
    el.querySelector('[data-u="s"]').textContent = pad(r % 60);
    if (r === 0) { clearInterval(timer); setTimeout(function () { location.reload(); }, 1500); }
  };
  var timer = setInterval(tick, 1000);
});
</script>
<?php
}

function app_footer(): void
{
    countdown_script();
    ?>
  </div>
</main>
<script>
(function () {
  var t = document.querySelector('.nav-toggle'), n = document.getElementById('app-nav');
  if (t && n) t.addEventListener('click', function () {
    var open = n.classList.toggle('open');
    t.setAttribute('aria-expanded', open ? 'true' : 'false');
    t.setAttribute('aria-label', open ? 'Fermer le menu' : 'Ouvrir le menu');
  });
  document.querySelectorAll('form[data-loading]').forEach(function (f) {
    f.addEventListener('submit', function () {
      var b = f.querySelector('button[type="submit"]');
      if (b) { b.disabled = true; b.classList.add('is-loading'); }
    });
  });
  document.querySelectorAll('[data-copy]').forEach(function (b) {
    b.addEventListener('click', function () {
      navigator.clipboard && navigator.clipboard.writeText(b.getAttribute('data-copy')).then(function () {
        var l = b.querySelector('.copy-label'); if (!l) return;
        var old = l.textContent; l.textContent = 'Copié'; setTimeout(function () { l.textContent = old; }, 1500);
      });
    });
  });
})();
</script>
</body>
</html>
<?php
}

/** Pages sans menu (connexion, inscription…) : carte centrée. */
function auth_header(string $title): void
{
    page_head($title);
    ?>
<body class="auth">
<?php if (DEMO_MODE): ?><div class="demo-bar" role="status">Mode démo : paiements, agents et appels sont simulés. Rien n'est facturé.</div><?php endif; ?>
<?php if ($imp = impersonator()): ?>
<div class="imp-bar" role="status">
  <span><?= icon('shield', 18) ?>Vous êtes dans le compte de <strong><?= e($user['name']) ?></strong> (<?= e($user['email']) ?>). Tout ce que vous faites ici est fait en son nom.</span>
  <form method="post" action="<?= BASE_PATH ?>/admin/retour.php"><?= csrf_field() ?><button class="btn btn-sm btn-primary" type="submit">Revenir à l'admin</button></form>
</div>
<?php endif; ?>
<main id="contenu" class="auth-main">
  <a class="logo auth-logo" href="<?= BASE_PATH ?>/"><span class="logo-mark" aria-hidden="true"></span><span><?= e(BRAND) ?></span></a>
  <div class="auth-card">
    <?= flashes_html() ?>
<?php
}

function auth_footer(): void
{
    countdown_script();
    ?>
  </div>
</main>
<script>
document.querySelectorAll('form[data-loading]').forEach(function (f) {
  f.addEventListener('submit', function () {
    var b = f.querySelector('button[type="submit"]');
    if (b) { b.disabled = true; b.classList.add('is-loading'); }
  });
});
</script>
</body>
</html>
<?php
}

/** Champ de formulaire avec son label et son éventuel message d'erreur. */
function field(string $name, string $label, string $value, array $errors, array $opt = []): string
{
    $type = $opt['type'] ?? 'text';
    $id = 'f-' . $name;
    $err = $errors[$name] ?? null;
    $attrs = ' id="' . $id . '" name="' . e($name) . '"';
    foreach (['autocomplete', 'placeholder', 'inputmode', 'maxlength', 'minlength'] as $a) {
        if (isset($opt[$a])) {
            $attrs .= ' ' . $a . '="' . e((string) $opt[$a]) . '"';
        }
    }
    if (!empty($opt['required'])) {
        $attrs .= ' required';
    }
    if ($err) {
        $attrs .= ' aria-invalid="true" aria-describedby="' . $id . '-err"';
    } elseif (isset($opt['help'])) {
        $attrs .= ' aria-describedby="' . $id . '-help"';
    }
    $html = '<div class="field"><label for="' . $id . '">' . e($label)
          . (!empty($opt['optional']) ? ' <span class="opt">(facultatif)</span>' : '') . '</label>';
    if ($type === 'textarea') {
        $html .= '<textarea' . $attrs . ' rows="' . ($opt['rows'] ?? 4) . '">' . e($value) . '</textarea>';
    } else {
        $html .= '<input type="' . $type . '"' . $attrs . ' value="' . ($type === 'password' ? '' : e($value)) . '">';
    }
    if (isset($opt['help']) && !$err) {
        $html .= '<p class="help" id="' . $id . '-help">' . e($opt['help']) . '</p>';
    }
    if ($err) {
        $html .= '<p class="field-error" id="' . $id . '-err">' . icon('alert', 16) . e($err) . '</p>';
    }
    return $html . '</div>';
}
