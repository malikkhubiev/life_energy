<?php

require_once __DIR__ . '/../lib/admin.php';

$page = 'leads.php';
$admin = admin_boot($page);
$authed = $admin['authed'];
$flash = $admin['flash'];
$flashErr = $admin['flashErr'];

if ($authed && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    $id = (int)($_POST['id'] ?? 0);

    if ($action !== '' && !admin_csrf_ok()) {
        $flashErr = 'Сессия устарела. Обновите страницу и повторите.';
    } elseif ($action === 'delete' && $id > 0) {
        leads_delete($id);
        $flash = 'Заявка удалена';
    } elseif ($action === 'save_comment' && $id > 0) {
        $comment = (string)($_POST['admin_comment'] ?? '');
        if (leads_set_admin_comment($id, $comment)) {
            $_SESSION['leads_flash'] = 'Комментарий сохранён';
            header('Location: leads.php#lead-' . $id);
            exit;
        }
        $flashErr = 'Не удалось сохранить комментарий';
    } elseif ($action === 'save_telemost' && $id > 0) {
        $url = (string)($_POST['telemost_url'] ?? '');
        if (leads_set_telemost_url($id, $url)) {
            $_SESSION['leads_flash'] = trim($url) === '' ? 'Ссылка Телемоста удалена' : 'Ссылка Телемоста сохранена';
            header('Location: leads.php#lead-' . $id);
            exit;
        }
        $flashErr = 'Некорректная ссылка Телемоста';
    } elseif ($action === 'convert' && $id > 0) {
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

require_once dirname(__DIR__) . '/lib/client_context.php';

$rows = [];
try {
    $rows = leads_list();
} catch (Throwable $e) {
    $flashErr = trim($flashErr . ' Не удалось загрузить заявки.');
    $rows = [];
}

$exportBounds = admin_export_bounds();
admin_render_shell_start($page, '', $flash, $flashErr, $exportBounds);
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
        <th>Телемост</th>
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
        $telemost = trim((string)($row['telemost_url'] ?? ''));
        $offlineLeft = $converted ? null : metrika_offline_days_left((string)($row['created_at'] ?? ''));
        $offlineLabel = $converted ? '' : metrika_offline_days_label((string)($row['created_at'] ?? ''));
        $deviceLine = client_context_label($row);
    ?>
      <tr class="<?= $converted ? 'converted' : '' ?>" id="lead-<?= (int)$row['id'] ?>">
        <td data-label="Дата">
          <?= h((string)$row['created_at']) ?>
          <?php if ($converted): ?><div class="meta">converted <?= h((string)$row['converted_at']) ?></div><?php endif; ?>
          <?php if ($paid): ?><div class="meta">paid</div><?php endif; ?>
          <?php if ($offlineLabel !== ''): ?>
            <div class="meta offline-left<?= ($offlineLeft !== null && $offlineLeft <= 3) ? ($offlineLeft <= 0 ? ' is-expired' : ' is-urgent') : '' ?>"
              title="Окно офлайн-конверсии Метрики — <?= (int)METRIKA_OFFLINE_WINDOW_DAYS ?> дней от заявки">
              <?= h($offlineLabel) ?>
            </div>
          <?php endif; ?>
          <?php if ($deviceLine !== ''): ?>
            <div class="meta"><?= h($deviceLine) ?></div>
          <?php endif; ?>
        </td>
        <td data-label="Клиент">
          <strong><?= h((string)$row['name']) ?></strong>
          <div class="meta"><?= h((string)$row['email']) ?></div>
          <?php if (!empty($row['consent_pd'])): ?>
            <div class="meta">ПДн ✓ <?= h((string)($row['consent_pd_at'] ?? '')) ?><?php if (!empty($row['consent_version'])): ?> · v<?= h((string)$row['consent_version']) ?><?php endif; ?></div>
          <?php else: ?>
            <div class="meta">ПДн: нет отметки</div>
          <?php endif; ?>
          <?php if (!empty($row['analytics_consent'])): ?>
            <div class="meta">аналитика ✓</div>
          <?php endif; ?>
          <?php if (!empty($row['consent_marketing'])): ?>
            <div class="meta">рассылка ✓</div>
          <?php endif; ?>
        </td>
        <td data-label="Телефон">
          <?php if ($tel): ?>
            <a class="tel" href="tel:<?= h($tel) ?>"><?= h((string)$row['phone']) ?></a>
          <?php else: ?>
            <?= h((string)$row['phone']) ?>
          <?php endif; ?>
        </td>
        <td data-label="Телемост">
          <div class="telemost-box<?= $telemost === '' ? ' is-editing' : '' ?>">
            <?php if ($telemost !== ''): ?>
              <div class="telemost-view">
                <a class="act btn-sq btn-join" href="<?= h($telemost) ?>" target="_blank" rel="noopener noreferrer" title="Открыть Телемост"><span>🚀</span></a>
                <button type="button" class="act btn-sq btn-edit telemost-edit" title="Изменить ссылку"><span>✏️</span></button>
              </div>
            <?php endif; ?>
            <form method="post" class="telemost-form<?= $telemost !== '' ? ' is-edit-only' : '' ?>">
              <?= admin_csrf_field() ?>
              <input type="hidden" name="action" value="save_telemost">
              <input type="hidden" name="id" value="<?= (int)$row['id'] ?>">
              <input type="url" name="telemost_url" value="<?= h($telemost) ?>"
                placeholder="https://telemost.yandex.ru/j/…" maxlength="512"
                <?= $telemost === '' ? 'required' : '' ?>>
              <button type="submit" class="act btn-sq btn-save" title="Сохранить ссылку"><span>✅</span></button>
            </form>
          </div>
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
            <?= admin_csrf_field() ?>
            <input type="hidden" name="action" value="save_comment">
            <input type="hidden" name="id" value="<?= (int)$row['id'] ?>">
            <textarea name="admin_comment" placeholder="Почему не идём дальше…" maxlength="4000"><?= h($comment) ?></textarea>
            <button type="submit" class="act btn-sq btn-save" title="Сохранить комментарий"><span>✅</span></button>
          </form>
        </td>
        <td data-label="Действия">
          <div class="actions" data-lead-id="<?= (int)$row['id'] ?>">
            <?php if ($paid): ?>
              <span class="paid-mark" title="Оплачено">💵</span>
            <?php elseif ($hasLink): ?>
              <button type="button" class="act btn-sq btn-copy" data-copy="<?= h((string)$pay['confirmation_url']) ?>" title="Скопировать ссылку ЮKassa"><span>📋</span></button>
            <?php else: ?>
              <button type="button" class="act btn-sq btn-gen" title="Сгенерировать ссылку ЮKassa"><span>💎</span></button>
            <?php endif; ?>
            <?php if (!$converted):
                $convertTitle = 'Конверсия';
                if ($offlineLeft !== null) {
                    $convertTitle .= $offlineLeft <= 0
                        ? ' (окно офлайн истекло)'
                        : ' (офлайн: ' . $offlineLeft . ' дн.)';
                }
                $convertConfirm = ($offlineLeft !== null && $offlineLeft <= 0)
                    ? 'Окно офлайн-конверсии уже истекло (21 день). Всё равно отправить booked_meeting в Метрику?'
                    : 'Отправить booked_meeting в Метрику?';
            ?>
              <form method="post" onsubmit="return confirm(<?= json_encode($convertConfirm, JSON_UNESCAPED_UNICODE) ?>);">
                <?= admin_csrf_field() ?>
                <input type="hidden" name="action" value="convert">
                <input type="hidden" name="id" value="<?= (int)$row['id'] ?>">
                <button class="act btn-sq btn-ok<?= ($offlineLeft !== null && $offlineLeft <= 0) ? ' is-expired' : '' ?>" type="submit" title="<?= h($convertTitle) ?>"><span>🤍</span></button>
              </form>
            <?php endif; ?>
            <form method="post" onsubmit="return confirm('Удалить заявку?');">
              <?= admin_csrf_field() ?>
              <input type="hidden" name="action" value="delete">
              <input type="hidden" name="id" value="<?= (int)$row['id'] ?>">
              <button class="act btn-sq btn-del" type="submit" title="Удалить"><span>❌</span></button>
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
