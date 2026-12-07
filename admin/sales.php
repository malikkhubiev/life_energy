<?php

require_once __DIR__ . '/../lib/admin.php';

$page = 'sales.php';
$admin = admin_boot($page);
$authed = $admin['authed'];
$flash = $admin['flash'];
$flashErr = $admin['flashErr'];

if ($authed && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    $id = (int)($_POST['id'] ?? 0);
    if ($action === 'delete_payment' && $id > 0) {
        if (!admin_csrf_ok()) {
            $flashErr = 'Сессия устарела. Обновите страницу и повторите.';
        } elseif (payments_delete($id)) {
            $_SESSION['leads_flash'] = 'Платёж удалён';
            header('Location: sales.php');
            exit;
        } else {
            $flashErr = 'Не удалось удалить платёж';
        }
    }
}

admin_render_head('Продажи');

if (!$authed) {
    admin_render_login($flashErr, 'Продажи и оплаты');
    echo '</body></html>';
    exit;
}

$stats = [
    'leads_total' => 0,
    'leads_new' => 0,
    'pay_pending' => 0,
    'pay_succeeded' => 0,
    'revenue' => 0,
    'income' => 0,
    'fees' => 0,
    'receipt_fees' => 0,
    'profit' => 0,
    'fees_known' => 0,
    'metrika_sent' => 0,
];
$pays = [];
try {
    $stats = array_merge($stats, funnel_stats());
} catch (Throwable $e) {
    $flashErr = trim($flashErr . ' Ошибка статистики продаж.');
}
try {
    $pays = payments_list();
} catch (Throwable $e) {
    $pays = [];
}

$exportBounds = admin_export_bounds();
admin_render_shell_start($page, 'Деньги, продажи и оплаты', $flash, $flashErr, $exportBounds);
?>

  <h2>Деньги (ЮKassa)</h2>
  <div class="funnel">
    <div class="card"><div class="n"><?= h(money($stats['revenue'])) ?></div><div class="l">Выручка (оплатили)</div></div>
    <div class="card"><div class="n"><?= h(money($stats['fees'])) ?></div><div class="l">Эквайринг + НДС</div></div>
    <div class="card"><div class="n"><?= h(money($stats['receipt_fees'])) ?></div><div class="l">Чеки ~1% (СБП 1,5%)</div></div>
    <div class="card"><div class="n"><?= h(money($stats['income'])) ?></div><div class="l">После эквайринга</div></div>
    <div class="card"><div class="n"><?= h(money($stats['profit'])) ?></div><div class="l">Прибыль − чеки</div></div>
  </div>

  <h2>Продажи</h2>
  <div class="funnel">
    <div class="card"><div class="n"><?= (int)$stats['leads_total'] ?></div><div class="l">Заявки</div></div>
    <div class="card"><div class="n"><?= (int)$stats['leads_new'] ?></div><div class="l">Новые</div></div>
    <div class="card"><div class="n"><?= (int)$stats['pay_pending'] ?></div><div class="l">Ждут оплату</div></div>
    <div class="card"><div class="n"><?= (int)$stats['pay_succeeded'] ?></div><div class="l">Оплачено</div></div>
    <div class="card"><div class="n"><?= (int)$stats['metrika_sent'] ?></div><div class="l">В Метрику</div></div>
  </div>

  <h2>Оплаты</h2>
  <?php if (!$pays): ?>
    <p class="muted">Пока нет платежей.</p>
  <?php else: ?>
  <table>
    <thead>
      <tr>
        <th>Дата</th>
        <th>Клиент</th>
        <th>Сумма</th>
        <th>Эквайринг</th>
        <th>Чек</th>
        <th>Прибыль</th>
        <th>Статус</th>
        <th>Действия</th>
      </tr>
    </thead>
    <tbody>
    <?php foreach ($pays as $p):
        $succeeded = ($p['status'] ?? '') === 'succeeded';
        $hasIncome = isset($p['income_rubles']) && $p['income_rubles'] !== null && $p['income_rubles'] !== '';
        $hasFee = isset($p['fee_rubles']) && $p['fee_rubles'] !== null && $p['fee_rubles'] !== '';
        $hasReceipt = isset($p['receipt_fee_rubles']) && $p['receipt_fee_rubles'] !== null && $p['receipt_fee_rubles'] !== '';
        $rowProfit = null;
        if ($hasIncome) {
            $rowProfit = (float)$p['income_rubles'] - ($hasReceipt ? (float)$p['receipt_fee_rubles'] : 0.0);
        }
    ?>
      <tr class="<?= $succeeded ? 'succeeded' : '' ?>">
        <td data-label="Дата">
          <?= h((string)$p['created_at']) ?>
          <?php if (!empty($p['paid_at'])): ?><div class="meta">paid <?= h((string)$p['paid_at']) ?></div><?php endif; ?>
        </td>
        <td data-label="Клиент">
          <strong><?= h((string)$p['name']) ?></strong>
          <div class="meta"><?= h((string)$p['email']) ?><br><?= h((string)$p['phone']) ?></div>
        </td>
        <td data-label="Сумма"><?= h(money((int)$p['amount_rubles'])) ?></td>
        <td data-label="Эквайринг"><?= $hasFee ? h(money($p['fee_rubles'])) : '—' ?></td>
        <td data-label="Чек"><?= $hasReceipt ? h(money($p['receipt_fee_rubles'])) : '—' ?></td>
        <td data-label="Прибыль"><?= $rowProfit !== null ? h(money($rowProfit)) : '—' ?></td>
        <td data-label="Статус">
          <span class="pill"><?= h((string)$p['status']) ?></span>
          <?php if (!empty($p['metrika_sent'])): ?><div class="meta">metrika ✓</div><?php endif; ?>
          <div class="meta"><?= h((string)$p['yookassa_id']) ?></div>
        </td>
        <td data-label="Действия">
          <div class="actions">
            <form method="post" onsubmit="return confirm('Удалить платёж из базы? Заявка не удалится.');">
              <input type="hidden" name="csrf" value="<?= h(admin_csrf_token()) ?>">
              <input type="hidden" name="action" value="delete_payment">
              <input type="hidden" name="id" value="<?= (int)$p['id'] ?>">
              <button class="act btn-sq btn-del" type="submit" title="Удалить платёж"><span>❌</span></button>
            </form>
          </div>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>

<?php
admin_render_footer(false);
