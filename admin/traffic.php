<?php

require_once __DIR__ . '/../lib/admin.php';

$page = 'traffic.php';
$admin = admin_boot($page);
$authed = $admin['authed'];
$flash = $admin['flash'];
$flashErr = $admin['flashErr'];

admin_render_head('Трафик');

if (!$authed) {
    admin_render_login($flashErr, 'Трафик');
    echo '</body></html>';
    exit;
}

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
try {
    $traffic = array_merge($traffic, traffic_stats());
} catch (Throwable $e) {
    $flashErr = trim($flashErr . ' Ошибка статистики трафика.');
}

$exportBounds = admin_export_bounds();
admin_render_shell_start($page, 'Уникальные визиты и воронка', $flash, $flashErr, $exportBounds);
?>

  <h2>Трафик</h2>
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

<?php
admin_render_footer(false);
