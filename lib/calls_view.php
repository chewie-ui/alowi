<?php
declare(strict_types=1);

/** Affiche un appel (tableau de bord, liste des appels, admin). */
function render_call(array $c): string
{
    $d = json_decode((string) $c['data_json'], true) ?: [];
    $name = trim((string) ($d['nom'] ?? '')) ?: 'Appelant';
    $urgent = !empty($d['urgent']);
    $type = $d['type_appel'] ?? 'client';
    $min = max(1, (int) $c['billed_minutes']);

    $html = '<article class="call-item"><div class="call-top"><div><strong>' . e($name) . '</strong>';
    if ($urgent) {
        $html .= ' <span class="badge badge-bad">Urgent</span>';
    } elseif ($type === 'demarchage') {
        $html .= ' <span class="badge badge-off">Démarchage</span>';
    }
    if (array_key_exists('resolu', $d)) {              // appel pris par un assistant « support »
        $html .= !empty($d['resolu']) && empty($d['rappel'])
            ? ' <span class="badge badge-on">Résolu</span>'
            : ' <span class="badge badge-wait">À rappeler</span>';
    }
    if (!empty($c['agent_name'])) {
        $html .= ' <span class="call-agent">' . e((string) $c['agent_name']) . '</span>';
    }
    $html .= '</div><div class="call-meta"><span>' . icon('clock', 16) . e(fr_date($c['started_at'], true)) . '</span><span>' . $min . ' min</span></div></div>';

    $rows = [
        'Rappeler au' => ($d['telephone'] ?? '') ?: format_phone($c['caller']),
        'Besoin'      => $d['besoin'] ?? '',
        'Question'    => $d['question'] ?? '',
        'Commune'     => $d['commune'] ?? '',
        'Quand'       => $d['moment_rappel'] ?? '',
    ];
    $kv = '';
    foreach ($rows as $k => $v) {
        if (trim((string) $v) !== '') {
            $val = $k === 'Rappeler au'
                ? '<a href="tel:' . e(preg_replace('/[^\d+]/', '', (string) $v)) . '">' . e((string) $v) . '</a>'
                : e((string) $v);
            $kv .= '<dt>' . e($k) . '</dt><dd>' . $val . '</dd>';
        }
    }
    if ($kv !== '') {
        $html .= '<dl class="kv">' . $kv . '</dl>';
    }
    if (trim((string) $c['summary']) !== '') {
        $html .= '<p>' . e((string) $c['summary']) . '</p>';
    }
    return $html . '</article>';
}
