<?php
declare(strict_types=1);

/* Réglages communs (nom, email, formules) : voir config.php */
require __DIR__ . '/config.php';
const DEMO_AUDIO   = 'assets/demo.mp3';          // déposer ici l'enregistrement d'un appel de démo
const EXTRA_MINUTE = EXTRA_MINUTE_PRICE;

$plans = [];
foreach (PLANS as $key => $p) {
    $plans[] = $p + ['key' => $key, 'calls' => '≈ ' . intdiv($p['minutes'], 2) . ' appels', 'featured' => $key === 'pro'];
}

$faq = [
    ['q' => 'Mes clients savent-ils qu\'ils parlent à une IA ?',
     'a' => 'Oui. L\'assistant se présente comme l\'assistant virtuel de votre entreprise. Vos clients apprécient surtout d\'avoir une réponse tout de suite plutôt qu\'un répondeur.'],
    ['q' => 'Est-ce que je dois changer de numéro ?',
     'a' => 'Non. Vous gardez votre numéro. Vous activez simplement un renvoi « si je ne décroche pas » vers l\'assistant. Quand vous répondez, rien ne change.'],
    ['q' => 'Et si l\'assistant ne sait pas répondre ?',
     'a' => 'Il note la question et vous la transmet. Il ne donne jamais de prix, ne promet jamais de date : il prend la demande pour que vous rappeliez.'],
    ['q' => 'Que se passe-t-il si je dépasse mes minutes ?',
     'a' => 'Vous êtes prévenu à 80 %. À 100 %, c\'est vous qui choisissez : l\'assistant se met en pause (vous ne payez jamais plus que votre forfait), ou il continue de répondre et chaque minute en plus est facturée ' . EXTRA_MINUTE . ' €.'],
    ['q' => 'Y a-t-il un engagement ?',
     'a' => 'Non. L\'abonnement est mensuel et s\'arrête quand vous le souhaitez.'],
    ['q' => 'Alowi fonctionne-t-il partout en Belgique ?',
     'a' => 'Oui : Bruxelles, Wallonie et Flandre, avec Proximus, Orange, Base, Telenet et la plupart des opérateurs. L\'assistant répond en français.'],
    ['q' => 'Quelle différence avec un secrétariat téléphonique ?',
     'a' => 'Un secrétariat téléphonique classique coûte souvent plusieurs centaines d\'euros par mois et ne répond qu\'aux heures de bureau. Alowi répond 24h/24, 7j/7, à chaque appel manqué, pour un prix fixe et sans engagement.'],
    ['q' => 'Combien de temps pour l\'installer ?',
     'a' => 'Après un appel de 15 minutes pour connaître votre activité, l\'assistant est prêt en général sous 48 heures. On le teste ensemble avant de l\'activer.'],
];

$metiers = ['Rénovation / construction', 'Plomberie / chauffage', 'Électricité', 'Dépannage / serrurerie', 'Garage auto', 'Coiffure / esthétique', 'Autre'];

/* ============================================================
 * FORMULAIRE DE CONTACT
 * ============================================================ */
ini_set('session.use_strict_mode', '1');
session_name('decroche_sid');
session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax', 'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off', 'path' => '/']);
session_start();
header_remove('X-Powered-By');
if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(16));
}

function e(?string $s): string { return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }

$form   = ['nom' => '', 'entreprise' => '', 'metier' => '', 'telephone' => '', 'message' => ''];
$errors = [];
$status = $_GET['envoye'] ?? '';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    foreach ($form as $k => $_) {
        $form[$k] = trim((string) ($_POST[$k] ?? ''));
    }
    $isBot   = ($_POST['site_web'] ?? '') !== '';                     // champ piège invisible
    $tokenOk = hash_equals($_SESSION['csrf'], (string) ($_POST['csrf'] ?? ''));

    if ($form['nom'] === '')        { $errors['nom'] = 'Indiquez votre nom.'; }
    if ($form['entreprise'] === '') { $errors['entreprise'] = 'Indiquez le nom de votre entreprise.'; }
    if (!in_array($form['metier'], $metiers, true)) { $errors['metier'] = 'Choisissez votre métier.'; }
    $digits = preg_replace('/\D/', '', $form['telephone']);
    if (strlen($digits) < 9 || strlen($digits) > 15) { $errors['telephone'] = 'Numéro invalide, par exemple 0477 12 34 56.'; }
    if (mb_strlen($form['message']) > 2000) { $errors['message'] = 'Message trop long (2000 caractères maximum).'; }
    if (!$tokenOk) { $errors['global'] = 'La page a expiré. Rechargez-la et renvoyez le formulaire.'; }
    // Anti-spam : 3 demandes maximum par heure depuis ce navigateur
    $sentAt = array_filter($_SESSION['contact_sent'] ?? [], fn($t) => $t > time() - 3600);
    if (count($sentAt) >= 3) { $errors['global'] = 'Vous avez déjà envoyé plusieurs demandes. On vous rappelle très vite.'; }

    if (!$errors) {
        if (!$isBot) {
            $body = "Nouvelle demande de démo " . BRAND . "\n\n"
                  . "Nom : {$form['nom']}\nEntreprise : {$form['entreprise']}\nMétier : {$form['metier']}\n"
                  . "Téléphone : {$form['telephone']}\n\nMessage :\n" . ($form['message'] ?: '(aucun)') . "\n";
            $headers = "Content-Type: text/plain; charset=UTF-8\r\n";
            $headers .= 'From: ' . BRAND . ' <' . MAIL_FROM . ">\r\n";
            $subject = '=?UTF-8?B?' . base64_encode('Demande de démo : ' . $form['entreprise']) . '?=';
            if (!@mail(CONTACT_EMAIL, $subject, $body, $headers)) {
                error_log('Formulaire ' . BRAND . ' : envoi impossible. ' . str_replace("\n", ' | ', $body));
                $errors['global'] = 'L\'envoi n\'a pas fonctionné. Écrivez-nous directement à ' . CONTACT_EMAIL . '.';
            }
        }
        if (!$errors) {
            $_SESSION['contact_sent'] = array_merge($sentAt, [time()]);
            unset($_SESSION['csrf']);
            header('Location: ?envoye=1#contact', true, 303);
            exit;
        }
    }
}

/* Icônes Lucide (trait 2px, outline) */
function icon(string $name, int $size = 20): string
{
    $p = [
        'phone'     => '<path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72 12.84 12.84 0 0 0 .7 2.81 2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45 12.84 12.84 0 0 0 2.81.7A2 2 0 0 1 22 16.92z"/>',
        'phone-forwarded' => '<polyline points="18 2 22 6 18 10"/><line x1="14" x2="22" y1="6" y2="6"/><path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72 12.84 12.84 0 0 0 .7 2.81 2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45 12.84 12.84 0 0 0 2.81.7A2 2 0 0 1 22 16.92z"/>',
        'phone-missed' => '<line x1="22" x2="16" y1="2" y2="8"/><line x1="16" x2="22" y1="2" y2="8"/><path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72 12.84 12.84 0 0 0 .7 2.81 2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45 12.84 12.84 0 0 0 2.81.7A2 2 0 0 1 22 16.92z"/>',
        'bot'       => '<path d="M12 8V4H8"/><rect width="16" height="12" x="4" y="8" rx="2"/><path d="M2 14h2"/><path d="M20 14h2"/><path d="M15 13v2"/><path d="M9 13v2"/>',
        'message'   => '<path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/>',
        'check'     => '<path d="M20 6 9 17l-5-5"/>',
        'clock'     => '<circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/>',
        'shield'    => '<path d="M20 13c0 5-3.5 7.5-7.66 8.95a1 1 0 0 1-.67-.01C7.5 20.5 4 18 4 13V6a1 1 0 0 1 1-1c2 0 4.5-1.2 6.24-2.72a1.17 1.17 0 0 1 1.52 0C14.51 3.81 17 5 19 5a1 1 0 0 1 1 1z"/>',
        'map-pin'   => '<path d="M20 10c0 6-8 12-8 12s-8-6-8-12a8 8 0 0 1 16 0Z"/><circle cx="12" cy="10" r="3"/>',
        'zap'       => '<path d="M4 14a1 1 0 0 1-.78-1.63l9.9-10.2a.5.5 0 0 1 .86.46l-1.92 6.02A1 1 0 0 0 13 10h7a1 1 0 0 1 .78 1.63l-9.9 10.2a.5.5 0 0 1-.86-.46l1.92-6.02A1 1 0 0 0 11 14z"/>',
        'sparkles'  => '<path d="M9.94 14.06A2 2 0 0 0 8.5 12.6l-6.14-1.58a.5.5 0 0 1 0-.96L8.5 8.48A2 2 0 0 0 9.94 7.04l1.58-6.14a.5.5 0 0 1 .96 0l1.58 6.14a2 2 0 0 0 1.44 1.44l6.14 1.58a.5.5 0 0 1 0 .96l-6.14 1.58a2 2 0 0 0-1.44 1.44l-1.58 6.14a.5.5 0 0 1-.96 0z"/>',
        'moon'      => '<path d="M12 3a6 6 0 0 0 9 9 9 9 0 1 1-9-9Z"/>',
        'play'      => '<polygon points="6 3 20 12 6 21 6 3"/>',
        'arrow'     => '<path d="M5 12h14"/><path d="m12 5 7 7-7 7"/>',
        'alert'     => '<circle cx="12" cy="12" r="10"/><line x1="12" x2="12" y1="8" y2="12"/><line x1="12" x2="12.01" y1="16" y2="16"/>',
        'menu'      => '<line x1="4" x2="20" y1="6" y2="6"/><line x1="4" x2="20" y1="12" y2="12"/><line x1="4" x2="20" y1="18" y2="18"/>',
        'x'         => '<path d="M18 6 6 18"/><path d="m6 6 12 12"/>',
    ];
    return '<svg class="icon" width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' . ($p[$name] ?? '') . '</svg>';
}

$hasAudio = is_file(__DIR__ . '/' . DEMO_AUDIO);
$marquee  = ['Rénovation', 'Plomberie', 'Chauffage', 'Électricité', 'Dépannage', 'Serrurerie', 'Garages', 'Menuiserie', 'Toiture', 'Coiffure', 'Esthétique', 'Carrelage'];
?><!doctype html>
<html lang="fr-BE">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<?php
$siteUrl = rtrim(defined('APP_URL') ? APP_URL : 'https://alowi.be', '/');
$seoTitle = 'Alowi · Réceptionniste IA pour artisans en Belgique, 24h/24';
$seoDesc  = 'Alowi répond à vos appels manqués 24h/24 : votre réceptionniste IA prend la demande du client et vous l\'envoie par email. Pour artisans et PME en Belgique. Sans engagement, prêt en 48 h.';
$ld = [
    '@context' => 'https://schema.org',
    '@graph' => [
        ['@type' => 'Organization', '@id' => $siteUrl . '/#org', 'name' => BRAND, 'url' => $siteUrl . '/', 'logo' => $siteUrl . '/assets/apple-touch-icon.png',
         'email' => CONTACT_EMAIL, 'areaServed' => 'BE', 'contactPoint' => ['@type' => 'ContactPoint', 'email' => CONTACT_EMAIL, 'contactType' => 'customer service', 'availableLanguage' => ['French']]],
        ['@type' => 'WebSite', '@id' => $siteUrl . '/#site', 'url' => $siteUrl . '/', 'name' => BRAND, 'inLanguage' => 'fr-BE', 'publisher' => ['@id' => $siteUrl . '/#org']],
        ['@type' => 'SoftwareApplication', 'name' => BRAND . ' · réceptionniste IA', 'applicationCategory' => 'BusinessApplication', 'operatingSystem' => 'Web',
         'description' => $seoDesc, 'provider' => ['@id' => $siteUrl . '/#org'],
         'offers' => array_map(fn($p) => ['@type' => 'Offer', 'name' => $p['name'], 'price' => (string) $p['price'], 'priceCurrency' => 'EUR',
             'url' => $siteUrl . '/compte/inscription.php?plan=' . $p['key'], 'description' => $p['minutes'] . ' minutes incluses par mois'], $plans)],
        ['@type' => 'FAQPage', 'mainEntity' => array_map(fn($f) => ['@type' => 'Question', 'name' => $f['q'], 'acceptedAnswer' => ['@type' => 'Answer', 'text' => $f['a']]], $faq)],
    ],
];
?>
<title><?= e($seoTitle) ?></title>
<meta name="description" content="<?= e($seoDesc) ?>">
<meta name="robots" content="index, follow, max-image-preview:large">
<link rel="canonical" href="<?= e($siteUrl) ?>/">
<link rel="alternate" hreflang="fr-BE" href="<?= e($siteUrl) ?>/">
<meta property="og:type" content="website">
<meta property="og:site_name" content="<?= e(BRAND) ?>">
<meta property="og:locale" content="fr_BE">
<meta property="og:title" content="<?= e($seoTitle) ?>">
<meta property="og:description" content="<?= e($seoDesc) ?>">
<meta property="og:url" content="<?= e($siteUrl) ?>/">
<meta property="og:image" content="<?= e($siteUrl) ?>/assets/og.png">
<meta property="og:image:width" content="1200">
<meta property="og:image:height" content="630">
<meta property="og:image:alt" content="Alowi : vous ratez un appel, pas le client.">
<meta name="twitter:card" content="summary_large_image">
<meta name="twitter:title" content="<?= e($seoTitle) ?>">
<meta name="twitter:description" content="<?= e($seoDesc) ?>">
<meta name="twitter:image" content="<?= e($siteUrl) ?>/assets/og.png">
<link rel="apple-touch-icon" href="<?= BASE_PATH ?>/assets/apple-touch-icon.png">
<script type="application/ld+json"><?= json_encode($ld, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) ?></script>
<meta name="theme-color" content="#FBFBFD">
<link rel="icon" href="<?= BASE_PATH ?>/assets/favicon.svg" type="image/svg+xml">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Geist:wght@400;500;600&family=Geist+Mono:wght@400;500&display=swap">
<style>
/* Identité Alowi : noir, blanc, un seul bleu (Signal). Geist + Geist Mono. */
:root{
  --background:#FBFBFD; --surface:#FFFFFF; --surface-2:#F2F2F6;
  --border:#E3E3E8; --border-strong:#8A8A94;
  --text:#16161A; --text-muted:#5B5B66;
  --accent:#3D4FE0; --accent-hover:#3443C4; --accent-foreground:#FFFFFF; --accent-glow:rgba(61,79,224,.18);
  --ink:#16161A; --on-ink:#FBFBFD; --on-ink-muted:#A1A1AA; --ink-2:#222228; --ink-border:#33333B;
  --success:#1D7A46; --success-soft:#E7F4EC;
  --danger:#B42318; --danger-soft:#FDECEA;
  --radius:24px; --radius-sm:14px;
  --font-body:"Geist",system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;
  --font-mono:"Geist Mono",ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;
}
*,*::before,*::after{box-sizing:border-box}
html{scroll-behavior:smooth;-webkit-text-size-adjust:100%}
body{margin:0;background:var(--background);color:var(--text);font:400 17px/1.6 var(--font-body);overflow-x:hidden;-webkit-font-smoothing:antialiased}
img,svg{max-width:100%}
h1,h2,h3{font-family:var(--font-body);line-height:1.05;margin:0 0 16px;font-weight:600;letter-spacing:-.045em}
h1{font-size:clamp(44px,8vw,88px)} h2{font-size:clamp(34px,5vw,56px);letter-spacing:-.04em} h3{font-size:24px;letter-spacing:-.025em;line-height:1.2}
p{margin:0 0 16px}
a{color:var(--accent)}
.wrap{max-width:1200px;margin:0 auto;padding:0 24px}
.section{padding:120px 0}
.lead{font-size:20px;color:var(--text-muted);max-width:56ch}
.muted{color:var(--text-muted)}
.hl{color:var(--accent)}
.kicker{display:block;font:400 14px/1.4 var(--font-mono);color:var(--text-muted);margin-bottom:20px}
.mono{font-family:var(--font-mono)}
.icon{flex:none}
.skip{position:absolute;left:-9999px;top:8px;background:var(--ink);color:var(--on-ink);padding:12px 16px;border-radius:8px;z-index:100;font-weight:600}
.skip:focus{left:16px}
:focus-visible{outline:3px solid var(--accent);outline-offset:3px;border-radius:6px}

/* Sections sombres (Encre) */
.dark{--surface:var(--ink-2);--surface-2:#2A2A31;--border:var(--ink-border);--border-strong:#6B6B75;--text:var(--on-ink);--text-muted:var(--on-ink-muted);background:var(--ink);color:var(--text)}

/* Logo : anneau + point Signal */
.logo{display:inline-flex;align-items:center;gap:10px;font:600 24px/1 var(--font-body);color:var(--text);text-decoration:none;letter-spacing:-.05em;text-transform:lowercase}
.logo-mark{position:relative;flex:none;width:22px;height:22px;border:4.5px solid currentColor;border-radius:50%}
.logo-mark::after{content:"";position:absolute;inset:3px;border-radius:50%;background:var(--accent)}

/* Boutons */
.btn{display:inline-flex;align-items:center;justify-content:center;gap:8px;min-height:48px;padding:12px 24px;border-radius:999px;border:1px solid transparent;font:600 16px/1.2 var(--font-body);text-decoration:none;cursor:pointer;transition:background-color .18s,color .18s,border-color .18s,transform .18s,box-shadow .18s}
.btn-primary{background:var(--accent);color:var(--accent-foreground)}
.btn-primary:hover{background:var(--accent-hover);box-shadow:0 0 0 6px var(--accent-glow)}
.btn-ink{background:var(--ink);color:var(--on-ink)}
.btn-ink:hover{background:#2A2A31}
.btn-ghost{background:var(--surface);color:var(--text);border-color:var(--border)}
.btn-ghost:hover{border-color:var(--border-strong)}
.dark .btn-ghost{background:transparent}
.btn:active{transform:scale(.98)}
.btn:disabled{opacity:.5;cursor:not-allowed;transform:none;box-shadow:none}
.btn-large{min-height:56px;padding:16px 32px;font-size:17px}
.btn-full{width:100%}
.btn .icon{transition:transform .18s}
.btn:hover .icon-arrow{transform:translateX(3px)}
.spinner{width:18px;height:18px;border:2px solid currentColor;border-right-color:transparent;border-radius:50%;animation:spin .7s linear infinite;display:none}
.is-loading .spinner{display:inline-block}
@keyframes spin{to{transform:rotate(360deg)}}

/* En-tête */
.header{position:sticky;top:0;z-index:50;background:rgba(251,251,253,.86);backdrop-filter:blur(16px);-webkit-backdrop-filter:blur(16px);border-bottom:1px solid var(--border)}
.header-inner{position:relative;max-width:1200px;margin:0 auto;padding:0 24px;display:flex;align-items:center;justify-content:space-between;gap:16px;min-height:72px}
.nav ul{display:flex;align-items:center;gap:4px;list-style:none;margin:0;padding:0}
.nav a:not(.btn){display:inline-flex;align-items:center;min-height:44px;padding:0 14px;color:var(--text);text-decoration:none;font-weight:500;border-radius:999px;transition:background-color .18s}
.nav a:not(.btn):hover{background:var(--surface-2)}
.nav .btn{margin-left:8px}
.nav-toggle{display:none;align-items:center;justify-content:center;width:48px;height:48px;border:1px solid var(--border);border-radius:999px;background:var(--surface);color:var(--text);cursor:pointer}
.nav-toggle .when-open{display:none}
.nav-open .nav-toggle .when-open{display:inline-flex}.nav-open .nav-toggle .when-closed{display:none}

/* Hero */
.hero{padding:112px 0 64px;text-align:center}
.pill{display:inline-flex;align-items:center;gap:8px;padding:8px 16px;border:1px solid var(--border);background:var(--surface);border-radius:999px;font:400 14px/1.2 var(--font-mono);color:var(--text-muted);margin-bottom:32px}
.hero h1{margin:0 auto}
.hero .lead{margin:28px auto 0}
.hero-actions{display:flex;flex-wrap:wrap;justify-content:center;gap:12px;margin:40px 0 28px}
.trust{display:flex;flex-wrap:wrap;justify-content:center;gap:8px 24px;list-style:none;padding:0;margin:0;color:var(--text-muted);font-size:15px}
.trust li{display:inline-flex;align-items:center;gap:8px}
.trust .icon{color:var(--text)}

/* Démo d'appel (bloc Encre) */
.demo{border-radius:32px;padding:64px;display:grid;grid-template-columns:.9fr 1.1fr;gap:56px;align-items:center}
.demo h2{font-size:clamp(32px,4vw,48px)}
.demo .kicker{color:var(--on-ink-muted)}
.call{position:relative;background:var(--background);color:#16161A;border-radius:24px;padding:20px;--text:#16161A;--text-muted:#5B5B66;--surface-2:#F2F2F6;--border:#E3E3E8;--border-strong:#8A8A94}
.call-head{display:flex;align-items:center;gap:12px;padding:4px 4px 16px;border-bottom:1px solid var(--border)}
.avatar{display:inline-flex;align-items:center;justify-content:center;width:44px;height:44px;border-radius:50%;background:var(--ink);color:var(--on-ink)}
.call-who{flex:1;min-width:0}
.call-who strong{display:block;font-size:15px}
.call-who span{font:400 13px/1.4 var(--font-mono);color:var(--text-muted);white-space:nowrap}
.status{display:inline-flex;align-items:center;gap:6px;padding:6px 12px;border-radius:999px;font:500 12px/1.2 var(--font-mono);background:var(--surface-2);color:var(--text-muted);white-space:nowrap;transition:background-color .3s,color .3s}
.status .dot{width:8px;height:8px;border-radius:50%;background:currentColor}
.call[data-state="ring"] .status .dot{animation:pulse 1s ease-in-out infinite}
.call[data-state="missed"] .status{color:var(--danger);background:var(--danger-soft)}
.call[data-state="ai"] .status,.call[data-state="done"] .status{color:var(--success);background:var(--success-soft)}
@keyframes pulse{50%{opacity:.25}}
.wave{display:flex;align-items:center;justify-content:center;gap:4px;height:48px;margin:16px 0 8px}
.wave i{display:block;width:4px;height:8px;border-radius:4px;background:var(--border);transition:background-color .3s}
.call[data-state="ai"] .wave i{background:var(--accent);animation:wave 1s ease-in-out infinite}
.wave i:nth-child(2n){animation-delay:-.2s}.wave i:nth-child(3n){animation-delay:-.45s}.wave i:nth-child(5n){animation-delay:-.7s}
@keyframes wave{0%,100%{height:8px}50%{height:40px}}
.lines{display:flex;flex-direction:column;gap:10px;min-height:236px;padding:4px 4px 96px}
.line{max-width:86%;padding:10px 14px;border-radius:18px;font-size:15px;line-height:1.45;transition:opacity .4s,transform .4s}
.line-ai{align-self:flex-end;background:var(--accent);color:#fff;border-bottom-right-radius:6px}
.line-client{align-self:flex-start;background:var(--surface-2);border-bottom-left-radius:6px}
.line b{display:block;font:500 11px/1.4 var(--font-mono);color:var(--text-muted);margin-bottom:2px}
.line-ai b{color:rgba(255,255,255,.85)}
.js .call .line{opacity:0;transform:translateY(8px)}
.js .call .line.on{opacity:1;transform:none}
.sms{position:absolute;left:-32px;bottom:-28px;width:290px;background:var(--surface);background:#fff;color:#16161A;border:1px solid #E3E3E8;border-radius:18px;padding:14px 16px;box-shadow:0 24px 60px -16px rgba(22,22,26,.45);transition:opacity .5s,transform .5s}
.js .call .sms{opacity:0;transform:translateY(16px) scale(.96)}
.js .call .sms.on{opacity:1;transform:none}
.sms-top{display:flex;align-items:center;gap:8px;font:500 12px/1 var(--font-mono);color:#5B5B66;margin-bottom:8px}
.sms-top .logo-mark{width:16px;height:16px;border-width:3.5px;color:#16161A}
.sms-top .logo-mark::after{inset:2px}
.sms p{margin:0;font-size:14px;line-height:1.45}

/* Bandeau défilant */
.marquee{border-top:1px solid var(--border);border-bottom:1px solid var(--border);padding:20px 0;overflow:hidden;margin-top:96px}
.marquee-track{display:flex;gap:40px;width:max-content;animation:scroll 40s linear infinite}
.marquee span{display:inline-flex;align-items:center;gap:40px;font:400 16px/1 var(--font-mono);color:var(--text-muted);white-space:nowrap}
.marquee span::after{content:"";width:6px;height:6px;border-radius:50%;background:var(--text)}
@keyframes scroll{to{transform:translateX(-50%)}}

/* Problème */
.problem h2{max-width:18ch}
.stats{display:grid;grid-template-columns:repeat(3,1fr);gap:16px;margin-top:56px}
.stat{background:var(--surface);border:1px solid var(--border);border-radius:var(--radius);padding:32px}
.stat strong{display:block;font:400 56px/1 var(--font-mono);letter-spacing:-.04em;margin-bottom:20px}
.stat p{margin:0;color:var(--text-muted)}

/* Étapes */
.steps{display:grid;grid-template-columns:repeat(3,1fr);gap:16px;margin-top:56px}
.step{background:var(--surface);border:1px solid var(--border);border-radius:var(--radius);padding:32px;transition:border-color .2s}
.step:hover{border-color:var(--border-strong)}
.step-num{font:400 14px/1 var(--font-mono);color:var(--text-muted);margin-bottom:40px;display:flex;justify-content:space-between;align-items:center}
.step-ico{display:inline-flex;align-items:center;justify-content:center;width:48px;height:48px;border-radius:50%;background:var(--surface-2);color:var(--text)}
.step p{margin:0;color:var(--text-muted)}

/* Avantages */
.bento{display:grid;grid-template-columns:repeat(6,1fr);gap:16px;margin-top:56px}
.tile{background:var(--surface);border:1px solid var(--border);border-radius:var(--radius);padding:32px;overflow:hidden}
.tile h3{font-size:22px}
.tile p{color:var(--text-muted);margin:0}
.tile-ico{display:inline-flex;align-items:center;justify-content:center;width:44px;height:44px;border-radius:50%;background:var(--surface-2);color:var(--text);margin-bottom:24px}
.t-a{grid-column:span 4}.t-b{grid-column:span 2}.t-c{grid-column:span 2}.t-d{grid-column:span 2}.t-e{grid-column:span 2}
.t-dark{border-color:var(--ink)}
.big-num{font:400 clamp(56px,7vw,88px)/.9 var(--font-mono);letter-spacing:-.05em;margin:8px 0 20px}
.checks{list-style:none;padding:0;margin:24px 0 0;display:grid;grid-template-columns:1fr 1fr;gap:12px 24px}
.checks li{display:flex;gap:10px;align-items:flex-start;color:var(--text)}
.checks .icon{color:var(--text);margin-top:4px}
.audio{margin-top:24px}
.audio audio{width:100%;margin-top:8px}

/* Tarifs */
.pricing-head{display:flex;justify-content:space-between;align-items:flex-end;gap:32px;flex-wrap:wrap}
.plans{display:grid;grid-template-columns:repeat(3,1fr);gap:16px;margin-top:56px;align-items:stretch}
.plan{display:flex;flex-direction:column;background:var(--surface);border:1px solid var(--border);border-radius:var(--radius);padding:32px}
.plan-top{display:flex;justify-content:space-between;align-items:center;gap:12px}
.plan h3{margin:0;font-size:22px}
.badge{font:500 12px/1 var(--font-mono);padding:8px 12px;border-radius:999px;border:1px solid var(--border);color:var(--text-muted)}
.plan .for{color:var(--text-muted);margin:8px 0 0}
.price{font:600 64px/1 var(--font-body);letter-spacing:-.05em;margin:32px 0 4px}
.price small{font:400 15px/1 var(--font-body);color:var(--text-muted);letter-spacing:0}
.plan ul{list-style:none;padding:24px 0 0;margin:24px 0 32px;display:grid;gap:12px;flex:1;border-top:1px solid var(--border)}
.plan li{display:flex;gap:10px;align-items:flex-start}
.plan li .icon{color:var(--text);margin-top:4px}
.plans-note{margin-top:24px;color:var(--text-muted);text-align:center}

/* FAQ */
.faq-grid{display:grid;grid-template-columns:.8fr 1.2fr;gap:64px;align-items:start}
.faq{display:grid;gap:8px}
.faq details{background:var(--surface);border:1px solid var(--border);border-radius:18px;transition:border-color .2s}
.faq details[open]{border-color:var(--border-strong)}
.faq summary{cursor:pointer;list-style:none;padding:20px 24px;font-weight:600;font-size:17px;display:flex;justify-content:space-between;align-items:center;gap:16px;min-height:44px;border-radius:18px}
.faq summary::-webkit-details-marker{display:none}
.faq summary::after{content:"+";display:inline-flex;align-items:center;justify-content:center;flex:none;width:32px;height:32px;border-radius:50%;background:var(--surface-2);color:var(--text);font-size:20px;font-weight:400;transition:transform .2s}
.faq details[open] summary::after{transform:rotate(45deg)}
.faq details p{padding:0 24px 24px;margin:0;color:var(--text-muted)}

/* Contact (bloc Encre) */
.cta{border-radius:32px;padding:64px}
.cta-grid{display:grid;grid-template-columns:.9fr 1.1fr;gap:64px;align-items:start}
.cta .kicker{color:var(--on-ink-muted)}
.cta .checks{grid-template-columns:1fr}
.cta .checks .icon{color:var(--on-ink)}
.form{background:var(--background);color:#16161A;border-radius:24px;padding:32px;--text:#16161A;--text-muted:#5B5B66;--surface:#FFFFFF;--surface-2:#F2F2F6;--border:#E3E3E8;--border-strong:#8A8A94}
.field{margin-bottom:20px}
.field label{display:block;font-weight:600;font-size:15px;margin-bottom:8px}
.field .opt{font-weight:400;color:var(--text-muted)}
.field input,.field select,.field textarea{width:100%;min-height:52px;padding:14px 16px;border:1px solid var(--border-strong);border-radius:var(--radius-sm);background:var(--surface);color:var(--text);font:inherit;transition:border-color .18s,box-shadow .18s}
.field select{appearance:none;background-image:url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='20' height='20' viewBox='0 0 24 24' fill='none' stroke='%235B5B66' stroke-width='2' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpath d='m6 9 6 6 6-6'/%3E%3C/svg%3E");background-repeat:no-repeat;background-position:right 14px center;padding-right:44px}
.field textarea{min-height:112px;resize:vertical}
.field input::placeholder{color:#8A8A94}
.field input:hover,.field select:hover,.field textarea:hover{border-color:var(--text-muted)}
.field input:focus-visible,.field select:focus-visible,.field textarea:focus-visible{outline:none;border-color:var(--accent);box-shadow:0 0 0 4px var(--accent-glow)}
.field [aria-invalid="true"]{border-color:var(--danger)}
.field-error{display:flex;gap:8px;align-items:center;color:var(--danger);font-weight:500;font-size:14px;margin:8px 0 0}
.row-2{display:grid;grid-template-columns:1fr 1fr;gap:16px}
.hp{position:absolute;left:-9999px;width:1px;height:1px;overflow:hidden}
.alert{display:flex;gap:12px;align-items:flex-start;padding:16px;border-radius:var(--radius-sm);margin-bottom:24px;font-weight:500}
.alert-error{background:var(--danger-soft);color:var(--danger)}
.alert-success{background:var(--success-soft);color:var(--success)}
.form-note{font-size:14px;color:var(--text-muted);margin:16px 0 0}

/* Pied de page */
.footer{padding:48px 0 64px}
.footer-inner{display:flex;flex-wrap:wrap;justify-content:space-between;gap:16px;align-items:center;color:var(--text-muted);border-top:1px solid var(--border);padding-top:32px;font-size:15px}
.footer a{color:var(--text)}
.footer .logo{font-size:20px}
.footer .logo-mark{width:18px;height:18px;border-width:3.5px}
.footer .logo-mark::after{inset:2.5px}

/* Apparition au scroll */
.js .reveal{opacity:0;transform:translateY(24px);transition:opacity .7s ease,transform .7s ease}
.js .reveal.in{opacity:1;transform:none}

/* Responsive */
@media (max-width:1024px){
  .demo,.cta-grid,.faq-grid{grid-template-columns:1fr;gap:48px}
  .demo{padding:48px 40px}
  .call{max-width:520px;margin:0 auto 32px;width:100%}
  .sms{left:auto;right:-8px}
  .bento{grid-template-columns:repeat(2,1fr)}
  .t-a{grid-column:span 2}.t-b,.t-c,.t-d,.t-e{grid-column:span 1}
  .plans{grid-template-columns:1fr;max-width:520px;margin-left:auto;margin-right:auto}
  .cta{padding:40px}
}
@media (max-width:860px){
  .nav-toggle{display:inline-flex}
  .nav{display:none;position:absolute;top:calc(100% + 8px);left:16px;right:16px;background:var(--surface);border:1px solid var(--border);border-radius:24px;padding:12px;box-shadow:0 24px 60px -24px rgba(22,22,26,.3)}
  .nav-open .nav{display:block}
  .nav ul{flex-direction:column;align-items:stretch;gap:4px}
  .nav a:not(.btn){min-height:48px}
  .nav .btn{margin:8px 0 0;width:100%}
}
@media (max-width:640px){
  .wrap,.header-inner{padding:0 16px}
  .section{padding:80px 0}
  .hero{padding:72px 0 48px}
  .lead{font-size:18px}
  .hero-actions .btn{width:100%}
  .demo{padding:28px 16px;border-radius:24px}
  .stats,.steps,.row-2,.checks{grid-template-columns:1fr}
  .bento{grid-template-columns:1fr}
  .t-a,.t-b,.t-c,.t-d,.t-e{grid-column:span 1}
  .tile,.step,.stat,.plan{padding:24px}
  .cta{padding:28px 16px;border-radius:24px}
  .form{padding:20px 16px}
  .sms{position:relative;left:auto;right:auto;bottom:auto;width:auto;margin-top:12px;box-shadow:none}
  .lines{padding-bottom:8px}
  .call{padding:16px}
  .avatar{display:none}
  .marquee{margin-top:64px}
}
@media (prefers-reduced-motion:reduce){
  *{transition:none!important;animation:none!important;scroll-behavior:auto!important}
  .js .reveal,.js .call .line,.js .call .sms{opacity:1!important;transform:none!important}
}
</style>
<script>document.documentElement.classList.add("js")</script>
</head>
<body>
<a class="skip" href="#contenu">Aller au contenu</a>

<header class="header" id="top">
  <div class="header-inner">
    <a class="logo" href="#top" aria-label="<?= e(BRAND) ?>, retour en haut">
      <span class="logo-mark" aria-hidden="true"></span><span><?= e(BRAND) ?></span>
    </a>
    <button class="nav-toggle" type="button" aria-expanded="false" aria-controls="menu" aria-label="Ouvrir le menu">
      <span class="when-closed"><?= icon('menu', 22) ?></span><span class="when-open"><?= icon('x', 22) ?></span>
    </button>
    <nav class="nav" id="menu" aria-label="Menu principal">
      <ul>
        <li><a href="#fonctionnement">Comment ça marche</a></li>
        <li><a href="#avantages">Avantages</a></li>
        <li><a href="#tarifs">Tarifs</a></li>
        <li><a href="#faq">FAQ</a></li>
        <li><a href="<?= BASE_PATH ?>/compte/connexion.php">Se connecter</a></li>
        <li><a class="btn btn-primary" href="<?= BASE_PATH ?>/compte/inscription.php">Créer un compte</a></li>
      </ul>
    </nav>
  </div>
</header>

<main id="contenu">

  <section class="hero">
    <div class="wrap">
      <p class="pill">Réceptionniste IA pour artisans · Belgique</p>
      <h1>Vous ratez un appel.<br> <span class="hl">Pas le client.</span></h1>
      <p class="lead">Quand vous êtes sur chantier, votre assistant IA décroche, prend la demande et vous l'envoie par email ou SMS. Vous rappelez quand vous avez les mains libres.</p>
      <div class="hero-actions">
        <a class="btn btn-primary btn-large" href="<?= BASE_PATH ?>/compte/inscription.php">Créer mon compte <?= str_replace('class="icon"', 'class="icon icon-arrow"', icon('arrow')) ?></a>
        <a class="btn btn-ghost btn-large" href="#tarifs">Voir les tarifs</a>
      </div>
      <ul class="trust">
        <li><?= icon('check', 18) ?>Sans engagement</li>
        <li><?= icon('check', 18) ?>Vous gardez votre numéro</li>
        <li><?= icon('check', 18) ?>Prêt en 48 h</li>
      </ul>
    </div>
    <div class="wrap">
      <div class="demo dark" style="margin-top:72px;text-align:left">
        <div>
          <p class="kicker">Appel entrant · Rénovation Martin</p>
          <h2>Un vrai échange, pas un répondeur.</h2>
          <p class="lead">L'assistant accueille le client au nom de votre entreprise, comprend sa demande et note tout. Vous recevez le résumé dans la foulée.</p>
        </div>
        <div class="call" data-state="done" data-call aria-label="Animation : un appel manqué est pris en charge par l'assistant IA, puis un SMS récapitulatif est envoyé à l'artisan.">
        <div class="call-head">
          <span class="avatar"><?= icon('phone', 20) ?></span>
          <div class="call-who"><strong>Appel entrant</strong><span>+32 477 12 34 56</span></div>
          <span class="status" data-status><span class="dot"></span><span data-status-text>L'IA a répondu</span></span>
        </div>
        <div class="wave" aria-hidden="true"><?= str_repeat('<i></i>', 24) ?></div>
        <div class="lines">
          <p class="line line-ai"><b>Assistant</b>Bonjour, Rénovation Martin, l'équipe est sur chantier. Je prends votre demande ?</p>
          <p class="line line-client"><b>Client</b>Oui, c'est pour refaire ma salle de bain à Wavre.</p>
          <p class="line line-ai"><b>Assistant</b>Parfait. À quel nom et quel numéro peut-on vous rappeler ?</p>
          <p class="line line-client"><b>Client</b>Sophie Laurent, 0477 12 34 56. Demain matin, c'est idéal.</p>
        </div>
        <div class="sms" data-sms>
          <div class="sms-top"><span class="logo-mark" aria-hidden="true"></span><?= e(BRAND) ?> · maintenant</div>
          <p><strong>Nouvelle demande :</strong> Sophie Laurent, salle de bain, 1300 Wavre. Rappeler demain matin au 0477 12 34 56.</p>
        </div>
      </div>
      </div>
    </div>
  </section>

  <div class="marquee" aria-hidden="true">
    <div class="marquee-track">
      <?php for ($r = 0; $r < 2; $r++): foreach ($marquee as $m): ?><span><?= e($m) ?></span><?php endforeach; endfor; ?>
    </div>
  </div>

  <section class="section problem">
    <div class="wrap">
      <p class="kicker reveal">01 — Le problème</p>
      <h2 class="reveal">Un appel manqué, c'est un client qui appelle votre concurrent.</h2>
      <p class="lead reveal">Les mains dans le béton, sous une voiture ou sur un toit : vous ne pouvez pas décrocher. Et presque personne ne laisse de message sur un répondeur.</p>
      <div class="stats">
        <div class="stat reveal"><strong>24/7</strong><p>L'assistant répond le soir, le week-end et pendant vos chantiers.</p></div>
        <div class="stat reveal"><strong>1</strong><p>seul chantier récupéré rembourse souvent toute une année d'abonnement.</p></div>
        <div class="stat reveal"><strong>0</strong><p>application à installer. Votre téléphone marche exactement comme avant.</p></div>
      </div>
    </div>
  </section>

  <section class="section" id="fonctionnement">
    <div class="wrap">
      <p class="kicker reveal">02 — Comment ça marche</p>
      <h2 class="reveal">En place en 3 étapes.</h2>
      <div class="steps">
        <div class="step reveal">
          <div class="step-num">01<span class="step-ico"><?= icon('phone-forwarded', 24) ?></span></div>
          <h3>Vous ne décrochez pas</h3>
          <p>Un renvoi « si je ne réponds pas » envoie l'appel vers votre assistant. Quand vous décrochez, rien ne change.</p>
        </div>
        <div class="step reveal">
          <div class="step-num">02<span class="step-ico"><?= icon('bot', 24) ?></span></div>
          <h3>L'assistant répond</h3>
          <p>Il accueille le client au nom de votre entreprise, comprend sa demande et note ses coordonnées.</p>
        </div>
        <div class="step reveal">
          <div class="step-num">03<span class="step-ico"><?= icon('message', 24) ?></span></div>
          <h3>Vous recevez le résumé</h3>
          <p>Par email (ou SMS en option) : nom, numéro, travaux, commune, urgence. Vous rappelez quand vous voulez.</p>
        </div>
      </div>
    </div>
  </section>

  <section class="section" id="avantages">
    <div class="wrap">
      <p class="kicker reveal">03 — Avantages</p>
      <h2 class="reveal">Une réceptionniste qui ne prend<br>jamais de pause.</h2>
      <div class="bento">
        <div class="tile t-a reveal">
          <span class="tile-ico"><?= icon('bot', 22) ?></span>
          <h3>Elle parle au nom de votre entreprise</h3>
          <p>Configurée avec vos services, votre zone et vos habitudes. Elle pose les bonnes questions, une à la fois, comme une vraie secrétaire.</p>
          <ul class="checks">
            <li><?= icon('check', 18) ?><span>Fait répéter le numéro, chiffre par chiffre</span></li>
            <li><?= icon('check', 18) ?><span>Repère les urgences en priorité</span></li>
            <li><?= icon('check', 18) ?><span>Filtre les démarcheurs</span></li>
            <li><?= icon('check', 18) ?><span>Vouvoie, reste polie, ne s'énerve jamais</span></li>
          </ul>
          <?php if ($hasAudio): ?>
          <div class="audio"><strong>Écouter un vrai appel</strong><audio controls preload="none" src="<?= e(DEMO_AUDIO) ?>">Votre navigateur ne lit pas l'audio.</audio></div>
          <?php endif; ?>
        </div>
        <div class="tile t-b t-dark dark reveal">
          <span class="tile-ico"><?= icon('moon', 22) ?></span>
          <div class="big-num">24/7</div>
          <p>Le soir, le week-end, pendant les congés : plus aucun appel dans le vide.</p>
        </div>
        <div class="tile t-c reveal">
          <span class="tile-ico"><?= icon('map-pin', 22) ?></span>
          <h3>Vérifie votre zone</h3>
          <p>Elle demande le code postal et vous dit tout de suite si le chantier est dans votre rayon.</p>
        </div>
        <div class="tile t-d reveal">
          <span class="tile-ico"><?= icon('shield', 22) ?></span>
          <h3>Jamais de promesse</h3>
          <p>Aucun prix, aucune date donnés à votre place. C'est vous qui décidez, toujours.</p>
        </div>
        <div class="tile t-e reveal">
          <span class="tile-ico"><?= icon('phone', 22) ?></span>
          <h3>Votre numéro reste le même</h3>
          <p>Vos clients appellent le numéro habituel. L'assistant ne prend le relais que si vous ne décrochez pas.</p>
        </div>
      </div>
    </div>
  </section>

  <section class="section" id="tarifs">
    <div class="wrap">
      <div class="pricing-head">
        <div>
          <p class="kicker reveal">04 — Tarifs</p>
          <h2 class="reveal">Simple. Sans engagement.</h2>
        </div>
        <p class="lead reveal">Offre de bienvenue : -<?= WELCOME_DISCOUNT ?> % sur votre 1er mois si vous choisissez votre formule dans les <?= WELCOME_HOURS ?> h après la création de votre compte. Ensuite, vous payez au mois et vous arrêtez quand vous voulez.</p>
      </div>
      <div class="plans">
        <?php foreach ($plans as $plan): ?>
        <div class="plan reveal<?= $plan['featured'] ? ' dark' : '' ?>">
          <div class="plan-top"><h3><?= e($plan['name']) ?></h3><?php if ($plan['featured']): ?><span class="badge">Populaire</span><?php endif; ?></div>
          <p class="for"><?= e($plan['for']) ?></p>
          <p class="price"><?= (int) $plan['price'] ?> €<small> /mois HTVA</small></p>
          <ul>
            <li><?= icon('check', 18) ?><span><strong><?= (int) $plan['minutes'] ?> minutes</strong> incluses (<?= e($plan['calls']) ?>)</span></li>
            <li><?= icon('check', 18) ?><span><strong><?= (int) $plan['agents'] ?> assistant<?= $plan['agents'] > 1 ? 's' : '' ?></strong> : permanence ou support client</span></li>
            <li><?= icon('check', 18) ?><span>Résumé de chaque appel par email</span></li>
            <li><?= icon('check', 18) ?><span>Option SMS après chaque appel : +<?= SMS_ADDON_PRICE ?> €/mois</span></li>
            <li><?= icon('check', 18) ?><span>Assistant configuré pour vous</span></li>
            <li><?= icon('check', 18) ?><span>Sans engagement</span></li>
          </ul>
          <a class="btn <?= $plan['featured'] ? 'btn-primary' : 'btn-ink' ?> btn-full" href="<?= BASE_PATH ?>/compte/inscription.php?plan=<?= e($plan['key']) ?>">Choisir <?= e($plan['name']) ?></a>
        </div>
        <?php endforeach; ?>
      </div>
      <p class="plans-note">Forfait atteint ? Vous choisissez : pause automatique, ou l'assistant continue à <?= EXTRA_MINUTE ?> € la minute en plus.</p>
    </div>
  </section>

  <section class="section" id="faq">
    <div class="wrap faq-grid">
      <div>
        <p class="kicker reveal">05 — FAQ</p>
        <h2 class="reveal">Vos questions.</h2>
        <p class="lead reveal">Une autre question ? Écrivez-nous à <a href="mailto:<?= e(CONTACT_EMAIL) ?>"><?= e(CONTACT_EMAIL) ?></a>.</p>
      </div>
      <div class="faq">
        <?php foreach ($faq as $f): ?>
        <details class="reveal"><summary><?= e($f['q']) ?></summary><p><?= e($f['a']) ?></p></details>
        <?php endforeach; ?>
      </div>
    </div>
  </section>

  <section class="section" id="contact">
    <div class="wrap">
      <div class="cta dark">
        <div class="cta-grid">
          <div>
            <p class="kicker">Offre de bienvenue</p>
            <h2>Votre 1er mois à -<?= WELCOME_DISCOUNT ?> %.</h2>
            <p class="lead">Créez votre compte en 2 minutes, ou laissez votre numéro : on vous rappelle pour tout configurer avec vous.</p>
            <p><a class="btn btn-primary btn-large" href="<?= BASE_PATH ?>/compte/inscription.php">Créer mon compte <?= str_replace('class="icon"', 'class="icon icon-arrow"', icon('arrow')) ?></a></p>
            <ul class="checks">
              <li><?= icon('check', 18) ?><span>On configure tout pour vous</span></li>
              <li><?= icon('check', 18) ?><span>1er mois à moitié prix, valable <?= WELCOME_HOURS ?> h après votre inscription</span></li>
              <li><?= icon('check', 18) ?><span>Vous arrêtez quand vous voulez</span></li>
            </ul>
          </div>

          <form class="form" method="post" action="#contact" novalidate data-form>
            <?php if ($status === '1'): ?>
              <div class="alert alert-success" role="status"><?= icon('check') ?><span>Merci, votre demande est bien envoyée. On vous rappelle très vite.</span></div>
            <?php endif; ?>
            <?php if (!empty($errors['global'])): ?>
              <div class="alert alert-error" role="alert"><?= icon('alert') ?><span><?= e($errors['global']) ?></span></div>
            <?php elseif ($errors): ?>
              <div class="alert alert-error" role="alert"><?= icon('alert') ?><span>Certains champs sont à corriger.</span></div>
            <?php endif; ?>

            <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf'] ?? '') ?>">
            <div class="hp" aria-hidden="true"><label for="site_web">Ne pas remplir</label><input type="text" id="site_web" name="site_web" tabindex="-1" autocomplete="off"></div>

            <div class="row-2">
              <div class="field">
                <label for="nom">Votre nom</label>
                <input id="nom" name="nom" type="text" autocomplete="name" required value="<?= e($form['nom']) ?>"<?= isset($errors['nom']) ? ' aria-invalid="true" aria-describedby="err-nom"' : '' ?>>
                <?php if (isset($errors['nom'])): ?><p class="field-error" id="err-nom"><?= icon('alert', 16) ?><?= e($errors['nom']) ?></p><?php endif; ?>
              </div>
              <div class="field">
                <label for="entreprise">Votre entreprise</label>
                <input id="entreprise" name="entreprise" type="text" autocomplete="organization" required value="<?= e($form['entreprise']) ?>"<?= isset($errors['entreprise']) ? ' aria-invalid="true" aria-describedby="err-entreprise"' : '' ?>>
                <?php if (isset($errors['entreprise'])): ?><p class="field-error" id="err-entreprise"><?= icon('alert', 16) ?><?= e($errors['entreprise']) ?></p><?php endif; ?>
              </div>
            </div>
            <div class="row-2">
              <div class="field">
                <label for="metier">Votre métier</label>
                <select id="metier" name="metier" required<?= isset($errors['metier']) ? ' aria-invalid="true" aria-describedby="err-metier"' : '' ?>>
                  <option value="">Choisir…</option>
                  <?php foreach ($metiers as $m): ?>
                  <option<?= $form['metier'] === $m ? ' selected' : '' ?>><?= e($m) ?></option>
                  <?php endforeach; ?>
                </select>
                <?php if (isset($errors['metier'])): ?><p class="field-error" id="err-metier"><?= icon('alert', 16) ?><?= e($errors['metier']) ?></p><?php endif; ?>
              </div>
              <div class="field">
                <label for="telephone">Votre téléphone</label>
                <input id="telephone" name="telephone" type="tel" autocomplete="tel" inputmode="tel" placeholder="0477 12 34 56" required value="<?= e($form['telephone']) ?>"<?= isset($errors['telephone']) ? ' aria-invalid="true" aria-describedby="err-telephone"' : '' ?>>
                <?php if (isset($errors['telephone'])): ?><p class="field-error" id="err-telephone"><?= icon('alert', 16) ?><?= e($errors['telephone']) ?></p><?php endif; ?>
              </div>
            </div>
            <div class="field">
              <label for="message">Un détail à nous dire ? <span class="opt">(facultatif)</span></label>
              <textarea id="message" name="message" maxlength="2000"<?= isset($errors['message']) ? ' aria-invalid="true" aria-describedby="err-message"' : '' ?>><?= e($form['message']) ?></textarea>
              <?php if (isset($errors['message'])): ?><p class="field-error" id="err-message"><?= icon('alert', 16) ?><?= e($errors['message']) ?></p><?php endif; ?>
            </div>
            <button class="btn btn-primary btn-large btn-full" type="submit"><span class="spinner" aria-hidden="true"></span><span class="btn-label">Être rappelé</span></button>
            <p class="form-note">Vos coordonnées servent uniquement à vous rappeler. Elles ne sont ni revendues ni utilisées pour autre chose.</p>
          </form>
        </div>
      </div>
    </div>
  </section>

</main>

<footer class="footer">
  <div class="wrap">
    <div class="footer-inner">
      <span class="logo"><span class="logo-mark" aria-hidden="true"></span><?= e(BRAND) ?></span>
      <span>Contact : <a href="mailto:<?= e(CONTACT_EMAIL) ?>"><?= e(CONTACT_EMAIL) ?></a></span>
      <span>© <?= date('Y') ?> <?= e(BRAND) ?></span>
    </div>
  </div>
</footer>

<script>
(function () {
  var reduce = window.matchMedia('(prefers-reduced-motion: reduce)').matches;

  /* Menu mobile */
  var header = document.querySelector('.header');
  var toggle = document.querySelector('.nav-toggle');
  function closeMenu() { header.classList.remove('nav-open'); toggle.setAttribute('aria-expanded', 'false'); toggle.setAttribute('aria-label', 'Ouvrir le menu'); }
  toggle.addEventListener('click', function () {
    var open = header.classList.toggle('nav-open');
    toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
    toggle.setAttribute('aria-label', open ? 'Fermer le menu' : 'Ouvrir le menu');
  });
  document.querySelectorAll('.nav a').forEach(function (a) { a.addEventListener('click', closeMenu); });
  document.addEventListener('keydown', function (ev) { if (ev.key === 'Escape') closeMenu(); });

  /* Apparition au scroll */
  var items = document.querySelectorAll('.reveal');
  if (reduce || !('IntersectionObserver' in window)) {
    items.forEach(function (el) { el.classList.add('in'); });
  } else {
    var io = new IntersectionObserver(function (entries) {
      entries.forEach(function (en) { if (en.isIntersecting) { en.target.classList.add('in'); io.unobserve(en.target); } });
    }, { rootMargin: '0px 0px -10% 0px' });
    items.forEach(function (el) { io.observe(el); });
  }

  /* Animation de l'appel */
  var call = document.querySelector('[data-call]');
  if (call) {
    var lines = call.querySelectorAll('.line');
    var sms = call.querySelector('[data-sms]');
    var label = call.querySelector('[data-status-text]');
    var states = { ring: 'Ça sonne…', missed: 'Pas de réponse', ai: 'L’IA répond', done: 'L’IA a répondu' };
    function set(state) { call.setAttribute('data-state', state); label.textContent = states[state]; }
    function showAll() { lines.forEach(function (l) { l.classList.add('on'); }); sms.classList.add('on'); set('done'); }
    function run() {
      lines.forEach(function (l) { l.classList.remove('on'); });
      sms.classList.remove('on');
      set('ring');
      var t = 0, step = function (fn, d) { t += d; setTimeout(fn, t); };
      step(function () { set('missed'); }, 1800);
      step(function () { set('ai'); }, 1200);
      lines.forEach(function (l) { step(function () { l.classList.add('on'); }, 1400); });
      step(function () { set('done'); }, 1200);
      step(function () { sms.classList.add('on'); }, 500);
      step(run, 6000);
    }
    if (reduce) { showAll(); } else { run(); }
  }

  /* Formule choisie : pré-remplie dans le message */
  document.querySelectorAll('[data-plan]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var msg = document.getElementById('message');
      if (msg && !msg.value) msg.value = 'Formule qui m’intéresse : ' + btn.getAttribute('data-plan');
    });
  });

  /* Bouton en cours d'envoi */
  var form = document.querySelector('[data-form]');
  if (form) form.addEventListener('submit', function () {
    var b = form.querySelector('button[type="submit"]');
    b.disabled = true; b.classList.add('is-loading');
    b.querySelector('.btn-label').textContent = 'Envoi en cours…';
  });
})();
</script>
</body>
</html>
