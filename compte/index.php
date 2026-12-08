<?php
declare(strict_types=1);
require __DIR__ . '/../lib/bootstrap.php';
$user = require_login();
$b = business_for((int) $user['id']);
$sub = subscription_for((int) $user['id']);
$live = subscription_is_live($sub);
$offerEnd = $live ? null : welcome_deadline($user);

if (($_GET['paiement'] ?? '') === 'ok') {
    flash('success', 'Merci ! Votre abonnement est enregistré. Il reste à compléter la fiche de votre entreprise.');
    redirect('/compte/');
}

$included = minutes_included($b, $sub);
$used = usage_for($b, $sub);
$bonus = bonus_active($b, $sub) ? (int) $b['bonus_minutes'] : 0;
$extra = (int) q('SELECT COALESCE(SUM(extra_minutes),0) FROM calls WHERE business_id = ? AND started_at >= ?',
    [$b['id'], usage_start($b, $sub)])->fetchColumn();
$pct = $included > 0 ? min(100, (int) round($used / $included * 100)) : 0;
$meterClass = $used >= $included && $included > 0 ? 'over' : ($pct >= 80 ? 'warn' : '');
$agents = agents_for((int) $b['id']);
$calls = q('SELECT c.*, IF(? > 1, a.name, NULL) AS agent_name FROM calls c LEFT JOIN agents a ON a.id = c.agent_id WHERE c.business_id = ? ORDER BY c.started_at DESC LIMIT 5', [count($agents), $b['id']])->fetchAll();
$callCount = (int) q('SELECT COUNT(*) FROM calls WHERE business_id = ?', [$b['id']])->fetchColumn();

$missing = business_missing($b);
$agentsReady = $agents && !array_filter($agents, fn ($a) => agent_missing($a, $b));
$anyActive = (bool) array_filter($agents, fn ($a) => $a['status'] === 'active');
$firstAgent = $agents[0] ?? null;
$steps = [
    ['Choisir votre formule', $offerEnd ? 'Votre 1er mois à -' . WELCOME_DISCOUNT . ' % si vous choisissez avant la fin du compte à rebours.' : 'Sans engagement, résiliable à tout moment.', $live, '/compte/abonnement.php', 'Choisir'],
    ['Compléter votre fiche', 'Vos services et votre zone : c\'est ce que votre assistant saura dire.', !$missing, '/compte/entreprise.php', 'Compléter'],
    ['Préparer vos assistants', 'Choisissez leur rôle : permanence quand vous ne décrochez pas, ou support client.', $agentsReady, '/compte/assistants.php', 'Voir mes assistants'],
    ['Mise en service', 'On prépare le numéro de chaque assistant, en général sous 48 heures. Vous recevez un email quand c\'est prêt.', $anyActive, null, null],
    ['Recevoir votre premier appel', 'Permanence : activez le renvoi d\'appel (1 minute). Support : donnez le numéro à vos clients.', $callCount > 0,
        $firstAgent && agent_type($firstAgent)['number'] === 'renvoi' ? '/compte/telephone.php' : '/compte/assistants.php', 'Voir comment faire'],
];
$allDone = $live && !$missing && $agentsReady && $anyActive && $callCount > 0;

$statuses = array_column($agents, 'status');
$agentBadge = in_array('active', $statuses, true) ? ['Vos assistants répondent', 'badge-on']
    : (in_array('pending', $statuses, true) ? ['Mise en service en cours', 'badge-wait']
    : (in_array('paused', $statuses, true) ? ['En pause', 'badge-off'] : ['Pas encore actif', 'badge-off']));

app_header('Tableau de bord', 'dashboard', $user);
?>
<div class="page-head">
  <div><h1>Bonjour <?= e(explode(' ', trim($user['name']))[0]) ?></h1><p><?= e($b['company'] ?: 'Votre entreprise') ?></p></div>
  <span class="badge <?= $agentBadge[1] ?>"><?= e($agentBadge[0]) ?></span>
</div>

<?php if ($b['limit_hit']): ?>
<div class="alert alert-error" role="alert"><?= icon('alert') ?><span><strong>Minutes épuisées : vos assistants sont en pause.</strong> <a href="<?= e(path('/compte/abonnement.php#recharger')) ?>" style="color:inherit">Rechargez des minutes</a> ou passez à une formule supérieure pour qu'ils reprennent tout de suite.</span></div>
<?php endif; ?>
<?php if ($sub && $sub['status'] === 'past_due'): ?>
<div class="alert alert-error" role="alert"><?= icon('alert') ?><span>Votre dernier paiement n'est pas passé. <a href="<?= BASE_PATH ?>/compte/abonnement.php" style="color:inherit">Mettez votre carte à jour</a> pour que votre assistant continue de répondre.</span></div>
<?php endif; ?>

<?php if ($offerEnd): ?>
<?= welcome_banner($offerEnd, 'Choisissez votre formule avant la fin du compte à rebours : votre premier mois est à moitié prix. Offre valable une seule fois.') ?>
<p class="section-gap" style="margin-top:0"><a class="btn btn-primary" href="<?= e(path('/compte/abonnement.php')) ?>">Voir les formules à -<?= WELCOME_DISCOUNT ?> % <?= icon('arrow', 18) ?></a></p>
<?php endif; ?>

<?php if (!$allDone): ?>
<section class="card" aria-labelledby="demarrage">
  <h2 id="demarrage">Mise en route</h2>
  <ol class="steps">
    <?php foreach ($steps as $i => [$title, $text, $done, $href, $cta]): ?>
    <li class="<?= $done ? 'done' : '' ?>">
      <span class="n"><?= $done ? icon('check', 16) : $i + 1 ?></span>
      <div>
        <strong><?= e($title) ?></strong>
        <p><?= e($text) ?></p>
        <?php if (!$done && $href): ?><a class="btn btn-sm btn-ghost" href="<?= e(path($href)) ?>"><?= e($cta) ?></a><?php endif; ?>
      </div>
    </li>
    <?php endforeach; ?>
  </ol>
</section>
<?php endif; ?>

<div class="grid grid-3 section-gap">
  <section class="card">
    <div class="card-title"><?= icon('clock', 18) ?>Minutes ce mois-ci</div>
    <?php if ($included > 0): ?>
      <p class="big"><?= $used ?> <small>/ <?= $included ?> min</small></p>
      <div class="meter <?= $meterClass ?>" role="progressbar" aria-valuemin="0" aria-valuemax="<?= $included ?>" aria-valuenow="<?= min($used, $included) ?>" aria-label="Minutes utilisées"><span style="width:<?= $pct ?>%"></span></div>
      <div class="meter-legend"><span><?= $pct ?> % utilisé</span><span><?= $live && !empty($sub['period_end']) ? 'Remise à zéro le ' . e(fr_date($sub['period_end'])) : '' ?></span></div>
      <?php if ($bonus > 0): ?>
        <p class="section-gap" style="margin-bottom:0"><span class="badge badge-on">Cadeau</span> <?= $bonus ?> minutes offertes<?= $live ? ' en plus de votre forfait' : ' pour tester votre assistant' ?>.</p>
      <?php endif; ?>
      <?php if ($live && ($credit = (int) $b['topup_minutes']) > 0): ?>
        <p class="section-gap" style="margin-bottom:0"><span class="badge badge-on">Rechargées</span> <strong><?= $credit ?> min</strong> <span class="muted">en réserve, utilisées quand le forfait est épuisé.</span></p>
      <?php elseif ($live && $used >= $included * ALERT_THRESHOLD): ?>
        <p class="section-gap" style="margin-bottom:0"><a class="btn btn-sm btn-primary" href="<?= e(path('/compte/abonnement.php#recharger')) ?>">Recharger des minutes</a></p>
      <?php endif; ?>
      <?php if ($extra > 0): ?>
        <p class="section-gap" style="margin-bottom:0"><strong><?= $extra ?> min en plus</strong> <span class="muted">≈ <?= number_format($extra * (float) str_replace(',', '.', EXTRA_MINUTE_PRICE), 2, ',', ' ') ?> € HTVA sur la prochaine facture</span></p>
      <?php endif; ?>
    <?php else: ?>
      <p class="muted">Vos minutes s'afficheront ici dès que votre abonnement sera actif.</p>
    <?php endif; ?>
  </section>
  <section class="card">
    <div class="card-title"><?= icon('list', 18) ?>Appels pris</div>
    <p class="big"><?= $callCount ?></p>
    <p class="muted">depuis le début. Les demandes à traiter vous sont aussi envoyées par email<?= !empty($b['sms_addon']) ? ' et SMS' : '' ?>.</p>
  </section>
  <section class="card">
    <div class="card-title"><?= icon('bot', 18) ?>Vos assistants</div>
    <ul class="mini-agents">
      <?php foreach ($agents as $a): ?>
      <li><a href="<?= e(path('/compte/assistant.php?id=' . (int) $a['id'])) ?>"><?= icon(agent_type($a)['icon'], 18) ?><span><strong><?= e(agent_label($a)) ?></strong><span class="muted"><?= $a['ai_number'] ? e(format_phone($a['ai_number'])) : 'Numéro à venir' ?></span></span></a></li>
      <?php endforeach; ?>
    </ul>
    <a class="btn btn-sm btn-ghost" href="<?= e(path('/compte/assistants.php')) ?>">Gérer mes assistants</a>
  </section>
</div>

<section class="section-gap" aria-labelledby="derniers">
  <div class="page-head" style="margin-bottom:16px"><h2 id="derniers" style="margin:0">Derniers appels</h2><?php if ($callCount > 5): ?><a href="<?= BASE_PATH ?>/compte/appels.php">Tout voir</a><?php endif; ?></div>
  <?php if ($calls): ?>
    <div class="calls"><?php foreach ($calls as $c) { echo render_call($c); } ?></div>
  <?php else: ?>
    <div class="empty"><?= icon('phone', 28) ?><strong>Aucun appel pour l'instant</strong>Dès que votre assistant aura répondu à un appel, il apparaîtra ici.</div>
  <?php endif; ?>
</section>
<?php app_footer();
