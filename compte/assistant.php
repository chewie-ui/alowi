<?php
declare(strict_types=1);
require __DIR__ . '/../lib/bootstrap.php';
$user = require_login();
$b = business_for((int) $user['id']);
$sub = subscription_for((int) $user['id']);
$a = agent_of((int) $b['id'], (int) ($_GET['id'] ?? 0));
if (!$a) {
    flash('error', 'Cet assistant n\'existe pas.');
    redirect('/compte/assistants.php');
}
$self = '/compte/assistant.php?id=' . (int) $a['id'];

$v = [
    'name'         => (string) $a['name'],
    'type'         => (string) $a['type'],
    'greeting'     => (string) $a['greeting'],
    'knowledge'    => (string) $a['knowledge'],
    'instructions' => (string) $a['instructions'],
    'voice_id'     => agent_voice($a),
];
$voices = available_voices();
$errors = [];

if (is_post()) {
    require_csrf();
    $action = (string) ($_POST['action'] ?? 'save');

    if ($action === 'delete') {
        if ($a['vapi_assistant_id']) {
            flash('error', 'Cet assistant est en service : écrivez-nous à ' . CONTACT_EMAIL . ' pour le retirer, on libère son numéro.');
            redirect($self);
        }
        q('DELETE FROM agents WHERE id = ?', [$a['id']]);
        flash('success', 'Assistant supprimé.');
        redirect('/compte/assistants.php');
    }

    foreach ($v as $k => $_) {
        $v[$k] = post($k);
    }
    if ($v['name'] === '') { $errors['name'] = 'Donnez un nom à cet assistant.'; }
    if (!isset($voices[$v['voice_id']])) { $v['voice_id'] = agent_voice($a); }
    if (!isset(AGENT_TYPES[$v['type']]) || (empty(AGENT_TYPES[$v['type']]['ready']) && $v['type'] !== $a['type'])) {
        $errors['type'] = 'Ce type d\'assistant n\'est pas encore disponible.';
    }
    foreach (['name' => 80, 'greeting' => 400, 'knowledge' => 30000, 'instructions' => 2000] as $f => $max) {
        if (mb_strlen($v[$f]) > $max) { $errors[$f] = "Texte trop long ($max caractères maximum)."; }
    }
    if ($v['type'] === 'support' && mb_strlen($v['knowledge']) < 40) {
        $errors['knowledge'] = 'Donnez à l\'assistant de quoi répondre : au moins quelques lignes.';
    }

    if (!$errors) {
        q('UPDATE agents SET name = ?, type = ?, greeting = ?, voice_id = ?, knowledge = ?, instructions = ? WHERE id = ?',
            [$v['name'], $v['type'], $v['greeting'], $v['voice_id'], $v['knowledge'], $v['instructions'], $a['id']]);
        $a = agent_of((int) $b['id'], (int) $a['id']);
        refresh_agent_status($a, $b, $sub);
        if ($a['status'] === 'active' || $a['status'] === 'paused') {
            try {
                update_agent($a, $b);
                flash('success', 'Enregistré. Votre assistant utilise déjà ces nouvelles informations.');
            } catch (Throwable $e) {
                error_log('Mise à jour assistant ' . $a['id'] . ' : ' . $e->getMessage());
                flash('success', 'Enregistré. Votre assistant sera mis à jour dans les prochaines heures.');
                send_mail(CONTACT_EMAIL, 'Assistant à mettre à jour : ' . $b['company'] . ' (' . agent_label($a) . ')', $e->getMessage());
            }
        } else {
            flash('success', 'Enregistré.');
        }
        redirect($self);
    }
}

$a = agent_of((int) $b['id'], (int) $a['id']);
$t = AGENT_TYPES[$v['type']] ?? agent_type($a);
$missing = agent_missing($a, $b);
$statusText = [
    'active'     => ['Répond aux appels', 'badge-on'],
    'pending'    => ['Mise en service en cours', 'badge-wait'],
    'paused'     => ['En pause', 'badge-off'],
    'incomplete' => ['À compléter', 'badge-off'],
][$a['status']];

app_header(agent_label($a), 'assistants', $user);
?>
<div class="page-head">
  <div>
    <p class="crumb"><a href="<?= e(path('/compte/assistants.php')) ?>">Assistants</a></p>
    <h1><?= e(agent_label($a)) ?></h1>
    <p><?= e(agent_type($a)['short']) ?></p>
  </div>
  <span class="badge <?= $statusText[1] ?>"><?= e($statusText[0]) ?></span>
</div>

<?php if ($errors): ?>
<div class="alert alert-error" role="alert"><?= icon('alert') ?><span>Certains champs sont à corriger.</span></div>
<?php elseif ($missing && !$a['vapi_assistant_id']): ?>
<div class="alert alert-info" role="status"><?= icon('alert') ?><span>Pour la mise en service, il manque : <?= e(implode(', ', $missing)) ?>.<?php if (!has_service($b, $sub)): ?> Et votre <a href="<?= e(path('/compte/abonnement.php')) ?>" style="color:inherit">formule</a> à choisir.<?php endif; ?></span></div>
<?php elseif (!has_service($b, $sub) && !$a['vapi_assistant_id']): ?>
<div class="alert alert-info" role="status"><?= icon('alert') ?><span>Tout est prêt. Il reste à <a href="<?= e(path('/compte/abonnement.php')) ?>" style="color:inherit">choisir votre formule</a> pour la mise en service.</span></div>
<?php endif; ?>

<div class="grid grid-2" style="align-items:start">
  <form method="post" novalidate data-loading class="stack">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="save">
    <section class="card">
      <h2>Rôle</h2>
      <?= field('name', 'Nom de l\'assistant', $v['name'], $errors, ['required' => true, 'maxlength' => 80, 'help' => 'Pour vous y retrouver. Vos clients ne le voient pas.']) ?>
      <div class="field">
        <label for="f-type">Type</label>
        <select id="f-type" name="type"<?= isset($errors['type']) ? ' aria-invalid="true" aria-describedby="f-type-err"' : '' ?>>
          <?php foreach (AGENT_TYPES as $key => $tt): if (!$tt['ready'] && $key !== $a['type']) { continue; } ?>
          <option value="<?= e($key) ?>"<?= $key === $v['type'] ? ' selected' : '' ?>><?= e($tt['name']) ?></option>
          <?php endforeach; ?>
        </select>
        <?php if (isset($errors['type'])): ?><p class="field-error" id="f-type-err"><?= icon('alert', 16) ?><?= e($errors['type']) ?></p><?php endif; ?>
      </div>
      <?= field('greeting', 'Phrase d\'accueil', $v['greeting'], $errors, ['type' => 'textarea', 'rows' => 3, 'optional' => true, 'maxlength' => 400, 'placeholder' => default_greeting(['type' => $v['type']] + $a, $b), 'help' => 'Ce que l\'assistant dit en décrochant. Laissez vide pour garder la phrase proposée.']) ?>
    </section>

    <?php if (count($voices) > 1): ?>
    <section class="card">
      <h2>Voix</h2>
      <p class="muted" style="margin-top:0">Écoutez chaque voix dire votre phrase d'accueil, puis choisissez celle qui répondra à vos clients.</p>
      <fieldset class="voices">
        <legend class="sr-only">Voix de l'assistant</legend>
        <?php foreach ($voices as $vid => $vo): ?>
        <label class="voice">
          <input type="radio" name="voice_id" value="<?= e($vid) ?>"<?= $vid === $v['voice_id'] ? ' checked' : '' ?>>
          <span class="voice-text"><strong><?= e($vo['name']) ?></strong><?php if ($vo['desc'] !== ''): ?><small><?= e($vo['desc']) ?></small><?php endif; ?></span>
          <button type="button" class="voice-play" data-voice="<?= e($vid) ?>" aria-label="Écouter la voix <?= e($vo['name']) ?>">
            <svg class="i-play" width="18" height="18" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M8 5.5v13a1 1 0 0 0 1.5.86l10.5-6.5a1 1 0 0 0 0-1.72L9.5 4.64A1 1 0 0 0 8 5.5z"/></svg>
            <svg class="i-stop" width="18" height="18" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><rect x="6" y="6" width="12" height="12" rx="2"/></svg>
            <span class="spinner" aria-hidden="true"></span>
          </button>
        </label>
        <?php endforeach; ?>
      </fieldset>
      <p class="help voice-msg" role="status" aria-live="polite">La voix choisie s'applique dès que vous enregistrez.</p>
    </section>
    <?php endif; ?>

    <section class="card" data-only="support"<?= $v['type'] === 'support' ? '' : ' hidden' ?>>
      <h2>Ce que l'assistant doit savoir</h2>
      <?= field('knowledge', 'Base de connaissances', $v['knowledge'], $errors, ['type' => 'textarea', 'rows' => 16, 'required' => true, 'maxlength' => 30000, 'placeholder' => "Changer son mot de passe : Paramètres > Sécurité > Changer le mot de passe.\nHoraires du support : du lundi au vendredi, 9h – 17h.\nRemboursement : sous 14 jours, depuis Mon compte > Commandes.", 'help' => 'Collez votre mode d\'emploi, vos questions fréquentes, vos démarches. L\'assistant répond uniquement avec ces informations : s\'il ne sait pas, il prend un message pour qu\'on rappelle.']) ?>
    </section>
    <section class="card" data-only="permanence"<?= $v['type'] === 'permanence' ? '' : ' hidden' ?>>
      <h2>Ce que l'assistant sait de vous</h2>
      <p class="muted" style="margin-top:0">Il utilise votre fiche entreprise : vos services, votre zone et vos horaires.</p>
      <a class="btn btn-sm btn-ghost" href="<?= e(path('/compte/entreprise.php')) ?>">Modifier ma fiche entreprise</a>
    </section>

    <section class="card">
      <h2>Consignes</h2>
      <?= field('instructions', 'Consignes particulières', $v['instructions'], $errors, ['type' => 'textarea', 'rows' => 4, 'optional' => true, 'maxlength' => 2000, 'placeholder' => $v['type'] === 'support' ? 'Ex. : toujours proposer le tutoriel vidéo sur notre site.' : 'Ex. : on ne fait pas de petits dépannages de moins de 2 heures.']) ?>
    </section>
    <button class="btn btn-primary btn-full" type="submit"><span class="spinner" aria-hidden="true"></span>Enregistrer</button>
  </form>

  <div class="stack">
    <section class="card">
      <div class="card-title"><?= icon('phone', 18) ?>Numéro de l'assistant</div>
      <?php if ($a['ai_number']): ?>
        <div class="number">
          <strong><?= e(format_phone($a['ai_number'])) ?></strong>
          <button type="button" class="btn btn-sm btn-ghost" data-copy="<?= e($a['ai_number']) ?>"><?= icon('copy', 18) ?><span class="copy-label">Copier</span></button>
        </div>
        <?php if ($t['number'] === 'renvoi'): ?>
          <p class="muted">Ne donnez pas ce numéro à vos clients : votre téléphone leur renvoie les appels que vous ne prenez pas.</p>
          <div class="code code-main" style="margin:12px 0"><span>Code à taper sur votre GSM (avec le +)</span><code>**61*<?= e($a['ai_number']) ?>*11*20#</code></div>
          <a class="btn btn-sm btn-primary" href="<?= e(path('/compte/telephone.php?id=' . (int) $a['id'])) ?>">Guide pas à pas + solutions si ça bloque</a>
        <?php else: ?>
          <p class="muted" style="margin-bottom:0">Donnez ce numéro à vos clients : sur votre site, vos factures, votre signature email. L'assistant répond à chaque appel.</p>
        <?php endif; ?>
      <?php else: ?>
        <p class="muted" style="margin:0">Il est attribué à la mise en service, en général sous 48 heures. Vous recevez un email quand c'est prêt.</p>
      <?php endif; ?>
    </section>

    <section class="card">
      <div class="card-title"><?= icon(agent_type($a)['icon'], 18) ?>Comment il répond</div>
      <?php if ($v['type'] === 'support'): ?>
        <ol class="steps">
          <li><span class="n">1</span><div><strong>Il écoute la question</strong><p>Et la fait préciser si besoin.</p></div></li>
          <li><span class="n">2</span><div><strong>Il guide pas à pas</strong><p>Une étape à la fois, avec les mots de vos menus.</p></div></li>
          <li><span class="n">3</span><div><strong>S'il ne sait pas, il ne l'invente pas</strong><p>Il prend un message et vous l'envoie par email (et SMS avec l'option) pour que vous rappeliez.</p></div></li>
        </ol>
      <?php else: ?>
        <ol class="steps">
          <li><span class="n">1</span><div><strong>Il décroche quand vous ne pouvez pas</strong><p>Grâce au renvoi d'appel sur votre téléphone.</p></div></li>
          <li><span class="n">2</span><div><strong>Il prend la demande</strong><p>Besoin, commune, nom, numéro, urgence, moment pour rappeler.</p></div></li>
          <li><span class="n">3</span><div><strong>Vous recevez le résumé</strong><p>Par email et dans votre espace (et par SMS avec l'option).</p></div></li>
        </ol>
      <?php endif; ?>
    </section>

    <?php if (!$a['vapi_assistant_id']): ?>
    <details class="card danger-zone">
      <summary>Supprimer cet assistant</summary>
      <p class="muted">Il n'est pas encore en service : rien ne sera coupé.</p>
      <form method="post" data-loading>
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="delete">
        <button class="btn btn-sm btn-danger" type="submit"><span class="spinner" aria-hidden="true"></span>Supprimer définitivement</button>
      </form>
    </details>
    <?php endif; ?>
  </div>
</div>
<audio id="voice-audio" preload="none"></audio>
<script>
// Écouter une voix : l'extrait est généré la 1re fois (1 à 3 secondes), puis il est instantané
(function () {
  var audio = document.getElementById('voice-audio'), current = null, msg = document.querySelector('.voice-msg');
  if (!audio) return;
  function reset() { if (current) { current.classList.remove('is-playing', 'is-loading'); current = null; } }
  document.querySelectorAll('.voice-play').forEach(function (btn) {
    btn.addEventListener('click', function (ev) {
      ev.preventDefault();
      if (current === btn) { audio.pause(); reset(); return; }
      reset(); current = btn; btn.classList.add('is-loading');
      btn.closest('.voice').querySelector('input').checked = true;
      audio.src = <?= json_encode(path('/compte/voix.php?id=' . (int) $a['id'] . '&v=')) ?> + encodeURIComponent(btn.dataset.voice);
      audio.play().catch(function () {});
    });
  });
  audio.addEventListener('playing', function () { if (current) { current.classList.remove('is-loading'); current.classList.add('is-playing'); } });
  audio.addEventListener('ended', reset);
  audio.addEventListener('error', function () { reset(); if (msg) msg.textContent = 'Écoute indisponible pour le moment. Vous pouvez quand même choisir cette voix.'; });
})();
// Le type choisi affiche les champs qui lui correspondent
document.getElementById('f-type').addEventListener('change', function () {
  var type = this.value;
  document.querySelectorAll('[data-only]').forEach(function (el) { el.hidden = el.getAttribute('data-only') !== type; });
});
</script>
<?php app_footer();
