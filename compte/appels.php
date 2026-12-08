<?php
declare(strict_types=1);
require __DIR__ . '/../lib/bootstrap.php';
$user = require_login();
$b = business_for((int) $user['id']);

$perPage = 20;
$page = max(1, (int) ($_GET['page'] ?? 1));
$total = (int) q('SELECT COUNT(*) FROM calls WHERE business_id = ?', [$b['id']])->fetchColumn();
$pages = max(1, (int) ceil($total / $perPage));
$page = min($page, $pages);
$calls = q('SELECT c.*, IF((SELECT COUNT(*) FROM agents WHERE business_id = c.business_id) > 1, a.name, NULL) AS agent_name FROM calls c LEFT JOIN agents a ON a.id = c.agent_id WHERE c.business_id = ? ORDER BY c.started_at DESC LIMIT ' . $perPage . ' OFFSET ' . (($page - 1) * $perPage), [$b['id']])->fetchAll();

app_header('Appels', 'appels', $user);
?>
<div class="page-head">
  <div><h1>Appels</h1><p><?= $total ?> appel<?= $total > 1 ? 's' : '' ?> pris par vos assistants.</p></div>
</div>
<?php if ($calls): ?>
  <div class="calls"><?php foreach ($calls as $c) { echo render_call($c); } ?></div>
  <?php if ($pages > 1): ?>
  <nav class="pager" aria-label="Pages">
    <?php if ($page > 1): ?><a class="btn btn-sm btn-ghost" href="?page=<?= $page - 1 ?>">Plus récents</a><?php else: ?><span></span><?php endif; ?>
    <span class="muted">Page <?= $page ?> / <?= $pages ?></span>
    <?php if ($page < $pages): ?><a class="btn btn-sm btn-ghost" href="?page=<?= $page + 1 ?>">Plus anciens</a><?php else: ?><span></span><?php endif; ?>
  </nav>
  <?php endif; ?>
<?php else: ?>
  <div class="empty"><?= icon('phone', 28) ?><strong>Aucun appel pour l'instant</strong>Dès que votre assistant aura répondu à un appel, il apparaîtra ici.</div>
<?php endif; ?>
<?php app_footer();
