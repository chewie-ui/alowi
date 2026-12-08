<?php
declare(strict_types=1);
require __DIR__ . '/../lib/bootstrap.php';
$user = require_login();
$sub = subscription_for((int) $user['id']);
$live = subscription_is_live($sub);
$offerEnd = $live ? null : welcome_deadline($user);
$b = business_for((int) $user['id']);
$stripeOn = !DEMO_MODE && STRIPE_SECRET_KEY !== '';

if (is_post()) {
    require_csrf();
    $action = (string) ($_POST['action'] ?? '');
    // Dépassement du forfait : accepté (facturé à la minute) ou refusé (l'assistant se met en pause à 100 %)
    if ($action === 'overage' && $live) {
        $on = !empty($_POST['allow']) ? 1 : 0;
        q('UPDATE businesses SET allow_overage = ? WHERE id = ?', [$on, $b['id']]);
        $relaunched = $on ? lift_limit($b) : false;
        flash('success', $on
            ? 'Dépassement accepté : au-delà du forfait, chaque minute est facturée ' . EXTRA_MINUTE_PRICE . ' €.' . ($relaunched ? ' Vos assistants répondent de nouveau.' : '')
            : 'C\'est noté : à 100 % du forfait, vos assistants se mettront en pause.');
        redirect('/compte/abonnement.php');
    }
    // Recharge de minutes (paiement unique)
    if ($action === 'topup' && $live) {
        $pack = (string) ($_POST['pack'] ?? '');
        if (!isset(MINUTE_PACKS[$pack])) {
            redirect('/compte/abonnement.php#recharger');
        }
        if (!$stripeOn && !DEMO_MODE) {
            // Paiement en ligne pas encore branché : demande envoyée, l'admin ajoute les minutes après paiement
            $pk = MINUTE_PACKS[$pack];
            send_mail(CONTACT_EMAIL, 'Demande de recharge : ' . $b['company'],
                "{$b['company']} ({$user['email']}) veut recharger {$pk['minutes']} minutes pour {$pk['price']} € HTVA.\n"
                . 'Après paiement, ajoute-les ici : ' . url('admin/client.php?id=' . $b['id'] . '#abonnement'));
            flash('success', 'Demande envoyée : on vous envoie le paiement de ' . $pk['price'] . ' € et vos ' . $pk['minutes'] . ' minutes sont ajoutées dès réception.');
            redirect('/compte/abonnement.php#recharger');
        }
        try {
            redirect(start_topup_checkout($user, $b, $pack));
        } catch (Throwable $e) {
            error_log('Recharge : ' . $e->getMessage());
            flash('error', 'Le paiement n\'a pas pu démarrer. Réessayez dans un instant, ou écrivez-nous à ' . CONTACT_EMAIL . '.');
            redirect('/compte/abonnement.php#recharger');
        }
    }
    // Option payante : SMS récap après chaque appel (désactivée par défaut)
    if ($action === 'sms_addon' && $live) {
        $on = !empty($_POST['on']) ? 1 : 0;
        if ($on && !$b['owner_mobile']) {
            flash('error', 'Ajoutez d\'abord votre numéro de GSM dans « Mon entreprise ».');
            redirect('/compte/abonnement.php#sms');
        }
        q('UPDATE businesses SET sms_addon = ? WHERE id = ?', [$on, $b['id']]);
        send_mail(CONTACT_EMAIL, 'Option SMS ' . ($on ? 'activée' : 'retirée') . ' : ' . $b['company'],
            "{$b['company']} " . ($on ? 'prend' : 'retire') . ' l\'option SMS (' . SMS_ADDON_PRICE . ' €/mois).');
        flash('success', $on
            ? 'Option SMS activée : vous recevrez un SMS après chaque appel au ' . format_phone($b['owner_mobile']) . ' (+' . SMS_ADDON_PRICE . ' €/mois HTVA).'
            : 'Option SMS retirée : vous recevez toujours le résumé par email et dans votre espace.');
        redirect('/compte/abonnement.php#sms');
    }
    // Changer de formule (tant que le paiement en ligne n'est pas branché ; ensuite, c'est la page Stripe)
    if ($action === 'change_plan' && $live && !$stripeOn) {
        $new = (string) ($_POST['plan'] ?? '');
        if (isset(PLANS[$new]) && $new !== $sub['plan']) {
            q('UPDATE subscriptions SET plan = ? WHERE id = ?', [$new, $sub['id']]);
            $relaunched = lift_limit($b);
            send_mail(CONTACT_EMAIL, 'Changement de formule : ' . $b['company'], "{$b['company']} passe de {$sub['plan']} à $new.");
            flash('success', 'Vous êtes passé à la formule ' . PLANS[$new]['name'] . '.' . ($relaunched ? ' Vos assistants répondent de nouveau.' : ''));
        }
        redirect('/compte/abonnement.php');
    }
    try {
        if ($action === 'portal' && $sub && (DEMO_MODE || STRIPE_SECRET_KEY === '')) {
            flash('error', 'La gestion de la carte et des factures arrive bientôt. Pour toute demande, écrivez-nous à ' . CONTACT_EMAIL . '.');
            redirect('/compte/abonnement.php');
        }
        if ($action === 'portal' && $sub) {
            redirect(open_portal($user));
        }
        $plan = (string) ($_POST['plan'] ?? '');
        if (!$live && isset(PLANS[$plan])) {
            redirect(start_checkout($user, $plan));
        }
    } catch (Throwable $e) {
        error_log('Paiement : ' . $e->getMessage());
        flash('error', 'Le paiement n\'a pas pu démarrer. Réessayez dans un instant, ou écrivez-nous à ' . CONTACT_EMAIL . '.');
    }
    redirect('/compte/abonnement.php');
}

if (($_GET['recharge'] ?? '') === 'ok') {
    flash('success', 'Merci ! Vos minutes sont ajoutées dès que le paiement est confirmé (en général tout de suite).');
    redirect('/compte/abonnement.php#recharger');
}
if (($_GET['recharge'] ?? '') === 'annule') {
    flash('error', 'Recharge annulée : rien n\'a été payé.');
    redirect('/compte/abonnement.php#recharger');
}
if (($_GET['paiement'] ?? '') === 'annule') {
    flash('error', 'Paiement annulé. Vous pouvez reprendre quand vous voulez.');
    redirect('/compte/abonnement.php');
}

$chosen = $_GET['plan'] ?? ($_SESSION['chosen_plan'] ?? 'pro');
$statusLabels = [
    'trialing' => ['Essai gratuit', 'badge-on'], 'active' => ['Actif', 'badge-on'],
    'past_due' => ['Paiement en retard', 'badge-bad'], 'unpaid' => ['Impayé', 'badge-bad'],
    'canceled' => ['Résilié', 'badge-off'], 'incomplete' => ['Paiement incomplet', 'badge-wait'],
    'incomplete_expired' => ['Paiement expiré', 'badge-off'], 'paused' => ['En pause', 'badge-off'],
];

app_header('Abonnement', 'abonnement', $user);
?>
<div class="page-head">
  <div><h1>Abonnement</h1><p><?= $live ? 'Gérez votre formule, votre carte et vos factures.' : 'Choisissez votre formule. Sans engagement, résiliable à tout moment.' ?></p></div>
</div>

<?php if ($live): $p = PLANS[$sub['plan']] ?? null; [$label, $cls] = $statusLabels[$sub['status']] ?? [$sub['status'], 'badge-off']; ?>
  <?php if ($b['limit_hit']): ?>
  <div class="alert alert-error" role="alert"><?= icon('alert') ?><span><strong>Minutes épuisées : vos assistants sont en pause.</strong> Pour qu'ils reprennent tout de suite : <a href="#recharger" style="color:inherit">rechargez des minutes</a> ou passez à une formule supérieure. Sinon, ils reprennent au début de votre prochaine période.</span></div>
  <?php endif; ?>
  <?php if ($sub['status'] === 'past_due'): ?>
  <div class="alert alert-error" role="alert"><?= icon('alert') ?><span>Le dernier paiement n'est pas passé. Mettez votre carte à jour pour que votre assistant continue de répondre.</span></div>
  <?php endif; ?>
  <div class="grid grid-2">
    <div class="card">
      <div class="card-title"><?= icon('card', 18) ?>Votre formule</div>
      <p class="big"><?= e($p['name'] ?? '—') ?> <small><?= (int) ($p['price'] ?? 0) ?> €/mois HTVA</small></p>
      <p><span class="badge <?= $cls ?>"><?= e($label) ?></span></p>
      <p class="muted"><?= (int) ($p['minutes'] ?? 0) ?> minutes incluses par mois, <?= (int) ($p['agents'] ?? 1) ?> assistant<?= ($p['agents'] ?? 1) > 1 ? 's' : '' ?>. Utilisé : <strong><?= usage_for($b, $sub) ?> / <?= minutes_included($b, $sub) ?> min</strong>.</p>
      <?php if ($sub['cancel_at_period_end']): ?>
        <p>Résiliation demandée : le service s'arrête le <strong><?= e(fr_date($sub['period_end'])) ?></strong>.</p>
      <?php elseif ($sub['period_end']): ?>
        <p>Prochain renouvellement : <strong><?= e(fr_date($sub['period_end'])) ?></strong>.</p>
      <?php endif; ?>
    </div>
    <div class="card">
      <div class="card-title"><?= icon('clock', 18) ?>Vos minutes</div>
      <?php $inc = minutes_included($b, $sub); $use = usage_for($b, $sub); $credit = (int) $b['topup_minutes']; ?>
      <p class="big"><?= max(0, $inc - $use) ?> <small>min restantes ce mois-ci</small></p>
      <p class="muted"><?= $use ?> utilisées sur les <?= $inc ?> de votre forfait<?= $sub['period_end'] ? ', remise à zéro le ' . e(fr_date($sub['period_end'])) : '' ?>.</p>
      <p style="margin:0"><strong><?= $credit ?> min rechargées</strong> <span class="muted">en réserve : elles prennent le relais quand le forfait est épuisé et n'expirent pas.</span></p>
      <?php if (!$b['allow_overage']): ?><p class="help" style="margin:12px 0 0">Quand il n'y a plus de minutes, vos assistants se mettent en pause : vous ne payez jamais plus que prévu.</p><?php endif; ?>
    </div>
  </div>

  <section class="section-gap" id="recharger" aria-labelledby="recharger-t">
    <h2 id="recharger-t">Recharger des minutes</h2>
    <p class="muted">Paiement unique, sans abonnement en plus. Les minutes s'ajoutent tout de suite et n'expirent pas.</p>
    <div class="packs">
      <?php foreach (MINUTE_PACKS as $key => $pk): ?>
      <form method="post" data-loading class="pack">
        <?= csrf_field() ?><input type="hidden" name="action" value="topup"><input type="hidden" name="pack" value="<?= e($key) ?>">
        <p class="pack-min"><?= (int) $pk['minutes'] ?> <small>minutes</small></p>
        <p class="pack-price"><?= (int) $pk['price'] ?> € <small>HTVA</small></p>
        <p class="muted pack-unit"><?= number_format($pk['price'] / $pk['minutes'], 2, ',', ' ') ?> € la minute</p>
        <button class="btn btn-primary btn-full" type="submit"><span class="spinner" aria-hidden="true"></span>Recharger</button>
      </form>
      <?php endforeach; ?>
    </div>
    <p class="muted" style="margin-top:12px">Vous rechargez souvent ? Une formule avec plus de minutes chaque mois vous reviendra moins cher<?= $stripeOn ? ' (bouton « Gérer mon abonnement » plus bas)' : '' ?>.</p>
  </section>
  <form method="post" data-loading class="card section-gap" id="sms">
    <?= csrf_field() ?><input type="hidden" name="action" value="sms_addon"><input type="hidden" name="on" value="<?= $b['sms_addon'] ? 0 : 1 ?>">
    <div class="card-title"><?= icon('phone', 18) ?>Option : SMS après chaque appel <span class="badge <?= $b['sms_addon'] ? 'badge-ok' : '' ?>" style="margin-left:auto"><?= $b['sms_addon'] ? 'Activée' : 'Non activée' ?></span></div>
    <p>Inclus dans toutes les formules : le résumé de chaque appel <strong>par email</strong> et dans votre espace. Avec l'option, vous recevez <strong>en plus un SMS</strong> sur votre GSM dès que l'appel se termine : nom, numéro et demande de l'appelant.</p>
    <p class="big" style="margin:0 0 12px">+<?= SMS_ADDON_PRICE ?> € <small>/mois HTVA, sans engagement</small></p>
    <?php if (!$b['owner_mobile']): ?><p class="muted">Ajoutez d'abord votre GSM dans <a href="<?= e(path('/compte/entreprise.php')) ?>">Mon entreprise</a>.</p><?php endif; ?>
    <?php if ($b['sms_addon']): ?>
      <p class="muted">Les SMS arrivent au <strong><?= e(format_phone($b['owner_mobile'])) ?></strong>.</p>
      <button class="btn btn-ghost" type="submit"><span class="spinner" aria-hidden="true"></span>Retirer l'option SMS</button>
    <?php else: ?>
      <button class="btn btn-primary" type="submit"<?= $b['owner_mobile'] ? '' : ' disabled' ?>><span class="spinner" aria-hidden="true"></span>Activer les SMS (+<?= SMS_ADDON_PRICE ?> €/mois)</button>
    <?php endif; ?>
  </form>
  <?php if (!$stripeOn): ?>
  <section class="section-gap" aria-labelledby="changer">
    <h2 id="changer">Changer de formule</h2>
    <div class="plans">
      <?php foreach (PLANS as $key => $pp): $cur = $key === $sub['plan']; ?>
      <div class="plan<?= $cur ? ' current' : '' ?>">
        <h3><?= e($pp['name']) ?></h3>
        <p class="price"><?= (int) $pp['price'] ?>€<small> /mois HTVA</small></p>
        <ul>
          <li><?= icon('check', 18) ?><span><strong><?= (int) $pp['minutes'] ?> minutes</strong> par mois</span></li>
          <li><?= icon('check', 18) ?><span><strong><?= (int) $pp['agents'] ?> assistant<?= $pp['agents'] > 1 ? 's' : '' ?></strong></span></li>
        </ul>
        <?php if ($cur): ?>
          <p class="badge badge-on" style="align-self:flex-start">Votre formule</p>
        <?php else: ?>
        <form method="post" data-loading><?= csrf_field() ?><input type="hidden" name="action" value="change_plan"><input type="hidden" name="plan" value="<?= e($key) ?>"><button class="btn <?= $pp['minutes'] > ($p['minutes'] ?? 0) ? 'btn-primary' : 'btn-ghost' ?> btn-full" type="submit"><span class="spinner" aria-hidden="true"></span>Passer à <?= e($pp['name']) ?></button></form>
        <?php endif; ?>
      </div>
      <?php endforeach; ?>
    </div>
  </section>
  <?php else: ?>
  <div class="grid grid-2 section-gap">
    <div class="card">
      <div class="card-title"><?= icon('zap', 18) ?>Gérer</div>
      <p>Changer de formule, mettre à jour votre carte, télécharger vos factures ou résilier : tout se fait sur la page sécurisée de notre prestataire de paiement, Stripe.</p>
      <form method="post" data-loading>
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="portal">
        <button class="btn btn-primary" type="submit"><span class="spinner" aria-hidden="true"></span>Gérer mon abonnement <?= icon('arrow', 18) ?></button>
      </form>
    </div>
  </div>
  <?php endif; ?>
<?php else: ?>
  <?php if ($sub && in_array($sub['status'], ['canceled', 'unpaid', 'incomplete_expired'], true)): ?>
  <div class="alert alert-info" role="status"><?= icon('alert') ?><span>Votre abonnement précédent est terminé. Choisissez une formule pour réactiver votre assistant.</span></div>
  <?php endif; ?>
  <?php if ($offerEnd): ?>
  <?= welcome_banner($offerEnd, 'Votre premier mois est à moitié prix si vous choisissez votre formule avant la fin du compte à rebours. Offre valable une seule fois.') ?>
  <?php endif; ?>
  <div class="plans">
    <?php foreach (PLANS as $key => $p): ?>
    <div class="plan<?= $key === $chosen ? ' current' : '' ?>">
      <h3><?= e($p['name']) ?></h3>
      <p class="muted" style="margin:8px 0 0"><?= e($p['for']) ?></p>
      <?php if ($offerEnd): ?>
      <p class="price-old"><s><?= (int) $p['price'] ?> €</s><span class="discount">-<?= WELCOME_DISCOUNT ?> %</span></p>
      <p class="price"><?= welcome_price((int) $p['price']) ?>€<small> le 1er mois</small></p>
      <p class="price-then">puis <?= (int) $p['price'] ?> €/mois HTVA</p>
      <?php else: ?>
      <p class="price"><?= (int) $p['price'] ?>€<small> /mois HTVA</small></p>
      <?php endif; ?>
      <ul>
        <li><?= icon('check', 18) ?><span><strong><?= (int) $p['minutes'] ?> minutes</strong> incluses par mois</span></li>
        <li><?= icon('check', 18) ?><span><strong><?= (int) $p['agents'] ?> assistant<?= $p['agents'] > 1 ? 's' : '' ?></strong>, chacun avec son numéro</span></li>
        <li><?= icon('check', 18) ?><span>Résumé de chaque appel par email</span></li>
        <li><?= icon('check', 18) ?><span>Option SMS après chaque appel : +<?= SMS_ADDON_PRICE ?> €/mois</span></li>
        <li><?= icon('check', 18) ?><span>Besoin de plus ? Recharges dès <?= (int) min(array_column(MINUTE_PACKS, 'price')) ?> €</span></li>
        <li><?= icon('check', 18) ?><span>Sans engagement</span></li>
      </ul>
      <form method="post" data-loading>
        <?= csrf_field() ?>
        <input type="hidden" name="plan" value="<?= e($key) ?>">
        <button class="btn <?= $key === $chosen ? 'btn-primary' : 'btn-ghost' ?> btn-full" type="submit"><span class="spinner" aria-hidden="true"></span>Choisir <?= e($p['name']) ?><?= $offerEnd ? ' à -' . WELCOME_DISCOUNT . ' %' : '' ?></button>
      </form>
    </div>
    <?php endforeach; ?>
  </div>
  <p class="muted section-gap">Paiement sécurisé par Stripe (carte, Bancontact selon votre réglage Stripe). Résiliable à tout moment.</p>
<?php endif; ?>
<?php app_footer();
