<?php

require_once __DIR__ . '/../lib/admin.php';

$page = 'quiz.php';
$admin = admin_boot($page);
$authed = $admin['authed'];
$flash = $admin['flash'];
$flashErr = $admin['flashErr'];

if ($authed && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    $id = (int)($_POST['id'] ?? 0);

    if ($action !== '' && !admin_csrf_ok()) {
        $flashErr = 'Сессия устарела. Обновите страницу и повторите.';
    } elseif ($action === 'convert_quiz' && $id > 0) {
        $lead = quiz_leads_get($id);
        if (!$lead) {
            $flashErr = 'Квиз-лид не найден';
        } elseif (!empty($lead['conversion_sent'])) {
            $flashErr = 'Конверсия quiz_to_site уже отправлена';
        } else {
            $meeting = leads_find_by_email((string)($lead['email'] ?? ''));
            $lead['meeting'] = $meeting;
            $lead['has_meeting'] = $meeting !== null;
            $payload = quiz_leads_conversion_payload($lead);
            $result = metrika_send_quiz_to_site($payload);
            if (!empty($result['ok'])) {
                quiz_leads_mark_conversion_sent($id, true);
                $_SESSION['leads_flash'] = 'Офлайн-конверсия quiz_to_site отправлена';
                header('Location: quiz.php#quiz-' . $id);
                exit;
            }
            $err = (string)($result['error'] ?? 'Ошибка Метрики');
            quiz_leads_mark_conversion_sent($id, false, $err);
            $flashErr = $err;
        }
    } elseif ($action === 'delete_quiz' && $id > 0) {
        if (quiz_leads_delete($id)) {
            $_SESSION['leads_flash'] = 'Заявка квиза удалена';
            header('Location: quiz.php');
            exit;
        }
        $flashErr = 'Не удалось удалить заявку квиза';
    }
}

admin_render_head('Заявки с квизов');

if (!$authed) {
    admin_render_login($flashErr, 'Заявки с квизов');
    echo '</body></html>';
    exit;
}

$rows = [];
try {
    $rows = quiz_leads_list_admin();
} catch (Throwable $e) {
    $flashErr = trim($flashErr . ' Не удалось загрузить квиз-лиды.');
    $rows = [];
}

$withMeeting = [];
$withoutMeeting = [];
foreach ($rows as $row) {
    if (!empty($row['has_meeting'])) {
        $withMeeting[] = $row;
    } else {
        $withoutMeeting[] = $row;
    }
}

$exportBounds = admin_export_bounds();
admin_render_shell_start($page, '', $flash, $flashErr, $exportBounds);

/**
 * @param list<array<string,mixed>> $list
 */
function admin_quiz_render_table(array $list, string $emptyText): void
{
    if (!$list) {
        echo '<p class="muted">' . h($emptyText) . '</p>';
        return;
    }
    ?>
  <table>
    <thead>
      <tr>
        <th>Дата квиза</th>
        <th>Email / профиль</th>
        <th>Заявка / переход</th>
        <th>Метки</th>
        <th></th>
      </tr>
    </thead>
    <tbody>
    <?php foreach ($list as $row):
        $id = (int)($row['id'] ?? 0);
        $sent = !empty($row['conversion_sent']);
        $meeting = is_array($row['meeting'] ?? null) ? $row['meeting'] : null;
        $clicked = trim((string)($row['clicked_site_at'] ?? ''));
        $payload = quiz_leads_conversion_payload($row);
        $hasAttr = $payload['yclid'] !== '' || $payload['client_id'] !== '';
        $offlineLeft = $sent ? null : metrika_offline_days_left((string)($row['created_at'] ?? ''));
        $offlineLabel = $sent ? '' : metrika_offline_days_label((string)($row['created_at'] ?? ''));
        $utmBits = array_filter([
            $row['utm_source'] ?? '',
            $row['utm_campaign'] ?? '',
            $row['utm_term'] ?? '',
        ]);
        $convErr = trim((string)($row['conversion_error'] ?? ''));
    ?>
      <tr class="<?= $sent ? 'converted' : '' ?>" id="quiz-<?= $id ?>">
        <td data-label="Дата квиза">
          <?= h((string)($row['created_at'] ?? '')) ?>
          <?php if ($sent): ?>
            <div class="meta">quiz_to_site <?= h((string)($row['conversion_sent_at'] ?? '')) ?></div>
          <?php endif; ?>
          <?php if ($offlineLabel !== ''): ?>
            <div class="meta offline-left<?= ($offlineLeft !== null && $offlineLeft <= 3) ? ($offlineLeft <= 0 ? ' is-expired' : ' is-urgent') : '' ?>"
              title="Окно офлайн-конверсии Метрики — <?= (int)METRIKA_OFFLINE_WINDOW_DAYS ?> дней от почты квиза">
              <?= h($offlineLabel) ?>
            </div>
          <?php endif; ?>
        </td>
        <td data-label="Email / профиль">
          <strong><?= h((string)($row['email'] ?? '')) ?></strong>
          <?php if (!empty($row['primary_profile'])): ?>
            <div class="meta"><?= h((string)$row['primary_profile']) ?></div>
          <?php endif; ?>
          <?php if (!empty($row['secondary_profile'])): ?>
            <div class="meta">+ <?= h((string)$row['secondary_profile']) ?></div>
          <?php endif; ?>
          <?php if (!empty($row['consent_marketing'])): ?>
            <div class="meta">рассылка ✓</div>
          <?php endif; ?>
        </td>
        <td data-label="Заявка / переход">
          <?php if ($meeting): ?>
            <div><strong><?= h((string)($meeting['name'] ?? '')) ?></strong></div>
            <div class="meta"><?= h((string)($meeting['phone'] ?? '')) ?></div>
            <div class="meta">заявка #<?= (int)$meeting['id'] ?> · <?= h((string)($meeting['created_at'] ?? '')) ?></div>
            <div class="meta"><a href="leads.php#lead-<?= (int)$meeting['id'] ?>">открыть в заявках →</a></div>
          <?php else: ?>
            <div class="meta">заявки на встречу нет</div>
          <?php endif; ?>
          <?php if ($clicked !== ''): ?>
            <div><strong style="color:#1f6b3a">Перешёл на сайт</strong></div>
            <div class="meta"><?= h($clicked) ?></div>
          <?php else: ?>
            <div class="meta">переход на сайт: нет</div>
          <?php endif; ?>
        </td>
        <td data-label="Метки">
          <div class="meta">
            <?php if ($utmBits): ?>utm: <?= h(implode(' / ', $utmBits)) ?><br><?php endif; ?>
            <?php if ($payload['yclid'] !== ''): ?>yclid: <?= h($payload['yclid']) ?><br><?php endif; ?>
            <?php if ($payload['client_id'] !== ''): ?>cid: <?= h($payload['client_id']) ?><br><?php endif; ?>
            <?php if (!$hasAttr): ?><span style="color:#a33">нет yclid/cid</span><?php endif; ?>
            <?php if ($convErr !== '' && !$sent): ?><br><span style="color:#a33"><?= h($convErr) ?></span><?php endif; ?>
          </div>
        </td>
        <td data-label="Конверсия">
          <div class="actions">
            <?php if ($sent): ?>
              <span class="paid-mark" title="quiz_to_site отправлена">✓</span>
            <?php else:
                $convertTitle = 'Отправить quiz_to_site';
                if (!$hasAttr) {
                    $convertTitle = 'Нет yclid/ClientID — конверсию не к чему привязать';
                } elseif ($offlineLeft !== null) {
                    $convertTitle .= $offlineLeft <= 0
                        ? ' (окно офлайн истекло)'
                        : ' (офлайн: ' . $offlineLeft . ' дн.)';
                }
                $convertConfirm = !$hasAttr
                    ? 'Нет yclid и ClientID. Всё равно попробовать отправить quiz_to_site?'
                    : (($offlineLeft !== null && $offlineLeft <= 0)
                        ? 'Окно офлайн-конверсии уже истекло (21 день). Всё равно отправить quiz_to_site в Метрику?'
                        : 'Отправить офлайн-конверсию quiz_to_site в Метрику?');
            ?>
              <form method="post" onsubmit="return confirm(<?= json_encode($convertConfirm, JSON_UNESCAPED_UNICODE) ?>);">
                <?= admin_csrf_field() ?>
                <input type="hidden" name="action" value="convert_quiz">
                <input type="hidden" name="id" value="<?= $id ?>">
                <button class="act btn-sq btn-ok<?= ($offlineLeft !== null && $offlineLeft <= 0) ? ' is-expired' : '' ?>" type="submit" title="<?= h($convertTitle) ?>"><span>✓</span></button>
              </form>
            <?php endif; ?>
            <form method="post" onsubmit="return confirm('Удалить заявку квиза?');">
              <?= admin_csrf_field() ?>
              <input type="hidden" name="action" value="delete_quiz">
              <input type="hidden" name="id" value="<?= $id ?>">
              <button class="act btn-sq btn-del" type="submit" title="Удалить"><span>❌</span></button>
            </form>
          </div>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
    <?php
}
?>

  <h2>Отправили заявку на встречу (<?= count($withMeeting) ?>)</h2>
  <p class="muted">Почта квиза совпала с заявкой в «Заявки». Галочка — офлайн <code>quiz_to_site</code> в Метрику (ты решаешь, когда слать).</p>
  <?php admin_quiz_render_table($withMeeting, 'Пока никого: квиз есть, но заявки на встречу с той же почтой нет.'); ?>

  <h2>Пока без заявки (<?= count($withoutMeeting) ?>)</h2>
  <p class="muted">Оставили почту в квизе, форму встречи ещё не отправили. Конверсию всё равно можно отметить вручную.</p>
  <?php admin_quiz_render_table($withoutMeeting, 'Пусто — все с квиза уже оставили заявку, либо квиз-лидов ещё нет.'); ?>

<?php
admin_render_footer(false);
