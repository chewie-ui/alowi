<?php
declare(strict_types=1);
require __DIR__ . '/../lib/bootstrap.php';
$user = require_login();
$b = business_for((int) $user['id']);
// L'assistant concerné : celui demandé, sinon le premier assistant « permanence » (celui qui reçoit les renvois)
$a = agent_of((int) $b['id'], (int) ($_GET['id'] ?? 0));
if (!$a) {
    foreach (agents_for((int) $b['id']) as $x) {
        if (agent_type($x)['number'] === 'renvoi') { $a = $x; break; }
    }
}
if ($a && agent_type($a)['number'] !== 'renvoi') {
    redirect('/compte/assistant.php?id=' . (int) $a['id']);   // numéro public : pas de renvoi à configurer
}
$n = $a['ai_number'] ?? '';
// Format international (+32…) en premier : c'est celui qui passe partout (iPhone, Android, tous opérateurs).
// Variantes de secours si le téléphone refuse : 0032… puis national 0…
$intl = $n;
$alt = [];
if ($n !== '' && str_starts_with($n, '+')) {
    $alt[] = '00' . substr($n, 1);
    if (str_starts_with($n, '+32')) {
        $alt[] = '0' . substr($n, 3);
    }
}
$foreign = $n !== '' && !str_starts_with($n, '+32');
$copy = fn(string $code) => '<button type="button" class="btn btn-sm btn-ghost" data-copy="' . e($code) . '">' . icon('copy', 16) . '<span class="copy-label">Copier</span></button>';

app_header('Brancher mon téléphone', 'assistants', $user);
?>
<div class="page-head">
  <div><?php if ($a): ?><p class="crumb"><a href="<?= e(path('/compte/assistant.php?id=' . (int) $a['id'])) ?>"><?= e(agent_label($a)) ?></a></p><?php endif; ?><h1>Brancher votre téléphone</h1><p>Vous gardez votre numéro. Votre téléphone envoie simplement vers l'assistant les appels que vous ne prenez pas.</p></div>
</div>

<?php if (!$n): ?>
  <div class="empty"><?= icon('phone', 28) ?><strong>Votre numéro d'assistant arrive bientôt</strong>Il vous sera attribué à la mise en service (en général sous 48 heures). Les codes à taper s'afficheront ici.</div>
<?php else: ?>
  <section class="card">
    <div class="card-title"><?= icon('phone', 18) ?>Numéro de votre assistant</div>
    <div class="number">
      <strong><?= e(format_phone($n)) ?></strong>
      <button type="button" class="btn btn-sm btn-ghost" data-copy="<?= e($n) ?>"><?= icon('copy', 18) ?><span class="copy-label">Copier</span></button>
    </div>
    <p class="muted" style="margin:16px 0 0">Ne donnez pas ce numéro à vos clients : ils continuent d'appeler votre numéro habituel.</p>
  </section>

  <section class="card section-gap">
    <h2>Comment ça marche</h2>
    <p>Votre téléphone peut <strong>transférer un appel</strong> vers l'assistant dans 3 situations. Chaque situation a son code. Vous tapez chaque code <strong>une seule fois</strong> : il reste actif tant que vous ne l'annulez pas, même si vous éteignez votre téléphone.</p>
    <div class="situations">
      <div class="situation"><span class="situation-n">1</span><div><span class="badge badge-on">Indispensable</span><strong>Vous ne décrochez pas</strong><p>Vous êtes sur un chantier, au volant, occupé. Le téléphone sonne 20 secondes, puis l'assistant décroche à votre place.</p></div></div>
      <div class="situation"><span class="situation-n">2</span><div><span class="badge badge-wait">Conseillé</span><strong>Vous êtes déjà au téléphone</strong><p>Un client appelle pendant que vous parlez à quelqu'un d'autre. Au lieu d'entendre « occupé », il tombe sur l'assistant.</p></div></div>
      <div class="situation"><span class="situation-n">3</span><div><span class="badge badge-wait">Conseillé</span><strong>Votre téléphone est éteint ou sans réseau</strong><p>Batterie à plat, mode avion, cave ou campagne sans réseau : l'assistant répond quand même.</p></div></div>
    </div>
  </section>

  <section class="card section-gap">
    <h2>Comment taper un code</h2>
    <ol class="steps">
      <li><span class="n">1</span><div><strong>Ouvrez l'application Téléphone</strong><p>Celle qui sert à appeler, sur l'écran avec le clavier des chiffres.</p></div></li>
      <li><span class="n">2</span><div><strong>Tapez le code en entier</strong><p>Ou appuyez sur « Copier » ci-dessous puis collez-le (appui long dans la zone du numéro › Coller). Pour le <strong>+</strong>, restez appuyé sur la touche <strong>0</strong>.</p></div></li>
      <li><span class="n">3</span><div><strong>Appuyez sur le bouton vert, comme pour appeler</strong><p>Le téléphone n'appelle personne : il affiche juste un message, par exemple « Renvoi activé » ou « Enregistrement réussi ». Fermez ce message, c'est fait.</p></div></li>
    </ol>
    <?php if ($foreign): ?>
    <div class="alert alert-warning section-gap" role="status"><?= icon('alert') ?><span>Ce numéro n'est pas belge : le renvoi est un appel international, souvent payant ou bloqué par l'opérateur. Pour un test, appelez plutôt directement ce numéro.</span></div>
    <?php endif; ?>
  </section>

  <section class="card section-gap">
    <h2>Vos 3 codes</h2>
    <p class="muted">Faites-les dans l'ordre. Recommencez les étapes ci-dessus pour chacun.</p>
    <div class="codes">
      <div class="code code-main"><span><strong>Code 1 · Vous ne décrochez pas</strong> (indispensable)</span><code>**61*<?= e($intl) ?>*11*20#</code><?= $copy('**61*' . $intl . '*11*20#') ?></div>
      <div class="code"><span><strong>Code 2 · Vous êtes déjà au téléphone</strong></span><code>**67*<?= e($intl) ?>*11#</code><?= $copy('**67*' . $intl . '*11#') ?></div>
      <div class="code"><span><strong>Code 3 · Téléphone éteint ou sans réseau</strong></span><code>**62*<?= e($intl) ?>*11#</code><?= $copy('**62*' . $intl . '*11#') ?></div>
    </div>
    <p class="muted" style="margin:0">Le <strong>20</strong> dans le code 1, c'est le nombre de secondes de sonnerie avant que l'assistant décroche. Vous voulez plus de temps pour répondre ? Remplacez-le par 25 ou 30.</p>

    <details class="explain section-gap">
      <summary>Que veulent dire tous ces symboles ?</summary>
      <ul>
        <li><code>**</code> = « activer »</li>
        <li><code>61</code>, <code>67</code>, <code>62</code> = la situation (pas de réponse, déjà en ligne, éteint)</li>
        <li><code><?= e($intl) ?></code> = le numéro de votre assistant</li>
        <li><code>*11</code> = seulement les appels vocaux (pas les SMS)</li>
        <li><code>#</code> = fin du code</li>
      </ul>
    </details>
  </section>

  <div class="grid grid-2 section-gap" style="align-items:start">
    <section class="card">
      <h2>Vérifier que c'est actif</h2>
      <p>Tapez <code>*#61#</code> puis le bouton vert. Le numéro de l'assistant doit s'afficher.</p>
      <p class="muted" style="margin:0">Même chose avec <code>*#67#</code> et <code>*#62#</code> pour les codes 2 et 3.</p>
    </section>
    <section class="card">
      <h2>Tout désactiver</h2>
      <p>Tapez <code>##002#</code> puis le bouton vert : tous les renvois sont annulés d'un coup, votre téléphone redevient comme avant.</p>
      <p class="muted" style="margin:0">Pour en annuler un seul : <code>##61#</code>, <code>##67#</code> ou <code>##62#</code>.</p>
    </section>
  </div>

  <section class="card section-gap" id="probleme">
    <h2>Ça affiche « Échec », « Setting Registration Failed » ?</h2>
    <p class="muted">Essayez dans cet ordre, en vous arrêtant dès que ça marche :</p>
    <ol class="steps">
      <li><span class="n">1</span><div><strong>Coupez les appels Wi-Fi</strong><p>iPhone : Réglages › Téléphone › Appels Wi-Fi › désactiver. Android : Téléphone › ⋮ › Paramètres › Appels Wi-Fi. Coupez aussi le Wi-Fi le temps de taper le code, puis retapez-le.</p></div></li>
      <li><span class="n">2</span><div><strong>Effacez les anciens renvois</strong> (messagerie vocale comprise)<p>Tapez <code>##002#</code> puis appel, attendez la confirmation, puis retapez le code principal.</p></div></li>
      <li><span class="n">3</span><div><strong>Essayez la version sans « *11 »</strong><p><code>**61*<?= e($intl) ?>**20#</code> <?= $copy('**61*' . $intl . '**20#') ?></p></div></li>
      <?php foreach ($alt as $i => $d): ?>
      <li><span class="n"><?= 4 + $i ?></span><div><strong>Essayez avec <?= $i === 0 ? '00 au lieu de +' : 'le numéro en format belge' ?></strong><p><code>**61*<?= e($d) ?>*11*20#</code> <?= $copy('**61*' . $d . '*11*20#') ?></p></div></li>
      <?php endforeach; ?>
      <li><span class="n"><?= 4 + count($alt) ?></span><div><strong>Passez par votre opérateur</strong><p>Dans l'app (MyProximus, My Orange, My Base…) cherchez « Renvoi d'appel » › « Si pas de réponse », ou appelez le service client et demandez : <em>« un renvoi sur non-réponse après 20 secondes vers le <?= e($intl) ?> »</em>. Sur Android, c'est aussi dans Téléphone › ⋮ › Paramètres › Comptes d'appel › Transfert d'appel › Si pas de réponse (tapez le numéro avec +32).</p></div></li>
    </ol>
    <p class="muted" style="margin:0">Toujours bloqué ? Écrivez-nous à <a href="mailto:<?= e(CONTACT_EMAIL) ?>"><?= e(CONTACT_EMAIL) ?></a> avec le nom de votre opérateur et une capture de l'erreur : on le règle avec vous.</p>
  </section>

  <div class="grid grid-2 section-gap" style="align-items:start">
    <section class="card">
      <h2>Sur un téléphone fixe</h2>
      <p>Le renvoi « si pas de réponse » se règle chez votre opérateur : dans votre espace client en ligne ou en appelant son service client.</p>
      <p>Demandez un <strong>renvoi sur non-réponse</strong> vers le <strong><?= e($intl) ?></strong>.</p>
      <p class="muted">Si votre fixe est déjà renvoyé vers votre GSM, configurez simplement le code sur votre GSM.</p>
    </section>
    <section class="card">
      <h2>Tester</h2>
      <ol class="steps">
        <li><span class="n">1</span><div><strong>Appelez votre numéro habituel</strong><p>Depuis un autre téléphone.</p></div></li>
        <li><span class="n">2</span><div><strong>Ne décrochez pas</strong><p>Après la sonnerie, l'assistant doit répondre.</p></div></li>
        <li><span class="n">3</span><div><strong>Vérifiez le résumé</strong><p>Vous le recevez par email<?= !empty($b['sms_addon']) ? ' et SMS' : '' ?>, et l'appel apparaît dans votre tableau de bord.</p></div></li>
      </ol>
      <p class="muted" style="margin:0">Si votre messagerie vocale répond à la place : elle a pris le relais avant l'assistant. Faites l'étape 2 ci-dessus (<code>##002#</code>), puis retapez le code.</p>
    </section>
  </div>
  <p class="muted section-gap">Le renvoi vers un numéro belge est en général inclus dans les abonnements illimités. En cas de doute, vérifiez auprès de votre opérateur.</p>
<?php endif; ?>
<?php app_footer();
