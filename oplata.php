<?php
require_once __DIR__ . '/lib/db.php';
require_once __DIR__ . '/lib/storage.php';

$cfg = app_config();
$price = (int)$cfg['product']['price_rubles'];
$priceLabel = number_format($price, 0, '', ' ') . ' ₽';
$token = trim((string)($_GET['t'] ?? ''));
$lead = $token !== '' ? leads_get_by_pay_token($token) : null;

function h(?string $s): string {
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

if (!$lead) {
    http_response_code(404);
    ?><!doctype html>
<html lang="ru"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Ссылка недействительна</title>
<meta name="robots" content="noindex,nofollow">
<link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:wght@500&family=Manrope:wght@400;500;600&display=swap" rel="stylesheet">
<style>
body{margin:0;font-family:Manrope,sans-serif;background:#f7f4ef;color:#161411;min-height:100vh;display:grid;place-items:center;padding:32px;text-align:center}
h1{font-family:"Cormorant Garamond",serif;font-weight:500;font-size:36px}
p{color:#6a635a;line-height:1.65}
a{color:#161411}
</style>
</head><body>
<div>
  <h1>Ссылка недействительна</h1>
  <p>Эта страница оплаты открывается только по персональной ссылке.<br>Если нужна помощь — напишите нам после заявки на встречу.</p>
  <p><a href="./vstrecha.html">К записи на встречу</a></p>
</div>
</body></html>
    <?php
    exit;
}

$alreadyPaid = false;
try {
    $chk = db()->prepare(
        "SELECT id FROM payments WHERE lead_id = :id AND status = 'succeeded' LIMIT 1"
    );
    $chk->execute([':id' => (int)$lead['id']]);
    $alreadyPaid = (bool)$chk->fetch();
} catch (Throwable $e) {
    $alreadyPaid = false;
}
?><!doctype html>
<html lang="ru">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Оплата — Верни себе себя</title>
<meta name="robots" content="noindex, nofollow">
<meta name="theme-color" content="#f7f4ef">
<link rel="icon" type="image/svg+xml" href="./img/fav/favicon.svg">
<link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:wght@500&family=Manrope:wght@400;500;600&display=swap" rel="stylesheet">
<script>
  (function(m,e,t,r,i,k,a){m[i]=m[i]||function(){(m[i].a=m[i].a||[]).push(arguments)};
  m[i].l=1*new Date();
  for (var j = 0; j < document.scripts.length; j++) {if (document.scripts[j].src === r) { return; }}
  k=e.createElement(t),a=e.getElementsByTagName(t)[0],k.async=1,k.src=r,a.parentNode.insertBefore(k,a)})
  (window, document, "script", "https://mc.yandex.ru/metrika/tag.js", "ym");
  ym(114593555, "init", {clickmap:true, trackLinks:true, accurateTrackBounce:true, webvisor:true});
</script>
<style>
  body{margin:0;font-family:Manrope,sans-serif;background:#f7f4ef;color:#161411;min-height:100vh}
  .wrap{max-width:480px;margin:0 auto;padding:48px 20px 64px}
  .kicker{letter-spacing:.14em;text-transform:uppercase;font-size:12px;color:#6a635a;margin-bottom:10px}
  h1{font-family:"Cormorant Garamond",serif;font-weight:500;font-size:clamp(34px,6vw,46px);line-height:1.05;margin:0 0 12px}
  .fade{color:#6a635a;line-height:1.65;margin:0 0 18px}
  .price{font-size:28px;font-weight:600;margin:0 0 22px}
  .card{background:#fff;border:1px solid #e4ddd2;padding:18px 16px;margin-bottom:22px}
  .card div{margin:6px 0;font-size:15px}
  .card .l{color:#6a635a;font-size:12px;text-transform:uppercase;letter-spacing:.06em}
  .lead-error{color:#8a2f2f;font-size:14px;margin:0 0 12px}
  .buy{display:inline-block;width:100%;border:0;background:#161411;color:#f7f1e8;padding:18px 22px;font:inherit;font-size:12px;font-weight:600;letter-spacing:.12em;text-transform:uppercase;cursor:pointer}
  .buy:disabled{opacity:.55;cursor:default}
  .ok{color:#1f6b3a}
</style>
</head>
<body>
<div class="wrap">
  <div class="kicker">Оплата</div>
  <h1>Программа «Верни себе себя»</h1>
  <?php if ($alreadyPaid): ?>
    <p class="fade ok">Оплата по этой заявке уже прошла. Чек — на email.</p>
  <?php else: ?>
    <p class="fade">Персональная ссылка для <?= h((string)$lead['name']) ?>. После оплаты чек придёт на email.</p>
    <p class="price"><?= h($priceLabel) ?></p>
    <div class="card">
      <div><span class="l">Имя</span><br><?= h((string)$lead['name']) ?></div>
      <div><span class="l">Email</span><br><?= h((string)$lead['email']) ?></div>
      <div><span class="l">Телефон</span><br><?= h((string)$lead['phone']) ?></div>
    </div>
    <p class="lead-error" id="pay-error" hidden></p>
    <button class="buy" type="button" id="pay-btn">Оплатить</button>
  <?php endif; ?>
</div>
<?php if (!$alreadyPaid): ?>
<script>
(function(){
  const YM = 114593555;
  const leadId = <?= (int)$lead['id'] ?>;
  const payToken = <?= json_encode((string)$lead['pay_token'], JSON_UNESCAPED_UNICODE) ?>;
  function getClientID(){
    return new Promise(resolve => {
      try { ym(YM, "getClientID", id => resolve(id || "")); }
      catch { resolve(""); }
      setTimeout(() => resolve(""), 1200);
    });
  }
  const btn = document.getElementById("pay-btn");
  const err = document.getElementById("pay-error");
  btn.addEventListener("click", async () => {
    err.hidden = true;
    btn.disabled = true;
    btn.textContent = "Переходим к оплате…";
    const cid = await getClientID();
    try {
      const r = await fetch("/api/pay_create.php", {
        method: "POST",
        headers: {"Content-Type":"application/json"},
        body: JSON.stringify({
          lead_id: leadId,
          pay_token: payToken,
          metrika_client_id: cid,
          landing_url: location.href,
          referrer: document.referrer
        })
      });
      const data = await r.json().catch(() => ({}));
      if (!r.ok || !data.ok || !data.confirmation_url) {
        err.textContent = data.message || "Не удалось создать платёж";
        err.hidden = false;
        btn.disabled = false;
        btn.textContent = "Оплатить";
        return;
      }
      location.href = data.confirmation_url;
    } catch {
      err.textContent = "Нет связи с сервером";
      err.hidden = false;
      btn.disabled = false;
      btn.textContent = "Оплатить";
    }
  });
})();
</script>
<?php endif; ?>
</body>
</html>
