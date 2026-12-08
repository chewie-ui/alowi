<?php
declare(strict_types=1);
require __DIR__ . '/../lib/bootstrap.php';
$user = require_login();
$b = business_for((int) $user['id']);
$sub = subscription_for((int) $user['id']);
$agents = agents_for((int) $b['id']);
$limit = agent_limit($sub);
$canAdd = count($agents) < $limit;
$errors = [];

if (is_post() && ($_POST['action'] ?? '') === 'create') {
    require_csrf();
    $type = (string) ($_POST['type'] ?? '');
    $name = mb_substr(post('name'), 0, 80);
    if (!$canAdd) {
        flash('error', 'Votre formule comprend ' . $limit . ' assistant' . ($limit > 1 ? 's' : '') . '. Passez à la formule supérieure pour en ajouter.');
        redirect('/compte/assistants.php');
    }
    if (!isset(AGENT_TYPES[$type]) || empty(AGENT_TYPES[$type]['ready'])) {
        $errors['type'] = 'Choisissez un type d\'assistant disponible.';
    } else {
        $id = create_agent((int) $b['id'], $type, $name);
        refresh_agent_status(agent_of((int) $b['id'], $id), $b, $sub);
        flash('success', 'Assistant créé. Donnez-lui maintenant ses informations.');
        redirect('/compte/assistant.php?id=' . $id);
    }
}

$statusBadges = [
    'active'     => ['Répond aux appels', 'badge-on'],
    'pending'    => ['Mise en service en cours', 'badge-wait'],
    'paused'     => ['En pause', 'badge-off'],
    'incomplete' => ['À compléter', 'badge-off'],
];
$nextPlan = null;
foreach (PLANS as $key => $p) {
    if ($p['agents'] > $limit) { $nextPlan = $p; break; }
}

app_header('Assistants', 'assistants', $user);
?>
<div class="page-head">
  <div><h1>Vos assistants</h1><p>Chaque assistant a son rôle et son propre numéro. Vos minutes sont partagées entre eux.</p></div>
  <span class="badge badge-off"><?= count($agents) ?> / <?= $limit ?> compris dans votre formule</span>
</div>

<?php if ($agents): ?>
<div class="agents">
  <?php foreach ($agents as $a): $t = agent_type($a); [$label, $cls] = $statusBadges[$a['status']] ?? $statusBadges['incomplete']; ?>
  <a class="agent-card" href="<?= e(path('/compte/assistant.php?id=' . (int) $a['id'])) ?>">
    <span class="agent-icon"><?= icon($t['icon'], 22) ?></span>
    <span class="agent-body">
      <strong><?= e(agent_label($a)) ?></strong>
      <?php if (agent_label($a) !== $t['name']): ?><span class="muted"><?= e($t['name']) ?></span><?php endif; ?>
      <span class="badge <?= $cls ?>"><?= e($label) ?></span>
      <span class="agent-number"><?= $a['ai_number'] ? e(format_phone($a['ai_number'])) : '<span class="muted agent-pending">Numéro à venir</span>' ?></span>
    </span>
    <span class="agent-go"><?= icon('arrow', 20) ?></span>
  </a>
  <?php endforeach; ?>
</div>
<?php else: ?>
  <div class="empty"><?= icon('bot', 28) ?><strong>Aucun assistant pour l'instant</strong>Choisissez ci-dessous le rôle de votre premier assistant.</div>
<?php endif; ?>

<section class="section-gap" aria-labelledby="ajouter">
  <h2 id="ajouter">Ajouter un assistant</h2>
  <?php if ($canAdd): ?>
  <form method="post" novalidate data-loading>
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="create">
    <fieldset class="type-picker">
      <legend class="sr-only">Type d'assistant</legend>
      <?php $first = true; foreach (AGENT_TYPES as $key => $t): ?>
      <label class="type-option<?= $t['ready'] ? '' : ' is-soon' ?>">
        <input type="radio" name="type" value="<?= e($key) ?>"<?= $t['ready'] ? '' : ' disabled' ?><?= $t['ready'] && $first ? ' checked' : '' ?>>
        <span class="type-card">
          <span class="type-top"><span class="agent-icon"><?= icon($t['icon'], 22) ?></span><?php if (!$t['ready']): ?><span class="badge badge-off">Bientôt</span><?php endif; ?></span>
          <strong><?= e($t['name']) ?></strong>
          <span class="muted"><?= e($t['short']) ?></span>
          <span class="type-how"><?= $t['number'] === 'renvoi' ? 'Vos clients appellent votre numéro habituel' : 'Vous donnez son numéro à vos clients' ?></span>
        </span>
      </label>
      <?php if ($t['ready']) { $first = false; } endforeach; ?>
    </fieldset>
    <?php if (isset($errors['type'])): ?><p class="field-error"><?= icon('alert', 16) ?><?= e($errors['type']) ?></p><?php endif; ?>
    <div class="add-row">
      <?= field('name', 'Nom de l\'assistant', post('name'), $errors, ['optional' => true, 'maxlength' => 80, 'placeholder' => 'Ex. : Support du jeu, Accueil chantier…', 'help' => 'Pour vous y retrouver. Vos clients ne le voient pas.']) ?>
      <button class="btn btn-primary" type="submit"><span class="spinner" aria-hidden="true"></span><?= icon('plus', 18) ?>Créer l'assistant</button>
    </div>
  </form>
  <?php else: ?>
  <div class="card">
    <p style="margin-top:0">Votre formule comprend <strong><?= $limit ?> assistant<?= $limit > 1 ? 's' : '' ?></strong> : <?= $limit > 1 ? 'ils sont tous utilisés' : 'il est déjà utilisé' ?>.</p>
    <?php if ($nextPlan): ?>
      <p class="muted">La formule <?= e($nextPlan['name']) ?> en comprend <?= (int) $nextPlan['agents'] ?>, avec <?= (int) $nextPlan['minutes'] ?> minutes par mois.</p>
      <a class="btn btn-ghost" href="<?= e(path('/compte/abonnement.php')) ?>">Voir les formules</a>
    <?php else: ?>
      <p class="muted" style="margin-bottom:0">Besoin de plus ? Écrivez-nous à <a href="mailto:<?= e(CONTACT_EMAIL) ?>"><?= e(CONTACT_EMAIL) ?></a>.</p>
    <?php endif; ?>
  </div>
  <?php endif; ?>
</section>
<?php app_footer();
