<?php

session_start();

require_once __DIR__ . '/lib/storage.php';
require_once __DIR__ . '/lib/payments.php';
require_once __DIR__ . '/lib/metrika.php';
require_once __DIR__ . '/lib/yookassa.php';
require_once __DIR__ . '/lib/visitors.php';

$cfg = app_config();
$password = (string)$cfg['admin_password'];
$flash = '';
$flashErr = '';

if (isset($_GET['logout'])) {
    $_SESSION = [];
    session_destroy();
    header('Location: leads.php');
    exit;
}

if (isset($_POST['login_password'])) {
    if (hash_equals($password, (string)$_POST['login_password'])) {
        $_SESSION['leads_auth'] = true;
        header('Location: leads.php');
        exit;
    }
    $flashErr = 'Неверный пароль';
}

$authed = !empty($_SESSION['leads_auth']);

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

    if ($action === 'sync_fees') {
        try {
            $sync = payments_sync_fees_from_yookassa(50);
            $msg = 'Комиссии ЮKassa: обновлено ' . (int)$sync['updated'];
            if (!empty($sync['skipped'])) {
                $msg .= ', пропущено ' . (int)$sync['skipped'];
            }
            if (!empty($sync['errors'])) {
                $msg .= '. ' . implode('; ', array_slice($sync['errors'], 0, 3));
            }
            $_SESSION['leads_flash'] = $msg;
            header('Location: leads.php');
            exit;
        } catch (Throwable $e) {
            $flashErr = 'Не удалось синхронизировать комиссии с ЮKassa';
        }
    }

    if ($action === 'wipe_db') {
        $confirm = trim((string)($_POST['confirm_text'] ?? ''));
        if ($confirm !== 'ОЧИСТИТЬ') {
            $flashErr = 'Для очистки введите ОЧИСТИТЬ в модалке';
        } else {
            try {
                db_wipe_all();
                $_SESSION['leads_flash'] = 'База очищена: leads, payments, visitors';
                header('Location: leads.php');
                exit;
            } catch (Throwable $e) {
                $flashErr = 'Не удалось очистить БД';
            }
        }
    }
}

if ($authed && isset($_GET['export']) && (string)$_GET['export'] === 'csv') {
    $bounds = visitors_export_date_bounds();
    $from = (string)($_GET['from'] ?? $bounds['min']);
    $to = (string)($_GET['to'] ?? $bounds['max']);
    if ($from < $bounds['min']) {
        $from = $bounds['min'];
    }
    if ($to > $bounds['max']) {
        $to = $bounds['max'];
    }
    if ($from > $to) {
        $tmp = $from;
        $from = $to;
        $to = $tmp;
    }

    $rows = visitors_export_rows($from, $to);
    $filename = 'funnel_' . $from . '_' . $to . '.csv';
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Cache-Control: no-store');

    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, [
        'visitor_key',
        'first_seen',
        'last_seen',
        'dwell_sec',
        'first_landing',
        'last_landing',
        'hit_programma',
        'hit_komu',
        'hit_faq',
        'hit_offer',
        'hit_privacy',
        'hit_consent',
        'scroll_principle_at',
        'scroll_problem_at',
        'scroll_invite_at',
        'scroll_stages_at',
        'scroll_format_at',
        'scroll_book_at',
        'hit_vstrecha',
        'touched_form',
        'lead_id',
        'lead_at',
        'name',
        'email',
        'phone',
        'status',
        'paid',
        'paid_at',
        'amount',
        'admin_comment',
        'utm_source',
        'utm_medium',
        'utm_campaign',
        'utm_content',
        'utm_term',
    ], ';');
    foreach ($rows as $r) {
        $paid = (($r['pay_status'] ?? '') === 'succeeded') ? 1 : 0;
        fputcsv($out, [
            $r['visitor_key'] ?? '',
            $r['first_seen'] ?? '',
            $r['last_seen'] ?? '',
            (int)($r['max_dwell_sec'] ?? 0),
            $r['first_landing'] ?? '',
            $r['last_landing'] ?? '',
            (int)($r['hit_programma'] ?? 0),
            (int)($r['hit_komu'] ?? 0),
            (int)($r['hit_faq'] ?? 0),
            (int)($r['hit_offer'] ?? 0),
            (int)($r['hit_privacy'] ?? 0),
            (int)($r['hit_consent'] ?? 0),
            $r['scroll_principle_at'] ?? '',
            $r['scroll_problem_at'] ?? '',
            $r['scroll_invite_at'] ?? '',
            $r['scroll_stages_at'] ?? '',
            $r['scroll_format_at'] ?? '',
            $r['scroll_book_at'] ?? '',
            (int)($r['hit_vstrecha'] ?? 0),
            (int)($r['touched_form'] ?? 0),
            $r['lead_id'] ?? '',
            $r['lead_at'] ?? '',
            $r['lead_name'] ?? '',
            $r['lead_email'] ?? '',
            $r['lead_phone'] ?? '',
            $r['lead_status'] ?? '',
            $paid,
            $r['paid_at'] ?? '',
            $paid ? (int)($r['amount_rubles'] ?? 0) : '',
            $r['admin_comment'] ?? '',
            $r['utm_source'] ?? '',
            $r['utm_medium'] ?? '',
            $r['utm_campaign'] ?? '',
            $r['utm_content'] ?? '',
            $r['utm_term'] ?? '',
        ], ';');
    }
    fclose($out);
    exit;
}

if ($authed && !empty($_SESSION['leads_flash'])) {
    $flash = (string)$_SESSION['leads_flash'];
    unset($_SESSION['leads_flash']);
}

function h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function phone_tel(string $phone): string
{
    $d = preg_replace('/\D+/', '', $phone) ?: '';
    if ($d === '') {
        return '';
    }
    if ($d[0] === '8' && strlen($d) === 11) {
        $d = '7' . substr($d, 1);
    }
    return '+' . $d;
}

function money($n): string
{
    $v = (float)$n;
    if (abs($v - round($v)) < 0.001) {
        return number_format((int)round($v), 0, '', ' ') . ' ₽';
    }
    return number_format($v, 2, ',', ' ') . ' ₽';
}

?><!doctype html>
<html lang="ru">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title>Воронка — Верни себе себя</title>
<style>
  :root { color-scheme: light; }
  * { box-sizing: border-box; }
  body {
    margin: 0;
    font-family: Manrope, Segoe UI, sans-serif;
    background: #f7f4ef;
    color: #161411;
    padding: 24px;
  }
  h1 { font-family: Georgia, "Cormorant Garamond", serif; font-weight: 500; margin: 0 0 8px; }
  h2 { font-size: 18px; margin: 28px 0 12px; }
  .top { display: flex; justify-content: space-between; align-items: baseline; gap: 16px; margin-bottom: 20px; flex-wrap: wrap; }
  .muted { color: #6a635a; font-size: 14px; }
  .flash { padding: 12px 14px; margin-bottom: 14px; background: #e7f3e7; border: 1px solid #b7d7b7; }
  .flash.err { background: #f8e8e6; border-color: #e0b4ae; }
  .login {
    max-width: 360px; margin: 12vh auto; background: #fff; padding: 28px;
    border: 1px solid #e4ddd2;
  }
  .login input {
    width: 100%; padding: 12px 14px; border: 1px solid #cfc6b8; font: inherit; margin: 12px 0 16px;
  }
  .login button, .act {
    border: 0; background: #161411; color: #f7f1e8; padding: 10px 16px; font: inherit; cursor: pointer;
  }
  .funnel {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(140px, 1fr));
    gap: 10px;
    margin-bottom: 18px;
  }
  .funnel-row-title {
    font-size: 12px; color: #6a635a; text-transform: uppercase; letter-spacing: .06em;
    margin: 0 0 8px;
  }
  .funnel .card {
    background: #fff;
    border: 1px solid #e4ddd2;
    padding: 14px 16px;
  }
  .funnel .n { font-size: 28px; font-weight: 600; line-height: 1.1; }
  .funnel .l { font-size: 12px; color: #6a635a; text-transform: uppercase; letter-spacing: .06em; margin-top: 6px; }
  table { width: 100%; border-collapse: collapse; background: #fff; border: 1px solid #e4ddd2; }
  th, td { text-align: left; padding: 10px 12px; border-bottom: 1px solid #efe9e0; vertical-align: top; font-size: 14px; }
  th { font-size: 12px; text-transform: uppercase; letter-spacing: .06em; color: #6a635a; background: #faf8f4; }
  tr.converted, tr.succeeded { opacity: .7; }
  .actions { display: flex; gap: 8px; white-space: nowrap; flex-wrap: wrap; }
  .actions form { display: inline; margin: 0; }
  .btn-ok { background: #1f6b3a; }
  .btn-del { background: #8a2f2f; }
  .btn-gen { background: #6b4a1f; }
  .btn-copy { background: #2c4a6e; }
  .btn-wipe { background: transparent; color: #8a2f2f; border: 1px solid #e0b4ae; padding: 8px 12px; font: inherit; cursor: pointer; }
  .btn-export { background: transparent; color: #161411; border: 1px solid #cfc6b8; padding: 8px 12px; font: inherit; cursor: pointer; }
  .top-actions { display: flex; gap: 12px; align-items: center; flex-wrap: wrap; }
  .btn-ok:disabled, .btn-del:disabled { opacity: .4; cursor: default; }
  .modal-backdrop {
    position: fixed; inset: 0; background: rgba(22,20,17,.45);
    display: none; align-items: center; justify-content: center; padding: 20px; z-index: 50;
  }
  .modal-backdrop.is-open { display: flex; }
  .modal {
    width: 100%; max-width: 420px; background: #fff; border: 1px solid #e4ddd2; padding: 22px;
  }
  .modal h3 { margin: 0 0 10px; font-family: Georgia, "Cormorant Garamond", serif; font-weight: 500; font-size: 26px; }
  .modal p { color: #6a635a; font-size: 14px; line-height: 1.55; margin: 0 0 14px; }
  .modal input {
    width: 100%; padding: 12px 14px; border: 1px solid #cfc6b8; font: inherit; margin-bottom: 14px;
  }
  .modal-actions { display: flex; gap: 10px; justify-content: flex-end; flex-wrap: wrap; }
  .modal-actions .cancel { background: #efe9e0; color: #161411; border: 0; padding: 10px 16px; font: inherit; cursor: pointer; }
  .modal-actions .danger { background: #8a2f2f; color: #fff; border: 0; padding: 10px 16px; font: inherit; cursor: pointer; }
  a.tel { color: #161411; font-weight: 600; }
  .meta { font-size: 12px; color: #6a635a; line-height: 1.45; }
  .pill { display: inline-block; padding: 2px 8px; border: 1px solid #d9d0c3; font-size: 12px; }
  .export-fields { display: flex; flex-wrap: wrap; gap: 12px; margin-bottom: 14px; }
  .export-fields label { display: flex; flex-direction: column; gap: 6px; flex: 1; min-width: 140px; font-size: 12px; color: #6a635a; text-transform: uppercase; letter-spacing: .06em; }
  .export-fields input[type=date] { padding: 10px 12px; border: 1px solid #cfc6b8; font: inherit; color: #161411; }
  .comment-form { margin-top: 8px; display: flex; flex-direction: column; gap: 6px; max-width: 320px; }
  .comment-form textarea {
    width: 100%; min-height: 56px; resize: vertical; padding: 8px 10px;
    border: 1px solid #cfc6b8; font: inherit; font-size: 13px;
  }
  .comment-form button { align-self: flex-start; }
  .btn-save { background: #4a5a3a; }
  @media (max-width: 800px) {
    table, thead, tbody, th, td, tr { display: block; }
    thead { display: none; }
    tr { border-bottom: 8px solid #f7f4ef; }
    td { border: 0; padding: 6px 12px; }
    td::before { content: attr(data-label); display: block; font-size: 11px; color: #6a635a; text-transform: uppercase; letter-spacing: .06em; margin-bottom: 2px; }
  }
</style>
</head>
<body>
<?php if (!$authed): ?>
  <div class="login">
    <h1>Воронка</h1>
    <p class="muted">Заявки и оплаты</p>
    <?php if ($flashErr): ?><div class="flash err"><?= h($flashErr) ?></div><?php endif; ?>
    <form method="post">
      <input type="password" name="login_password" placeholder="Пароль" required autofocus>
      <button type="submit">Войти</button>
    </form>
  </div>
<?php else:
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
    $traffic = [
        'unique' => 0,
        'dwell_10' => 0,
        'dwell_60' => 0,
        'vstrecha' => 0,
        'vstrecha_pct' => 0,
        'form' => 0,
        'form_pct' => 0,
        'dwell_10_pct' => 0,
        'dwell_60_pct' => 0,
        'programma' => 0,
        'programma_pct' => 0,
        'komu' => 0,
        'komu_pct' => 0,
        'faq' => 0,
        'faq_pct' => 0,
        'offer' => 0,
        'offer_pct' => 0,
        'privacy' => 0,
        'privacy_pct' => 0,
        'consent' => 0,
        'consent_pct' => 0,
        'scroll_principle' => 0,
        'scroll_principle_pct' => 0,
        'scroll_problem' => 0,
        'scroll_problem_pct' => 0,
        'scroll_invite' => 0,
        'scroll_invite_pct' => 0,
        'scroll_stages' => 0,
        'scroll_stages_pct' => 0,
        'scroll_format' => 0,
        'scroll_format_pct' => 0,
        'scroll_book' => 0,
        'scroll_book_pct' => 0,
    ];
    $rows = [];
    $pays = [];
    $exportBounds = ['min' => date('Y-m-d'), 'max' => date('Y-m-d')];
    try {
        $stats = array_merge($stats, funnel_stats());
    } catch (Throwable $e) {
        $flashErr = trim($flashErr . ' Ошибка статистики продаж.');
    }
    try {
        $traffic = array_merge($traffic, traffic_stats());
    } catch (Throwable $e) {
        $flashErr = trim($flashErr . ' Ошибка статистики трафика.');
    }
    try {
        $exportBounds = visitors_export_date_bounds();
    } catch (Throwable $e) {
    }
    try {
        $rows = leads_list();
    } catch (Throwable $e) {
        $flashErr = trim($flashErr . ' Не удалось загрузить заявки.');
        $rows = [];
    }
    try {
        $pays = payments_list();
    } catch (Throwable $e) {
        $pays = [];
    }
?>
  <div class="top">
    <div>
      <h1>Воронка</h1>
      <p class="muted">⚡ сгенерировать ссылку ЮKassa → 📋 скопировать → она платит → Метрика</p>
    </div>
    <div class="top-actions">
      <button type="button" class="btn-export" id="export-open">Скачать CSV</button>
      <button type="button" class="btn-wipe" id="wipe-open">Очистить БД</button>
      <a class="muted" href="?logout=1">Выйти</a>
    </div>
  </div>

  <div class="modal-backdrop" id="export-modal" role="dialog" aria-modal="true" aria-labelledby="export-title">
    <div class="modal">
      <h3 id="export-title">Скачать CSV</h3>
      <p>Одна строка на человека: скроллы, страницы, заявка, оплата, комментарий. Диапазон — по дате первого визита.</p>
      <form method="get" action="leads.php" id="export-form">
        <input type="hidden" name="export" value="csv">
        <div class="export-fields">
          <label>С
            <input type="date" name="from" required
              min="<?= h($exportBounds['min']) ?>"
              max="<?= h($exportBounds['max']) ?>"
              value="<?= h($exportBounds['min']) ?>">
          </label>
          <label>По
            <input type="date" name="to" required
              min="<?= h($exportBounds['min']) ?>"
              max="<?= h($exportBounds['max']) ?>"
              value="<?= h($exportBounds['max']) ?>">
          </label>
        </div>
        <div class="modal-actions">
          <button type="button" class="cancel" id="export-cancel">Отмена</button>
          <button type="submit" class="act">Скачать</button>
        </div>
      </form>
    </div>
  </div>

  <div class="modal-backdrop" id="wipe-modal" role="dialog" aria-modal="true" aria-labelledby="wipe-title">
    <div class="modal">
      <h3 id="wipe-title">Очистить базу?</h3>
      <p>Будут удалены <strong>все</strong> заявки, оплаты и визиты (<code>leads</code>, <code>payments</code>, <code>visitors</code>). Это необратимо.</p>
      <p>Для подтверждения введите <strong>ОЧИСТИТЬ</strong>:</p>
      <form method="post" id="wipe-form">
        <input type="hidden" name="action" value="wipe_db">
        <input type="text" name="confirm_text" id="wipe-confirm" autocomplete="off" placeholder="ОЧИСТИТЬ">
        <div class="modal-actions">
          <button type="button" class="cancel" id="wipe-cancel">Отмена</button>
          <button type="submit" class="danger" id="wipe-submit" disabled>Очистить всё</button>
        </div>
      </form>
    </div>
  </div>

  <?php if ($flash): ?><div class="flash"><?= h($flash) ?></div><?php endif; ?>
  <?php if ($flashErr): ?><div class="flash err"><?= h($flashErr) ?></div><?php endif; ?>

  <h2>Трафик (уникальные)</h2>
  <p class="funnel-row-title">Внимание</p>
  <div class="funnel">
    <div class="card"><div class="n"><?= (int)$traffic['unique'] ?></div><div class="l">Зашли на сайт</div></div>
    <div class="card">
      <div class="n"><?= (int)$traffic['dwell_10'] ?></div>
      <div class="l">&gt; 10 сек · <?= h((string)$traffic['dwell_10_pct']) ?>%</div>
    </div>
    <div class="card">
      <div class="n"><?= (int)$traffic['dwell_60'] ?></div>
      <div class="l">&gt; 60 сек · <?= h((string)$traffic['dwell_60_pct']) ?>%</div>
    </div>
  </div>

  <p class="funnel-row-title">Скроллы и воронка</p>
  <div class="funnel">
    <div class="card">
      <div class="n"><?= (int)$traffic['scroll_principle'] ?></div>
      <div class="l">Почему советы не работают · <?= h((string)$traffic['scroll_principle_pct']) ?>%</div>
    </div>
    <div class="card">
      <div class="n"><?= (int)$traffic['scroll_problem'] ?></div>
      <div class="l">Узнавание · <?= h((string)$traffic['scroll_problem_pct']) ?>%</div>
    </div>
    <div class="card">
      <div class="n"><?= (int)$traffic['scroll_invite'] ?></div>
      <div class="l">Приглашение · <?= h((string)$traffic['scroll_invite_pct']) ?>%</div>
    </div>
    <div class="card">
      <div class="n"><?= (int)$traffic['vstrecha'] ?></div>
      <div class="l">Личная встреча · <?= h((string)$traffic['vstrecha_pct']) ?>%</div>
    </div>
    <div class="card">
      <div class="n"><?= (int)$traffic['scroll_stages'] ?></div>
      <div class="l">Как проходит встреча · <?= h((string)$traffic['scroll_stages_pct']) ?>%</div>
    </div>
    <div class="card">
      <div class="n"><?= (int)$traffic['scroll_format'] ?></div>
      <div class="l">Формат · <?= h((string)$traffic['scroll_format_pct']) ?>%</div>
    </div>
    <div class="card">
      <div class="n"><?= (int)$traffic['scroll_book'] ?></div>
      <div class="l">Запись · <?= h((string)$traffic['scroll_book_pct']) ?>%</div>
    </div>
    <div class="card">
      <div class="n"><?= (int)$traffic['form'] ?></div>
      <div class="l">Кликнули форму · <?= h((string)$traffic['form_pct']) ?>%</div>
    </div>
  </div>

  <p class="funnel-row-title">Доп. страницы</p>
  <div class="funnel">
    <div class="card">
      <div class="n"><?= (int)$traffic['programma'] ?></div>
      <div class="l">Программа · <?= h((string)$traffic['programma_pct']) ?>%</div>
    </div>
    <div class="card">
      <div class="n"><?= (int)$traffic['komu'] ?></div>
      <div class="l">Кому подходит · <?= h((string)$traffic['komu_pct']) ?>%</div>
    </div>
    <div class="card">
      <div class="n"><?= (int)$traffic['faq'] ?></div>
      <div class="l">FAQ · <?= h((string)$traffic['faq_pct']) ?>%</div>
    </div>
    <div class="card">
      <div class="n"><?= (int)$traffic['offer'] ?></div>
      <div class="l">Оферта · <?= h((string)$traffic['offer_pct']) ?>%</div>
    </div>
    <div class="card">
      <div class="n"><?= (int)$traffic['privacy'] ?></div>
      <div class="l">Политика ПДн · <?= h((string)$traffic['privacy_pct']) ?>%</div>
    </div>
    <div class="card">
      <div class="n"><?= (int)$traffic['consent'] ?></div>
      <div class="l">Согласие на обработку · <?= h((string)$traffic['consent_pct']) ?>%</div>
    </div>
  </div>

  <h2>Продажи</h2>
  <div class="funnel">
    <div class="card"><div class="n"><?= (int)$stats['leads_total'] ?></div><div class="l">Заявки</div></div>
    <div class="card"><div class="n"><?= (int)$stats['leads_new'] ?></div><div class="l">Новые</div></div>
    <div class="card"><div class="n"><?= (int)$stats['pay_pending'] ?></div><div class="l">Ждут оплату</div></div>
    <div class="card"><div class="n"><?= (int)$stats['pay_succeeded'] ?></div><div class="l">Оплачено</div></div>
    <div class="card"><div class="n"><?= (int)$stats['metrika_sent'] ?></div><div class="l">В Метрику</div></div>
  </div>

  <p class="funnel-row-title">Деньги (ЮKassa)</p>
  <div class="funnel">
    <div class="card"><div class="n"><?= h(money($stats['revenue'])) ?></div><div class="l">Выручка (оплатили)</div></div>
    <div class="card"><div class="n"><?= h(money($stats['fees'])) ?></div><div class="l">Эквайринг + НДС</div></div>
    <div class="card"><div class="n"><?= h(money($stats['receipt_fees'])) ?></div><div class="l">Чеки ~1% (СБП 1,5%)</div></div>
    <div class="card"><div class="n"><?= h(money($stats['income'])) ?></div><div class="l">После эквайринга</div></div>
    <div class="card"><div class="n"><?= h(money($stats['profit'])) ?></div><div class="l">Прибыль − чеки</div></div>
  </div>
  <p class="muted">
    Эквайринг = <code>amount − income_amount</code>. Чеки — оценка по тарифу ЮKassa (1% / 1,5% СБП, мин. 0,65 ₽); в API точной цифры нет.
    <?php if ((int)$stats['pay_succeeded'] > (int)$stats['fees_known']): ?>
      У <?= (int)$stats['pay_succeeded'] - (int)$stats['fees_known'] ?> оплат ещё нет income —
    <?php endif; ?>
    <form method="post" style="display:inline">
      <input type="hidden" name="action" value="sync_fees">
      <button type="submit" class="act" style="padding:4px 10px;font-size:13px">Подтянуть из ЮKassa</button>
    </form>
  </p>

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
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>

  <h2>Заявки (<?= count($rows) ?>)</h2>
  <p class="muted">⚡ сгенерировать ссылку ЮKassa · 📋 скопировать · ✓ Метрика · ✗ удалить</p>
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
            <button type="submit" class="act btn-save">Сохранить</button>
          </form>
        </td>
        <td data-label="Действия">
          <div class="actions" data-lead-id="<?= (int)$row['id'] ?>">
            <?php if ($paid): ?>
              <span class="pill">оплачено</span>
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
<?php endif; ?>
<script>
async function copyText(url) {
  try {
    await navigator.clipboard.writeText(url);
    return true;
  } catch {
    window.prompt("Скопируйте ссылку:", url);
    return false;
  }
}

document.querySelectorAll(".btn-copy").forEach(btn => {
  btn.addEventListener("click", async () => {
    const url = btn.getAttribute("data-copy") || "";
    await copyText(url);
    const prev = btn.textContent;
    btn.textContent = "✓";
    setTimeout(() => { btn.textContent = prev; }, 1000);
  });
});

document.querySelectorAll(".btn-gen").forEach(btn => {
  btn.addEventListener("click", async () => {
    const wrap = btn.closest("[data-lead-id]");
    const leadId = Number(wrap && wrap.getAttribute("data-lead-id"));
    if (!leadId) return;
    btn.disabled = true;
    btn.textContent = "…";
    try {
      const r = await fetch("/api/admin_pay_link.php", {
        method: "POST",
        headers: {"Content-Type": "application/json"},
        body: JSON.stringify({ lead_id: leadId })
      });
      const data = await r.json().catch(() => ({}));
      if (!r.ok || !data.ok || !data.confirmation_url) {
        alert(data.message || "Не удалось создать ссылку");
        btn.disabled = false;
        btn.textContent = "⚡";
        return;
      }
      const copyBtn = document.createElement("button");
      copyBtn.type = "button";
      copyBtn.className = "act btn-copy";
      copyBtn.title = "Скопировать ссылку ЮKassa";
      copyBtn.textContent = "📋";
      copyBtn.setAttribute("data-copy", data.confirmation_url);
      copyBtn.addEventListener("click", async () => {
        await copyText(data.confirmation_url);
        const prev = copyBtn.textContent;
        copyBtn.textContent = "✓";
        setTimeout(() => { copyBtn.textContent = prev; }, 1000);
      });
      btn.replaceWith(copyBtn);
    } catch {
      alert("Нет связи с сервером");
      btn.disabled = false;
      btn.textContent = "⚡";
    }
  });
});

(function exportModal(){
  const openBtn = document.getElementById("export-open");
  const modal = document.getElementById("export-modal");
  const cancel = document.getElementById("export-cancel");
  if (!openBtn || !modal) return;
  function open(){ modal.classList.add("is-open"); }
  function close(){ modal.classList.remove("is-open"); }
  openBtn.addEventListener("click", open);
  if (cancel) cancel.addEventListener("click", close);
  modal.addEventListener("click", e => { if (e.target === modal) close(); });
  document.addEventListener("keydown", e => {
    if (e.key === "Escape" && modal.classList.contains("is-open")) close();
  });
})();

(function wipeModal(){
  const openBtn = document.getElementById("wipe-open");
  const modal = document.getElementById("wipe-modal");
  const cancel = document.getElementById("wipe-cancel");
  const input = document.getElementById("wipe-confirm");
  const submit = document.getElementById("wipe-submit");
  const form = document.getElementById("wipe-form");
  if (!openBtn || !modal || !input || !submit || !form) return;

  function open(){
    modal.classList.add("is-open");
    input.value = "";
    submit.disabled = true;
    setTimeout(() => input.focus(), 50);
  }
  function close(){
    modal.classList.remove("is-open");
  }
  function sync(){
    submit.disabled = input.value.trim() !== "ОЧИСТИТЬ";
  }

  openBtn.addEventListener("click", open);
  cancel.addEventListener("click", close);
  modal.addEventListener("click", e => { if (e.target === modal) close(); });
  document.addEventListener("keydown", e => {
    if (e.key === "Escape" && modal.classList.contains("is-open")) close();
  });
  input.addEventListener("input", sync);
  form.addEventListener("submit", () => {
    if (input.value.trim() !== "ОЧИСТИТЬ") {
      return false;
    }
    submit.disabled = true;
    submit.textContent = "Очищаем…";
  });
})();
</script>
</body>
</html>
