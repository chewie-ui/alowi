<?php
declare(strict_types=1);
require __DIR__ . '/../lib/bootstrap.php';
$user = require_admin();

// Renvoie tous les assistants en service chez ElevenLabs (nouveaux réglages : voix, modèle, réactivité…)
if (is_post() && ($_POST['action'] ?? '') === 'sync_all') {
    require_csrf();
    $ok = 0; $ko = [];
    foreach (q('SELECT a.*, b.id AS bid FROM agents a JOIN businesses b ON b.id = a.business_id WHERE a.vapi_assistant_id IS NOT NULL')->fetchAll() as $a) {
        try {
            update_agent($a, q('SELECT * FROM businesses WHERE id = ?', [$a['bid']])->fetch());
            $ok++;
        } catch (Throwable $e) {
            $ko[] = agent_label($a) . ' : ' . $e->getMessage();
        }
    }
    flash($ko ? 'error' : 'success', "$ok assistant(s) mis à jour chez ElevenLabs." . ($ko ? ' Erreurs : ' . implode(' | ', $ko) : ''));
    redirect('/admin/');
}

$search = trim((string) ($_GET['q'] ?? ''));
$filter = (string) ($_GET['f'] ?? '');
$where = ['u.is_admin = 0'];
$params = [];
if ($search !== '') {
    $where[] = '(u.name LIKE ? OR u.email LIKE ? OR b.company LIKE ? OR u.phone LIKE ? OR b.owner_mobile LIKE ?)';
    $like = '%' . $search . '%';
    $digits = preg_replace('/\D/', '', $search);
    array_push($params, $like, $like, $like, $digits !== '' ? '%' . substr($digits, -8) . '%' : $like, $digits !== '' ? '%' . substr($digits, -8) . '%' : $like);
}
$rows = q('SELECT b.*, u.name, u.email, u.phone, u.disabled, u.created_at AS signup,
                  s.plan, s.status AS sub_status, s.period_start,
                  (SELECT COUNT(*) FROM calls c WHERE c.business_id = b.id) AS nb_calls,
                  (SELECT COUNT(*) FROM agents a WHERE a.business_id = b.id) AS nb_agents,
                  (SELECT COUNT(*) FROM agents a WHERE a.business_id = b.id AND a.status = "pending") AS nb_pending,
                  (SELECT COUNT(*) FROM agents a WHERE a.business_id = b.id AND a.status = "active") AS nb_active,
                  (SELECT COUNT(*) FROM agents a WHERE a.business_id = b.id AND a.status = "paused") AS nb_paused
           FROM businesses b
           JOIN users u ON u.id = b.user_id
           LEFT JOIN subscriptions s ON s.user_id = b.user_id
           WHERE ' . implode(' AND ', $where) . '
           ORDER BY nb_pending DESC, u.created_at DESC', $params)->fetchAll();
$all = $rows;

$mrr = 0; $liveCount = 0; $toActivate = 0;
foreach ($all as $r) {
    if (subscription_is_live(['status' => $r['sub_status']])) {
        $liveCount++;
        if ($r['sub_status'] !== 'trialing') {
            $mrr += PLANS[$r['plan']]['price'] ?? 0;
        }
    }
    $toActivate += (int) $r['nb_pending'];
}
$subBadges = ['trialing' => ['Essai', 'badge-on'], 'active' => ['Payé', 'badge-on'], 'past_due' => ['Retard', 'badge-bad'], 'canceled' => ['Résilié', 'badge-off'], 'unpaid' => ['Impayé', 'badge-bad']];

$filters = ['' => 'Tous', 'pending' => 'À activer', 'live' => 'Abonnés', 'none' => 'Sans abonnement', 'disabled' => 'Suspendus'];
$rows = array_values(array_filter($all, function ($r) use ($filter) {
    $live = subscription_is_live(['status' => $r['sub_status']]);
    return match ($filter) {
        'pending' => $r['nb_pending'] > 0,
        'live' => $live,
        'none' => !$live,
        'disabled' => (bool) $r['disabled'],
        default => true,
    };
}));

app_header('Admin', 'admin', $user);
?>
<div class="page-head"><div><h1>Admin</h1><p>Tous tes clients, et ceux qui attendent leur mise en service.</p></div>
  <form method="post" data-loading><?= csrf_field() ?><input type="hidden" name="action" value="sync_all"><button class="btn btn-ghost btn-sm" type="submit"><span class="spinner" aria-hidden="true"></span>Mettre à jour tous les assistants</button></form>
</div>

<div class="grid grid-3">
  <section class="card"><div class="card-title"><?= icon('card', 18) ?>Revenu mensuel (hors essais)</div><p class="big"><?= $mrr ?> €</p><p class="muted" style="margin:0">+ minutes en plus, facturées par Stripe</p></section>
  <section class="card"><div class="card-title"><?= icon('building', 18) ?>Clients actifs</div><p class="big"><?= $liveCount ?></p><p class="muted" style="margin:0">essais compris</p></section>
  <section class="card"><div class="card-title"><?= icon('zap', 18) ?>À mettre en service</div><p class="big"><?= $toActivate ?></p><p class="muted" style="margin:0">assistants qui attendent leur numéro</p></section>
</div>

<div class="section-gap">
<form method="get" class="search" role="search">
  <?= field('q', 'Rechercher un client', $search, [], ['placeholder' => 'Nom, email, entreprise ou numéro']) ?>
  <?php if ($filter !== ''): ?><input type="hidden" name="f" value="<?= e($filter) ?>"><?php endif; ?>
  <button class="btn btn-ghost" type="submit">Rechercher</button>
</form>
<nav class="tabs" aria-label="Filtres" style="position:static">
  <?php foreach ($filters as $k => $l): ?><a href="?<?= e(http_build_query(array_filter(['q' => $search, 'f' => $k]))) ?>"<?= $k === $filter ? ' aria-current="page"' : '' ?>><?= e($l) ?></a><?php endforeach; ?>
</nav>
<?php if (!$rows): ?>
  <div class="empty"><?= icon('building', 28) ?><strong><?= $search !== '' || $filter !== '' ? 'Aucun client ne correspond' : 'Aucun client pour l\'instant' ?></strong><?= $search !== '' || $filter !== '' ? 'Change la recherche ou le filtre.' : 'Les comptes créés depuis le site apparaîtront ici.' ?></div>
<?php else: ?>
  <div class="table-wrap">
    <table>
      <thead><tr><th>Entreprise</th><th>Contact</th><th>Formule</th><th>Paiement</th><th>Assistants</th><th>Minutes</th><th>Appels</th></tr></thead>
      <tbody>
      <?php foreach ($rows as $r):
          $ab = $r['nb_pending'] ? ['À activer (' . $r['nb_pending'] . ')', 'badge-wait']
              : ($r['nb_active'] ? [$r['nb_active'] . ' / ' . $r['nb_agents'] . ' actif' . ($r['nb_active'] > 1 ? 's' : ''), 'badge-on']
              : ($r['nb_paused'] ? ['En pause', 'badge-off'] : ['Incomplet', 'badge-off']));
          $sb = $subBadges[$r['sub_status'] ?? ''] ?? ['Aucun', 'badge-off'];
          $rs = $r['sub_status'] ? ['status' => $r['sub_status'], 'plan' => $r['plan'], 'period_start' => $r['period_start']] : null;
          $inc = minutes_included($r, $rs);
          $used = $inc ? usage_for($r, $rs) : 0; ?>
        <tr>
          <td><a href="<?= BASE_PATH ?>/admin/client.php?id=<?= (int) $r['id'] ?>"><?= e($r['company'] ?: '(sans nom)') ?></a><br><span class="muted"><?= e($r['trade']) ?></span><?= $r['disabled'] ? ' <span class="badge badge-bad">Suspendu</span>' : '' ?></td>
          <td><?= e($r['name']) ?><br><span class="muted"><?= e(format_phone($r['phone'])) ?></span></td>
          <td><?= e(PLANS[$r['plan']]['name'] ?? '—') ?><?= bonus_active($r, $rs) ? '<br><span class="muted">+' . (int) $r['bonus_minutes'] . ' min offertes</span>' : '' ?></td>
          <td><span class="badge <?= $sb[1] ?>"><?= e($sb[0]) ?></span></td>
          <td><span class="badge <?= $ab[1] ?>"><?= e($ab[0]) ?></span></td>
          <td><?= $inc ? $used . ' / ' . $inc : '—' ?></td>
          <td><?= (int) $r['nb_calls'] ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
<?php endif; ?>
</div>
<?php app_footer();
