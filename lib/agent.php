<?php
declare(strict_types=1);

/*
 * Les assistants vocaux (ElevenLabs Agents). Une entreprise peut en avoir plusieurs, chacun avec :
 *  - son type (permanence, support, rendez-vous : voir AGENT_TYPES dans config.php)
 *  - ses consignes et, pour le support, sa base de connaissances
 *  - son agent ElevenLabs et son numéro Twilio
 * Le prompt est écrit automatiquement à partir de la fiche entreprise + de la fiche de l'assistant.
 */

/* ---------- Lecture ---------- */

/** Tous les assistants d'une entreprise, du plus ancien au plus récent. */
function agents_for(int $businessId): array
{
    return q('SELECT * FROM agents WHERE business_id = ? ORDER BY id', [$businessId])->fetchAll();
}

/** Un assistant, seulement s'il appartient bien à cette entreprise. */
function agent_of(int $businessId, int $agentId): ?array
{
    return q('SELECT * FROM agents WHERE id = ? AND business_id = ?', [$agentId, $businessId])->fetch() ?: null;
}

function agent_type(array $a): array
{
    return AGENT_TYPES[$a['type']] ?? AGENT_TYPES['permanence'];
}

/** Nom affiché : celui choisi par le client, sinon le type. */
function agent_label(array $a): string
{
    return trim((string) $a['name']) ?: agent_type($a)['name'];
}

/** Nombre d'assistants compris dans la formule (1 sans abonnement, pour pouvoir préparer le premier). */
function agent_limit(?array $sub): int
{
    return (int) (PLANS[$sub['plan'] ?? '']['agents'] ?? 1);
}

function create_agent(int $businessId, string $type, string $name = ''): int
{
    if (!isset(AGENT_TYPES[$type])) {
        $type = 'permanence';
    }
    q('INSERT INTO agents (business_id, type, name) VALUES (?, ?, ?)', [$businessId, $type, $name !== '' ? $name : AGENT_TYPES[$type]['name']]);
    return (int) db()->lastInsertId();
}

/* ---------- Ce qui manque avant la mise en service ---------- */

/** Fiche entreprise : le minimum commun à tous les assistants. */
function business_missing(array $b): array
{
    $missing = [];
    if (trim($b['company']) === '') { $missing[] = 'le nom de l\'entreprise'; }
    if (trim($b['owner_mobile']) === '' && trim($b['owner_email']) === '') { $missing[] = 'un GSM ou un email pour recevoir les demandes'; }
    return $missing;
}

/** Ce qui manque pour mettre CET assistant en service (fiche entreprise comprise). */
function agent_missing(array $a, array $b): array
{
    $missing = business_missing($b);
    if ($a['type'] === 'permanence') {
        if (trim($b['trade']) === '')             { $missing[] = 'votre métier (fiche entreprise)'; }
        if (trim((string) $b['services']) === '') { $missing[] = 'vos services (fiche entreprise)'; }
    }
    if ($a['type'] === 'support' && mb_strlen(trim((string) $a['knowledge'])) < 40) {
        $missing[] = 'les informations que l\'assistant doit connaître';
    }
    if (empty(agent_type($a)['ready'])) {
        $missing[] = 'ce type d\'assistant, pas encore disponible';
    }
    return $missing;
}

/**
 * Met à jour l'état d'un assistant pas encore activé : « incomplet » ou « à activer ».
 * Prévient l'admin quand un assistant devient prêt à être mis en service.
 */
function refresh_agent_status(array $a, array $b, ?array $sub): string
{
    if ($a['vapi_assistant_id']) {
        return $a['status'];                     // déjà activé : géré par activer / pause / reprise
    }
    $status = has_service($b, $sub) && !agent_missing($a, $b) ? 'pending' : 'incomplete';
    if ($status !== $a['status']) {
        q('UPDATE agents SET status = ? WHERE id = ?', [$status, $a['id']]);
        if ($status === 'pending') {
            // Mise en service automatique : achat du numéro + création chez ElevenLabs, sans intervention
            if (auto_numbers_enabled()) {
                try {
                    auto_activate(agent_of((int) $b['id'], (int) $a['id']), $b);
                    return 'active';
                } catch (Throwable $e) {
                    error_log('Mise en service automatique ' . $a['id'] . ' : ' . $e->getMessage());
                    send_mail(CONTACT_EMAIL, 'Mise en service automatique ratée : ' . $b['company'],
                        "L'assistant « " . agent_label($a) . " » n'a pas pu être activé tout seul :\n" . $e->getMessage()
                        . "\n\nÀ faire à la main : " . url('admin/client.php?id=' . $b['id']));
                    return 'pending';
                }
            }
            send_mail(CONTACT_EMAIL, 'Assistant à activer : ' . $b['company'] . ' (' . agent_label($a) . ')',
                "{$b['company']} a un assistant « " . agent_label($a) . ' » (' . agent_type($a)['name'] . ") prêt à être mis en service.\n"
                . 'Activation : ' . url('admin/client.php?id=' . $b['id']));
        }
    }
    return $status;
}

/* ---------- Numéros achetés automatiquement chez Twilio ---------- */

/** NUMBER_AUTO = true dans config.local.php : chaque nouvel assistant prêt reçoit son numéro tout seul. */
function auto_numbers_enabled(): bool
{
    if (!defined('NUMBER_AUTO') || !NUMBER_AUTO) {
        return false;
    }
    return DEMO_MODE || (TWILIO_ACCOUNT_SID !== '' && TWILIO_AUTH_TOKEN !== '' && EL_API_KEY !== '');
}

/**
 * Achète un numéro chez Twilio (pays et type réglés dans config.local.php).
 * Belgique : le numéro est rattaché à ton dossier réglementaire (TWILIO_BUNDLE_SID + TWILIO_ADDRESS_SID).
 * Renvoie ['number' => '+32…', 'sid' => 'PN…'].
 */
function buy_number(array $a, array $b): array
{
    if (DEMO_MODE) {
        return ['number' => '+3246' . str_pad((string) random_int(0, 9999999), 7, '0', STR_PAD_LEFT), 'sid' => 'demo_pn_' . $a['id']];
    }
    $country = defined('NUMBER_COUNTRY') ? NUMBER_COUNTRY : 'BE';
    $kind = defined('NUMBER_KIND') ? NUMBER_KIND : 'Mobile';
    $found = twilio('GET', "AvailablePhoneNumbers/$country/$kind.json", ['VoiceEnabled' => 'true', 'SmsEnabled' => 'true', 'PageSize' => 5]);
    $list = $found['available_phone_numbers'] ?? [];
    if (!$list) {
        $found = twilio('GET', "AvailablePhoneNumbers/$country/$kind.json", ['VoiceEnabled' => 'true', 'PageSize' => 5]);
        $list = $found['available_phone_numbers'] ?? [];
    }
    if (!$list) {
        throw new ServiceError("Aucun numéro $kind disponible chez Twilio pour le pays $country.");
    }
    $params = [
        'PhoneNumber'  => $list[0]['phone_number'],
        'FriendlyName' => mb_substr(BRAND . ' - ' . $b['company'] . ' - ' . agent_label($a), 0, 64),
    ];
    if (defined('TWILIO_BUNDLE_SID') && TWILIO_BUNDLE_SID !== '') {
        $params['BundleSid'] = TWILIO_BUNDLE_SID;
    }
    if (defined('TWILIO_ADDRESS_SID') && TWILIO_ADDRESS_SID !== '') {
        $params['AddressSid'] = TWILIO_ADDRESS_SID;
    }
    $bought = twilio('POST', 'IncomingPhoneNumbers.json', $params);
    if (empty($bought['sid']) || empty($bought['phone_number'])) {
        throw new ServiceError('Réponse de Twilio inattendue à l\'achat du numéro.');
    }
    return ['number' => (string) $bought['phone_number'], 'sid' => (string) $bought['sid']];
}

/** Rend à Twilio un numéro acheté automatiquement (il n'est plus facturé). */
function release_number(array $a): void
{
    if (DEMO_MODE || empty($a['twilio_sid'])) {
        return;
    }
    try {
        twilio('DELETE', 'IncomingPhoneNumbers/' . rawurlencode($a['twilio_sid']) . '.json');
    } catch (Throwable $e) {
        error_log('Numéro Twilio non libéré ' . $a['twilio_sid'] . ' : ' . $e->getMessage());
    }
}

/** Achète le numéro, crée l'agent chez ElevenLabs, branche le tout et prévient le client. */
function auto_activate(array $a, array $b): void
{
    $num = buy_number($a, $b);
    try {
        activate_agent($a, $b, $num['number']);
    } catch (Throwable $e) {
        release_number(['twilio_sid' => $num['sid']]);      // pas de numéro payé pour rien
        throw $e;
    }
    q('UPDATE agents SET twilio_sid = ? WHERE id = ?', [$num['sid'], $a['id']]);
    $a = agent_of((int) $b['id'], (int) $a['id']);
    $client = q('SELECT * FROM users WHERE id = ?', [$b['user_id']])->fetch();
    send_mail($b['owner_email'] ?: $client['email'], 'Votre assistant « ' . agent_label($a) . ' » est prêt', agent_ready_text($a, $client));
    send_mail(CONTACT_EMAIL, 'Assistant activé automatiquement : ' . $b['company'],
        agent_label($a) . ' : ' . format_phone($num['number']) . "\n" . url('admin/client.php?id=' . $b['id']));
}

/** Email « votre assistant est prêt », selon le type d'assistant. */
function agent_ready_text(array $a, array $client): string
{
    $how = agent_type($a)['number'] === 'renvoi'
        ? "Il reste une étape de 1 minute : activer le renvoi d'appel sur votre téléphone.\nLes codes à taper sont ici : " . url('compte/telephone.php?id=' . $a['id'])
        : 'Son numéro : ' . format_phone((string) $a['ai_number']) . ".\nDonnez-le à vos clients (site, factures, signature email) : il répond à chaque appel.";
    return "Bonjour {$client['name']},\n\nVotre assistant « " . agent_label($a) . " » est en service.\n$how\n\nÀ très vite,\n" . BRAND;
}

function refresh_all_agents(array $b): void
{
    $sub = subscription_for((int) $b['user_id']);
    foreach (agents_for((int) $b['id']) as $a) {
        refresh_agent_status($a, $b, $sub);
    }
}

/* ---------- Prompts ---------- */

function build_prompt(array $a, array $b): string
{
    return $a['type'] === 'support' ? prompt_support($a, $b) : prompt_permanence($a, $b);
}

function prompt_common_rules(): string
{
    return <<<TXT
# Règles de conversation
- Réponses courtes : 1 à 2 phrases, comme au téléphone. Vouvoiement, ton chaleureux et professionnel.
- Parle naturellement, comme une vraie secrétaire : pas de listes, pas de formules toutes faites, pas de « en tant qu'assistant ».
- Écoute vraiment : reformule brièvement ce que la personne a dit ("D'accord, une fuite sous l'évier.") avant ta question suivante.
- Ne redemande jamais une information déjà donnée. Si la personne pose une question, réponds-y d'abord, puis reviens à ta prise de demande.
- Une seule question à la fois.
- Les appelants sont belges : ils disent "septante", "nonante". Comprends-les et utilise ces mots aussi.
- Tu es une IA et tu le dis si on te le demande.
- Si tu es coupé par un bruit, une autre personne qui parle à côté ou un petit « oui », ne recommence JAMAIS depuis le début : reprends là où tu en étais, ou pose simplement ta question suivante.
- Si tu n'as pas compris, demande de répéter en une phrase courte ("Pardon, vous pouvez répéter ?").

TXT;
}

function prompt_permanence(array $a, array $b): string
{
    $company  = trim($b['company']);
    $trade    = trim($b['trade']) ?: 'artisan';
    $services = trim((string) $b['services']) ?: '(non précisé : prends la demande telle qu\'elle est décrite)';
    $zone     = trim((string) $b['zone']) ?: '(non précisée : prends toutes les demandes)';
    $hours    = trim($b['hours']);
    $extra    = trim((string) $a['instructions']);

    $p = <<<TXT
# Rôle
Tu es l'assistant téléphonique de {$company} ({$trade}, Belgique). Tu réponds quand l'équipe ne peut pas décrocher.

# Objectif
Prendre la demande de l'appelant pour que le responsable le rappelle. Tu ne vends rien, tu ne donnes aucun prix, tu ne fixes aucune date d'intervention.

# Informations à récupérer (une question à la fois)
1. Ce dont la personne a besoin
2. Le CODE POSTAL et la commune (confirme la commune : "1300, c'est bien Wavre ?")
3. Son nom
4. Son numéro de téléphone (fais-le répéter chiffre par chiffre pour confirmer)
5. Si c'est urgent
6. Le meilleur moment pour la rappeler
Si la personne donne plusieurs informations d'un coup, ne les redemande pas.

# Ce que fait {$company}
{$services}

# Zone d'intervention
{$zone}
Si la commune semble hors zone, n'invente jamais son nom : prends quand même la demande et dis que le responsable confirmera s'il peut se déplacer.

TXT;
    if ($hours !== '') {
        $p .= "# Horaires de l'entreprise\n{$hours}\n\n";
    }
    if ($extra !== '') {
        $p .= "# Consignes particulières du client\n{$extra}\n\n";
    }
    $p .= prompt_common_rules();
    $p .= <<<TXT
# Règles métier
- Jamais de prix, de délai ou de promesse. Si on insiste : "Chaque demande est différente, le responsable vous fera un devis gratuit."
- Si c'est urgent : "Je le note comme urgent, on vous rappelle en priorité."
- Démarchage, fournisseur, publicité : prends le nom et le motif en une phrase, puis termine poliment.
- Si tu ne sais pas répondre : "Je note votre question, on vous répondra en vous rappelant."

# Fin d'appel
1. Récapitule en une phrase (besoin, commune, nom, numéro, moment de rappel) et demande si c'est correct.
2. Si la personne confirme, dis : "Parfait, merci ! {$company} vous rappelle très vite. Bonne journée, au revoir !"
3. SEULEMENT APRÈS avoir dit cette phrase en entier, raccroche avec l'outil de fin d'appel.
TXT;
    return $p;
}

function prompt_support(array $a, array $b): string
{
    $company   = trim($b['company']);
    $knowledge = trim((string) $a['knowledge']);
    $hours     = trim($b['hours']);
    $extra     = trim((string) $a['instructions']);

    $p = <<<TXT
# Rôle
Tu es le support client téléphonique de {$company}. Tu réponds à tous les appels et tu aides les clients à résoudre leur problème ou à trouver une information.

# Ta seule source d'information
Tout ce que tu sais sur {$company} est dans la base de connaissances ci-dessous. N'invente JAMAIS une fonctionnalité, un prix, une procédure ou un délai qui n'y figure pas.

<base_de_connaissances>
{$knowledge}
</base_de_connaissances>

# Comment aider
1. Fais d'abord préciser la question si elle est vague ("Sur quel écran êtes-vous ?", "Qu'est-ce qui s'affiche ?").
2. Pour une démarche, guide étape par étape : donne UNE étape, attends que la personne confirme ("C'est bon, vous y êtes ?"), puis passe à la suivante.
3. Utilise les mots exacts des menus et boutons tels qu'ils sont écrits dans la base de connaissances.
4. À la fin, vérifie : "Est-ce que ça a résolu votre problème ?"

# Si la réponse n'est pas dans la base de connaissances
Dis-le honnêtement : "Je n'ai pas cette information, mais je peux transmettre votre question à l'équipe pour qu'on vous rappelle."
Si la personne accepte, récupère son nom, son numéro (fais-le répéter chiffre par chiffre) et sa question en une phrase.

TXT;
    if ($hours !== '') {
        $p .= "# Horaires de l'équipe (pour les rappels)\n{$hours}\n\n";
    }
    if ($extra !== '') {
        $p .= "# Consignes particulières du client\n{$extra}\n\n";
    }
    $p .= prompt_common_rules();
    $p .= <<<TXT
- Ne demande jamais de mot de passe, de code bancaire ou de code reçu par SMS. Si la personne veut en donner un, arrête-la poliment.
- Si la personne est énervée, reste calme, reformule son problème et propose une solution ou un rappel.

# Fin d'appel
Quand la personne n'a plus de question, dis : "Merci d'avoir appelé {$company}, bonne journée, au revoir !"
SEULEMENT APRÈS avoir dit cette phrase en entier, raccroche avec l'outil de fin d'appel.
TXT;
    return $p;
}

/** Phrase d'accueil par défaut (le client peut la remplacer). */
function default_greeting(array $a, array $b): string
{
    $company = trim($b['company']) ?: 'notre entreprise';
    return $a['type'] === 'support'
        ? "Bonjour, bienvenue au support de {$company}. Je suis l'assistant virtuel, comment puis-je vous aider ?"
        : "Bonjour, vous êtes bien chez {$company}. Je suis l'assistant virtuel de l'entreprise, l'équipe n'est pas disponible pour le moment. Je prends votre demande et on vous rappelle rapidement. C'est à quel sujet ?";
}

/** Ce que l'IA doit extraire de chaque appel (affiché au client et envoyé par SMS / email). */
function call_schema(array $a): array
{
    if ($a['type'] === 'support') {
        return [
            'type' => 'object',
            'properties' => [
                'nom'       => ['type' => 'string', 'description' => 'Nom de l\'appelant, s\'il l\'a donné'],
                'telephone' => ['type' => 'string', 'description' => 'Numéro à rappeler, confirmé par l\'appelant'],
                'question'  => ['type' => 'string', 'description' => 'La question ou le problème, en une phrase'],
                'resolu'    => ['type' => 'boolean', 'description' => 'Le problème a été résolu pendant l\'appel'],
                'rappel'    => ['type' => 'boolean', 'description' => 'L\'appelant attend un rappel de l\'équipe'],
            ],
        ];
    }
    return [
        'type' => 'object',
        'properties' => [
            'nom'           => ['type' => 'string', 'description' => 'Nom de l\'appelant'],
            'telephone'     => ['type' => 'string', 'description' => 'Numéro à rappeler, confirmé par l\'appelant'],
            'besoin'        => ['type' => 'string', 'description' => 'Ce dont la personne a besoin, en quelques mots'],
            'commune'       => ['type' => 'string', 'description' => 'Code postal et commune'],
            'urgent'        => ['type' => 'boolean', 'description' => 'La personne a dit que c\'était urgent'],
            'moment_rappel' => ['type' => 'string', 'description' => 'Quand la rappeler'],
            'type_appel'    => ['type' => 'string', 'enum' => ['client', 'demarchage', 'autre']],
        ],
    ];
}

/** Consigne du résumé envoyé au client : en français, direct, sans parler de l'IA. */
function summary_instructions(array $a): string
{
    $base = "Tu écris le résumé d'un appel pour le patron de l'entreprise, qui va le lire sur son téléphone. "
          . "Écris en français, en 1 à 3 phrases courtes, au style direct et factuel. "
          . "Ne parle jamais de l'assistant, de l'IA, ni du fait que l'équipe n'était pas disponible : seulement de l'appelant et de sa demande. ";
    if ($a['type'] === 'support') {
        return $base . "Commence par la question de l'appelant, puis dis si elle a été résolue pendant l'appel ou s'il attend un rappel. "
             . "Si l'appelant a raccroché sans poser de question, écris seulement : « Appel sans question : l'appelant a raccroché. »";
    }
    return $base . "Commence directement par la demande (exemple : « Mme Dupont souhaite un devis pour refaire sa salle de bain à Wavre. »), "
         . "puis l'urgence et le moment pour rappeler s'ils ont été donnés. "
         . "Si l'appelant a raccroché sans rien demander, écris seulement : « Appel sans demande : l'appelant a raccroché. »";
}

/** Champs à extraire de chaque appel, au format « data collection » d'ElevenLabs (+ le résumé écrit pour le patron). */
function data_collection(array $a): array
{
    $out = [];
    foreach (call_schema($a)['properties'] as $key => $prop) {
        $desc = (string) ($prop['description'] ?? $key);
        if (!empty($prop['enum'])) {
            $desc = $key === 'type_appel'
                ? 'Type d\'appel. Réponds exactement par un de ces mots : client (une vraie demande), demarchage (vendeur, fournisseur, publicité), autre.'
                : $desc . ' Valeurs possibles : ' . implode(', ', $prop['enum']) . '.';
        }
        $desc = rtrim($desc, '. ') . '. ' . ($prop['type'] === 'boolean'
            ? 'Mets false si ça n\'a pas été dit clairement.'
            : 'Laisse vide si l\'information n\'a pas été donnée : n\'invente rien.');
        $out[$key] = ['type' => $prop['type'], 'description' => $desc];
    }
    $out['resume'] = ['type' => 'string', 'description' => summary_instructions($a)];
    return $out;
}

/** Configuration complète de l'agent chez ElevenLabs (création et mise à jour). */
function agent_payload(array $a, array $b): array
{
    $company = trim($b['company']);
    $greeting = trim((string) $a['greeting']) ?: default_greeting($a, $b);
    $platform = [
        'data_collection'  => data_collection($a),
        'summary_language' => EL_LANGUAGE,
    ];
    if (EL_WEBHOOK_ID !== '') {
        $platform['workspace_overrides'] = ['webhooks' => ['post_call_webhook_id' => EL_WEBHOOK_ID]];
    }
    return [
        'name' => mb_substr(BRAND . ' - ' . agent_label($a) . ' - ' . $company, 0, 80),
        'tags' => [BRAND, 'business-' . $b['id']],
        'conversation_config' => [
            'agent' => [
                'first_message' => $greeting,
                'language'      => EL_LANGUAGE,
                'disable_first_message_interruptions' => true,   // un bruit de fond ne coupe plus la phrase d'accueil
                'prompt'        => [
                    'prompt'         => build_prompt($a, $b),
                    'llm'            => EL_LLM,
                    'reasoning_effort' => defined('EL_LLM_REASONING') ? EL_LLM_REASONING : 'low',
                    'temperature'    => 0.4,          // un peu de naturel, sans inventer
                    'built_in_tools' => [
                        'end_call' => ['type' => 'system', 'name' => 'end_call', 'description' => '', 'params' => ['system_tool_type' => 'end_call']],
                    ],
                ],
            ],
            'tts' => [
                'voice_id' => agent_voice($a),
                'model_id' => EL_TTS_MODEL,
            ],
            'conversation' => ['max_duration_seconds' => EL_MAX_CALL_SECONDS],
            // Prise de parole : l'agent attend un peu plus avant de répondre, et les petits « oui », « hm », « d'accord »
            // ou un bruit court ne le coupent plus en pleine phrase
            'turn' => [
                'turn_eagerness' => 'normal',     // répond dès que l'appelant a fini (« patient » le rendait lent)
                'speculative_turn' => true,       // prépare sa réponse pendant le silence : gagne du temps
                'interruption_ignore_terms' => ['oui', 'ouais', 'ok', 'okay', 'd\'accord', 'hm', 'hmm', 'mh', 'mmh', 'euh', 'ah', 'oh', 'ben', 'bon', 'voilà', 'allô'],
                'interruption_ignore_term_languages' => [EL_LANGUAGE],
                'merge_with_default_ignore_terms' => true,
            ],
        ],
        'platform_settings' => $platform,
    ];
}

/* ---------- Cycle de vie chez ElevenLabs ----------
 * En base, les colonnes gardent leur ancien nom :
 *   vapi_assistant_id    = ID de l'agent ElevenLabs (agent_id)
 *   vapi_phone_number_id = ID du numéro importé chez ElevenLabs (phone_number_id)
 *   engine               = 'elevenlabs' (NULL ou 'vapi' = ancien assistant encore chez Vapi, à migrer)
 */

/** Ancien assistant créé chez Vapi : ses IDs ne valent rien chez ElevenLabs, il faut le recréer. */
function agent_on_vapi(array $a): bool
{
    return !empty($a['vapi_assistant_id']) && ($a['engine'] ?? '') !== 'elevenlabs';
}

/** Importe le numéro Twilio chez ElevenLabs (ElevenLabs règle lui-même Twilio pour recevoir les appels). */
function import_number(array $a, array $b, string $number, ?string $agentId): string
{
    $res = elevenlabs('POST', 'convai/phone-numbers', [
        'provider'     => 'twilio',
        'phone_number' => $number,
        'label'        => mb_substr(agent_label($a) . ' - ' . $b['company'], 0, 60),
        'sid'          => TWILIO_ACCOUNT_SID,
        'token'        => TWILIO_AUTH_TOKEN,
        'agent_id'     => $agentId,
        'enable_sms'   => false,      // les SMS restent envoyés par le site (option payante)
    ]);
    if (empty($res['phone_number_id'])) {
        throw new ServiceError('Réponse d\'ElevenLabs inattendue à l\'import du numéro.');
    }
    return (string) $res['phone_number_id'];
}

/**
 * Mise en service (bouton « Activer » de l'admin, ou automatique) :
 * crée l'agent chez ElevenLabs et y branche le numéro Twilio belge acheté pour cet assistant.
 */
function activate_agent(array $a, array $b, string $aiNumber): void
{
    if (DEMO_MODE) {
        q('UPDATE agents SET vapi_assistant_id = ?, vapi_phone_number_id = ?, ai_number = ?, engine = ?, status = ? WHERE id = ?',
            [$a['vapi_assistant_id'] ?: 'demo_agent_' . $a['id'], $a['vapi_phone_number_id'] ?: 'demo_pn_' . $a['id'], $aiNumber, 'elevenlabs', 'active', $a['id']]);
        return;
    }
    if (TWILIO_ACCOUNT_SID === '' || TWILIO_AUTH_TOKEN === '') {
        throw new ServiceError('Identifiants Twilio manquants dans config.local.php.');
    }
    if (agent_on_vapi($a)) {                       // ancien assistant Vapi : on repart de zéro chez ElevenLabs
        $a['vapi_assistant_id'] = null;
        $a['vapi_phone_number_id'] = null;
    }
    $agentId = $a['vapi_assistant_id'];
    if ($agentId) {
        elevenlabs('PATCH', 'convai/agents/' . rawurlencode($agentId), agent_payload($a, $b));
    } else {
        $agentId = (string) (elevenlabs('POST', 'convai/agents/create', agent_payload($a, $b))['agent_id'] ?? '');
        if ($agentId === '') {
            throw new ServiceError('Réponse d\'ElevenLabs inattendue à la création de l\'agent.');
        }
        q('UPDATE agents SET vapi_assistant_id = ?, vapi_phone_number_id = NULL, engine = ? WHERE id = ?', [$agentId, 'elevenlabs', $a['id']]);
    }

    $phoneId = $a['vapi_phone_number_id'];
    if ($phoneId) {
        elevenlabs('PATCH', 'convai/phone-numbers/' . rawurlencode($phoneId), ['agent_id' => $agentId]);
    } else {
        try {
            $phoneId = import_number($a, $b, $aiNumber, $agentId);
        } catch (ServiceError $e) {
            if (stripos($e->getMessage(), 'Twilio account') === false) {
                throw $e;
            }
            // Numéro absent du compte Twilio (ex. numéro gratuit fourni par Vapi) : l'agent est prêt chez ElevenLabs,
            // il ne manque qu'un vrai numéro Twilio. On le remet « à activer » pour que l'admin lui en donne un.
            q('UPDATE agents SET vapi_assistant_id = ?, vapi_phone_number_id = NULL, ai_number = NULL, engine = ?, status = ? WHERE id = ?',
                [$agentId, 'elevenlabs', 'pending', $a['id']]);
            throw new ServiceError('Le numéro ' . format_phone($aiNumber) . ' n\'est pas dans ton compte Twilio '
                . '(sans doute un numéro gratuit de Vapi, qui ne marche pas avec ElevenLabs). '
                . 'L\'agent est prêt chez ElevenLabs : donne-lui un numéro Twilio avec « Acheter un numéro et activer », '
                . 'ou colle un numéro que tu as déjà dans ton compte Twilio.');
        }
    }
    q('UPDATE agents SET vapi_assistant_id = ?, vapi_phone_number_id = ?, ai_number = ?, engine = ?, status = ? WHERE id = ?',
        [$agentId, $phoneId, $aiNumber, 'elevenlabs', 'active', $a['id']]);
}

/** Envoie à ElevenLabs le prompt à jour (après une modification de la fiche ou de l'assistant). */
function update_agent(array $a, array $b): void
{
    if (!$a['vapi_assistant_id'] || DEMO_MODE) {
        return;
    }
    if (agent_on_vapi($a)) {                       // migration Vapi → ElevenLabs : recrée l'agent et rebranche son numéro
        if (!$a['ai_number']) {
            throw new ServiceError('Ancien assistant Vapi sans numéro : réactive-le avec un numéro.');
        }
        $wasPaused = $a['status'] === 'paused';
        activate_agent($a, $b, (string) $a['ai_number']);
        if ($wasPaused) {
            pause_agent(agent_of((int) $b['id'], (int) $a['id']));
        }
        return;
    }
    elevenlabs('PATCH', 'convai/agents/' . rawurlencode($a['vapi_assistant_id']), agent_payload($a, $b));
}

/** Met à jour tous les assistants déjà activés d'une entreprise. Renvoie les erreurs éventuelles. */
function update_all_agents(array $b): array
{
    $errors = [];
    foreach (agents_for((int) $b['id']) as $a) {
        try {
            update_agent($a, $b);
        } catch (Throwable $e) {
            $errors[] = agent_label($a) . ' : ' . $e->getMessage();
        }
    }
    return $errors;
}

/** Débranche l'agent de son numéro : les appels ne sont plus pris (abonnement arrêté, pause). */
function pause_agent(array $a): void
{
    if ($a['vapi_phone_number_id'] && !DEMO_MODE && !agent_on_vapi($a)) {
        try {
            elevenlabs('PATCH', 'convai/phone-numbers/' . rawurlencode($a['vapi_phone_number_id']), ['agent_id' => null]);
        } catch (ServiceError $e) {
            // Si ElevenLabs refuse un numéro sans agent : on retire le numéro, il sera réimporté à la reprise
            elevenlabs('DELETE', 'convai/phone-numbers/' . rawurlencode($a['vapi_phone_number_id']));
            q('UPDATE agents SET vapi_phone_number_id = NULL WHERE id = ?', [$a['id']]);
        }
    }
    q('UPDATE agents SET status = ? WHERE id = ?', ['paused', $a['id']]);
}

function resume_agent(array $a): void
{
    if (!$a['vapi_assistant_id'] || !$a['ai_number']) {
        throw new ServiceError('Cet assistant n\'a jamais été activé.');
    }
    if (!DEMO_MODE) {
        $b = q('SELECT * FROM businesses WHERE id = ?', [$a['business_id']])->fetch();
        if (agent_on_vapi($a) || !$a['vapi_phone_number_id']) {
            activate_agent($a, $b, (string) $a['ai_number']);    // recrée / rebranche ce qui manque
            return;
        }
        elevenlabs('PATCH', 'convai/phone-numbers/' . rawurlencode($a['vapi_phone_number_id']), ['agent_id' => $a['vapi_assistant_id']]);
    }
    q('UPDATE agents SET status = ? WHERE id = ?', ['active', $a['id']]);
}

/** Change le numéro d'un assistant. Le nouveau est branché d'abord, l'ancien retiré ensuite. */
function change_agent_number(array $a, array $b, string $newNumber): void
{
    if (!$a['vapi_assistant_id']) {
        throw new ServiceError('Cet assistant n\'a jamais été activé.');
    }
    if (DEMO_MODE) {
        q('UPDATE agents SET ai_number = ? WHERE id = ?', [$newNumber, $a['id']]);
        return;
    }
    if (TWILIO_ACCOUNT_SID === '' || TWILIO_AUTH_TOKEN === '') {
        throw new ServiceError('Identifiants Twilio manquants dans config.local.php.');
    }
    if (agent_on_vapi($a)) {                       // ancien assistant Vapi : on le recrée directement sur le nouveau numéro
        activate_agent($a, $b, $newNumber);
        return;
    }
    $phoneId = import_number($a, $b, $newNumber, $a['status'] === 'active' ? $a['vapi_assistant_id'] : null);
    if ($a['vapi_phone_number_id']) {
        try {
            elevenlabs('DELETE', 'convai/phone-numbers/' . rawurlencode($a['vapi_phone_number_id']));
        } catch (Throwable $e) {
            error_log('Ancien numéro non retiré d\'ElevenLabs : ' . $e->getMessage());
        }
    }
    q('UPDATE agents SET vapi_phone_number_id = ?, ai_number = ? WHERE id = ?', [$phoneId, $newNumber, $a['id']]);
}

/** Abonnement arrêté : tous les assistants actifs sont mis en pause. */
function pause_all_agents(array $b): int
{
    $n = 0;
    foreach (agents_for((int) $b['id']) as $a) {
        if ($a['status'] === 'active') {
            try {
                pause_agent($a);
                $n++;
            } catch (Throwable $e) {
                error_log('Pause assistant ' . $a['id'] . ' : ' . $e->getMessage());
            }
        }
    }
    return $n;
}

/** Abonnement repris : les assistants en pause repartent, les autres sont réévalués. */
function wake_agents(array $b): void
{
    foreach (agents_for((int) $b['id']) as $a) {
        if ($a['status'] === 'paused' && $a['vapi_assistant_id']) {
            try {
                resume_agent($a);
            } catch (Throwable $e) {
                error_log('Reprise assistant ' . $a['id'] . ' : ' . $e->getMessage());
            }
        }
    }
    refresh_all_agents($b);
}

/** Le numéro de l'assistant ne doit jamais être celui du client, ni celui d'un autre assistant. */
function agent_number_error(array $a, array $b, array $client, string $e164): ?string
{
    if ($e164 === '') {
        return 'Numéro invalide. Format attendu : +32 2 123 45 67 ou 02 123 45 67.';
    }
    if ($e164 === normalize_phone((string) $b['owner_mobile']) || $e164 === normalize_phone((string) $client['phone'])) {
        return 'C\'est le numéro du client lui-même : ses appels tourneraient en boucle. Il faut le numéro Twilio acheté pour l\'assistant.';
    }
    if (q('SELECT id FROM agents WHERE ai_number = ? AND id <> ?', [$e164, $a['id']])->fetch()) {
        return 'Ce numéro est déjà utilisé par un autre assistant.';
    }
    return null;
}

/**
 * Supprime un assistant pour de bon : son agent et son numéro sont retirés d'ElevenLabs, puis la ligne en base.
 * Les appels passés restent (ils ne sont plus rattachés à un assistant).
 * Le numéro reste acheté chez Twilio : à libérer à la main si on ne le réutilise pas.
 */
function delete_agent(array $a): void
{
    if (!DEMO_MODE && !agent_on_vapi($a)) {
        foreach ([['convai/phone-numbers/', $a['vapi_phone_number_id']], ['convai/agents/', $a['vapi_assistant_id']]] as [$path, $id]) {
            if ($id) {
                try {
                    elevenlabs('DELETE', $path . rawurlencode((string) $id));
                } catch (Throwable $e) {
                    error_log("Suppression ElevenLabs $path$id : " . $e->getMessage());
                }
            }
        }
    }
    release_number($a);
    q('DELETE FROM agents WHERE id = ?', [$a['id']]);
}

/** Supprime un compte client et tout ce qui lui appartient (assistants, appels, abonnement en base). */
function delete_client(array $user): void
{
    $b = q('SELECT * FROM businesses WHERE user_id = ?', [$user['id']])->fetch();
    if ($b) {
        foreach (agents_for((int) $b['id']) as $a) {
            delete_agent($a);
        }
    }
    $sub = subscription_for((int) $user['id']);
    if ($sub && $sub['stripe_subscription_id'] && !DEMO_MODE && STRIPE_SECRET_KEY !== '' && subscription_is_live($sub)
        && !str_starts_with((string) $sub['stripe_subscription_id'], 'demo_') && !str_starts_with((string) $sub['stripe_subscription_id'], 'manual_')) {
        try {
            stripe('DELETE', 'subscriptions/' . $sub['stripe_subscription_id']);   // arrête les prélèvements
        } catch (Throwable $e) {
            error_log('Résiliation Stripe à la suppression : ' . $e->getMessage());
        }
    }
    q('DELETE FROM users WHERE id = ?', [$user['id']]);   // le reste suit (ON DELETE CASCADE)
}
