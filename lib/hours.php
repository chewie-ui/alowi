<?php
declare(strict_types=1);

/*
 * Horaires de l'entreprise : choisis jour par jour (comme sur Google) ou écrits en une phrase.
 * Le choix jour par jour est gardé dans businesses.hours_json ; la phrase lue par l'assistant
 * est toujours businesses.hours (générée automatiquement à partir du choix).
 *
 * Format : ['mon' => [['07:30', '12:00'], ['13:00', '17:00']], 'tue' => [...], …]  (jour absent ou vide = fermé)
 */

const HOURS_DAYS = ['mon' => 'lundi', 'tue' => 'mardi', 'wed' => 'mercredi', 'thu' => 'jeudi', 'fri' => 'vendredi', 'sat' => 'samedi', 'sun' => 'dimanche'];
const HOURS_MAX_TEXT = 600;

/** Horaires proposés par défaut : du lundi au vendredi, 8h – 17h. */
function hours_default(): array
{
    $h = [];
    foreach (array_keys(HOURS_DAYS) as $d) {
        $h[$d] = in_array($d, ['sat', 'sun'], true) ? [] : [['08:00', '17:00']];
    }
    return $h;
}

/** Horaires enregistrés pour cette entreprise (ou null si elle a écrit une phrase). */
function hours_of(array $b): ?array
{
    $h = json_decode((string) ($b['hours_json'] ?? ''), true);
    return is_array($h) ? $h : null;
}

/**
 * Lit les horaires envoyés par le formulaire. Renvoie [horaires, erreur ou null].
 * Champs : open_<jour>, from1_<jour>, to1_<jour>, split_<jour>, from2_<jour>, to2_<jour>
 */
function hours_from_post(array $post): array
{
    $h = [];
    foreach (HOURS_DAYS as $d => $label) {
        $h[$d] = [];
        if (empty($post['open_' . $d])) {
            continue;
        }
        $slots = [[$post['from1_' . $d] ?? '', $post['to1_' . $d] ?? '']];
        if (!empty($post['split_' . $d])) {
            $slots[] = [$post['from2_' . $d] ?? '', $post['to2_' . $d] ?? ''];
        }
        $prevEnd = '';
        foreach ($slots as [$from, $to]) {
            $from = (string) $from; $to = (string) $to;
            if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $from) || !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $to)) {
                return [$h, 'Indiquez une heure d\'ouverture et de fermeture pour le ' . $label . '.'];
            }
            if ($to <= $from) {
                return [$h, 'Le ' . $label . ', l\'heure de fermeture doit être après l\'heure d\'ouverture.'];
            }
            if ($prevEnd !== '' && $from < $prevEnd) {
                return [$h, 'Le ' . $label . ', la reprise doit être après la pause.'];
            }
            $h[$d][] = [$from, $to];
            $prevEnd = $to;
        }
    }
    return [$h, null];
}

/** « 07:30 » → « 7h30 », « 17:00 » → « 17h ». */
function hours_time(string $t): string
{
    [$hh, $mm] = array_map('intval', explode(':', $t));
    return $hh . 'h' . ($mm ? sprintf('%02d', $mm) : '');
}

/** Phrase lisible pour l'assistant et le client, en regroupant les jours qui ont les mêmes horaires. */
function hours_text(array $h): string
{
    $days = array_keys(HOURS_DAYS);
    $groups = [];                       // [[premier jour, dernier jour, créneaux], …]
    foreach ($days as $d) {
        $slots = $h[$d] ?? [];
        $last = count($groups) - 1;
        if ($last >= 0 && $groups[$last][2] === $slots) {
            $groups[$last][1] = $d;
        } else {
            $groups[] = [$d, $d, $slots];
        }
    }
    $parts = [];
    foreach ($groups as [$first, $lastDay, $slots]) {
        $a = HOURS_DAYS[$first]; $z = HOURS_DAYS[$lastDay];
        if ($first === $lastDay) {
            $when = ucfirst($a);
        } elseif (array_search($lastDay, $days, true) - array_search($first, $days, true) === 1) {
            $when = ucfirst($a) . ' et ' . $z;
        } else {
            $when = 'Du ' . $a . ' au ' . $z;
        }
        $what = $slots
            ? implode(' et ', array_map(fn ($s) => hours_time($s[0]) . ' – ' . hours_time($s[1]), $slots))
            : 'fermé';
        $parts[] = $when . ' : ' . $what;
    }
    return implode('. ', $parts) . '.';
}
