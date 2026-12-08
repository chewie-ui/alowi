<?php
declare(strict_types=1);
if (!headers_sent()) { header_remove('X-Powered-By'); }

/*
 * Chargé en premier par toutes les pages de l'application.
 * Config, base de données, session, sécurité (CSRF), helpers.
 */

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/services.php';
require_once __DIR__ . '/billing.php';
require_once __DIR__ . '/agent.php';
require_once __DIR__ . '/voices.php';
require_once __DIR__ . '/hours.php';
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/calls_view.php';
require_once __DIR__ . '/calls.php';
require_once __DIR__ . '/google.php';

date_default_timezone_set('Europe/Brussels');

// En ligne : jamais de message d'erreur technique affiché aux visiteurs (il révélerait des chemins et des infos de config)
ini_set('display_errors', '0');
set_exception_handler(function (Throwable $e): void {
    error_log('Alowi : ' . $e->getMessage() . ' (' . $e->getFile() . ':' . $e->getLine() . ')');
    @file_put_contents(__DIR__ . '/errors.log', date('c') . ' ' . get_class($e) . ' : ' . $e->getMessage() . ' (' . $e->getFile() . ':' . $e->getLine() . ")\n", FILE_APPEND | LOCK_EX);
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: text/html; charset=UTF-8');
    }
    $msg = $e instanceof PDOException
        ? 'Le site n\'arrive pas à joindre sa base de données. Réessayez dans quelques minutes.'
        : 'Une erreur est survenue. Réessayez dans quelques minutes.';
    echo '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Erreur</title>'
       . '<body style="margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;background:#FBFBFD;color:#16161A;font:16px/1.6 system-ui,sans-serif;padding:24px">'
       . '<div style="max-width:440px;text-align:center"><h1 style="font-size:24px">Oups</h1><p style="color:#5B5B66">' . htmlspecialchars($msg) . '</p>'
       . '<p><a style="color:#3D4FE0" href="' . htmlspecialchars(BASE_PATH . '/') . '">Retour à l\'accueil</a></p></div></body>';
});

/* ---------- Base de données ---------- */
function db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $pdo = new PDO(DB_DSN, DB_USER, DB_PASS, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
        $pdo->exec("SET time_zone = '" . (new DateTime())->format('P') . "'");
        ensure_schema($pdo);
    }
    return $pdo;
}

/** Base vide (1re mise en ligne) : crée les tables à partir de schema.sql. */
function ensure_schema(PDO $pdo): void
{
    if ($pdo->query("SHOW TABLES LIKE 'agents'")->fetch()) {
        ensure_columns($pdo);
        return;
    }
    $isNew = !$pdo->query("SHOW TABLES LIKE 'users'")->fetch();
    $file = __DIR__ . '/../schema.sql';
    if (!is_file($file)) {
        throw new RuntimeException('schema.sql introuvable : tables non créées.');
    }
    $sql = preg_replace('/^\s*--.*$/m', '', (string) file_get_contents($file));
    foreach (array_filter(array_map('trim', explode(';', $sql))) as $stmt) {
        $pdo->exec($stmt);                        // « IF NOT EXISTS » : les tables existantes ne bougent pas
    }
    if ($isNew) {
        return;
    }
    // Ancienne base (un seul assistant par entreprise) : on passe aux assistants multiples
    if (!$pdo->query("SHOW COLUMNS FROM calls LIKE 'agent_id'")->fetch()) {
        $pdo->exec('ALTER TABLE calls ADD agent_id INT UNSIGNED NULL AFTER business_id, '
            . 'ADD CONSTRAINT fk_call_agent FOREIGN KEY (agent_id) REFERENCES agents(id) ON DELETE SET NULL');
    }
    $pdo->exec("INSERT INTO agents (business_id, type, name, instructions, status, vapi_assistant_id, vapi_phone_number_id, ai_number)
                SELECT b.id, 'permanence', 'Permanence', b.extra, b.status, b.vapi_assistant_id, b.vapi_phone_number_id, b.ai_number
                FROM businesses b WHERE NOT EXISTS (SELECT 1 FROM agents a WHERE a.business_id = b.id)");
    $pdo->exec('UPDATE calls c JOIN agents a ON a.business_id = c.business_id SET c.agent_id = a.id WHERE c.agent_id IS NULL');
    ensure_columns($pdo);
}

/** Colonnes ajoutées après coup (admin complet) : ajoutées une seule fois sur une base existante. */
function ensure_columns(PDO $pdo): void
{
    // Passage de Vapi à ElevenLabs : on note quel moteur porte chaque assistant (les anciens sont à migrer)
    if (!$pdo->query("SHOW COLUMNS FROM agents LIKE 'engine'")->fetch()) {
        $pdo->exec("ALTER TABLE agents ADD engine VARCHAR(20) NULL AFTER twilio_sid");
        $pdo->exec("UPDATE agents SET engine = 'vapi' WHERE vapi_assistant_id IS NOT NULL");
    }
    // Minutes rechargées (solde qui n'expire pas) + journal des recharges
    if (!$pdo->query("SHOW COLUMNS FROM businesses LIKE 'topup_minutes'")->fetch()) {
        $pdo->exec("ALTER TABLE businesses ADD topup_minutes INT UNSIGNED NOT NULL DEFAULT 0 AFTER bonus_since");
        $pdo->exec("CREATE TABLE IF NOT EXISTS topups (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, business_id INT UNSIGNED NOT NULL, minutes INT UNSIGNED NOT NULL, amount_cents INT UNSIGNED NOT NULL DEFAULT 0, source VARCHAR(20) NOT NULL, ref VARCHAR(120) NULL UNIQUE, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, INDEX idx_topup_business (business_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }
    // Horaires choisis jour par jour (la phrase générée va dans hours, qui peut être plus longue)
    if (!$pdo->query("SHOW COLUMNS FROM businesses LIKE 'hours_json'")->fetch()) {
        $pdo->exec("ALTER TABLE businesses MODIFY hours VARCHAR(600) NOT NULL DEFAULT '', ADD hours_json TEXT NULL AFTER hours");
    }
    // Voix choisie par le client (vide = voix par défaut)
    if (!$pdo->query("SHOW COLUMNS FROM agents LIKE 'voice_id'")->fetch()) {
        $pdo->exec("ALTER TABLE agents ADD voice_id VARCHAR(64) NULL AFTER greeting");
    }
    if ($pdo->query("SHOW COLUMNS FROM businesses LIKE 'sms_addon'")->fetch()) {
        return;                                   // base à jour
    }
    if ($pdo->query("SHOW COLUMNS FROM businesses LIKE 'limit_hit'")->fetch()) {
        // Option payante « SMS après chaque appel » (désactivée par défaut)
        $pdo->exec('ALTER TABLE businesses ADD sms_addon TINYINT(1) NOT NULL DEFAULT 0 AFTER limit_hit');
        return;
    }
    if (!$pdo->query("SHOW COLUMNS FROM users LIKE 'disabled'")->fetch()) {
        $pdo->exec('ALTER TABLE users ADD disabled TINYINT(1) NOT NULL DEFAULT 0 AFTER had_trial');
        $pdo->exec('ALTER TABLE businesses ADD bonus_minutes INT UNSIGNED NOT NULL DEFAULT 0 AFTER alert100_period, '
            . 'ADD bonus_since DATETIME NULL AFTER bonus_minutes, ADD admin_notes TEXT NULL AFTER bonus_since');
    }
    if (!$pdo->query("SHOW COLUMNS FROM users LIKE 'google_sub'")->fetch()) {
        $pdo->exec('ALTER TABLE users ADD google_sub VARCHAR(64) NULL UNIQUE AFTER disabled');   // « Continuer avec Google »
    }
    // Limite de minutes (blocage / dépassement accepté) et numéros achetés automatiquement
    $pdo->exec('ALTER TABLE businesses ADD allow_overage TINYINT(1) NOT NULL DEFAULT 0 AFTER bonus_since, ADD limit_hit TINYINT(1) NOT NULL DEFAULT 0 AFTER allow_overage');
    $pdo->exec('ALTER TABLE agents ADD twilio_sid VARCHAR(64) NULL AFTER ai_number');
    $pdo->exec('ALTER TABLE businesses ADD sms_addon TINYINT(1) NOT NULL DEFAULT 0 AFTER limit_hit');
}

function q(string $sql, array $params = []): PDOStatement
{
    $st = db()->prepare($sql);
    $st->execute($params);
    return $st;
}

/* ---------- Session ---------- */
function start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    ini_set('session.use_strict_mode', '1');      // refuse les identifiants de session inventés
    ini_set('session.use_only_cookies', '1');
    session_name('decroche_sid');
    session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax', 'secure' => $https, 'path' => '/']);
    session_start();
}

/** Adresse IP du visiteur (pour limiter les essais à répétition). */
function client_ip(): string
{
    return substr((string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'), 0, 45);
}

/**
 * Anti-force brute : true si l'action est encore permise, false si la limite est atteinte.
 * $max essais par fenêtre de $seconds secondes, comptés côté serveur (impossible à contourner en changeant de navigateur).
 */
function throttle(string $key, int $max, int $seconds, bool $count = true): bool
{
    $k = hash('sha256', $key);
    try {
        $row = q('SELECT hits, UNIX_TIMESTAMP(window_start) AS ws FROM throttle WHERE k = ?', [$k])->fetch();
    } catch (PDOException $e) {
        db()->exec('CREATE TABLE IF NOT EXISTS throttle (k CHAR(64) PRIMARY KEY, hits INT UNSIGNED NOT NULL DEFAULT 0, window_start DATETIME NOT NULL) ENGINE=InnoDB');
        $row = false;
    }
    if ($row && time() - (int) $row['ws'] < $seconds) {
        if ((int) $row['hits'] >= $max) {
            return false;
        }
        if ($count) {
            q('UPDATE throttle SET hits = hits + 1 WHERE k = ?', [$k]);
        }
        return true;
    }
    if ($count) {
        q('REPLACE INTO throttle (k, hits, window_start) VALUES (?, 1, NOW())', [$k]);
    }
    if (mt_rand(1, 50) === 1) {
        q('DELETE FROM throttle WHERE window_start < NOW() - INTERVAL 1 DAY');   // ménage
    }
    return true;
}

/** Remet un compteur à zéro (ex. connexion réussie). */
function throttle_clear(string $key): void
{
    try { q('DELETE FROM throttle WHERE k = ?', [hash('sha256', $key)]); } catch (PDOException $e) {}
}

/* ---------- Helpers ---------- */
function e(?string $s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function url(string $path = ''): string
{
    return rtrim(APP_URL, '/') . '/' . ltrim($path, '/');
}

/** Chemin interne vers une page du site, en tenant compte du sous-dossier éventuel. */
function path(string $p): string
{
    return BASE_PATH . $p;
}

function redirect(string $to): never
{
    if (str_starts_with($to, '/') && !str_starts_with($to, '//')) {
        $to = BASE_PATH . $to;     // chemin interne : on ajoute le sous-dossier
    }
    header('Location: ' . $to, true, 303);
    exit;
}

function flash(string $type, string $msg): void
{
    start_session();
    $_SESSION['flash'][] = ['type' => $type, 'msg' => $msg];
}

function take_flashes(): array
{
    start_session();
    $f = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $f;
}

function csrf_token(): string
{
    start_session();
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . e(csrf_token()) . '">';
}

/** À appeler au début de chaque traitement POST. */
function require_csrf(): void
{
    start_session();
    $t = (string) ($_POST['csrf'] ?? '');
    if ($t === '' || empty($_SESSION['csrf']) || !hash_equals($_SESSION['csrf'], $t)) {
        http_response_code(400);
        flash('error', 'La page a expiré. Merci de recommencer.');
        header('Location: ' . ($_SERVER['REQUEST_URI'] ?? (BASE_PATH . '/')), true, 303);
        exit;
    }
}

function is_post(): bool
{
    return ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
}

function post(string $key): string
{
    return trim((string) ($_POST[$key] ?? ''));
}

/** Numéro belge/international → format E.164 (+32...). Renvoie '' si invalide. */
function normalize_phone(string $raw): string
{
    $s = preg_replace('/[^\d+]/', '', $raw);
    if (str_starts_with($s, '00')) {
        $s = '+' . substr($s, 2);
    } elseif (str_starts_with($s, '0')) {
        $s = '+32' . substr($s, 1);
    }
    return preg_match('/^\+\d{8,15}$/', $s) ? $s : '';
}

/** +32477123456 → 0477 12 34 56 (affichage belge) */
function format_phone(?string $e164): string
{
    $s = (string) $e164;
    if (preg_match('/^\+32(4\d{2})(\d{2})(\d{2})(\d{2})$/', $s, $m)) {
        return "0{$m[1]} {$m[2]} {$m[3]} {$m[4]}";
    }
    if (preg_match('/^\+32(\d)(\d{3})(\d{2})(\d{2})$/', $s, $m)) {
        return "0{$m[1]} {$m[2]} {$m[3]} {$m[4]}";
    }
    return $s;
}

function fr_date(?string $datetime, bool $withTime = false): string
{
    if (!$datetime) {
        return '';
    }
    $d = new DateTime($datetime);
    $mois = ['janv.', 'févr.', 'mars', 'avr.', 'mai', 'juin', 'juil.', 'août', 'sept.', 'oct.', 'nov.', 'déc.'];
    $out = $d->format('j') . ' ' . $mois[(int) $d->format('n') - 1] . ' ' . $d->format('Y');
    return $withTime ? $out . ' à ' . $d->format('H\hi') : $out;
}

/* ---------- Utilisateur connecté ---------- */
function current_user(): ?array
{
    static $user = false;
    if ($user === false) {
        start_session();
        $user = null;
        if (!empty($_SESSION['uid'])) {
            $user = q('SELECT * FROM users WHERE id = ?', [$_SESSION['uid']])->fetch() ?: null;
            // Compte suspendu : déconnecté partout (sauf si c'est l'admin qui regarde ce compte)
            if ($user && $user['disabled'] && !impersonator()) {
                unset($_SESSION['uid']);
                $user = null;
            }
        }
    }
    return $user;
}

function require_login(): array
{
    $u = current_user();
    if (!$u) {
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/compte/');
        if (BASE_PATH !== '' && str_starts_with($uri, BASE_PATH)) {
            $uri = substr($uri, strlen(BASE_PATH)) ?: '/';
        }
        $_SESSION['after_login'] = $uri;
        redirect('/compte/connexion.php');
    }
    return $u;
}

function require_admin(): array
{
    $u = require_login();
    if (!$u['is_admin']) {
        http_response_code(403);
        exit('Accès réservé.');
    }
    return $u;
}

function login_user(int $userId): void
{
    start_session();
    session_regenerate_id(true);
    $_SESSION['uid'] = $userId;
    unset($_SESSION['csrf'], $_SESSION['admin_uid'], $_SESSION['admin_return']);
}

/**
 * Crée un compte client complet : utilisateur, fiche entreprise et premier assistant.
 * $passwordHash null = compte créé avec Google (mot de passe impossible à deviner ; « mot de passe oublié » permet d'en choisir un).
 */
function create_account(string $name, string $company, string $email, string $phone, ?string $passwordHash, ?string $googleSub = null): int
{
    db()->beginTransaction();
    q('INSERT INTO users (email, password_hash, name, phone, is_admin, google_sub) VALUES (?, ?, ?, ?, ?, ?)', [
        $email, $passwordHash ?? password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT), $name, $phone,
        strcasecmp($email, ADMIN_EMAIL) === 0 ? 1 : 0, $googleSub,
    ]);
    $uid = (int) db()->lastInsertId();
    q('INSERT INTO businesses (user_id, company, owner_mobile, owner_email) VALUES (?, ?, ?, ?)', [$uid, $company, $phone, $email]);
    create_agent((int) db()->lastInsertId(), 'permanence');   // premier assistant, modifiable ensuite
    db()->commit();
    send_mail(CONTACT_EMAIL, 'Nouveau compte : ' . $company, "$name ($email, $phone) vient de créer un compte pour $company" . ($googleSub ? ' (avec Google).' : '.'));
    return $uid;
}

/* ---------- L'admin se connecte en tant que client (pour l'aider) ---------- */
function impersonator(): ?array
{
    if (empty($_SESSION['admin_uid'])) {
        return null;
    }
    $admin = q('SELECT * FROM users WHERE id = ? AND is_admin = 1', [$_SESSION['admin_uid']])->fetch();
    return $admin ?: null;
}

function start_impersonation(array $admin, array $client, int $businessId): void
{
    login_user((int) $client['id']);
    $_SESSION['admin_uid'] = (int) $admin['id'];
    $_SESSION['admin_return'] = $businessId;
}

/** Revient au compte admin. Renvoie la fiche client à rouvrir. */
function stop_impersonation(): int
{
    $admin = impersonator();
    $back = (int) ($_SESSION['admin_return'] ?? 0);
    if (!$admin) {
        return 0;
    }
    login_user((int) $admin['id']);
    return $back;
}

/** Lien « choisir un nouveau mot de passe » (1 heure), envoyé par email. */
function send_reset_link(array $user, bool $byAdmin = false): void
{
    $token = bin2hex(random_bytes(32));
    q('INSERT INTO password_resets (user_id, token_hash, expires_at) VALUES (?, ?, ?)',
        [$user['id'], hash('sha256', $token), date('Y-m-d H:i:s', time() + 3600)]);
    send_mail($user['email'], 'Choisir un nouveau mot de passe',
        "Bonjour {$user['name']},\n\n" . ($byAdmin ? "Comme convenu, voici votre lien pour choisir un nouveau mot de passe (valable 1 heure) :\n" : "Pour choisir un nouveau mot de passe, ouvrez ce lien (valable 1 heure) :\n")
        . url('compte/reinitialiser.php?t=' . $token) . "\n\nSi vous n'avez rien demandé, ignorez cet email.\n\n" . BRAND);
}

function business_for(int $userId): array
{
    $b = q('SELECT * FROM businesses WHERE user_id = ?', [$userId])->fetch();
    if (!$b) {
        q('INSERT INTO businesses (user_id) VALUES (?)', [$userId]);
        $b = q('SELECT * FROM businesses WHERE user_id = ?', [$userId])->fetch();
        create_agent((int) $b['id'], 'permanence');
    }
    return $b;
}

function subscription_for(int $userId): ?array
{
    return q('SELECT * FROM subscriptions WHERE user_id = ?', [$userId])->fetch() ?: null;
}

/** Abonnement qui donne droit au service (essai en cours ou payé). */
function subscription_is_live(?array $sub): bool
{
    return $sub && in_array($sub['status'], ['trialing', 'active', 'past_due'], true);
}
