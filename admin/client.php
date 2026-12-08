<?php
declare(strict_types=1);
require __DIR__ . '/../lib/bootstrap.php';
$admin = require_admin();

/*
 * Fiche client de l'admin : tout ce qu'il faut pour aider un client, sans qu'il ait à faire quoi que ce soit.
 * Compte, abonnement et minutes offertes, fiche entreprise, assistants, appels, notes privées.
 */

$id = (int) ($_GET['id'] ?? 0);
$b = q('SELECT * FROM businesses WHERE id = ?', [$id])->fetch();
if (!$b) {
    flash('error', 'Client introuvable (il a peut-être été supprimé).');
    redirect('/admin/');
}
$client = q('SELECT * FROM users WHERE id = ?', [$b['user_id']])->fetch();
$sub = subscription_for((int) $b['user_id']);
$self = '/admin/client.php?id=' . $id;
$errors = [];
$old = [];               // valeurs saisies à réafficher quand un formulaire a une erreur
$mailTo = $b['owner_email'] ?: $client['email'];

/** Ce qu'il reste à faire au client, en clair (pour la relance). */
function todo_for(array $b, ?array $sub, array $agents): array
{
    $todo = [];
    if (!has_service($b, $sub)) {
        $todo[] = 'choisir votre formule : ' . url('compte/abonnement.php');
    }
    foreach (business_missing($b) as $m) {
        $todo[] = 'indiquer ' . $m . ' : ' . url('compte/entreprise.php');
    }
    foreach ($agents as $a) {
        foreach (agent_missing($a, $b) as $m) {
            if (!in_array($m, business_missing($b), true)) {
                $todo[] = 'assistant « ' . agent_label($a) . ' » : ' . $m . ' : ' . url('compte/assistant.php?id=' . $a['id']);
            }
        }
    }
    return array_values(array_unique($todo));
}

if (is_post()) {
    require_csrf();
    $action = (string) ($_POST['action'] ?? '');
    $old = $_POST;
    $a = null;
    if (isset($_POST['agent_id'])) {
        $a = agent_of($id, (int) $_POST['agent_id']);
        if (!$a) {
            flash('error', 'Assistant introuvable.');
            redirect($self . '#assistants');
        }
    }
    $aid = $a ? (int) $a['id'] : 0;

    try {
        switch ($action) {
            /* ----- Compte ----- */
            case 'impersonate':
                if ($client['is_admin']) {
                    flash('error', 'C\'est un compte admin : connecte-toi avec ses identifiants.');
                    redirect($self);
                }
                start_impersonation($admin, $client, $id);
                flash('success', 'Tu es dans le compte de ' . $client['name'] . '. Le bandeau en haut te ramène à l\'admin.');
                redirect('/compte/');

            case 'save_user':
                $name = post('name');
                $email = mb_strtolower(post('email'));
                $phone = normalize_phone(post('phone'));
                if ($name === '') { $errors['name'] = 'Nom obligatoire.'; }
                if (!filter_var($email, FILTER_VALIDATE_EMAIL)) { $errors['email'] = 'Email invalide.'; }
                elseif (q('SELECT id FROM users WHERE email = ? AND id <> ?', [$email, $client['id']])->fetch()) { $errors['email'] = 'Un autre compte utilise déjà cet email.'; }
                if (post('phone') !== '' && $phone === '') { $errors['phone'] = 'Numéro invalide.'; }
                if ($errors) { break; }
                $isAdmin = !empty($_POST['is_admin']) ? 1 : 0;
                q('UPDATE users SET name = ?, email = ?, phone = ?, is_admin = ? WHERE id = ?', [$name, $email, $phone, $isAdmin, $client['id']]);
                flash('success', 'Compte mis à jour.');
                redirect($self . '#compte');

            case 'set_password':
                $pw = (string) ($_POST['new_password'] ?? '');
                if (mb_strlen($pw) < 8) { $errors['new_password'] = '8 caractères minimum.'; break; }
                q('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($pw, PASSWORD_DEFAULT), $client['id']]);
                flash('success', 'Mot de passe changé. Donne-le au client de vive voix, pas par email.');
                redirect($self . '#compte');

            case 'send_reset':
                send_reset_link($client, true);
                flash('success', 'Lien envoyé à ' . $client['email'] . ' (valable 1 heure).');
                redirect($self . '#compte');

            case 'suspend':
                q('UPDATE users SET disabled = 1 WHERE id = ?', [$client['id']]);
                $n = pause_all_agents($b);
                flash('success', 'Compte suspendu : le client ne peut plus se connecter' . ($n ? " et $n assistant(s) sont en pause." : '.'));
                redirect($self);

            case 'unsuspend':
                q('UPDATE users SET disabled = 0 WHERE id = ?', [$client['id']]);
                if (has_service($b, $sub)) {
                    wake_agents($b);
                }
                flash('success', 'Compte réactivé.' . (has_service($b, $sub) ? ' Ses assistants reprennent.' : ''));
                redirect($self);

            case 'delete_user':
                if ((int) $client['id'] === (int) $admin['id']) {
                    flash('error', 'Tu ne peux pas supprimer ton propre compte.');
                    redirect($self);
                }
                if (post('confirm') !== 'SUPPRIMER') {
                    $errors['confirm'] = 'Tape SUPPRIMER en majuscules pour confirmer.';
                    break;
                }
                delete_client($client);
                flash('success', 'Compte de ' . $client['name'] . ' supprimé, avec ses assistants et ses appels. Pense à libérer ses numéros dans Twilio.');
                redirect('/admin/');

            /* ----- Abonnement et minutes ----- */
            case 'save_sub':
                $plan = (string) ($_POST['plan'] ?? '');
                $status = (string) ($_POST['status'] ?? '');
                $end = (string) ($_POST['period_end'] ?? '');
                if (!isset(PLANS[$plan])) { $errors['plan'] = 'Choisis une formule.'; }
                if (!in_array($status, ['active', 'trialing', 'past_due', 'canceled'], true)) { $errors['status'] = 'État invalide.'; }
                $endTs = $end !== '' ? strtotime($end . ' 00:00:00') : false;
                if (!$endTs) { $errors['period_end'] = 'Date invalide.'; }
                if ($errors) { break; }
                if (!$sub) {
                    q('INSERT INTO subscriptions (user_id, stripe_customer_id) VALUES (?, ?)', [$client['id'], 'manual_cus_' . $client['id']]);
                    $sub = subscription_for((int) $client['id']);
                }
                $start = $sub['period_start'] && strtotime($sub['period_start']) < $endTs ? $sub['period_start'] : date('Y-m-d 00:00:00');
                q('UPDATE subscriptions SET plan = ?, status = ?, period_start = ?, period_end = ?, stripe_subscription_id = COALESCE(stripe_subscription_id, ?) WHERE id = ?',
                    [$plan, $status, $start, date('Y-m-d 00:00:00', $endTs), 'manual_sub_' . $client['id'], $sub['id']]);
                $sub = subscription_for((int) $client['id']);
                if (subscription_is_live($sub)) {
                    q('UPDATE users SET had_trial = 1 WHERE id = ?', [$client['id']]);
                    q('UPDATE businesses SET limit_hit = 0 WHERE id = ?', [$b['id']]);
                    wake_agents($b);
                } elseif (!has_service($b, $sub)) {
                    pause_all_agents($b);
                }
                flash('success', 'Abonnement enregistré : ' . PLANS[$plan]['name'] . ', ' . $status . '.');
                redirect($self . '#abonnement');

            case 'give_bonus':
                $min = (int) ($_POST['bonus'] ?? 0);
                if ($min < 1 || $min > 100000) { $errors['bonus'] = 'Entre 1 et 100 000 minutes.'; break; }
                $current = bonus_active($b, $sub) ? (int) $b['bonus_minutes'] : 0;
                $since = $current > 0 && $b['bonus_since'] ? $b['bonus_since'] : date('Y-m-d H:i:s');
                q('UPDATE businesses SET bonus_minutes = ?, bonus_since = ? WHERE id = ?', [$current + $min, $since, $b['id']]);
                q('UPDATE businesses SET limit_hit = 0 WHERE id = ?', [$b['id']]);   // minutes en plus : on relance
                $b = q('SELECT * FROM businesses WHERE id = ?', [$id])->fetch();
                wake_agents($b);
                if (!empty($_POST['notify'])) {
                    send_mail($mailTo, 'Cadeau : ' . $min . ' minutes offertes',
                        "Bonjour {$client['name']},\n\nOn vous offre {$min} minutes" . (subscription_is_live($sub) ? ' en plus de votre forfait ce mois-ci.' : ' pour tester votre assistant.')
                        . "\nVotre espace : " . url('compte/') . "\n\nÀ très vite,\n" . BRAND);
                }
                flash('success', "$min minutes offertes (total en cours : " . ($current + $min) . ').' . (!empty($_POST['notify']) ? ' Le client a reçu un email.' : ''));
                redirect($self . '#abonnement');

            case 'add_topup':
                $min = (int) ($_POST['topup'] ?? 0);
                $eur = (float) str_replace(',', '.', (string) ($_POST['topup_eur'] ?? '0'));
                if ($min < 1 || $min > 100000) { $errors['topup'] = 'Entre 1 et 100 000 minutes.'; break; }
                add_topup($b, $min, 'admin', 'admin-' . bin2hex(random_bytes(6)), (int) round($eur * 100), !empty($_POST['notify']));
                flash('success', "$min minutes rechargées. Solde : " . topup_left((int) $b['id']) . ' min.');
                redirect($self . '#abonnement');

            case 'clear_bonus':
                q('UPDATE businesses SET bonus_minutes = 0, bonus_since = NULL WHERE id = ?', [$b['id']]);
                $b = q('SELECT * FROM businesses WHERE id = ?', [$id])->fetch();
                if (!has_service($b, $sub)) {
                    pause_all_agents($b);
                }
                flash('success', 'Minutes offertes retirées.');
                redirect($self . '#abonnement');

            /* ----- Entreprise ----- */
            case 'save_business':
                $f = [];
                foreach (['company', 'trade', 'services', 'zone', 'hours', 'owner_mobile', 'owner_email'] as $k) {
                    $f[$k] = post($k);
                }
                if ($f['company'] === '') { $errors['company'] = 'Nom obligatoire.'; }
                $mobile = $f['owner_mobile'] !== '' ? normalize_phone($f['owner_mobile']) : '';
                if ($f['owner_mobile'] !== '' && $mobile === '') { $errors['owner_mobile'] = 'Numéro invalide.'; }
                if ($f['owner_email'] !== '' && !filter_var($f['owner_email'], FILTER_VALIDATE_EMAIL)) { $errors['owner_email'] = 'Email invalide.'; }
                if ($errors) { break; }
                q('UPDATE businesses SET company = ?, trade = ?, services = ?, zone = ?, hours = ?, owner_mobile = ?, owner_email = ? WHERE id = ?',
                    [$f['company'], $f['trade'], $f['services'], $f['zone'], $f['hours'], $mobile, mb_strtolower($f['owner_email']), $b['id']]);
                if ($f['hours'] !== (string) $b['hours']) {            // horaires réécrits à la main : on quitte le choix jour par jour
                    q('UPDATE businesses SET hours_json = NULL WHERE id = ?', [$b['id']]);
                }
                $b = q('SELECT * FROM businesses WHERE id = ?', [$id])->fetch();
                refresh_all_agents($b);
                $failed = update_all_agents($b);
                flash($failed ? 'error' : 'success', $failed ? 'Fiche enregistrée, mais mise à jour ElevenLabs ratée : ' . implode(' | ', $failed) : 'Fiche enregistrée, assistants à jour.');
                redirect($self . '#entreprise');

            case 'save_notes':
                q('UPDATE businesses SET admin_notes = ? WHERE id = ?', [mb_substr((string) ($_POST['admin_notes'] ?? ''), 0, 10000), $b['id']]);
                flash('success', 'Notes enregistrées.');
                redirect($self . '#notes');

            case 'remind':
                $msg = trim((string) ($_POST['message'] ?? ''));
                if (mb_strlen($msg) < 10) { $errors['message'] = 'Écris un message.'; break; }
                send_mail($mailTo, 'Votre assistant ' . BRAND . ' : il reste une étape', $msg . "\n\n" . BRAND);
                if (!empty($_POST['sms']) && $b['owner_mobile']) {
                    $fromNum = q('SELECT ai_number FROM agents WHERE business_id = ? AND ai_number IS NOT NULL LIMIT 1', [$b['id']])->fetchColumn() ?: null;
                    send_sms($b['owner_mobile'], BRAND . ' : il reste une étape pour activer votre assistant. Détails par email.', $fromNum);
                }
                flash('success', 'Relance envoyée à ' . $mailTo . (!empty($_POST['sms']) && $b['owner_mobile'] ? ' (+ SMS)' : '') . '.');
                redirect($self);

            /* ----- Assistants ----- */
            case 'add_agent':
                $type = (string) ($_POST['type'] ?? '');
                if (!isset(AGENT_TYPES[$type]) || !AGENT_TYPES[$type]['ready']) { flash('error', 'Type indisponible.'); redirect($self . '#assistants'); }
                $newId = create_agent($id, $type, mb_substr(post('agent_name'), 0, 80));
                refresh_agent_status(agent_of($id, $newId), $b, $sub);
                flash('success', 'Assistant ajouté (hors limite de la formule si besoin : tu es admin).');
                redirect($self . '#agent-' . $newId);

            case 'save_agent':
                $v = [];
                foreach (['name', 'type', 'greeting', 'knowledge', 'instructions'] as $k) {
                    $v[$k] = trim((string) ($_POST[$k . '_' . $aid] ?? ''));
                }
                if ($v['name'] === '') { $errors['name_' . $aid] = 'Nom obligatoire.'; }
                if (!isset(AGENT_TYPES[$v['type']])) { $errors['type_' . $aid] = 'Type invalide.'; }
                if (mb_strlen($v['knowledge']) > 30000) { $errors['knowledge_' . $aid] = '30 000 caractères maximum.'; }
                if ($errors) { break; }
                q('UPDATE agents SET name = ?, type = ?, greeting = ?, knowledge = ?, instructions = ? WHERE id = ?',
                    [$v['name'], $v['type'], $v['greeting'], $v['knowledge'], $v['instructions'], $aid]);
                $a = agent_of($id, $aid);
                refresh_agent_status($a, $b, $sub);
                update_agent($a, $b);
                flash('success', 'Assistant « ' . agent_label($a) . ' » enregistré' . ($a['vapi_assistant_id'] ? ' et mis à jour chez ElevenLabs.' : '.'));
                redirect($self . '#agent-' . $aid);

            case 'delete_agent':
                delete_agent($a);
                flash('success', 'Assistant supprimé.' . ($a['twilio_sid'] ? ' Son numéro a été rendu à Twilio (plus facturé).' : ($a['ai_number'] ? ' Son numéro ' . format_phone($a['ai_number']) . ' est libre : réutilise-le ou libère-le dans Twilio.' : '')));
                redirect($self . '#assistants');

            case 'activate':
                if (post('ai_number_' . $aid) === '') { $errors['ai_number_' . $aid] = 'Indique le numéro Twilio acheté pour cet assistant.'; break; }
                $e164 = normalize_phone(post('ai_number_' . $aid));
                if ($err = agent_number_error($a, $b, $client, $e164)) { $errors['ai_number_' . $aid] = $err; break; }
                if ($missing = agent_missing($a, $b)) {
                    flash('error', 'Pas prêt : il manque ' . implode(', ', $missing) . '. Complète-le ci-dessous ou relance le client.');
                    redirect($self . '#agent-' . $aid);
                }
                activate_agent($a, $b, $e164);
                $how = agent_type($a)['number'] === 'renvoi'
                    ? "Il reste une étape de 1 minute : activer le renvoi d'appel sur votre téléphone.\nLes codes à taper sont ici : " . url('compte/telephone.php?id=' . $aid)
                    : 'Son numéro : ' . format_phone($e164) . ".\nDonnez-le à vos clients (site, factures, signature email) : il répond à chaque appel.";
                if (!empty($_POST['notify'])) {
                    send_mail($mailTo, 'Votre assistant « ' . agent_label($a) . ' » est prêt',
                        "Bonjour {$client['name']},\n\nVotre assistant « " . agent_label($a) . " » est en service.\n$how\n\nÀ très vite,\n" . BRAND);
                }
                flash('success', 'Assistant activé et numéro branché.' . (!empty($_POST['notify']) ? ' Le client a reçu un email.' : ''));
                redirect($self . '#agent-' . $aid);

            case 'auto_number':
                if ($missing = agent_missing($a, $b)) {
                    flash('error', 'Pas prêt : il manque ' . implode(', ', $missing) . '.');
                    redirect($self . '#agent-' . $aid);
                }
                auto_activate($a, $b);
                $a = agent_of($id, $aid);
                flash('success', 'Numéro acheté (' . format_phone((string) $a['ai_number']) . ') et assistant activé. Le client a reçu un email.');
                redirect($self . '#agent-' . $aid);

            case 'set_overage':
                $on = !empty($_POST['allow']) ? 1 : 0;
                q('UPDATE businesses SET allow_overage = ? WHERE id = ?', [$on, $b['id']]);
                $relaunched = $on ? lift_limit($b) : false;
                flash('success', $on ? 'Dépassement accepté pour ce client.' . ($relaunched ? ' Ses assistants reprennent.' : '') : 'Blocage à 100 % du forfait réactivé.');
                redirect($self . '#abonnement');

            case 'set_sms':
                $on = !empty($_POST['sms_on']) ? 1 : 0;
                q('UPDATE businesses SET sms_addon = ? WHERE id = ?', [$on, $b['id']]);
                flash('success', $on ? 'Option SMS activée pour ce client (+' . SMS_ADDON_PRICE . ' €/mois).' : 'Option SMS retirée : email seulement.');
                redirect($self . '#abonnement');

            case 'change_number':
                $e164 = normalize_phone(post('new_number_' . $aid));
                if ($err = agent_number_error($a, $b, $client, $e164)) { $errors['new_number_' . $aid] = $err; break; }
                if ($e164 === $a['ai_number']) { flash('success', 'C\'est déjà ce numéro.'); redirect($self . '#agent-' . $aid); }
                change_agent_number($a, $b, $e164);
                send_mail($mailTo, 'Votre assistant a un nouveau numéro',
                    "Bonjour {$client['name']},\n\nLe numéro de votre assistant « " . agent_label($a) . ' » a changé : ' . format_phone($e164) . ".\n"
                    . (agent_type($a)['number'] === 'renvoi'
                        ? "Refaites le renvoi d'appel avec les nouveaux codes : " . url('compte/telephone.php?id=' . $aid)
                        : 'Pensez à mettre à jour ce numéro là où vous l\'aviez donné à vos clients.')
                    . "\n\n" . BRAND);
                flash('success', 'Numéro changé. Le client a reçu un email.');
                redirect($self . '#agent-' . $aid);

            case 'update':
                update_agent($a, $b);
                flash('success', 'Assistant renvoyé à ElevenLabs avec les fiches actuelles.');
                redirect($self . '#agent-' . $aid);

            case 'pause':
                pause_agent($a);
                flash('success', 'Assistant en pause : son numéro ne répond plus.');
                redirect($self . '#agent-' . $aid);

            case 'resume':
                resume_agent($a);
                flash('success', 'Assistant réactivé.');
                redirect($self . '#agent-' . $aid);

            case 'simulate':
                if (DEMO_MODE && $a['status'] === 'active') {
                    record_call_report($a, $b, demo_call_report($a));
                    flash('success', 'Appel simulé.');
                }
                redirect($self . '#appels');
        }
    } catch (Throwable $e) {
        error_log('Admin ' . $action . ' : ' . $e->getMessage());
        flash('error', $e->getMessage());
        redirect($self . ($aid ? '#agent-' . $aid : ''));
    }
}

// Ce qu'il faut dans config.local.php pour mettre un assistant en service pour de vrai
$keysMissing = [];
if (!DEMO_MODE) {
    if (EL_API_KEY === '')  { $keysMissing[] = 'EL_API_KEY'; }
    if (EL_WEBHOOK_SECRET === '') { $keysMissing[] = 'EL_WEBHOOK_SECRET'; }
    if (TWILIO_ACCOUNT_SID === '' || TWILIO_AUTH_TOKEN === '') { $keysMissing[] = 'TWILIO_ACCOUNT_SID et TWILIO_AUTH_TOKEN'; }
}

$agents = agents_for($id);
$calls = q('SELECT c.*, a.name AS agent_name FROM calls c LEFT JOIN agents a ON a.id = c.agent_id WHERE c.business_id = ? ORDER BY c.started_at DESC LIMIT 20', [$id])->fetchAll();
$callCount = (int) q('SELECT COUNT(*) FROM calls WHERE business_id = ?', [$id])->fetchColumn();
$inc = minutes_included($b, $sub);
$used = usage_for($b, $sub);
$bonusNow = bonus_active($b, $sub) ? (int) $b['bonus_minutes'] : 0;
$todo = todo_for($b, $sub, $agents);
$live = subscription_is_live($sub);
$stripeManaged = $sub && $sub['stripe_subscription_id'] && !preg_match('/^(demo|manual)_/', (string) $sub['stripe_subscription_id']);
$val = fn (string $k, $default) => array_key_exists($k, $old) ? (string) $old[$k] : (string) $default;
$remindText = "Bonjour {$client['name']},\n\nVotre assistant " . BRAND . " est presque prêt. Pour qu'on puisse le mettre en service, il reste à :\n- "
    . ($todo ? implode("\n- ", $todo) : '(rien : tout est prêt)') . "\n\nSi vous préférez, répondez à cet email ou appelez-nous : on le fait avec vous.\n";
$agentStatus = [
    'active' => ['Répond aux appels', 'badge-on'], 'pending' => ['À activer', 'badge-wait'],
    'paused' => ['En pause', 'badge-off'], 'incomplete' => ['Incomplet', 'badge-off'],
];
$subLabels = ['active' => 'Actif / payé', 'trialing' => 'Essai', 'past_due' => 'Paiement en retard', 'canceled' => 'Résilié'];

app_header($b['company'] ?: 'Client', 'admin', $admin);
?>
<div class="page-head">
  <div>
    <p class="crumb"><a href="<?= e(path('/admin/')) ?>">Admin</a></p>
    <h1><?= e($b['company'] ?: '(sans nom)') ?></h1>
    <p><?= e($client['name']) ?> · <a href="mailto:<?= e($client['email']) ?>"><?= e($client['email']) ?></a><?= $client['phone'] ? ' · <a href="tel:' . e($client['phone']) . '">' . e(format_phone($client['phone'])) . '</a>' : '' ?> · inscrit le <?= e(fr_date($client['created_at'])) ?></p>
  </div>
  <div class="actions">
    <?php if ($client['disabled']): ?><span class="badge badge-bad">Compte suspendu</span><?php endif; ?>
    <?php if (!$client['is_admin']): ?>
    <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="impersonate"><button class="btn btn-sm btn-primary" type="submit"><?= icon('shield', 18) ?>Ouvrir son espace</button></form>
    <?php endif; ?>
    <a class="btn btn-sm btn-ghost" href="#relance">Relancer</a>
  </div>
</div>

<nav class="tabs" aria-label="Sections">
  <a href="#compte">Compte</a><a href="#abonnement">Abonnement et minutes</a><a href="#entreprise">Entreprise</a><a href="#assistants">Assistants (<?= count($agents) ?>)</a><a href="#appels">Appels (<?= $callCount ?>)</a><a href="#notes">Notes</a>
</nav>

<?php if ($errors): ?>
<div class="alert alert-error" role="alert"><?= icon('alert') ?><span>Ce n'est pas enregistré : <?= e(implode(' · ', array_unique($errors))) ?></span></div>
<?php endif; ?>

<?php if ($todo): ?>
<div class="alert alert-warning" role="status"><?= icon('alert') ?><span>Il reste à faire : <?= e(implode(' · ', array_map(fn ($t) => preg_replace('/ : https?:\S+$/', '', $t), $todo))) ?>. Tu peux le faire pour lui ci-dessous, ou <a href="#relance" style="color:inherit">le relancer</a>.</span></div>
<?php endif; ?>

<!-- ===== Compte ===== -->
<section id="compte" class="admin-section">
  <h2>Compte</h2>
  <div class="grid grid-2" style="align-items:start">
    <form method="post" novalidate data-loading class="card">
      <?= csrf_field() ?><input type="hidden" name="action" value="save_user">
      <?= field('name', 'Nom', $val('name', $client['name']), $errors, ['required' => true]) ?>
      <?= field('email', 'Email de connexion', $val('email', $client['email']), $errors, ['type' => 'email', 'required' => true]) ?>
      <?= field('phone', 'GSM', $val('phone', format_phone($client['phone'])), $errors, ['type' => 'tel', 'optional' => true]) ?>
      <?php if ($client['google_sub']): ?><p class="muted" style="margin-top:0">Se connecte aussi avec Google.</p><?php endif; ?>
      <label class="check"><input type="checkbox" name="is_admin" value="1"<?= $client['is_admin'] ? ' checked' : '' ?>> <span>Administrateur (accès à cette page admin)</span></label>
      <button class="btn btn-primary" type="submit"><span class="spinner" aria-hidden="true"></span>Enregistrer le compte</button>
    </form>
    <div class="stack">
      <section class="card">
        <h3>Mot de passe</h3>
        <form method="post" data-loading class="actions" style="margin-bottom:16px"><?= csrf_field() ?><input type="hidden" name="action" value="send_reset"><button class="btn btn-sm btn-ghost" type="submit"><span class="spinner" aria-hidden="true"></span>Envoyer un lien de réinitialisation</button></form>
        <form method="post" novalidate data-loading>
          <?= csrf_field() ?><input type="hidden" name="action" value="set_password">
          <?= field('new_password', 'Ou définir un nouveau mot de passe', '', $errors, ['type' => 'password', 'autocomplete' => 'new-password', 'minlength' => 8, 'help' => 'Pratique pendant un appel avec lui. 8 caractères minimum.']) ?>
          <button class="btn btn-sm btn-ghost" type="submit"><span class="spinner" aria-hidden="true"></span>Changer le mot de passe</button>
        </form>
      </section>
      <section class="card">
        <h3>Accès</h3>
        <?php if ($client['disabled']): ?>
          <p class="muted">Suspendu : il ne peut plus se connecter et ses assistants sont en pause.</p>
          <form method="post" data-loading><?= csrf_field() ?><input type="hidden" name="action" value="unsuspend"><button class="btn btn-sm btn-primary" type="submit"><span class="spinner" aria-hidden="true"></span>Réactiver le compte</button></form>
        <?php else: ?>
          <p class="muted">Suspendre bloque la connexion et met ses assistants en pause. Rien n'est supprimé.</p>
          <form method="post" data-loading><?= csrf_field() ?><input type="hidden" name="action" value="suspend"><button class="btn btn-sm btn-danger" type="submit"><span class="spinner" aria-hidden="true"></span>Suspendre le compte</button></form>
        <?php endif; ?>
      </section>
      <?php if ((int) $client['id'] !== (int) $admin['id']): ?>
      <details class="card danger-zone"<?= isset($errors['confirm']) ? ' open' : '' ?>>
        <summary>Supprimer ce client</summary>
        <p class="muted">Supprime le compte, la fiche, les assistants (retirés d'ElevenLabs) et l'historique des appels<?= $stripeManaged ? ', et résilie son abonnement Stripe' : '' ?>. Irréversible.</p>
        <form method="post" novalidate data-loading>
          <?= csrf_field() ?><input type="hidden" name="action" value="delete_user">
          <?= field('confirm', 'Tape SUPPRIMER pour confirmer', '', $errors, ['autocomplete' => 'off']) ?>
          <button class="btn btn-sm btn-danger" type="submit"><span class="spinner" aria-hidden="true"></span>Supprimer définitivement</button>
        </form>
      </details>
      <?php endif; ?>
    </div>
  </div>
</section>

<!-- ===== Abonnement et minutes ===== -->
<section id="abonnement" class="admin-section">
  <h2>Abonnement et minutes</h2>
  <div class="grid grid-2" style="align-items:start">
    <form method="post" novalidate data-loading class="card">
      <?= csrf_field() ?><input type="hidden" name="action" value="save_sub">
      <p class="muted" style="margin-top:0">
        <?= $sub ? 'Actuellement : <strong>' . e(PLANS[$sub['plan']]['name'] ?? '—') . '</strong>, ' . e($subLabels[$sub['status']] ?? $sub['status']) . ($sub['period_end'] ? ' jusqu\'au ' . e(fr_date($sub['period_end'])) : '') . '.' : 'Pas encore d\'abonnement.' ?>
        <?= $stripeManaged ? '<br>Abonnement géré par Stripe : une modif ici peut être écrasée au prochain événement Stripe. Pour la facturation, passe par le tableau de bord Stripe.' : '' ?>
      </p>
      <div class="field"><label for="f-plan">Formule</label>
        <select id="f-plan" name="plan"><?php foreach (PLANS as $k => $p): ?><option value="<?= e($k) ?>"<?= $val('plan', $sub['plan'] ?? 'pro') === $k ? ' selected' : '' ?>><?= e($p['name']) ?> · <?= (int) $p['price'] ?> € · <?= (int) $p['minutes'] ?> min · <?= (int) $p['agents'] ?> assistant(s)</option><?php endforeach; ?></select></div>
      <div class="field"><label for="f-status">État</label>
        <select id="f-status" name="status"><?php foreach ($subLabels as $k => $l): ?><option value="<?= e($k) ?>"<?= $val('status', $sub['status'] ?? 'active') === $k ? ' selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></div>
      <?= field('period_end', 'Valable jusqu\'au', $val('period_end', !empty($sub['period_end']) ? date('Y-m-d', strtotime($sub['period_end'])) : date('Y-m-d', strtotime('+1 month'))), $errors, ['type' => 'date', 'help' => 'Pour offrir un mois : formule, « Actif », et la date dans un mois.']) ?>
      <button class="btn btn-primary" type="submit"><span class="spinner" aria-hidden="true"></span>Enregistrer l'abonnement</button>
    </form>
    <div class="stack">
      <section class="card">
        <div class="card-title"><?= icon('clock', 18) ?>Minutes de la période</div>
        <p class="big"><?= $used ?> <small>/ <?= $inc ?> min</small></p>
        <p class="muted" style="margin:0">Depuis le <?= e(fr_date(usage_start($b, $sub))) ?><?= $bonusNow ? ', dont ' . $bonusNow . ' minutes offertes' : '' ?>.</p>
        <p style="margin:8px 0 0"><strong><?= (int) $b['topup_minutes'] ?> min rechargées</strong> <span class="muted">en réserve</span></p>
        <?php if ($b['limit_hit']): ?><p style="margin:12px 0 0"><span class="badge badge-bad">Forfait atteint : assistants en pause</span></p><?php endif; ?>
        <form method="post" data-loading class="section-gap" style="margin-top:16px">
          <?= csrf_field() ?><input type="hidden" name="action" value="set_overage">
          <label class="check"><input type="checkbox" name="allow" value="1"<?= $b['allow_overage'] ? ' checked' : '' ?>> <span>Dépassement accepté (<?= EXTRA_MINUTE_PRICE ?> €/min) au lieu du blocage à 100 %</span></label>
          <button class="btn btn-sm btn-ghost" type="submit"><span class="spinner" aria-hidden="true"></span>Enregistrer</button>
        </form>
        <form method="post" data-loading style="margin-top:12px">
          <?= csrf_field() ?><input type="hidden" name="action" value="set_sms">
          <label class="check"><input type="checkbox" name="sms_on" value="1"<?= $b['sms_addon'] ? ' checked' : '' ?>> <span>Option SMS après chaque appel (+<?= SMS_ADDON_PRICE ?> €/mois)<?= $b['owner_mobile'] ? '' : ' : aucun GSM renseigné' ?></span></label>
          <button class="btn btn-sm btn-ghost" type="submit"><span class="spinner" aria-hidden="true"></span>Enregistrer</button>
        </form>
      </section>
      <form method="post" novalidate data-loading class="card">
        <?= csrf_field() ?><input type="hidden" name="action" value="give_bonus">
        <h3>Offrir des minutes</h3>
        <p class="muted">Sans abonnement, c'est un essai gratuit : ses assistants peuvent être activés et s'arrêtent quand les minutes sont utilisées. Avec un abonnement, elles s'ajoutent au forfait de ce mois.</p>
        <div class="add-row">
          <?= field('bonus', 'Nombre de minutes', $val('bonus', '30'), $errors, ['type' => 'number', 'inputmode' => 'numeric']) ?>
          <button class="btn btn-primary" type="submit"><span class="spinner" aria-hidden="true"></span>Offrir</button>
        </div>
        <label class="check"><input type="checkbox" name="notify" value="1" checked> <span>Prévenir le client par email</span></label>
      </form>
      <form method="post" novalidate data-loading class="card">
        <?= csrf_field() ?><input type="hidden" name="action" value="add_topup">
        <h3>Ajouter des minutes rechargées</h3>
        <p class="muted">Pour une recharge payée hors ligne (virement, Payconiq…). Elles servent quand le forfait est épuisé et n'expirent pas.</p>
        <div class="add-row">
          <?= field('topup', 'Minutes', $val('topup', '60'), $errors, ['type' => 'number', 'inputmode' => 'numeric']) ?>
          <?= field('topup_eur', 'Montant payé (€)', $val('topup_eur', ''), $errors, ['inputmode' => 'decimal', 'optional' => true]) ?>
          <button class="btn btn-primary" type="submit"><span class="spinner" aria-hidden="true"></span>Ajouter</button>
        </div>
        <label class="check"><input type="checkbox" name="notify" value="1" checked> <span>Prévenir le client par email</span></label>
      </form>
      <?php if ($bonusNow): ?>
      <form method="post" data-loading><?= csrf_field() ?><input type="hidden" name="action" value="clear_bonus"><button class="btn btn-sm btn-ghost" type="submit"><span class="spinner" aria-hidden="true"></span>Retirer les <?= $bonusNow ?> minutes offertes</button></form>
      <?php endif; ?>
    </div>
  </div>
</section>

<!-- ===== Entreprise ===== -->
<section id="entreprise" class="admin-section">
  <h2>Fiche entreprise</h2>
  <form method="post" novalidate data-loading class="card">
    <?= csrf_field() ?><input type="hidden" name="action" value="save_business">
    <div class="grid grid-2">
      <div>
        <?= field('company', 'Nom de l\'entreprise', $val('company', $b['company']), $errors, ['required' => true]) ?>
        <?= field('trade', 'Métier', $val('trade', $b['trade']), $errors, ['placeholder' => 'Rénovation, kiné, jeu vidéo…']) ?>
        <?= field('services', 'Services', $val('services', $b['services']), $errors, ['type' => 'textarea', 'rows' => 6]) ?>
      </div>
      <div>
        <?= field('zone', 'Zone d\'intervention', $val('zone', $b['zone']), $errors, ['type' => 'textarea', 'rows' => 3, 'optional' => true]) ?>
        <?= field('hours', 'Horaires', $val('hours', $b['hours']), $errors, ['optional' => true]) ?>
        <?= field('owner_mobile', 'GSM (SMS si option)', $val('owner_mobile', format_phone($b['owner_mobile'])), $errors, ['type' => 'tel']) ?>
        <?= field('owner_email', 'Email qui reçoit les résumés', $val('owner_email', $b['owner_email']), $errors, ['type' => 'email']) ?>
      </div>
    </div>
    <button class="btn btn-primary" type="submit"><span class="spinner" aria-hidden="true"></span>Enregistrer la fiche</button>
  </form>
</section>

<!-- ===== Assistants ===== -->
<section id="assistants" class="admin-section">
  <h2>Assistants</h2>
  <p class="muted">Formule : <?= agent_limit($sub) ?> assistant(s) compris. En tant qu'admin, tu peux en ajouter au-delà.</p>
  <div class="stack">
  <?php foreach ($agents as $a): $aid = (int) $a['id']; $t = agent_type($a); $am = agent_missing($a, $b); [$sl, $sc] = $agentStatus[$a['status']] ?? $agentStatus['incomplete']; ?>
    <section class="card" id="agent-<?= $aid ?>">
      <div class="page-head" style="margin-bottom:16px">
        <h3 style="margin:0"><?= icon($t['icon'], 20) ?> <?= e(agent_label($a)) ?> <span class="muted" style="font-weight:400">· <?= e($t['name']) ?></span></h3>
        <span class="badge <?= $sc ?>"><?= e($sl) ?></span>
      </div>
      <div class="grid grid-2" style="align-items:start">
        <form method="post" novalidate data-loading>
          <?= csrf_field() ?><input type="hidden" name="action" value="save_agent"><input type="hidden" name="agent_id" value="<?= $aid ?>">
          <?= field('name_' . $aid, 'Nom', $val('name_' . $aid, $a['name']), $errors) ?>
          <div class="field"><label for="f-type_<?= $aid ?>">Type</label>
            <select id="f-type_<?= $aid ?>" name="type_<?= $aid ?>"><?php foreach (AGENT_TYPES as $k => $tt): ?><option value="<?= e($k) ?>"<?= $val('type_' . $aid, $a['type']) === $k ? ' selected' : '' ?>><?= e($tt['name']) ?><?= $tt['ready'] ? '' : ' (bientôt)' ?></option><?php endforeach; ?></select></div>
          <?= field('greeting_' . $aid, 'Phrase d\'accueil', $val('greeting_' . $aid, $a['greeting']), $errors, ['type' => 'textarea', 'rows' => 2, 'optional' => true, 'placeholder' => default_greeting($a, $b)]) ?>
          <?= field('knowledge_' . $aid, 'Base de connaissances (support)', $val('knowledge_' . $aid, $a['knowledge']), $errors, ['type' => 'textarea', 'rows' => 6, 'optional' => $a['type'] !== 'support']) ?>
          <?= field('instructions_' . $aid, 'Consignes particulières', $val('instructions_' . $aid, $a['instructions']), $errors, ['type' => 'textarea', 'rows' => 3, 'optional' => true]) ?>
          <button class="btn btn-primary" type="submit"><span class="spinner" aria-hidden="true"></span>Enregistrer l'assistant</button>
        </form>
        <div class="stack">
          <?php if ($a['status'] === 'active' || $a['status'] === 'paused'): ?>
            <p style="margin:0">Numéro : <strong><?= e(format_phone($a['ai_number'])) ?></strong> <span class="muted">· <?= $t['number'] === 'renvoi' ? 'reçoit les renvois d\'appel' : 'numéro public' ?></span></p>
            <p class="muted" style="margin:0"><?= agent_on_vapi($a) ? 'Ancien agent Vapi : clique sur « Renvoyer à ElevenLabs » pour le migrer' : 'ElevenLabs : ' . e($a['vapi_assistant_id']) ?></p>
            <div class="actions">
              <form method="post" data-loading><?= csrf_field() ?><input type="hidden" name="agent_id" value="<?= $aid ?>"><input type="hidden" name="action" value="update"><button class="btn btn-sm btn-ghost" type="submit"><span class="spinner" aria-hidden="true"></span>Renvoyer à ElevenLabs</button></form>
              <?php if (DEMO_MODE && $a['status'] === 'active'): ?>
              <form method="post" data-loading><?= csrf_field() ?><input type="hidden" name="agent_id" value="<?= $aid ?>"><input type="hidden" name="action" value="simulate"><button class="btn btn-sm btn-ghost" type="submit"><span class="spinner" aria-hidden="true"></span>Simuler un appel</button></form>
              <?php endif; ?>
              <?php if ($a['status'] === 'active'): ?>
              <form method="post" data-loading><?= csrf_field() ?><input type="hidden" name="agent_id" value="<?= $aid ?>"><input type="hidden" name="action" value="pause"><button class="btn btn-sm btn-danger" type="submit"><span class="spinner" aria-hidden="true"></span>Mettre en pause</button></form>
              <?php else: ?>
              <form method="post" data-loading><?= csrf_field() ?><input type="hidden" name="agent_id" value="<?= $aid ?>"><input type="hidden" name="action" value="resume"><button class="btn btn-sm btn-primary" type="submit"><span class="spinner" aria-hidden="true"></span>Réactiver</button></form>
              <?php endif; ?>
            </div>
            <form method="post" novalidate data-loading>
              <?= csrf_field() ?><input type="hidden" name="agent_id" value="<?= $aid ?>"><input type="hidden" name="action" value="change_number">
              <?= field('new_number_' . $aid, 'Changer le numéro', $val('new_number_' . $aid, format_phone($a['ai_number'])), $errors, ['type' => 'tel', 'help' => 'Le client reçoit un email avec la marche à suivre.']) ?>
              <button class="btn btn-sm btn-ghost" type="submit"><span class="spinner" aria-hidden="true"></span>Enregistrer le numéro</button>
            </form>
          <?php else: ?>
            <?php if ($am): ?><div class="alert alert-warning" role="status" style="margin:0"><?= icon('alert') ?><span>Pas prêt : il manque <?= e(implode(', ', $am)) ?>.</span></div><?php endif; ?>
            <?php if (!has_service($b, $sub)): ?><div class="alert alert-info" role="status" style="margin:0"><?= icon('alert') ?><span>Pas d'abonnement ni de minutes offertes : ses assistants ne pourront pas répondre. Offre-lui des minutes ou mets-lui une formule (section Abonnement).</span></div><?php endif; ?>
            <?php if ($keysMissing): ?><div class="alert alert-warning" role="status" style="margin:0"><?= icon('alert') ?><span>Activation impossible pour l'instant : il manque <?= e(implode(', ', $keysMissing)) ?> dans le config.local.php du serveur.</span></div><?php endif; ?>
            <?php if (!$keysMissing): ?>
            <form method="post" data-loading>
              <?= csrf_field() ?><input type="hidden" name="agent_id" value="<?= $aid ?>"><input type="hidden" name="action" value="auto_number">
              <button class="btn btn-primary" type="submit"<?= $am ? ' disabled' : '' ?>><span class="spinner" aria-hidden="true"></span>Acheter un numéro et activer</button>
              <p class="help">Achète un numéro <?= e(defined('NUMBER_COUNTRY') ? NUMBER_COUNTRY : 'BE') ?> chez Twilio, crée l'agent chez ElevenLabs et prévient le client. Ou colle un numéro que tu as déjà :</p>
            </form>
            <?php endif; ?>
            <form method="post" novalidate data-loading>
              <?= csrf_field() ?><input type="hidden" name="agent_id" value="<?= $aid ?>"><input type="hidden" name="action" value="activate">
              <?= field('ai_number_' . $aid, 'Numéro Twilio de l\'assistant', $val('ai_number_' . $aid, ''), $errors, ['type' => 'tel', 'placeholder' => '+32 2 123 45 67', 'help' => 'Twilio › Phone Numbers › Buy a number › Belgique (dossier réglementaire validé).' . (DEMO_MODE ? ' Mode démo : n\'importe quel numéro belge.' : '')]) ?>
              <label class="check"><input type="checkbox" name="notify" value="1" checked> <span>Prévenir le client par email</span></label>
              <button class="btn btn-primary" type="submit"<?= $am || $keysMissing ? ' disabled' : '' ?>><span class="spinner" aria-hidden="true"></span>Activer l'assistant</button>
            </form>
          <?php endif; ?>
          <details><summary>Voir le prompt généré</summary><pre class="prompt"><?= e(build_prompt($a, $b)) ?></pre></details>
          <details class="danger-zone"><summary>Supprimer cet assistant</summary>
            <p class="muted"><?= $a['vapi_assistant_id'] ? 'Il est retiré d\'ElevenLabs et son numéro ne répond plus. Les appels passés restent dans l\'historique.' : 'Il n\'est pas encore en service : rien ne sera coupé.' ?></p>
            <form method="post" data-loading><?= csrf_field() ?><input type="hidden" name="agent_id" value="<?= $aid ?>"><input type="hidden" name="action" value="delete_agent"><button class="btn btn-sm btn-danger" type="submit"><span class="spinner" aria-hidden="true"></span>Supprimer l'assistant</button></form>
          </details>
        </div>
      </div>
    </section>
  <?php endforeach; ?>
    <form method="post" novalidate data-loading class="card">
      <?= csrf_field() ?><input type="hidden" name="action" value="add_agent">
      <h3>Ajouter un assistant</h3>
      <div class="add-row">
        <div class="field"><label for="f-newtype">Type</label>
          <select id="f-newtype" name="type"><?php foreach (AGENT_TYPES as $k => $tt): if (!$tt['ready']) { continue; } ?><option value="<?= e($k) ?>"><?= e($tt['name']) ?></option><?php endforeach; ?></select></div>
        <?= field('agent_name', 'Nom', '', $errors, ['optional' => true, 'placeholder' => 'Ex. : Support du jeu']) ?>
        <button class="btn btn-primary" type="submit"><span class="spinner" aria-hidden="true"></span><?= icon('plus', 18) ?>Ajouter</button>
      </div>
    </form>
  </div>
</section>

<!-- ===== Relance ===== -->
<section id="relance" class="admin-section">
  <h2>Relancer le client</h2>
  <form method="post" novalidate data-loading class="card">
    <?= csrf_field() ?><input type="hidden" name="action" value="remind">
    <?= field('message', 'Message envoyé à ' . $mailTo, $val('message', $remindText), $errors, ['type' => 'textarea', 'rows' => 9, 'help' => 'Pré-rempli avec ce qu\'il lui reste à faire. Modifie-le librement.']) ?>
    <?php if ($b['owner_mobile']): ?><label class="check"><input type="checkbox" name="sms" value="1"> <span>Envoyer aussi un SMS court au <?= e(format_phone($b['owner_mobile'])) ?></span></label><?php endif; ?>
    <button class="btn btn-primary" type="submit"><span class="spinner" aria-hidden="true"></span>Envoyer la relance</button>
  </form>
</section>

<!-- ===== Appels ===== -->
<section id="appels" class="admin-section">
  <h2>Appels <span class="muted" style="font-weight:400">(20 derniers sur <?= $callCount ?>)</span></h2>
  <?php if ($calls): ?>
    <div class="calls"><?php foreach ($calls as $c) { echo render_call($c); } ?></div>
  <?php else: ?>
    <div class="empty"><?= icon('phone', 28) ?><strong>Aucun appel</strong>Les appels pris par ses assistants apparaîtront ici.</div>
  <?php endif; ?>
  <?php if (DEMO_MODE && ($msgs = demo_messages(8))): ?>
    <h3 class="section-gap">SMS et emails envoyés (mode démo)</h3>
    <div class="calls"><?php foreach ($msgs as $msg): ?><article class="call-item"><strong><?= e($msg['title']) ?></strong><p style="white-space:pre-line"><?= e($msg['body']) ?></p></article><?php endforeach; ?></div>
  <?php endif; ?>
</section>

<!-- ===== Notes ===== -->
<section id="notes" class="admin-section">
  <h2>Notes privées</h2>
  <form method="post" novalidate data-loading class="card">
    <?= csrf_field() ?><input type="hidden" name="action" value="save_notes">
    <?= field('admin_notes', 'Visible seulement par toi', $val('admin_notes', $b['admin_notes']), $errors, ['type' => 'textarea', 'rows' => 5, 'placeholder' => 'Ex. : rappelé le 3/10, préfère être appelé le matin, veut tester le support avant de payer.']) ?>
    <button class="btn btn-primary" type="submit"><span class="spinner" aria-hidden="true"></span>Enregistrer les notes</button>
  </form>
</section>
<script>
// Après l'envoi d'un formulaire, la page revient sur sa section (pour voir le résultat ou l'erreur)
document.querySelectorAll('main form[method=post]').forEach(function (f) {
  var sec = f.closest('[id^="agent-"]') || f.closest('section[id]');
  if (sec) { f.setAttribute('action', location.pathname + location.search + '#' + sec.id); }
});
<?php if ($errors): ?>
(function () { var el = document.querySelector('[aria-invalid="true"]'); if (el) { el.scrollIntoView({block: 'center'}); el.focus(); } })();
<?php endif; ?>
</script>
<?php app_footer();
