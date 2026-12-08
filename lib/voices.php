<?php
declare(strict_types=1);

/*
 * Choix de la voix de l'assistant par le client.
 *
 * Les voix proposées = les voix de TON compte ElevenLabs (« My voices », hors voix par défaut anglaises),
 * ou la liste EL_VOICES de config.local.php si tu veux choisir toi-même : ['voice_id' => 'Nom affiché', …].
 * Le client écoute chaque voix dire SA phrase d'accueil (extrait généré une fois puis gardé en cache).
 */

const VOICE_CACHE_DIR = __DIR__ . '/../cache';
const VOICE_LIST_TTL  = 6 * 3600;   // la liste des voix est relue chez ElevenLabs toutes les 6 heures
const VOICE_MAX       = 6;          // au plus 6 voix proposées

function el_base(): string
{
    return defined('EL_API_BASE') ? EL_API_BASE : 'https://api.elevenlabs.io/v1/';
}

function voice_cache_dir(): string
{
    $dir = VOICE_CACHE_DIR;
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
        @file_put_contents($dir . '/.htaccess', "Require all denied\n");   // jamais accessible depuis le web
    }
    return $dir;
}

/**
 * Les voix proposées au client : [voice_id => ['name', 'desc']].
 * La voix par défaut (EL_VOICE_ID) est toujours en premier.
 */
function available_voices(): array
{
    static $voices = null;
    if ($voices !== null) {
        return $voices;
    }
    $voices = [];
    if (defined('EL_VOICES') && is_array(EL_VOICES) && EL_VOICES) {
        foreach (EL_VOICES as $id => $v) {
            $voices[(string) $id] = is_array($v)
                ? ['name' => (string) ($v['name'] ?? 'Voix'), 'desc' => (string) ($v['desc'] ?? '')]
                : ['name' => (string) $v, 'desc' => ''];
        }
        return $voices = array_slice($voices, 0, VOICE_MAX, true);
    }
    // Sans liste : les voix ajoutées au compte ElevenLabs, la voix par défaut en premier
    $default = EL_VOICE_ID !== '' ? EL_VOICE_ID : EL_DEFAULT_VOICE;
    $voices = EL_API_KEY !== '' ? voices_from_account() : [];
    $voices = [$default => $voices[$default] ?? ['name' => 'Voix standard', 'desc' => '']] + $voices;
    return $voices = array_slice($voices, 0, VOICE_MAX, true);
}

/** Voix utilisée quand le client n'a rien choisi : la 1re de la liste. */
function default_voice(): string
{
    return (string) (array_key_first(available_voices()) ?? (EL_VOICE_ID !== '' ? EL_VOICE_ID : EL_DEFAULT_VOICE));
}

/** Lit les voix ajoutées au compte ElevenLabs (avec un cache de quelques heures). */
function voices_from_account(): array
{
    $file = voice_cache_dir() . '/voices.json';
    if (is_file($file) && time() - filemtime($file) < VOICE_LIST_TTL) {
        $cached = json_decode((string) file_get_contents($file), true);
        if (is_array($cached)) {
            return $cached;
        }
    }
    $out = [];
    try {
        $res = elevenlabs('GET', str_replace('/v1/', '/v2/', el_base()) . 'voices?page_size=50&voice_type=non-default');
        foreach (($res['voices'] ?? []) as $v) {
            if (empty($v['voice_id']) || ($v['category'] ?? '') === 'premade') {
                continue;
            }
            $labels = is_array($v['labels'] ?? null) ? $v['labels'] : [];
            $gender = ['female' => 'Voix féminine', 'male' => 'Voix masculine'][strtolower((string) ($labels['gender'] ?? ''))] ?? '';
            $desc = trim($gender . ($gender && !empty($labels['description']) ? ', ' : '') . (string) ($labels['description'] ?? ''));
            $out[(string) $v['voice_id']] = ['name' => voice_short_name((string) ($v['name'] ?? 'Voix')), 'desc' => $desc];
        }
    } catch (Throwable $e) {
        error_log('Liste des voix ElevenLabs : ' . $e->getMessage());
        if (is_file($file)) {                                      // en cas de panne, on garde l'ancienne liste
            return json_decode((string) file_get_contents($file), true) ?: [];
        }
        return [];
    }
    @file_put_contents($file, json_encode($out, JSON_UNESCAPED_UNICODE));
    return $out;
}

/** « Mathieu - French narrator, calm » → « Mathieu » : seulement le prénom pour le client. */
function voice_short_name(string $name): string
{
    $name = trim((string) preg_split('/\s+[-–|:(]\s*/u', $name)[0]);
    return mb_substr($name !== '' ? $name : 'Voix', 0, 30);
}

/** La voix de cet assistant (celle choisie par le client si elle est toujours proposée, sinon la voix par défaut). */
function agent_voice(array $a): string
{
    $chosen = (string) ($a['voice_id'] ?? '');
    if ($chosen !== '' && isset(available_voices()[$chosen])) {
        return $chosen;
    }
    return default_voice();
}

/**
 * Extrait audio (MP3) : la voix lit la phrase d'accueil de l'assistant.
 * Généré une seule fois par voix et par phrase, puis gardé dans cache/ (ça ne coûte que quelques caractères).
 * Renvoie le chemin du fichier, ou null si l'extrait n'a pas pu être généré.
 */
function voice_sample(string $voiceId, string $text): ?string
{
    $text = mb_substr(trim($text), 0, 300);
    $file = voice_cache_dir() . '/sample-' . md5($voiceId . '|' . EL_TTS_MODEL . '|' . $text) . '.mp3';
    if (is_file($file) && filesize($file) > 1000) {
        return $file;
    }
    if (DEMO_MODE || EL_API_KEY === '') {
        return null;
    }
    [$code, , $raw] = http_call(
        'POST',
        el_base() . 'text-to-speech/' . rawurlencode($voiceId) . '?output_format=mp3_44100_64',
        ['xi-api-key: ' . EL_API_KEY, 'Content-Type: application/json', 'Accept: audio/mpeg'],
        json_encode(['text' => $text, 'model_id' => EL_TTS_MODEL, 'language_code' => EL_LANGUAGE], JSON_UNESCAPED_UNICODE)
    );
    if ($code >= 400 || strlen($raw) < 1000) {
        error_log('Extrait de voix ' . $voiceId . ' : erreur ' . $code . ' ' . mb_substr($raw, 0, 200));
        return null;
    }
    file_put_contents($file, $raw);
    return $file;
}
