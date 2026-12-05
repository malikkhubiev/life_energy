<?php

require_once __DIR__ . '/lib/admin.php';

$page = 'leads.php';
$admin = admin_boot($page);
$authed = $admin['authed'];
$flash = $admin['flash'];
$flashErr = $admin['flashErr'];

if ($authed && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    $id = (int)($_POST['id'] ?? 0);

    if ($action === 'delete' && $id > 0) {
        leads_delete($id);
        $flash = 'Заявка удалена';
    }

    if ($action === 'save_comment' && $id > 0) {
        $comment = (string)($_POST['admin_comment'] ?? '');
        if (leads_set_admin_comment($id, $comment)) {
            $_SESSION['leads_flash'] = 'Комментарий сохранён';
            header('Location: leads.php#lead-' . $id);
            exit;
        }
        $flashErr = 'Не удалось сохранить комментарий';
    }

    if ($action === 'convert' && $id > 0) {
        $lead = leads_get($id);
        if (!$lead) {
            $flashErr = 'Заявка не найдена';
        } elseif (($lead['status'] ?? '') === 'converted') {
            $flashErr = 'Конверсия уже отправлена';
        } else {
            $result = metrika_send_booked_meeting($lead);
            if (!empty($result['ok'])) {
                leads_mark_converted($id);
                $flash = 'Офлайн-конверсия booked_meeting отправлена';
            } else {
                $flashErr = $result['error'] ?? 'Ошибка Метрики';
            }
        }
    }
}

admin_render_head('Заявки');

if (!$authed) {
    admin_render_login($flashErr, 'Заявки');
    echo '</body></html>';
    exit;
}

$rows = [];
try {
    $rows = leads_list();
} catch (Throwable $e) {
    $flashErr = trim($flashErr . ' Не удалось загрузить заявки.');
    $rows = [];
}

$exportBounds = admin_export_bounds();
admin_render_shell_start(
    $page,
    '⚡ ссылка ЮKassa → 📋 скопировать → оплата → Метрика',
    $flash,
    $flashErr,
    $exportBounds
);
?>

  <h2>Заявки (<?= count($rows) ?>)</h2>
  <?php if (!$rows): ?>
    <p class="muted">Пока нет заявок. Если только что отправили форму — обновите страницу (после «Очистить БД» старые заявки удалены).</p>
  <?php else: ?>
  <table>
    <thead>
      <tr>
        <th>Дата</th>
        <th>Клиент</th>
        <th>Телефон</th>
        <th>Метки</th>
        <th>Комментарий</th>
        <th></th>
      </tr>
    </thead>
    <tbody>
    <?php foreach ($rows as $row):
        $converted = ($row['status'] ?? '') === 'converted';
        $tel = phone_tel((string)$row['phone']);
        $pay = payments_latest_for_lead((int)$row['id']);
        $hasLink = $pay
            && !empty($pay['confirmation_url'])
            && (string)$pay['status'] !== 'canceled'
            && (string)$pay['status'] !== 'cancelled';
        $paid = $pay && (string)($pay['status'] ?? '') === 'succeeded';
        $utmBits = array_filter([
            $row['utm_source'] ?? '',
            $row['utm_campaign'] ?? '',
            $row['utm_term'] ?? '',
        ]);
        $comment = (string)($row['admin_comment'] ?? '');
    ?>
      <tr class="<?= $converted ? 'converted' : '' ?>" id="lead-<?= (int)$row['id'] ?>">
        <td data-label="Дата">
          <?= h((string)$row['created_at']) ?>
          <?php if ($converted): ?><div class="meta">converted <?= h((string)$row['converted_at']) ?></div><?php endif; ?>
          <?php if ($paid): ?><div class="meta">paid</div><?php endif; ?>
        </td>
        <td data-label="Клиент">
          <strong><?= h((string)$row['name']) ?></strong>
          <div class="meta"><?= h((string)$row['email']) ?></div>
        </td>
        <td data-label="Телефон">
          <?php if ($tel): ?>
            <a class="tel" href="tel:<?= h($tel) ?>"><?= h((string)$row['phone']) ?></a>
          <?php else: ?>
            <?= h((string)$row['phone']) ?>
          <?php endif; ?>
        </td>
        <td data-label="Метки">
          <div class="meta">
            <?php if ($utmBits): ?>utm: <?= h(implode(' / ', $utmBits)) ?><br><?php endif; ?>
            <?php if (!empty($row['yclid'])): ?>yclid: <?= h((string)$row['yclid']) ?><br><?php endif; ?>
            <?php if (!empty($row['client_id'])): ?>cid: <?= h((string)$row['client_id']) ?><br><?php endif; ?>
            <?php if (!empty($row['visitor_key'])): ?>vid: <?= h((string)$row['visitor_key']) ?><?php endif; ?>
          </div>
        </td>
        <td data-label="Комментарий">
          <form method="post" class="comment-form">
            <input type="hidden" name="action" value="save_comment">
            <input type="hidden" name="id" value="<?= (int)$row['id'] ?>">
            <textarea name="admin_comment" placeholder="Почему не идём дальше…" maxlength="4000"><?= h($comment) ?></textarea>
            <button type="submit" class="btn-save" title="Сохранить комментарий">😊</button>
          </form>
        </td>
        <td data-label="Действия">
          <div class="actions" data-lead-id="<?= (int)$row['id'] ?>">
            <?php if ($paid): ?>
              <span class="paid-mark" title="Оплачено">💵</span>
            <?php elseif ($hasLink): ?>
              <button type="button" class="act btn-copy" data-copy="<?= h((string)$pay['confirmation_url']) ?>" title="Скопировать ссылку ЮKassa">📋</button>
            <?php else: ?>
              <button type="button" class="act btn-gen" title="Сгенерировать ссылку ЮKassa">⚡</button>
            <?php endif; ?>
            <form method="post" onsubmit="return confirm('Отправить booked_meeting в Метрику?');">
              <input type="hidden" name="action" value="convert">
              <input type="hidden" name="id" value="<?= (int)$row['id'] ?>">
              <button class="act btn-ok" type="submit" <?= $converted ? 'disabled' : '' ?> title="Конверсия">✓</button>
            </form>
            <form method="post" onsubmit="return confirm('Удалить заявку?');">
              <input type="hidden" name="action" value="delete">
              <input type="hidden" name="id" value="<?= (int)$row['id'] ?>">
              <button class="act btn-del" type="submit" title="Удалить">✗</button>
            </form>
          </div>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>

<?php
admin_render_footer(true);
