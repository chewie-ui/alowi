<?php
declare(strict_types=1);
require __DIR__ . '/../lib/bootstrap.php';
$user = require_login();
$b = business_for((int) $user['id']);
$sub = subscription_for((int) $user['id']);

$fields = ['company', 'trade', 'services', 'zone', 'hours', 'owner_mobile', 'owner_email'];
$v = [];
foreach ($fields as $f) {
    $v[$f] = (string) ($b[$f] ?? '');
}
$v['owner_mobile'] = format_phone($v['owner_mobile']);
$errors = [];
// Horaires : choisis jour par jour (par défaut) ou écrits en une phrase
$hours = hours_of($b);
$hoursMode = ($hours === null && trim($v['hours']) !== '') ? 'text' : 'pick';
$hours = $hours ?? hours_default();

if (is_post()) {
    require_csrf();
    foreach ($fields as $f) {
        $v[$f] = post($f);
    }
    $hoursMode = post('hours_mode') === 'text' ? 'text' : 'pick';
    $hoursJson = null;
    if ($hoursMode === 'pick') {
        [$hours, $hoursErr] = hours_from_post($_POST);
        if ($hoursErr) {
            $errors['hours_pick'] = $hoursErr;
        } else {
            $v['hours'] = hours_text($hours);
            $hoursJson = json_encode($hours);
        }
    }
    if ($v['company'] === '')  { $errors['company'] = 'Indiquez le nom de votre entreprise.'; }
    if ($v['trade'] === '')    { $errors['trade'] = 'Indiquez votre métier.'; }
    $mobile = '';
    if ($v['owner_mobile'] !== '') {
        $mobile = normalize_phone($v['owner_mobile']);
        if ($mobile === '') { $errors['owner_mobile'] = 'Numéro invalide, par exemple 0477 12 34 56.'; }
    }
    if ($v['owner_email'] !== '' && !filter_var($v['owner_email'], FILTER_VALIDATE_EMAIL)) {
        $errors['owner_email'] = 'Adresse email invalide.';
    }
    if ($v['owner_mobile'] === '' && $v['owner_email'] === '') {
        $errors['owner_mobile'] = 'Indiquez au moins un GSM ou un email pour recevoir les demandes.';
    }
    foreach (['services' => 3000, 'zone' => 2000, 'hours' => HOURS_MAX_TEXT] as $f => $max) {
        if (mb_strlen($v[$f]) > $max) { $errors[$f] = "Texte trop long ($max caractères maximum)."; }
    }

    if (!$errors) {
        q('UPDATE businesses SET company = ?, trade = ?, services = ?, zone = ?, hours = ?, hours_json = ?, owner_mobile = ?, owner_email = ? WHERE id = ?', [
            $v['company'], $v['trade'], $v['services'], $v['zone'], $v['hours'], $hoursJson, $mobile, mb_strtolower($v['owner_email']), $b['id'],
        ]);
        $b = business_for((int) $user['id']);
        refresh_all_agents($b);                 // les assistants prêts passent « à activer »
        $failed = update_all_agents($b);        // les assistants en service reçoivent la fiche à jour
        if ($failed) {
            error_log('Mise à jour assistants : ' . implode(' | ', $failed));
            send_mail(CONTACT_EMAIL, 'Assistants à mettre à jour : ' . $b['company'], implode("\n", $failed));
            flash('success', 'Enregistré. Vos assistants seront mis à jour dans les prochaines heures.');
        } else {
            flash('success', 'Enregistré. Vos assistants utilisent ces informations.');
        }
        redirect('/compte/entreprise.php');
    }
}

app_header('Mon entreprise', 'entreprise', $user);
?>
<div class="page-head">
  <div><h1>Mon entreprise</h1><p>Ces informations sont communes à tous vos assistants.</p></div>
</div>
<?php if ($errors): ?>
<div class="alert alert-error" role="alert"><?= icon('alert') ?><span>Certains champs sont à corriger.</span></div>
<?php endif; ?>
<form method="post" novalidate data-loading class="grid grid-2" style="align-items:start">
  <?= csrf_field() ?>
  <section class="card">
    <h2>Votre activité</h2>
    <?= field('company', 'Nom de l\'entreprise', $v['company'], $errors, ['required' => true, 'autocomplete' => 'organization', 'help' => 'L\'assistant décroche avec : « Bonjour, vous êtes bien chez… »']) ?>
    <?= field('trade', 'Métier', $v['trade'], $errors, ['required' => true, 'placeholder' => 'Rénovation, plomberie, garage…']) ?>
    <?= field('services', 'Vos services', $v['services'], $errors, ['type' => 'textarea', 'rows' => 6, 'placeholder' => "Rénovation de salle de bain\nCarrelage intérieur et extérieur\nPose de parquet", 'help' => 'Un service par ligne. L\'assistant s\'en sert pour répondre « oui, on fait ça ».']) ?>
    <?= field('zone', 'Zone d\'intervention', $v['zone'], $errors, ['type' => 'textarea', 'rows' => 4, 'optional' => true, 'placeholder' => "20 km autour de Wavre : 1300 Wavre, 1325 Chaumont-Gistoux, 1390 Grez-Doiceau…", 'help' => 'Mettez les codes postaux : l\'assistant les comprend mieux que les noms de communes.']) ?>
  </section>
  <div class="stack">
    <section class="card">
      <h2>Où recevoir les demandes</h2>
      <?= field('owner_mobile', 'GSM', $v['owner_mobile'], $errors, ['type' => 'tel', 'inputmode' => 'tel', 'autocomplete' => 'tel', 'placeholder' => '0477 12 34 56', 'help' => 'Pour l\'option SMS après chaque appel.']) ?>
      <?= field('owner_email', 'Email', $v['owner_email'], $errors, ['type' => 'email', 'autocomplete' => 'email', 'help' => 'Le résumé complet de chaque appel.']) ?>
    </section>
    <section class="card hours-card">
      <h2>Horaires</h2>
      <p class="muted" style="margin-top:0">L'assistant s'en sert pour dire quand vous rappelez.</p>
      <div class="seg" role="radiogroup" aria-label="Façon d'indiquer les horaires">
        <label><input type="radio" name="hours_mode" value="pick"<?= $hoursMode === 'pick' ? ' checked' : '' ?>><span>Jour par jour</span></label>
        <label><input type="radio" name="hours_mode" value="text"<?= $hoursMode === 'text' ? ' checked' : '' ?>><span>En une phrase</span></label>
      </div>

      <div data-hours="pick"<?= $hoursMode === 'pick' ? '' : ' hidden' ?>>
        <?php if (isset($errors['hours_pick'])): ?><p class="field-error" role="alert"><?= icon('alert', 16) ?><?= e($errors['hours_pick']) ?></p><?php endif; ?>
        <div class="days">
          <?php foreach (HOURS_DAYS as $d => $label): $slots = $hours[$d] ?? []; $open = (bool) $slots; $s1 = $slots[0] ?? ['08:00', '17:00']; $s2 = $slots[1] ?? ['13:00', '17:00']; $split = count($slots) > 1; ?>
          <div class="day<?= $open ? '' : ' is-closed' ?>" data-day="<?= $d ?>">
            <label class="day-open"><input type="checkbox" name="open_<?= $d ?>" value="1"<?= $open ? ' checked' : '' ?>><span><?= e(ucfirst($label)) ?></span></label>
            <div class="day-slots">
              <span class="day-closed muted">Fermé</span>
              <div class="slot">
                <input type="time" name="from1_<?= $d ?>" value="<?= e($s1[0]) ?>" step="900" aria-label="<?= e(ucfirst($label)) ?> : ouverture">
                <span aria-hidden="true">–</span>
                <input type="time" name="to1_<?= $d ?>" value="<?= e($s1[1]) ?>" step="900" aria-label="<?= e(ucfirst($label)) ?> : fermeture">
              </div>
              <div class="slot slot-2"<?= $split ? '' : ' hidden' ?>>
                <input type="time" name="from2_<?= $d ?>" value="<?= e($s2[0]) ?>" step="900" aria-label="<?= e(ucfirst($label)) ?> : reprise">
                <span aria-hidden="true">–</span>
                <input type="time" name="to2_<?= $d ?>" value="<?= e($s2[1]) ?>" step="900" aria-label="<?= e(ucfirst($label)) ?> : fermeture après la pause">
              </div>
              <label class="day-split"><input type="checkbox" name="split_<?= $d ?>" value="1"<?= $split ? ' checked' : '' ?>><span>Pause midi</span></label>
            </div>
          </div>
          <?php endforeach; ?>
        </div>
        <button type="button" class="btn btn-sm btn-ghost" id="copy-monday">Copier le lundi sur toute la semaine</button>
      </div>

      <div data-hours="text"<?= $hoursMode === 'text' ? '' : ' hidden' ?>>
        <?= field('hours', 'Vos horaires en une phrase', $v['hours'], $errors, ['type' => 'textarea', 'rows' => 3, 'maxlength' => HOURS_MAX_TEXT, 'placeholder' => 'Du lundi au vendredi de 7h30 à 17h, le samedi matin sur rendez-vous.']) ?>
      </div>
      <p class="help" style="margin:12px 0 0">Les consignes propres à chaque assistant se règlent dans <a href="<?= e(path('/compte/assistants.php')) ?>">Assistants</a>.</p>
    </section>
    <button class="btn btn-primary btn-full" type="submit"><span class="spinner" aria-hidden="true"></span>Enregistrer</button>
  </div>
</form>
<script>
(function () {
  // Choisir jour par jour / écrire une phrase
  document.querySelectorAll('input[name=hours_mode]').forEach(function (r) {
    r.addEventListener('change', function () {
      document.querySelectorAll('[data-hours]').forEach(function (el) { el.hidden = el.getAttribute('data-hours') !== r.value; });
    });
  });
  // Ouvert / fermé et pause midi
  document.querySelectorAll('.day').forEach(function (day) {
    var open = day.querySelector('.day-open input'), split = day.querySelector('.day-split input'), s2 = day.querySelector('.slot-2');
    open.addEventListener('change', function () { day.classList.toggle('is-closed', !open.checked); });
    split.addEventListener('change', function () { s2.hidden = !split.checked; });
  });
  // Copier le lundi sur les autres jours ouverts… et ouvrir mardi → vendredi
  var copy = document.getElementById('copy-monday');
  if (copy) copy.addEventListener('click', function () {
    var mon = document.querySelector('.day[data-day=mon]');
    var get = function (n) { return mon.querySelector('[name=' + n + '_mon]'); };
    ['tue', 'wed', 'thu', 'fri', 'sat', 'sun'].forEach(function (d) {
      var day = document.querySelector('.day[data-day=' + d + ']');
      var weekday = ['tue', 'wed', 'thu', 'fri'].indexOf(d) > -1;
      var open = day.querySelector('[name=open_' + d + ']');
      if (weekday) { open.checked = get('open').checked; day.classList.toggle('is-closed', !open.checked); }
      if (!open.checked) return;
      ['from1', 'to1', 'from2', 'to2'].forEach(function (f) { day.querySelector('[name=' + f + '_' + d + ']').value = get(f).value; });
      var sp = day.querySelector('[name=split_' + d + ']'); sp.checked = get('split').checked; day.querySelector('.slot-2').hidden = !sp.checked;
    });
    copy.textContent = 'Copié ✓';
    setTimeout(function () { copy.textContent = 'Copier le lundi sur toute la semaine'; }, 1500);
  });
})();
</script>
<?php app_footer();
