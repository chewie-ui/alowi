<?php
declare(strict_types=1);

/*
 * « Continuer avec Google » (OpenID Connect, sans bibliothèque).
 * Réglages dans config.local.php : GOOGLE_CLIENT_ID et GOOGLE_CLIENT_SECRET.
 * Adresse de retour à déclarer chez Google : APP_URL . 'compte/google.php'
 */

function google_enabled(): bool
{
    return defined('GOOGLE_CLIENT_ID') && GOOGLE_CLIENT_ID !== '' && defined('GOOGLE_CLIENT_SECRET') && GOOGLE_CLIENT_SECRET !== '';
}

function google_redirect_uri(): string
{
    return url('compte/google.php');
}

/** Adresse de la page Google « Choisir un compte ». */
function google_auth_url(string $state): string
{
    $base = defined('GOOGLE_AUTH_URL') ? GOOGLE_AUTH_URL : 'https://accounts.google.com/o/oauth2/v2/auth';
    return $base . '?' . http_build_query([
        'client_id'     => GOOGLE_CLIENT_ID,
        'redirect_uri'  => google_redirect_uri(),
        'response_type' => 'code',
        'scope'         => 'openid email profile',
        'state'         => $state,
        'prompt'        => 'select_account',
    ]);
}

/**
 * Échange le code reçu contre l'identité Google de la personne.
 * Le jeton vient directement de Google (HTTPS, avec notre secret) : on vérifie ses champs, pas besoin de vérifier sa signature.
 * Renvoie ['sub', 'email', 'name'] ou lève une ServiceError.
 */
function google_identity(string $code): array
{
    $tokenUrl = defined('GOOGLE_TOKEN_URL') ? GOOGLE_TOKEN_URL : 'https://oauth2.googleapis.com/token';
    [$status, $json] = http_call('POST', $tokenUrl, ['Content-Type: application/x-www-form-urlencoded'], http_build_query([
        'code'          => $code,
        'client_id'     => GOOGLE_CLIENT_ID,
        'client_secret' => GOOGLE_CLIENT_SECRET,
        'redirect_uri'  => google_redirect_uri(),
        'grant_type'    => 'authorization_code',
    ]));
    if ($status >= 400 || empty($json['id_token'])) {
        throw new ServiceError('Google a refusé la connexion : ' . ($json['error_description'] ?? $json['error'] ?? 'HTTP ' . $status));
    }
    $parts = explode('.', (string) $json['id_token']);
    $claims = json_decode((string) base64_decode(strtr($parts[1] ?? '', '-_', '+/')), true);
    if (!is_array($claims)) {
        throw new ServiceError('Réponse de Google illisible.');
    }
    $issOk = in_array($claims['iss'] ?? '', ['https://accounts.google.com', 'accounts.google.com'], true);
    if (!$issOk || ($claims['aud'] ?? '') !== GOOGLE_CLIENT_ID || (int) ($claims['exp'] ?? 0) < time() - 60) {
        throw new ServiceError('Jeton Google invalide.');
    }
    $email = mb_strtolower((string) ($claims['email'] ?? ''));
    if ($email === '' || empty($claims['email_verified'])) {
        throw new ServiceError('Ce compte Google n\'a pas d\'adresse email vérifiée.');
    }
    return [
        'sub'   => (string) $claims['sub'],
        'email' => $email,
        'name'  => trim((string) ($claims['name'] ?? '')),
    ];
}

/** Bouton « Continuer avec Google » (logo officiel, à utiliser tel quel selon les règles de Google). */
function google_button(string $label = 'Continuer avec Google'): string
{
    if (!google_enabled()) {
        return '';
    }
    $logo = '<svg width="20" height="20" viewBox="0 0 48 48" aria-hidden="true" focusable="false">'
        . '<path fill="#EA4335" d="M24 9.5c3.54 0 6.71 1.22 9.21 3.6l6.85-6.85C35.9 2.38 30.47 0 24 0 14.62 0 6.51 5.38 2.56 13.22l7.98 6.19C12.43 13.72 17.74 9.5 24 9.5z"/>'
        . '<path fill="#4285F4" d="M46.98 24.55c0-1.57-.15-3.09-.38-4.55H24v9.02h12.94c-.58 2.96-2.26 5.48-4.78 7.18l7.73 6c4.51-4.18 7.09-10.36 7.09-17.65z"/>'
        . '<path fill="#FBBC05" d="M10.53 28.59c-.48-1.45-.76-2.99-.76-4.59s.27-3.14.76-4.59l-7.98-6.19C.92 16.46 0 20.12 0 24c0 3.88.92 7.54 2.56 10.78l7.97-6.19z"/>'
        . '<path fill="#34A853" d="M24 48c6.48 0 11.93-2.13 15.89-5.81l-7.73-6c-2.15 1.45-4.92 2.3-8.16 2.3-6.26 0-11.57-4.22-13.47-9.91l-7.98 6.19C6.51 42.62 14.62 48 24 48z"/>'
        . '</svg>';
    return '<a class="btn btn-google btn-full" href="' . e(path('/compte/google.php?start=1')) . '">' . $logo . '<span>' . e($label) . '</span></a>'
        . '<div class="or" role="separator"><span>ou</span></div>';
}
