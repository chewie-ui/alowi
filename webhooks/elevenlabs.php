<?php
declare(strict_types=1);

/*
 * Webhook ElevenLabs « post-call » : reçu à la fin de chaque appel (type post_call_transcription).
 * À régler une fois dans ElevenLabs > Agents > Settings > Post-call webhook :
 *   URL : https://alowi.be/webhooks/elevenlabs.php   — puis copier le secret HMAC dans EL_WEBHOOK_SECRET.
 * Le traitement de l'appel est dans lib/calls.php.
 */

require __DIR__ . '/../lib/bootstrap.php';

$raw = (string) file_get_contents('php://input');
if (!elevenlabs_verify_signature($raw, (string) ($_SERVER['HTTP_ELEVENLABS_SIGNATURE'] ?? ''), EL_WEBHOOK_SECRET)) {
    http_response_code(401);
    exit('Non autorisé');
}

$body = json_decode($raw, true);
if (!is_array($body) || ($body['type'] ?? '') !== 'post_call_transcription' || !is_array($body['data'] ?? null)) {
    http_response_code(200);    // autres événements (audio, échec d'appel…) : rien à faire
    exit('Ignoré');
}

$d = $body['data'];
$agentId = (string) ($d['agent_id'] ?? '');
$a = $agentId !== '' ? q('SELECT * FROM agents WHERE vapi_assistant_id = ?', [$agentId])->fetch() : null;
if (!$a) {
    http_response_code(200);
    exit('Agent inconnu');
}
$b = q('SELECT * FROM businesses WHERE id = ?', [$a['business_id']])->fetch();

http_response_code(200);
echo record_call_report($a, $b, elevenlabs_report($d));
