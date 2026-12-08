<?php
declare(strict_types=1);

/*
 * Extrait audio d'une voix : la voix lit la phrase d'accueil de l'assistant (MP3).
 * Usage : /compte/voix.php?id=<assistant>&v=<voice_id>  — réservé au client connecté.
 */
require __DIR__ . '/../lib/bootstrap.php';
$user = require_login();
$b = business_for((int) $user['id']);
$a = $b ? agent_of((int) $b['id'], (int) ($_GET['id'] ?? 0)) : null;
$voiceId = (string) ($_GET['v'] ?? '');
if (!$a || !isset(available_voices()[$voiceId])) {
    http_response_code(404);
    exit;
}
// Anti-abus : chaque nouvel extrait coûte quelques caractères ElevenLabs
if (!throttle('voice:' . $user['id'], 40, 3600)) {
    http_response_code(429);
    exit;
}
$text = trim((string) $a['greeting']) ?: default_greeting($a, $b);
$file = voice_sample($voiceId, $text);
if (!$file) {
    http_response_code(503);
    exit;
}
header('Content-Type: audio/mpeg');
header('Content-Length: ' . filesize($file));
header('Cache-Control: private, max-age=86400');
readfile($file);
