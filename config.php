<?php
declare(strict_types=1);

/*
 * RÉGLAGES DE L'APPLICATION
 * ------------------------------------------------------------------
 * Les SECRETS (mots de passe, clés API) ne vont PAS ici :
 * copier config.local.example.php en config.local.php et les mettre dedans.
 * config.local.php ne doit jamais être envoyé sur GitHub.
 */

const BRAND         = 'Alowi';
const CONTACT_EMAIL = 'contact@alowi.be';

// Formules : prix affichés et minutes incluses par mois.
// L'identifiant Stripe de chaque prix (price_...) se met dans config.local.php.
const PLANS = [
    'essentiel' => ['name' => 'Essentiel', 'price' => 79,  'minutes' => 100, 'agents' => 1, 'for' => 'Artisan seul, quelques appels manqués par jour.'],
    'pro'       => ['name' => 'Pro',       'price' => 149, 'minutes' => 300, 'agents' => 2, 'for' => 'Petite entreprise, toujours sur chantier.'],
    'premium'   => ['name' => 'Premium',   'price' => 249, 'minutes' => 600, 'agents' => 3, 'for' => 'Équipe, dépannage, beaucoup d\'appels.'],
];
// 'agents' = nombre d'assistants (donc de numéros) compris dans la formule. Les minutes sont partagées entre eux.

// Types d'assistant que le client peut choisir. 'ready' => false : affiché comme « bientôt », pas encore sélectionnable.
const AGENT_TYPES = [
    'permanence' => ['name' => 'Permanence', 'icon' => 'forward', 'ready' => true,
        'short' => 'Répond quand vous ne décrochez pas, prend la demande et vous l\'envoie par email.',
        'number' => 'renvoi'],   // les clients appellent votre numéro habituel, le renvoi d'appel envoie vers l'assistant
    'support'    => ['name' => 'Support client', 'icon' => 'headset', 'ready' => true,
        'short' => 'Répond à tous les appels et aide vos clients avec vos informations : mode d\'emploi, questions fréquentes, démarches.',
        'number' => 'public'],   // le numéro de l'assistant est donné directement aux clients
    'rdv'        => ['name' => 'Prise de rendez-vous', 'icon' => 'calendar', 'ready' => false,
        'short' => 'Vérifie vos disponibilités, réserve dans votre Google Agenda et envoie la confirmation par SMS.',
        'number' => 'public'],
];
const SMS_ADDON_PRICE    = 9;        // option « SMS après chaque appel » en €/mois HTVA (désactivée par défaut : seuls ceux qui paient la reçoivent)
const EXTRA_MINUTE_PRICE = '0,35';   // affiché ; le vrai prix est celui du prix Stripe « minutes en plus »
const WELCOME_DISCOUNT   = 50;       // offre de bienvenue : -50 % sur le 1er mois…
const WELCOME_HOURS      = 48;       // …si le client choisit sa formule dans les 48 h après la création du compte (une seule fois)
// Recharges de minutes (paiement unique) : elles s'ajoutent au forfait quand il est épuisé et n'expirent pas
const MINUTE_PACKS = [
    'p60'  => ['minutes' => 60,  'price' => 25],
    'p150' => ['minutes' => 150, 'price' => 55],
    'p300' => ['minutes' => 300, 'price' => 99],
];
const ALERT_THRESHOLD    = 0.8;      // email au client quand 80 % des minutes sont utilisées

// Agent vocal (ElevenLabs Agents) : réglages communs à tous les clients
const EL_LLM             = 'gemini-3.8-flash';    // le « cerveau » : rapide, récent, ~3x moins cher que gpt-4o (qui est abandonné)
const EL_LLM_REASONING   = 'low';                 // réflexion courte = réponse rapide au téléphone (low / medium / high)
const EL_TTS_MODEL       = 'eleven_v4_turbo';     // dernier modèle d'ElevenLabs pour les agents : plus naturel que flash v2.5, même prix
const EL_LANGUAGE        = 'fr';
const EL_DEFAULT_VOICE   = 'cjVigY5qzO86Huf0OWal'; // voix par défaut d'ElevenLabs, utilisée si EL_VOICE_ID est vide
const EL_MAX_CALL_SECONDS = 600;                  // un appel ne dépasse jamais 10 minutes

$localConfig = __DIR__ . '/config.local.php';
if (!is_file($localConfig)) {
    http_response_code(500);
    exit('Configuration manquante : copiez config.local.example.php en config.local.php et remplissez-le.');
}
require $localConfig;

// Dossier du site, détecté automatiquement : '' à la racine d'un domaine,
// '/others_website/decroche' si le site est dans un sous-dossier. On peut le forcer dans config.local.php.
if (!defined('BASE_PATH')) {
    $base = '';
    $scriptFile = realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) ?: '';
    $rootDir = realpath(__DIR__) ?: __DIR__;
    $scriptFile = str_replace('\\', '/', $scriptFile);
    $rootDir = str_replace('\\', '/', $rootDir);
    $scriptName = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? ''));
    if ($scriptFile !== '' && str_starts_with($scriptFile, $rootDir)) {
        $rel = substr($scriptFile, strlen($rootDir));          // ex. /compte/connexion.php
        if ($rel !== '' && str_ends_with($scriptName, $rel)) {
            $base = substr($scriptName, 0, -strlen($rel));     // ex. /others_website/decroche
        }
    }
    define('BASE_PATH', rtrim($base, '/'));
}

// ElevenLabs : valeurs par défaut si config.local.php ne les définit pas encore
foreach (['EL_API_KEY' => '', 'EL_VOICE_ID' => '', 'EL_WEBHOOK_SECRET' => '', 'EL_WEBHOOK_ID' => ''] as $k => $v) {
    if (!defined($k)) {
        define($k, $v);
    }
}
// Voix proposées au client : voix françaises de la Voice Library faites pour le service client (prix normal, x1).
// La 1re est la voix par défaut. On peut remplacer la liste dans config.local.php.
if (!defined('EL_VOICES')) {
    define('EL_VOICES', [
        '3C1zYzXNXNzrB66ON8rj' => ['name' => 'Jade',   'desc' => 'Voix féminine, claire et rassurante'],
        'lvQdCgwZfBuOzxyV5pxu' => ['name' => 'Audia',  'desc' => 'Voix féminine, jeune et chaleureuse'],
        'kENkNtk0xyzG09WW40xE' => ['name' => 'Marcel', 'desc' => 'Voix masculine, chaleureuse et naturelle'],
        'eOwAMwUJEGkP44SKOXIH' => ['name' => 'Julien', 'desc' => 'Voix masculine, calme et professionnelle'],
        'CYR0HqHoZAUmoZsLWPob' => ['name' => 'Marco',  'desc' => 'Voix masculine, dynamique, faite pour les agents'],
    ]);
}

// Mode démo (test en local) : aucun appel à Stripe, ElevenLabs ou Twilio, tout est simulé
if (!defined('DEMO_MODE')) {
    define('DEMO_MODE', false);
}
