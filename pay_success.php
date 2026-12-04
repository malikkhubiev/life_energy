<?php
require_once __DIR__ . '/lib/yookassa.php';
require_once __DIR__ . '/lib/payments.php';

$pid = (int)($_GET['pid'] ?? 0);
$status = 'unknown';
$payment = $pid > 0 ? payments_get($pid) : null;

if ($payment && !empty($payment['yookassa_id']) && strpos((string)$payment['yookassa_id'], 'tmp_') !== 0) {
    $fetched = yookassa_get_payment((string)$payment['yookassa_id']);
    if (!empty($fetched['ok'])) {
        $applied = payments_apply_yookassa_status($payment, $fetched['data']);
        if (!empty($applied['payment'])) {
            $payment = $applied['payment'];
        }
    }
}
if ($payment) {
    $status = (string)$payment['status'];
}

$ok = $status === 'succeeded';
$pending = in_array($status, ['pending', 'waiting_for_capture'], true);

function h(?string $s): string {
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
?><!doctype html>
<html lang="ru">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= $ok ? 'Оплата прошла' : 'Статус оплаты' ?> — Верни себе себя</title>
<meta name="robots" content="noindex,nofollow">
<meta name="theme-color" content="#f7f4ef">
<link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:wght@500&family=Manrope:wght@400;500;600&display=swap" rel="stylesheet">
<style>
body{font-family:Manrope,sans-serif;background:#f7f4ef;color:#161411;min-height:100vh;display:grid;place-items:center;text-align:center;padding:32px;margin:0}
.wrap{max-width:520px}
h1{font-family:"Cormorant Garamond",serif;font-weight:500;font-size:42px;margin-bottom:14px;line-height:1.05}
p{color:#6a635a;line-height:1.65;margin-bottom:10px}
a{display:inline-block;margin-top:22px;background:#161411;color:#f7f1e8;text-decoration:none;padding:16px 28px;letter-spacing:.12em;text-transform:uppercase;font-size:12px;font-weight:600}
</style>
</head>
<body>
<div class="wrap">
<?php if ($ok): ?>
  <h1>Оплата прошла</h1>
  <p>Чек отправлен на email. Мы свяжемся с вами по дальнейшим шагам программы.</p>
<?php elseif ($pending): ?>
  <h1>Платёж обрабатывается</h1>
  <p>ЮKassa ещё подтверждает оплату. Обновите страницу через минуту или дождитесь письма на email.</p>
<?php else: ?>
  <h1>Оплата не завершена</h1>
  <p>Если деньги не списались — можно попробовать ещё раз. Если списались, напишите нам, разберёмся.</p>
  <a href="./oplata.php">К оплате</a>
<?php endif; ?>
  <p style="margin-top:28px"><a href="./" style="background:transparent;color:#6a635a;letter-spacing:0;text-transform:none;font-weight:500;padding:0">На главную</a></p>
</div>
</body>
</html>
