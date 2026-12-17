<?php

require_once __DIR__ . '/storage.php';
require_once __DIR__ . '/payments.php';
require_once __DIR__ . '/metrika.php';
require_once __DIR__ . '/yookassa.php';
require_once __DIR__ . '/visitors.php';
require_once __DIR__ . '/rate_limit.php';

function admin_session_start(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || ((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')
        || ((string)($_SERVER['SERVER_PORT'] ?? '') === '443');
    session_name('vs_admin');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => $secure,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

function admin_csrf_token(): string
{
    admin_session_start();
    if (empty($_SESSION['admin_csrf']) || !is_string($_SESSION['admin_csrf'])) {
        $_SESSION['admin_csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['admin_csrf'];
}

function admin_csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . h(admin_csrf_token()) . '">';
}

function admin_csrf_ok(?string $token = null): bool
{
    admin_session_start();
    $expected = (string)($_SESSION['admin_csrf'] ?? '');
    if ($expected === '') {
        return false;
    }
    if ($token === null) {
        $token = (string)($_POST['csrf'] ?? '');
        if ($token === '' && isset($_SERVER['HTTP_X_CSRF_TOKEN'])) {
            $token = (string)$_SERVER['HTTP_X_CSRF_TOKEN'];
        }
        if ($token === '') {
            $raw = file_get_contents('php://input');
            $json = json_decode($raw ?: '', true);
            if (is_array($json) && isset($json['csrf'])) {
                $token = (string)$json['csrf'];
            }
        }
    }
    return hash_equals($expected, (string)$token);
}

function admin_boot(string $selfPage): array
{
    admin_session_start();

    $cfg = app_config();
    $password = (string)$cfg['admin_password'];
    $flash = '';
    $flashErr = '';

    if (isset($_GET['logout'])) {
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
        header('Location: ' . $selfPage);
        exit;
    }

    if (isset($_POST['login_password'])) {
        // 5 попыток / 15 мин с IP; дальше — отказ без проверки пароля.
        $attempt = rate_limit_hit('admin_login_attempt', 5, 15 * 60);
        if (!$attempt['ok']) {
            usleep(400000);
            $flashErr = 'Слишком много попыток входа. Подождите '
                . (int)$attempt['retry_after'] . ' сек.';
        } else {
            $ok = hash_equals($password, (string)$_POST['login_password']);
            usleep(250000);
            if ($ok) {
                rate_limit_clear('admin_login_attempt');
                session_regenerate_id(true);
                $_SESSION['leads_auth'] = true;
                admin_csrf_token();
                header('Location: ' . $selfPage);
                exit;
            }
            $flashErr = 'Неверный пароль';
        }
    }

    $authed = !empty($_SESSION['leads_auth']);
    if ($authed) {
        admin_csrf_token();
    }

    if ($authed && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $action = (string)($_POST['action'] ?? '');
        if ($action === 'wipe_db') {
            if (!admin_csrf_ok()) {
                $flashErr = 'Сессия устарела. Обновите страницу и повторите.';
            } else {
                $confirm = trim((string)($_POST['confirm_text'] ?? ''));
                if ($confirm !== 'ОЧИСТИТЬ') {
                    $flashErr = 'Для очистки введите ОЧИСТИТЬ в модалке';
                } else {
                    try {
                        db_wipe_all();
                        $_SESSION['leads_flash'] = 'База очищена: leads, payments, visitors, quiz_leads';
                        header('Location: ' . $selfPage);
                        exit;
                    } catch (Throwable $e) {
                        $flashErr = 'Не удалось очистить БД';
                    }
                }
            }
        }
        if ($action === 'wipe_quiz') {
            if (!admin_csrf_ok()) {
                $flashErr = 'Сессия устарела. Обновите страницу и повторите.';
            } else {
                $confirm = trim((string)($_POST['confirm_text'] ?? ''));
                if ($confirm !== 'КВИЗ') {
                    $flashErr = 'Для очистки заявок квиза введите КВИЗ в модалке';
                } else {
                    try {
                        $n = quiz_leads_wipe();
                        $_SESSION['leads_flash'] = 'Заявки квиза очищены (' . $n . ')';
                        header('Location: ' . $selfPage);
                        exit;
                    } catch (Throwable $e) {
                        $flashErr = 'Не удалось очистить заявки квиза';
                    }
                }
            }
        }
    }

    if ($authed && isset($_GET['export']) && (string)$_GET['export'] === 'csv') {
        admin_export_csv();
    }

    if ($authed && isset($_GET['export']) && (string)$_GET['export'] === 'quiz_emails') {
        admin_export_quiz_emails_csv();
    }

    if ($authed && !empty($_SESSION['leads_flash'])) {
        $flash = (string)$_SESSION['leads_flash'];
        unset($_SESSION['leads_flash']);
    }

    return [
        'authed' => $authed,
        'flash' => $flash,
        'flashErr' => $flashErr,
        'self' => $selfPage,
    ];
}

function admin_export_csv(): void
{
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

function admin_export_quiz_emails_csv(): void
{
    $rows = quiz_emails_unique_for_csv();
    $filename = 'quiz_emails_' . date('Y-m-d') . '.csv';
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Cache-Control: no-store');

    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['email', 'primary_profile', 'created_at'], ';');
    foreach ($rows as $r) {
        fputcsv($out, [
            $r['email'] ?? '',
            $r['primary_profile'] ?? '',
            $r['created_at'] ?? '',
        ], ';');
    }
    fclose($out);
    exit;
}

if (!function_exists('h')) {
    function h(?string $s): string
    {
        return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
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

function admin_export_bounds(): array
{
    try {
        return visitors_export_date_bounds();
    } catch (Throwable $e) {
        $today = date('Y-m-d');
        return ['min' => $today, 'max' => $today];
    }
}

function admin_nav_items(): array
{
    return [
        'leads.php' => 'Заявки',
        'quiz.php' => 'Квиз',
        'sales.php' => 'Продажи',
        'traffic.php' => 'Трафик',
    ];
}

function admin_render_styles(): void
{
    ?>
<style>
  :root { color-scheme: light; }
  * { box-sizing: border-box; }
  body {
    margin: 0;
    font-family: Manrope, Segoe UI, sans-serif;
    font-size: 17px;
    line-height: 1.45;
    background: #f7f4ef;
    color: #161411;
    padding: 24px;
  }
  h1 { font-family: Georgia, "Cormorant Garamond", serif; font-weight: 500; font-size: 34px; margin: 0 0 8px; }
  h2 { font-size: 22px; margin: 28px 0 12px; }
  .top {
    position: relative;
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 16px;
    margin-bottom: 24px;
    min-height: 52px;
  }
  .top-brand {
    position: absolute;
    left: 0;
    top: 50%;
    transform: translateY(-50%);
    min-width: 0;
  }
  .nav {
    display: flex; gap: 10px; flex-wrap: wrap; justify-content: center;
  }
  .nav a {
    text-decoration: none; color: #161411; padding: 10px 16px;
    border: 1px solid #cfc6b8; background: #fff; font-size: 16px;
  }
  .nav a.is-active { background: #161411; color: #f7f1e8; border-color: #161411; }
  .admin-body {
    display: grid;
    grid-template-columns: minmax(0, 1fr) 220px;
    gap: 20px;
    align-items: start;
  }
  .admin-main { min-width: 0; }
  .admin-side {
    position: sticky;
    top: 24px;
    display: flex;
    flex-direction: column;
    gap: 10px;
    padding: 16px;
    background: #fff;
    border: 1px solid #e4ddd2;
  }
  .admin-side > a,
  .admin-side > button {
    display: block;
    width: 100%;
    box-sizing: border-box;
    text-align: center;
    white-space: normal;
    font-size: 15px;
    padding: 11px 12px;
  }
  @media (max-width: 900px) {
    .top { justify-content: flex-start; flex-wrap: wrap; min-height: 0; }
    .top-brand { position: static; transform: none; width: 100%; }
    .nav { justify-content: flex-start; }
    .admin-body { grid-template-columns: 1fr; }
    .admin-side { position: static; order: -1; }
  }
  .muted { color: #6a635a; font-size: 16px; }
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
    border: 0; background: #161411; color:rgb(0, 0, 0); padding: 10px 16px; font: inherit; cursor: pointer;
  }
  .funnel {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(140px, 1fr));
    gap: 10px;
    margin-bottom: 18px;
  }
  .funnel-row-title {
    font-size: 13px; color: #6a635a; text-transform: uppercase; letter-spacing: .06em;
    margin: 0 0 8px;
  }
  .funnel .card {
    background: #fff;
    border: 1px solid #e4ddd2;
    padding: 14px 16px;
  }
  .funnel .n { font-size: 32px; font-weight: 600; line-height: 1.1; }
  .funnel .l { font-size: 13px; color: #6a635a; text-transform: uppercase; letter-spacing: .06em; margin-top: 6px; }
  .seg {
    background: #fff;
    border: 1px solid #e4ddd2;
    padding: 14px 16px;
    margin-bottom: 18px;
  }
  .seg-row {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    align-items: center;
    margin: 0 0 10px;
  }
  .seg-row:last-child { margin-bottom: 0; }
  .seg-label {
    min-width: 84px;
    font-size: 12px;
    letter-spacing: .06em;
    text-transform: uppercase;
    color: #6a635a;
  }
  .seg a {
    display: inline-block;
    text-decoration: none;
    color: #1a1714;
    border: 1px solid #1a1714;
    background: #fff;
    padding: 7px 10px;
    font-size: 12px;
    letter-spacing: .04em;
    text-transform: uppercase;
  }
  .seg a.is-on {
    background: #1a1714;
    color: #fff;
  }
  table { width: 100%; border-collapse: collapse; background: #fff; border: 1px solid #e4ddd2; }
  th, td { text-align: left; padding: 12px 14px; border-bottom: 1px solid #efe9e0; vertical-align: top; font-size: 16px; }
  th { font-size: 13px; text-transform: uppercase; letter-spacing: .06em; color: #6a635a; background: #faf8f4; }
  tr.converted, tr.succeeded { opacity: .7; }
  .actions { display: flex; gap: 8px; white-space: nowrap; flex-wrap: wrap; align-items: flex-start; }
  .actions form { display: inline; margin: 0; }
  .act.btn-sq {
    position: relative;
    width: 42px; height: 42px; padding: 0;
    display: inline-flex; align-items: center; justify-content: center;
    line-height: 1; font-size: 18px; text-decoration: none;
  }
  .act.btn-sq > span {
    position: absolute; left: 50%; top: 50%;
    transform: translate(-50%, -50%);
    line-height: 1;
  }
  .btn-ok { background: none; border: 1px solid black; }
  .btn-ok.is-expired { border-color: #8a2f2f; opacity: .55; }
  .btn-del { background: none; border: 1px solid black; }
  .btn-gen { background: none; border: 1px solid black; color: black; }
  .btn-copy { background: #2c4a6e; }
  .btn-join { background: none; border: 1px solid black; }
  .btn-edit { background: none; border: 1px solid black; }
  .btn-save { background: none; border: 1px solid black; }
  .btn-wipe { background: transparent; color: #8a2f2f; border: 1px solid #e0b4ae; padding: 8px 12px; font: inherit; cursor: pointer; }
  .btn-export {
    background: transparent; color: #161411; border: 1px solid #cfc6b8;
    padding: 8px 12px; font: inherit; cursor: pointer; text-decoration: none;
    display: inline-block; line-height: 1.2;
  }
  .btn-ok:disabled, .btn-del:disabled { opacity: .4; cursor: default; }
  .modal-backdrop {
    position: fixed; inset: 0; background: rgba(22,20,17,.45);
    display: none; align-items: center; justify-content: center; padding: 20px; z-index: 50;
  }
  .modal-backdrop.is-open { display: flex; }
  .modal {
    width: 100%; max-width: 420px; background: #fff; border: 1px solid #e4ddd2; padding: 22px;
  }
  .modal h3 { margin: 0 0 10px; font-family: Georgia, "Cormorant Garamond", serif; font-weight: 500; font-size: 28px; }
  .modal p { color: #6a635a; font-size: 16px; line-height: 1.55; margin: 0 0 14px; }
  .modal input {
    width: 100%; padding: 12px 14px; border: 1px solid #cfc6b8; font: inherit; margin-bottom: 14px;
  }
  .modal-actions { display: flex; gap: 10px; justify-content: flex-end; flex-wrap: wrap; }
  .modal-actions .cancel { background: #efe9e0; color: #161411; border: 0; padding: 10px 16px; font: inherit; cursor: pointer; }
  .modal-actions .danger { background: #8a2f2f; color: #fff; border: 0; padding: 10px 16px; font: inherit; cursor: pointer; }
  a.tel { color: #161411; font-weight: 600; }
  .meta { font-size: 14px; color: #6a635a; line-height: 1.45; }
  .meta.offline-left.is-urgent { color: #9a6a32; font-weight: 600; }
  .meta.offline-left.is-expired { color: #8a2f2f; font-weight: 600; }
  .pill { display: inline-block; padding: 2px 8px; border: 1px solid #d9d0c3; font-size: 14px; }
  .export-fields { display: flex; flex-wrap: wrap; gap: 12px; margin-bottom: 14px; }
  .export-fields label { display: flex; flex-direction: column; gap: 6px; flex: 1; min-width: 140px; font-size: 13px; color: #6a635a; text-transform: uppercase; letter-spacing: .06em; }
  .export-fields input[type=date] { padding: 10px 12px; border: 1px solid #cfc6b8; font: inherit; color: #161411; }
  .comment-form, .telemost-form {
    margin-top: 0; display: flex; flex-direction: row; align-items: flex-start; gap: 6px; max-width: 360px;
  }
  .comment-form textarea {
    flex: 1; min-width: 0; min-height: 56px; resize: vertical; padding: 8px 10px;
    border: 1px solid #cfc6b8; font: inherit; font-size: 13px;
  }
  .telemost-form input[type=url] {
    flex: 1; min-width: 0; padding: 8px 10px; border: 1px solid #cfc6b8;
    font: inherit; font-size: 13px; height: 42px;
  }
  .telemost-box { display: flex; flex-direction: column; gap: 6px; min-width: 180px; max-width: 320px; }
  .telemost-view { display: flex; gap: 6px; align-items: center; flex-wrap: wrap; }
  .telemost-box.is-editing .telemost-view { display: none; }
  .telemost-box:not(.is-editing) .telemost-form.is-edit-only { display: none; }
  .paid-mark { font-size: 18px; line-height: 1; display: inline-flex; width: 42px; height: 42px; align-items: center; justify-content: center; }
  @media (max-width: 800px) {
    table, thead, tbody, th, td, tr { display: block; }
    thead { display: none; }
    tr { border-bottom: 8px solid #f7f4ef; }
    td { border: 0; padding: 6px 12px; }
    td::before { content: attr(data-label); display: block; font-size: 12px; color: #6a635a; text-transform: uppercase; letter-spacing: .06em; margin-bottom: 2px; }
  }
</style>
    <?php
}

function admin_render_head(string $title): void
{
    ?>
<!doctype html>
<html lang="ru">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title><?= h($title) ?> — Верни себе себя</title>
    <?php admin_render_styles(); ?>
</head>
<body>
    <?php
}

function admin_render_login(string $flashErr, string $subtitle = 'Заявки и оплаты'): void
{
    ?>
  <div class="login">
    <h1>Воронка</h1>
    <p class="muted"><?= h($subtitle) ?></p>
    <?php if ($flashErr): ?><div class="flash err"><?= h($flashErr) ?></div><?php endif; ?>
    <form method="post">
      <input type="password" name="login_password" placeholder="Пароль" required autofocus>
      <button type="submit">Войти</button>
    </form>
  </div>
    <?php
}

function admin_render_shell_start(string $activePage, string $subtitle, string $flash, string $flashErr, ?array $exportBounds = null): void
{
    if ($exportBounds === null) {
        $exportBounds = admin_export_bounds();
    }
    ?>
  <div class="top">
    <div class="top-brand">
      <h1>Воронка</h1>
      <?php if ($subtitle !== ''): ?><p class="muted"><?= h($subtitle) ?></p><?php endif; ?>
    </div>
    <nav class="nav" aria-label="Разделы">
      <?php foreach (admin_nav_items() as $href => $label): ?>
        <a href="<?= h($href) ?>" class="<?= $href === $activePage ? 'is-active' : '' ?>"><?= h($label) ?></a>
      <?php endforeach; ?>
    </nav>
  </div>

  <div class="admin-body">
  <main class="admin-main">

  <div class="modal-backdrop" id="export-modal" role="dialog" aria-modal="true" aria-labelledby="export-title">
    <div class="modal">
      <h3 id="export-title">Скачать CSV</h3>
      <p>Одна строка на человека: скроллы, страницы, заявка, оплата, комментарий. Диапазон — по дате первого визита.</p>
      <form method="get" action="<?= h($activePage) ?>" id="export-form">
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

  <div class="modal-backdrop" id="wipe-quiz-modal" role="dialog" aria-modal="true" aria-labelledby="wipe-quiz-title">
    <div class="modal">
      <h3 id="wipe-quiz-title">Очистить заявки квиза?</h3>
      <p>Будут удалены только почты и ответы квиза (<code>quiz_leads</code>). Заявки на встречу, оплаты и визиты не трогаются.</p>
      <p>Для подтверждения введите <strong>КВИЗ</strong>:</p>
      <form method="post" id="wipe-quiz-form">
        <?= admin_csrf_field() ?>
        <input type="hidden" name="action" value="wipe_quiz">
        <input type="text" name="confirm_text" id="wipe-quiz-confirm" autocomplete="off" placeholder="КВИЗ">
        <div class="modal-actions">
          <button type="button" class="cancel" id="wipe-quiz-cancel">Отмена</button>
          <button type="submit" class="danger" id="wipe-quiz-submit" disabled>Очистить заявки квиза</button>
        </div>
      </form>
    </div>
  </div>

  <div class="modal-backdrop" id="wipe-modal" role="dialog" aria-modal="true" aria-labelledby="wipe-title">
    <div class="modal">
      <h3 id="wipe-title">Очистить базу?</h3>
      <p>Будут удалены <strong>все</strong> заявки, оплаты, визиты и почты квиза (<code>leads</code>, <code>payments</code>, <code>visitors</code>, <code>quiz_leads</code>). Это необратимо.</p>
      <p>Для подтверждения введите <strong>ОЧИСТИТЬ</strong>:</p>
      <form method="post" id="wipe-form">
        <?= admin_csrf_field() ?>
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
    <?php
}

function admin_render_footer(bool $withLeadsJs = false): void
{
    ?>
  </main>
  <aside class="admin-side" aria-label="Действия">
    <button type="button" class="btn-export" id="export-open">Скачать CSV</button>
    <a class="btn-export" href="?export=quiz_emails">CSV почт квиза</a>
    <button type="button" class="btn-wipe" id="wipe-quiz-open">Очистить заявки квиза</button>
    <button type="button" class="btn-wipe" id="wipe-open">Очистить БД</button>
    <a class="btn-export" href="?logout=1">Выйти</a>
  </aside>
  </div>
<script>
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

(function wipeQuizModal(){
  const openBtn = document.getElementById("wipe-quiz-open");
  const modal = document.getElementById("wipe-quiz-modal");
  const cancel = document.getElementById("wipe-quiz-cancel");
  const input = document.getElementById("wipe-quiz-confirm");
  const submit = document.getElementById("wipe-quiz-submit");
  const form = document.getElementById("wipe-quiz-form");
  if (!openBtn || !modal || !input || !submit || !form) return;

  function open(){
    modal.classList.add("is-open");
    input.value = "";
    submit.disabled = true;
    setTimeout(() => input.focus(), 50);
  }
  function close(){
    modal.classList.remove("is-open");
    input.value = "";
    submit.disabled = true;
  }
  openBtn.addEventListener("click", open);
  if (cancel) cancel.addEventListener("click", close);
  modal.addEventListener("click", e => { if (e.target === modal) close(); });
  input.addEventListener("input", () => {
    submit.disabled = input.value.trim() !== "КВИЗ";
  });
  form.addEventListener("submit", e => {
    if (input.value.trim() !== "КВИЗ") e.preventDefault();
  });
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
<?php if ($withLeadsJs): ?>
async function copyText(url) {
  try {
    await navigator.clipboard.writeText(url);
    return true;
  } catch {
    window.prompt("Скопируйте ссылку:", url);
    return false;
  }
}

function setBtnIcon(btn, icon) {
  let span = btn.querySelector("span");
  if (!span) {
    span = document.createElement("span");
    btn.textContent = "";
    btn.appendChild(span);
  }
  span.textContent = icon;
}

function bindCopyBtn(btn) {
  btn.addEventListener("click", async () => {
    const url = btn.getAttribute("data-copy") || "";
    await copyText(url);
    setBtnIcon(btn, "✓");
    setTimeout(() => setBtnIcon(btn, "📋"), 1000);
  });
}

document.querySelectorAll(".btn-copy").forEach(bindCopyBtn);

document.querySelectorAll(".btn-gen").forEach(btn => {
  btn.addEventListener("click", async () => {
    const wrap = btn.closest("[data-lead-id]");
    const leadId = Number(wrap && wrap.getAttribute("data-lead-id"));
    if (!leadId) return;
    btn.disabled = true;
    setBtnIcon(btn, "…");
    try {
      const r = await fetch("/api/admin_pay_link.php", {
        method: "POST",
        headers: {
          "Content-Type": "application/json",
          "X-CSRF-Token": <?= json_encode(admin_csrf_token(), JSON_UNESCAPED_UNICODE) ?>
        },
        body: JSON.stringify({
          lead_id: leadId,
          csrf: <?= json_encode(admin_csrf_token(), JSON_UNESCAPED_UNICODE) ?>
        })
      });
      const data = await r.json().catch(() => ({}));
      if (!r.ok || !data.ok || !data.confirmation_url) {
        alert(data.message || "Не удалось создать ссылку");
        btn.disabled = false;
        setBtnIcon(btn, "💎");
        return;
      }
      const copyBtn = document.createElement("button");
      copyBtn.type = "button";
      copyBtn.className = "act btn-sq btn-copy";
      copyBtn.title = "Скопировать ссылку ЮKassa";
      copyBtn.innerHTML = "<span>📋</span>";
      copyBtn.setAttribute("data-copy", data.confirmation_url);
      bindCopyBtn(copyBtn);
      btn.replaceWith(copyBtn);
    } catch {
      alert("Нет связи с сервером");
      btn.disabled = false;
      setBtnIcon(btn, "💎");
    }
  });
});

document.querySelectorAll(".telemost-edit").forEach(btn => {
  btn.addEventListener("click", () => {
    const box = btn.closest(".telemost-box");
    if (!box) return;
    box.classList.add("is-editing");
    const input = box.querySelector('input[name="telemost_url"]');
    if (input) {
      input.focus();
      input.select();
    }
  });
});
<?php endif; ?>
</script>
</body>
</html>
    <?php
}
