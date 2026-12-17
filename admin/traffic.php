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

$segment = [
    'form' => null,
    'lead' => null,
    'device' => '',
];
$traffic = [
    'unique' => 0,
    'dwell_10' => 0,
    'dwell_60' => 0,
    'vstrecha' => 0,
    'vstrecha_pct' => 0,
    'form' => 0,
    'form_pct' => 0,
    'leads' => 0,
    'leads_pct' => 0,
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
    require_once dirname(__DIR__) . '/lib/visitors.php';
    $segment = traffic_segment_from_request($_GET);
    $traffic = array_merge($traffic, traffic_stats($segment));
} catch (Throwable $e) {
    $flashErr = trim($flashErr . ' Ошибка статистики трафика.');
}

function traffic_seg_url(array $segment, string $key, $value): string
{
    $q = [];
    foreach (['form', 'lead', 'device'] as $k) {
        $cur = $segment[$k] ?? null;
        if ($k === $key) {
            $cur = $value;
        }
        if ($cur === null || $cur === '') {
            continue;
        }
        $q[$k] = (string)$cur;
    }
    $qs = http_build_query($q);
    return 'traffic.php' . ($qs !== '' ? ('?' . $qs) : '');
}

function traffic_seg_active($cur, $want): bool
{
    if ($want === null || $want === '') {
        return $cur === null || $cur === '';
    }
    return (string)$cur === (string)$want;
}

$exportBounds = admin_export_bounds();
admin_render_shell_start($page, 'Уникальные визиты и воронка', $flash, $flashErr, $exportBounds);
?>

  <h2>Трафик</h2>
  <p class="funnel-row-title">Срезы ЦА</p>
  <div class="seg">
    <div class="seg-row">
      <span class="seg-label">Форма</span>
      <a class="<?= traffic_seg_active($segment['form'], null) ? 'is-on' : '' ?>" href="<?= h(traffic_seg_url($segment, 'form', null)) ?>">Все</a>
      <a class="<?= traffic_seg_active($segment['form'], 1) ? 'is-on' : '' ?>" href="<?= h(traffic_seg_url($segment, 'form', 1)) ?>">Кликнули</a>
      <a class="<?= traffic_seg_active($segment['form'], 0) ? 'is-on' : '' ?>" href="<?= h(traffic_seg_url($segment, 'form', 0)) ?>">Не кликнули</a>
    </div>
    <div class="seg-row">
      <span class="seg-label">Заявка</span>
      <a class="<?= traffic_seg_active($segment['lead'], null) ? 'is-on' : '' ?>" href="<?= h(traffic_seg_url($segment, 'lead', null)) ?>">Все</a>
      <a class="<?= traffic_seg_active($segment['lead'], 1) ? 'is-on' : '' ?>" href="<?= h(traffic_seg_url($segment, 'lead', 1)) ?>">Оставили</a>
      <a class="<?= traffic_seg_active($segment['lead'], 0) ? 'is-on' : '' ?>" href="<?= h(traffic_seg_url($segment, 'lead', 0)) ?>">Не оставили</a>
    </div>
    <div class="seg-row">
      <span class="seg-label">Устройство</span>
      <a class="<?= traffic_seg_active($segment['device'], '') ? 'is-on' : '' ?>" href="<?= h(traffic_seg_url($segment, 'device', '')) ?>">Все</a>
      <a class="<?= traffic_seg_active($segment['device'], 'phone') ? 'is-on' : '' ?>" href="<?= h(traffic_seg_url($segment, 'device', 'phone')) ?>">Телефон</a>
      <a class="<?= traffic_seg_active($segment['device'], 'tablet') ? 'is-on' : '' ?>" href="<?= h(traffic_seg_url($segment, 'device', 'tablet')) ?>">Планшет</a>
      <a class="<?= traffic_seg_active($segment['device'], 'pc') ? 'is-on' : '' ?>" href="<?= h(traffic_seg_url($segment, 'device', 'pc')) ?>">ПК</a>
    </div>
  </div>

  <p class="funnel-row-title">Внимание</p>
  <div class="funnel">
    <div class="card"><div class="n"><?= (int)$traffic['unique'] ?></div><div class="l">В срезе</div></div>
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
      <div class="n"><?= (int)$traffic['scroll_problem'] ?></div>
      <div class="l">Твоя жизнь · <?= h((string)$traffic['scroll_problem_pct']) ?>%</div>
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
    <div class="card">
      <div class="n"><?= (int)$traffic['leads'] ?></div>
      <div class="l">Заявки · <?= h((string)$traffic['leads_pct']) ?>%</div>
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
