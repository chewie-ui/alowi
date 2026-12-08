<?php
declare(strict_types=1);

/*
 * Appels aux services externes : Stripe, ElevenLabs, Twilio, email.
 * Pas de librairie à installer : tout passe par cURL.
 */

final class ServiceError extends RuntimeException {}

function http_call(string $method, string $url, array $headers, ?string $body, ?string $basicAuth = null): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_CONNECTTIMEOUT => 10,
    ]);
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    }
    if ($basicAuth !== null) {
        curl_setopt($ch, CURLOPT_USERPWD, $basicAuth);
    }
    $raw = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($raw === false) {
        throw new ServiceError('Connexion impossible : ' . $err);
    }
    $json = json_decode((string) $raw, true);
    return [$code, is_array($json) ? $json : [], (string) $raw];
}

/* ---------- Stripe ---------- */
function stripe(string $method, string $path, array $params = [], ?string $idempotencyKey = null): array
{
    $headers = ['Content-Type: application/x-www-form-urlencoded'];
    if ($idempotencyKey) {
        $headers[] = 'Idempotency-Key: ' . $idempotencyKey;
    }
    $url = (defined('STRIPE_API_BASE') ? STRIPE_API_BASE : 'https://api.stripe.com/v1/') . ltrim($path, '/');
    $body = null;
    if ($method === 'GET' && $params) {
        $url .= '?' . http_build_query($params);
    } elseif ($params) {
        $body = http_build_query($params);
    }
    [$code, $json] = http_call($method, $url, $headers, $body, STRIPE_SECRET_KEY . ':');
    if ($code >= 400) {
        throw new ServiceError('Stripe : ' . ($json['error']['message'] ?? "erreur $code"));
    }
    return $json;
}

/** Vérifie la signature d'un webhook Stripe (en-tête Stripe-Signature). */
function stripe_verify_signature(string $payload, string $header, string $secret, int $tolerance = 300): bool
{
    $ts = null;
    $sigs = [];
    foreach (explode(',', $header) as $part) {
        [$k, $v] = array_pad(explode('=', trim($part), 2), 2, '');
        if ($k === 't') { $ts = (int) $v; }
        if ($k === 'v1') { $sigs[] = $v; }
    }
    if (!$ts || !$sigs || abs(time() - $ts) > $tolerance) {
        return false;
    }
    $expected = hash_hmac('sha256', $ts . '.' . $payload, $secret);
    foreach ($sigs as $s) {
        if (hash_equals($expected, $s)) {
            return true;
        }
    }
    return false;
}

/* ---------- ElevenLabs (agents vocaux) ---------- */
function elevenlabs(string $method, string $path, ?array $body = null): array
{
    if (EL_API_KEY === '') {
        throw new ServiceError('Clé API ElevenLabs manquante dans config.local.php (EL_API_KEY).');
    }
    [$code, $json, $raw] = http_call(
        $method,
        preg_match('#^https?://#', $path) ? $path : (defined('EL_API_BASE') ? EL_API_BASE : 'https://api.elevenlabs.io/v1/') . ltrim($path, '/'),
        ['xi-api-key: ' . EL_API_KEY, 'Content-Type: application/json'],
        $body === null ? null : json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
    );
    if ($code >= 400) {
        $msg = $json['detail']['message'] ?? $json['detail'] ?? $json['message'] ?? $raw;
        if (is_array($msg)) {
            $msg = json_encode($msg, JSON_UNESCAPED_UNICODE);
        }
        throw new ServiceError('ElevenLabs : ' . mb_substr((string) $msg, 0, 400));
    }
    return $json;
}

/**
 * Vérifie la signature d'un webhook ElevenLabs (en-tête ElevenLabs-Signature : « t=…,v0=… »).
 * Signature = HMAC-SHA256 hexadécimal de « timestamp.corps_brut », tolérance 30 minutes (comme le SDK officiel).
 */
function elevenlabs_verify_signature(string $payload, string $header, string $secret, int $tolerance = 1800): bool
{
    if ($secret === '' || $header === '') {
        return false;
    }
    $ts = null;
    $sig = null;
    foreach (explode(',', $header) as $part) {
        $part = trim($part);
        if (str_starts_with($part, 't=')) { $ts = substr($part, 2); }
        if (str_starts_with($part, 'v0=')) { $sig = $part; }
    }
    if ($ts === null || $sig === null || !ctype_digit($ts) || (int) $ts < time() - $tolerance) {
        return false;
    }
    return hash_equals('v0=' . hash_hmac('sha256', $ts . '.' . $payload, $secret), $sig);
}

/* ---------- SMS (Twilio) ---------- */
function sms_enabled(): bool
{
    return DEMO_MODE || TWILIO_ACCOUNT_SID !== '' && TWILIO_AUTH_TOKEN !== '';
}

/** Appel à l'API Twilio (compte principal). $path est relatif au compte, ex. 'IncomingPhoneNumbers.json'. */
function twilio(string $method, string $path, array $params = []): array
{
    if (TWILIO_ACCOUNT_SID === '' || TWILIO_AUTH_TOKEN === '') {
        throw new ServiceError('Identifiants Twilio manquants dans config.local.php.');
    }
    $url = (defined('TWILIO_API_BASE') ? TWILIO_API_BASE : 'https://api.twilio.com/2010-04-01/Accounts/')
         . rawurlencode(TWILIO_ACCOUNT_SID) . '/' . ltrim($path, '/');
    $body = null;
    if ($method === 'GET' && $params) {
        $url .= '?' . http_build_query($params);
    } elseif ($params) {
        $body = http_build_query($params);
    }
    [$code, $json] = http_call($method, $url, ['Content-Type: application/x-www-form-urlencoded'], $body, TWILIO_ACCOUNT_SID . ':' . TWILIO_AUTH_TOKEN);
    if ($code >= 400) {
        throw new ServiceError('Twilio : ' . ($json['message'] ?? 'erreur HTTP ' . $code));
    }
    return $json;
}

/**
 * Envoie un SMS. $from = le numéro Twilio de l'assistant concerné (chaque client a le sien).
 * Sans numéro d'assistant, on prend TWILIO_SMS_FROM de config.local.php s'il est rempli (facultatif).
 */
function send_sms(string $to, string $text, ?string $from = null): bool
{
    if (DEMO_MODE) {
        return demo_log('SMS à ' . $to . ($from ? ' (de ' . $from . ')' : ''), $text);
    }
    $from = $from ?: (defined('TWILIO_SMS_FROM') ? TWILIO_SMS_FROM : '');
    if (!sms_enabled() || $to === '' || $from === '') {
        if ($from === '' && $to !== '') {
            error_log("SMS non envoyé à $to : aucun numéro d'expéditeur.");
        }
        return false;
    }
    try {
        [$code, $json] = http_call(
            'POST',
            (defined('TWILIO_API_BASE') ? TWILIO_API_BASE : 'https://api.twilio.com/2010-04-01/Accounts/') . rawurlencode(TWILIO_ACCOUNT_SID) . '/Messages.json',
            ['Content-Type: application/x-www-form-urlencoded'],
            http_build_query(['To' => $to, 'From' => $from, 'Body' => $text]),
            TWILIO_ACCOUNT_SID . ':' . TWILIO_AUTH_TOKEN
        );
        if ($code >= 400) {
            error_log('SMS non envoyé : ' . ($json['message'] ?? $code));
            return false;
        }
        return true;
    } catch (ServiceError $e) {
        error_log('SMS non envoyé : ' . $e->getMessage());
        return false;
    }
}

/* ---------- Email ---------- */
function send_mail(string $to, string $subject, string $text): bool
{
    if ($to === '') {
        return false;
    }
    if (DEMO_MODE) {
        return demo_log('EMAIL à ' . $to . ' : ' . $subject, $text);
    }
    $headers = "Content-Type: text/plain; charset=UTF-8\r\n"
             . 'From: ' . BRAND . ' <' . MAIL_FROM . ">\r\n";
    if (!function_exists('mail')) {
        error_log("mail() indisponible : email non envoyé à $to");
        return false;
    }
    try {
        $ok = @mail($to, '=?UTF-8?B?' . base64_encode($subject) . '?=', $text, $headers, '-f' . MAIL_FROM);
    } catch (Throwable $e) {
        error_log('mail() a échoué : ' . $e->getMessage());
        $ok = false;
    }
    if (!$ok) {
        error_log("Email non envoyé à $to : $subject");
    }
    return $ok;
}

/** Mode démo : les SMS et emails sont écrits dans demo-messages.txt au lieu d'être envoyés. */
function demo_log(string $title, string $text): bool
{
    $line = '===== ' . date('d/m/Y H:i:s') . ' · ' . $title . " =====\n" . $text . "\n\n";
    file_put_contents(__DIR__ . '/../demo-messages.txt', $line, FILE_APPEND | LOCK_EX);
    return true;
}

/** Mode démo : les derniers messages « envoyés », pour les afficher dans l'admin. */
function demo_messages(int $max = 10): array
{
    $file = __DIR__ . '/../demo-messages.txt';
    if (!is_file($file)) {
        return [];
    }
    $parts = preg_split('/^===== /m', (string) file_get_contents($file), -1, PREG_SPLIT_NO_EMPTY);
    $out = [];
    foreach (array_slice(array_reverse($parts), 0, $max) as $p) {
        [$head, $body] = array_pad(explode("=====\n", $p, 2), 2, '');
        $out[] = ['title' => trim($head), 'body' => trim($body)];
    }
    return $out;
}
