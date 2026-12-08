<?php
declare(strict_types=1);

/*
 * Traitement d'un appel terminé (webhook « post-call » d'ElevenLabs) :
 * 1. Enregistre l'appel  2. Compte les minutes (et facture le dépassement)  3. Prévient le client
 * Utilisé par webhooks/elevenlabs.php, et par le bouton « Simuler un appel » en mode démo.
 *
 * $r = rapport déjà mis à plat (voir elevenlabs_report()) :
 *   id, started (timestamp), duration (secondes), caller, summary, data (tableau), ended_reason
 */

/** Transforme le webhook ElevenLabs « post_call_transcription » en rapport simple pour record_call_report(). */
function elevenlabs_report(array $d): array
{
    $meta = $d['metadata'] ?? [];
    $analysis = $d['analysis'] ?? [];
    $data = [];
    foreach (($analysis['data_collection_results'] ?? []) as $key => $item) {
        $v = is_array($item) && array_key_exists('value', $item) ? $item['value'] : $item;
        if ($v === null || $v === '' || is_array($v)) {
            continue;
        }
        if (is_string($v) && in_array(mb_strtolower(trim($v)), ['true', 'oui', 'yes'], true)) { $v = true; }
        if (is_string($v) && in_array(mb_strtolower(trim($v)), ['false', 'non', 'no'], true)) { $v = false; }
        $data[(string) $key] = $v;
    }
    $summary = trim((string) ($data['resume'] ?? ''));
    unset($data['resume']);
    if ($summary === '') {
        $summary = trim((string) ($analysis['transcript_summary'] ?? ''));
    }
    $phone = $meta['phone_call'] ?? [];
    return [
        'id'           => (string) ($d['conversation_id'] ?? ''),
        'started'      => (int) ($meta['start_time_unix_secs'] ?? time()),
        'duration'     => (int) round((float) ($meta['call_duration_secs'] ?? 0)),
        'caller'       => (string) ($phone['external_number'] ?? ''),
        'summary'      => $summary,
        'data'         => $data,
        'ended_reason' => (string) ($meta['termination_reason'] ?? ($d['status'] ?? '')),
    ];
}

function record_call_report(array $a, array $b, array $r): string
{
    $callId = (string) ($r['id'] ?? '');
    if ($callId === '') {
        return 'Appel sans identifiant';
    }
    if (q('SELECT id FROM calls WHERE vapi_call_id = ?', [$callId])->fetch()) {   // colonne historique : ID de conversation ElevenLabs
        return 'Déjà enregistré';
    }

    $duration = max(0, (int) ($r['duration'] ?? 0));
    $started = date('Y-m-d H:i:s', (int) ($r['started'] ?? time()));
    $minutes = $duration > 0 ? (int) ceil($duration / 60) : 0;   // toute minute commencée est comptée

    $summary = trim((string) ($r['summary'] ?? ''));
    $data = is_array($r['data'] ?? null) ? $r['data'] : [];
    $caller = (string) ($r['caller'] ?? '');
    $endedReason = (string) ($r['ended_reason'] ?? '');

    q('INSERT INTO calls (business_id, agent_id, vapi_call_id, started_at, duration_sec, billed_minutes, caller, summary, data_json, ended_reason) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)', [
        $b['id'], $a['id'], $callId, $started, $duration, $minutes, $caller, $summary,
        json_encode($data, JSON_UNESCAPED_UNICODE), mb_substr($endedReason, 0, 80),
    ]);

    // Minutes hors forfait → Stripe
    $sub = subscription_for((int) $b['user_id']);
    try {
        $extra = bill_call($b, $sub, $callId, $minutes);
        if ($extra > 0) {
            q('UPDATE calls SET extra_minutes = ? WHERE vapi_call_id = ?', [$extra, $callId]);
        }
    } catch (Throwable $e) {
        error_log('Facturation appel ' . $callId . ' : ' . $e->getMessage());
    }

    if ($duration >= 10) {                       // appels vides (raccroché avant de parler) : on ne prévient pas
        notify_call($a, $b, $data, $summary, $caller);
    }
    return 'OK';
}

/** Email (toujours) + SMS (seulement avec l'option payante) au client après un appel, selon le type d'assistant. */
function notify_call(array $a, array $b, array $data, string $summary, string $caller): void
{
    $user = q('SELECT email FROM users WHERE id = ?', [$b['user_id']])->fetch();
    $email = $b['owner_email'] ?: $user['email'];
    $nom = trim((string) ($data['nom'] ?? '')) ?: 'Un appelant';
    $tel = trim((string) ($data['telephone'] ?? '')) ?: format_phone($caller);
    $via = count(agents_for((int) $b['id'])) > 1 ? ' [' . agent_label($a) . ']' : '';
    $smsOn = !empty($b['sms_addon']) && $b['owner_mobile'];   // chaque SMS coûte : uniquement pour ceux qui ont pris l'option

    if ($a['type'] === 'support') {
        $question = trim((string) ($data['question'] ?? ''));
        $resolu = !empty($data['resolu']);
        $rappel = !empty($data['rappel']);
        if ($resolu && !$rappel) {
            return;                                // réglé au téléphone : visible dans l'espace client, pas besoin de déranger
        }
        $sms = 'Support' . $via . ' - à rappeler : ' . $nom . ($tel ? " ($tel)" : '') . ($question ? ", $question" : '') . '.';
        if ($smsOn) {
            send_sms($b['owner_mobile'], mb_substr($sms, 0, 300), $a['ai_number'] ?: null);
        }
        $lines = array_filter([
            'Nom : ' . $nom,
            $tel ? 'Téléphone : ' . $tel : '',
            $question ? 'Question : ' . $question : '',
            'Résolu pendant l\'appel : ' . ($resolu ? 'oui' : 'non'),
        ]);
        send_mail($email, 'Support' . $via . ' : question à traiter (' . $nom . ')',
            implode("\n", $lines) . ($summary ? "\n\nRésumé de l'appel :\n" . $summary : '')
            . "\n\nTous vos appels : " . url('compte/appels.php') . "\n\n" . BRAND);
        return;
    }

    $besoin = trim((string) ($data['besoin'] ?? ''));
    $commune = trim((string) ($data['commune'] ?? ''));
    $quand = trim((string) ($data['moment_rappel'] ?? ''));
    $urgent = !empty($data['urgent']);
    $demarchage = ($data['type_appel'] ?? '') === 'demarchage';

    $sms = ($urgent ? 'URGENT - ' : '') . ($demarchage ? 'Démarchage : ' : 'Nouvelle demande' . $via . ' : ')
         . $nom . ($tel ? " ($tel)" : '')
         . ($besoin ? ", $besoin" : '') . ($commune ? ", $commune" : '')
         . ($quand ? ". Rappeler : $quand" : '') . '.';
    if (!$demarchage && $smsOn) {
        send_sms($b['owner_mobile'], mb_substr($sms, 0, 300), $a['ai_number'] ?: null);
    }
    $lines = array_filter([
        'Nom : ' . $nom,
        $tel ? 'Téléphone : ' . $tel : '',
        $besoin ? 'Besoin : ' . $besoin : '',
        $commune ? 'Commune : ' . $commune : '',
        'Urgent : ' . ($urgent ? 'oui' : 'non'),
        $quand ? 'Rappeler : ' . $quand : '',
    ]);
    send_mail($email,
        ($urgent ? '[URGENT] ' : '') . ($demarchage ? 'Démarchage' : 'Nouvelle demande') . $via . ' : ' . $nom,
        implode("\n", $lines) . ($summary ? "\n\nRésumé de l'appel :\n" . $summary : '')
        . "\n\nTous vos appels : " . url('compte/appels.php') . "\n\n" . BRAND);
}

/** Mode démo : fabrique un faux rapport d'appel réaliste. */
function demo_call_report(array $a): array
{
    if ($a['type'] === 'support') {
        return demo_support_report($a);
    }
    $samples = [
        ['Sophie Laurent', '0477 12 34 56', 'Rénovation de salle de bain', '1300 Wavre', false, 'demain matin', 'Mme Laurent souhaite refaire entièrement sa salle de bain (environ 6 m²) et remplacer la baignoire par une douche.'],
        ['Marc Dubois', '0471 11 22 33', 'Terrasse carrelée 30 m²', '1325 Chaumont-Gistoux', false, 'après 17h', 'M. Dubois demande un devis pour une terrasse carrelée d\'environ 30 m² derrière sa maison.'],
        ['Julie Peeters', '0496 55 44 33', 'Fuite sous l\'évier, dégât des eaux', '1390 Grez-Doiceau', true, 'dès que possible', 'Mme Peeters a une fuite sous l\'évier de la cuisine, l\'eau coule sur le sol. Elle demande une intervention rapide.'],
        ['Thomas Lemaire', '0485 67 89 01', 'Isolation des combles', '1340 Ottignies', false, 'lundi', 'M. Lemaire veut isoler ses combles avant l\'hiver et souhaite une visite pour un devis.'],
    ];
    [$nom, $tel, $besoin, $commune, $urgent, $quand, $resume] = $samples[array_rand($samples)];
    $duration = random_int(70, 240);
    return [
        'id' => 'demo-' . bin2hex(random_bytes(6)),
        'started' => time() - $duration,
        'duration' => $duration,
        'caller' => normalize_phone($tel),
        'summary' => $resume,
        'data' => ['nom' => $nom, 'telephone' => $tel, 'besoin' => $besoin, 'commune' => $commune, 'urgent' => $urgent, 'moment_rappel' => $quand, 'type_appel' => 'client'],
        'ended_reason' => 'end_call tool',
    ];
}

function demo_support_report(array $a): array
{
    $samples = [
        ['Jeanne Martin', '0478 22 33 44', 'Comment changer mon mot de passe', true, false, 'Mme Martin ne savait pas où changer son mot de passe. L\'assistant l\'a guidée : Paramètres, puis Sécurité, puis Changer le mot de passe. C\'est réglé.'],
        ['Paul Renard', '0472 98 76 54', 'Facture introuvable dans son espace', false, true, 'M. Renard ne trouve pas sa facture de septembre. L\'information n\'est pas dans la base : il souhaite être rappelé.'],
        ['Nadia Benali', '', 'Horaires d\'ouverture le samedi', true, false, 'Mme Benali voulait connaître les horaires du samedi. L\'assistant a répondu.'],
    ];
    [$nom, $tel, $question, $resolu, $rappel, $resume] = $samples[array_rand($samples)];
    $duration = random_int(60, 300);
    return [
        'id' => 'demo-' . bin2hex(random_bytes(6)),
        'started' => time() - $duration,
        'duration' => $duration,
        'caller' => $tel ? normalize_phone($tel) : '+32470000000',
        'summary' => $resume,
        'data' => ['nom' => $nom, 'telephone' => $tel, 'question' => $question, 'resolu' => $resolu, 'rappel' => $rappel],
        'ended_reason' => 'end_call tool',
    ];
}
