<?php

require_once __DIR__ . '/db.php';

/**
 * Upsert визитора и флаги поведения.
 * @param array{
 *   visitor_key:string,
 *   dwell_sec?:int,
 *   hit_vstrecha?:bool,
 *   hit_programma?:bool,
 *   hit_komu?:bool,
 *   hit_faq?:bool,
 *   hit_offer?:bool,
 *   hit_privacy?:bool,
 *   hit_consent?:bool,
 *   touched_form?:bool,
 *   left_lead?:bool,
 *   device_type?:string,
 *   country?:string,
 *   landing?:string,
 *   sections?:string[]
 * } $data
 * @return array{id:int,dwell:int}|null
 */
function visitors_track(array $data): ?array
{
    $key = preg_replace('/[^a-zA-Z0-9_-]/', '', (string)($data['visitor_key'] ?? '')) ?: '';
    if ($key === '' || strlen($key) > 64) {
        return null;
    }

    require_once __DIR__ . '/client_context.php';

    $dwell = max(0, (int)($data['dwell_sec'] ?? 0));
    $touchedForm = !empty($data['touched_form']) ? 1 : 0;
    $leftLead = !empty($data['left_lead']) ? 1 : 0;
    $landing = mb_substr(trim((string)($data['landing'] ?? '')), 0, 64);
    $deviceType = client_context_normalize_device((string)($data['device_type'] ?? ''));
    if ($deviceType === '') {
        $deviceType = client_context_parse_ua((string)($_SERVER['HTTP_USER_AGENT'] ?? ''))['device_type'];
    }
    $country = trim((string)($data['country'] ?? ''));
    if ($country === '') {
        $country = client_context_country();
    }
    $country = mb_substr($country, 0, 8);

    $pageHits = visitor_page_hit_map();
    $hits = [];
    foreach ($pageHits as $page => $col) {
        $flagKey = $col; // hit_vstrecha etc — same as request keys
        $hits[$col] = !empty($data[$flagKey]) && $data[$flagKey] !== '0' ? 1 : 0;
    }
    if ($landing !== '' && isset($pageHits[$landing])) {
        $hits[$pageHits[$landing]] = 1;
    }

    $scrollMap = visitor_scroll_key_map();
    $reached = [];
    $rawSections = $data['sections'] ?? [];
    if (is_string($rawSections)) {
        $rawSections = preg_split('/[\s,]+/', $rawSections) ?: [];
    }
    if (is_array($rawSections)) {
        foreach ($rawSections as $sec) {
            $sec = preg_replace('/[^a-z_]/', '', strtolower((string)$sec)) ?: '';
            if ($sec !== '' && isset($scrollMap[$sec])) {
                $reached[$scrollMap[$sec]] = true;
            }
        }
    }

    $hitCols = array_values($pageHits);
    $selectCols = array_merge(
        [
            'id', 'max_dwell_sec', 'touched_form', 'left_lead',
            'device_type', 'country', 'first_landing', 'last_landing',
        ],
        $hitCols,
        visitor_scroll_columns()
    );

    $pdo = db();
    $sel = $pdo->prepare(
        'SELECT ' . implode(', ', $selectCols) . ' FROM visitors WHERE visitor_key = :k LIMIT 1'
    );
    $sel->execute([':k' => $key]);
    $row = $sel->fetch();

    if (!$row) {
        $cols = [
            'visitor_key', 'first_seen', 'last_seen', 'max_dwell_sec',
            'touched_form', 'left_lead', 'device_type', 'country',
            'first_landing', 'last_landing',
        ];
        $vals = [
            ':k', 'NOW()', 'NOW()', ':dwell',
            ':form', ':lead', ':device', ':country',
            ':first_landing', ':last_landing',
        ];
        $params = [
            ':k' => $key,
            ':dwell' => $dwell,
            ':form' => $touchedForm,
            ':lead' => $leftLead,
            ':device' => $deviceType,
            ':country' => $country,
            ':first_landing' => $landing,
            ':last_landing' => $landing,
        ];
        foreach ($hitCols as $col) {
            $cols[] = $col;
            $param = ':' . $col;
            $vals[] = $param;
            $params[$param] = (int)($hits[$col] ?? 0);
        }
        foreach (array_keys($reached) as $col) {
            $cols[] = $col;
            $vals[] = 'NOW()';
        }
        $sql = 'INSERT INTO visitors (' . implode(', ', $cols) . ') VALUES (' . implode(', ', $vals) . ')';
        $ins = $pdo->prepare($sql);
        $ins->execute($params);
        $id = (int)$pdo->lastInsertId();
        visitors_notify_first_signals([
            'prev_dwell' => 0,
            'new_dwell' => $dwell,
            'prev_vstrecha' => 0,
            'new_vstrecha' => (int)($hits['hit_vstrecha'] ?? 0),
            'prev_form' => 0,
            'new_form' => $touchedForm,
        ]);
        return ['id' => $id, 'dwell' => $dwell];
    }

    $prevDwell = (int)$row['max_dwell_sec'];
    $prevForm = (int)$row['touched_form'];
    $prevVstrecha = (int)($row['hit_vstrecha'] ?? 0);
    $newDwell = max($prevDwell, $dwell);
    $newForm = max($prevForm, $touchedForm);
    $newLead = max((int)($row['left_lead'] ?? 0), $leftLead);
    $newVstrecha = max($prevVstrecha, (int)($hits['hit_vstrecha'] ?? 0));
    $prevDevice = trim((string)($row['device_type'] ?? ''));
    $newDevice = $prevDevice !== '' ? $prevDevice : $deviceType;
    $prevCountry = trim((string)($row['country'] ?? ''));
    $newCountry = $prevCountry !== '' ? $prevCountry : $country;

    $set = [
        'last_seen = NOW()',
        'max_dwell_sec = :dwell',
        'touched_form = :form',
        'left_lead = :lead',
        'device_type = :device',
        'country = :country',
        'last_landing = :last_landing',
        'first_landing = :first_landing',
    ];
    $params = [
        ':dwell' => $newDwell,
        ':form' => $newForm,
        ':lead' => $newLead,
        ':device' => $newDevice,
        ':country' => $newCountry,
        ':last_landing' => $landing !== '' ? $landing : (string)$row['last_landing'],
        ':first_landing' => ((string)$row['first_landing'] === '' && $landing !== '')
            ? $landing
            : (string)$row['first_landing'],
        ':id' => (int)$row['id'],
    ];
    foreach ($hitCols as $col) {
        $param = ':' . $col;
        $set[] = "{$col} = {$param}";
        $params[$param] = max((int)($row[$col] ?? 0), (int)($hits[$col] ?? 0));
    }
    foreach (array_keys($reached) as $col) {
        if (empty($row[$col])) {
            $set[] = "{$col} = COALESCE({$col}, NOW())";
        }
    }
    $upd = $pdo->prepare(
        'UPDATE visitors SET ' . implode(",\n            ", $set) . ' WHERE id = :id'
    );
    $upd->execute($params);

    visitors_notify_first_signals([
        'prev_dwell' => $prevDwell,
        'new_dwell' => $newDwell,
        'prev_vstrecha' => $prevVstrecha,
        'new_vstrecha' => $newVstrecha,
        'prev_form' => $prevForm,
        'new_form' => $newForm,
    ]);

    return ['id' => (int)$row['id'], 'dwell' => $newDwell];
}

/**
 * Один раз на визитора: пуш в MAX при первом пересечении метрики.
 * @param array{
 *   prev_dwell:int,new_dwell:int,
 *   prev_vstrecha:int,new_vstrecha:int,
 *   prev_form:int,new_form:int
 * } $s
 */
function visitors_notify_first_signals(array $s): void
{
    try {
        require_once __DIR__ . '/notify.php';
        if ((int)$s['prev_dwell'] < 60 && (int)$s['new_dwell'] >= 60) {
            notify_traffic_signal('dwell_60');
        }
        if ((int)$s['prev_vstrecha'] < 1 && (int)$s['new_vstrecha'] >= 1) {
            notify_traffic_signal('vstrecha');
        }
        if ((int)$s['prev_form'] < 1 && (int)$s['new_form'] >= 1) {
            notify_traffic_signal('form');
        }
    } catch (Throwable $e) {
        // трекинг не должен падать из‑за пуша
    }
}

/**
 * Срезы воронки: form/lead = ''|0|1, device = ''|phone|tablet|pc
 *
 * @return array{form:?int,lead:?int,device:string}
 */
function traffic_segment_from_request(array $src): array
{
    require_once __DIR__ . '/client_context.php';
    $tri = static function ($v): ?int {
        if ($v === null || $v === '') {
            return null;
        }
        if ($v === '1' || $v === 1 || $v === true || $v === 'yes') {
            return 1;
        }
        if ($v === '0' || $v === 0 || $v === false || $v === 'no') {
            return 0;
        }
        return null;
    };

    return [
        'form' => $tri($src['form'] ?? null),
        'lead' => $tri($src['lead'] ?? null),
        'device' => client_context_normalize_device((string)($src['device'] ?? '')),
    ];
}

/**
 * @param array{form:?int,lead:?int,device?:string} $filters
 */
function traffic_stats(array $filters = []): array
{
    require_once __DIR__ . '/client_context.php';

    $pdo = db();
    $where = [];
    $params = [];

    if (array_key_exists('form', $filters) && $filters['form'] !== null) {
        $where[] = 'touched_form = :form';
        $params[':form'] = (int)$filters['form'];
    }
    if (array_key_exists('lead', $filters) && $filters['lead'] !== null) {
        $where[] = 'left_lead = :lead';
        $params[':lead'] = (int)$filters['lead'];
    }
    $device = client_context_normalize_device((string)($filters['device'] ?? ''));
    if ($device !== '') {
        $where[] = 'device_type = :device';
        $params[':device'] = $device;
    }

    $sqlWhere = $where ? (' WHERE ' . implode(' AND ', $where)) : '';
    $count = static function (string $extra = '') use ($pdo, $sqlWhere, $params): int {
        $sql = 'SELECT COUNT(*) FROM visitors' . $sqlWhere;
        if ($extra !== '') {
            $sql .= ($sqlWhere === '' ? ' WHERE ' : ' AND ') . $extra;
        }
        if ($params === []) {
            return (int)$pdo->query($sql)->fetchColumn();
        }
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return (int)$stmt->fetchColumn();
    };

    $unique = $count();
    $d10 = $count('max_dwell_sec >= 10');
    $d60 = $count('max_dwell_sec >= 60');
    $vstrecha = $count('hit_vstrecha = 1');
    $form = $count('touched_form = 1');
    $leads = $count('left_lead = 1');

    $pct = static function (int $part, int $whole): float {
        if ($whole <= 0) {
            return 0.0;
        }
        return round($part * 1000 / $whole) / 10;
    };

    $out = [
        'unique' => $unique,
        'dwell_10' => $d10,
        'dwell_60' => $d60,
        'vstrecha' => $vstrecha,
        'vstrecha_pct' => $pct($vstrecha, $unique),
        'form' => $form,
        'form_pct' => $pct($form, $unique),
        'form_pct_of_vstrecha' => $pct($form, $vstrecha),
        'leads' => $leads,
        'leads_pct' => $pct($leads, $unique),
        'dwell_10_pct' => $pct($d10, $unique),
        'dwell_60_pct' => $pct($d60, $unique),
        'filters' => [
            'form' => $filters['form'] ?? null,
            'lead' => $filters['lead'] ?? null,
            'device' => $device,
        ],
    ];

    foreach (visitor_extra_page_columns() as $col) {
        $key = substr($col, 4); // programma, komu, faq, offer
        try {
            $n = $count("{$col} = 1");
        } catch (Throwable $e) {
            $n = 0;
        }
        $out[$key] = $n;
        $out[$key . '_pct'] = $pct($n, $unique);
    }

    foreach (visitor_scroll_columns() as $col) {
        $short = preg_replace('/^scroll_/', '', preg_replace('/_at$/', '', $col)) ?: $col;
        try {
            $n = $count("{$col} IS NOT NULL");
        } catch (Throwable $e) {
            $n = 0;
        }
        $out['scroll_' . $short] = $n;
        $out['scroll_' . $short . '_pct'] = $pct($n, $unique);
    }

    return $out;
}

/** Самая ранняя дата среди визитов и заявок (Y-m-d), либо сегодня. */
function visitors_export_date_bounds(): array
{
    $today = date('Y-m-d');
    $min = $today;
    try {
        $v = db()->query('SELECT MIN(DATE(first_seen)) FROM visitors')->fetchColumn();
        if ($v) {
            $min = min($min, (string)$v);
        }
    } catch (Throwable $e) {
    }
    try {
        $l = db()->query('SELECT MIN(DATE(created_at)) FROM leads')->fetchColumn();
        if ($l) {
            $min = min($min, (string)$l);
        }
    } catch (Throwable $e) {
    }
    return ['min' => $min, 'max' => $today];
}

/**
 * Одна строка на visitor за период first_seen ∈ [from, to].
 * @return list<array<string,mixed>>
 */
function visitors_export_rows(string $from, string $to): array
{
    $from = preg_replace('/[^0-9-]/', '', $from) ?: '';
    $to = preg_replace('/[^0-9-]/', '', $to) ?: '';
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
        return [];
    }

    $sql = "SELECT
            v.visitor_key,
            v.first_seen,
            v.last_seen,
            v.max_dwell_sec,
            v.first_landing,
            v.last_landing,
            v.hit_programma,
            v.hit_komu,
            v.hit_faq,
            v.hit_offer,
            v.hit_privacy,
            v.hit_consent,
            v.hit_vstrecha,
            v.touched_form,
            v.scroll_principle_at,
            v.scroll_problem_at,
            v.scroll_invite_at,
            v.scroll_stages_at,
            v.scroll_format_at,
            v.scroll_book_at,
            l.id AS lead_id,
            l.created_at AS lead_at,
            l.name AS lead_name,
            l.email AS lead_email,
            l.phone AS lead_phone,
            l.status AS lead_status,
            l.admin_comment,
            l.utm_source,
            l.utm_medium,
            l.utm_campaign,
            l.utm_content,
            l.utm_term,
            p.status AS pay_status,
            p.paid_at,
            p.amount_rubles
         FROM visitors v
         LEFT JOIN leads l ON l.id = (
            SELECT l2.id FROM leads l2
            WHERE l2.visitor_key = v.visitor_key AND l2.visitor_key <> ''
            ORDER BY l2.id DESC
            LIMIT 1
         )
         LEFT JOIN payments p ON p.id = (
            SELECT p2.id FROM payments p2
            WHERE p2.lead_id = l.id
            ORDER BY (p2.status = 'succeeded') DESC, p2.id DESC
            LIMIT 1
         )
         WHERE DATE(v.first_seen) >= :from AND DATE(v.first_seen) <= :to
         ORDER BY v.first_seen ASC";

    $stmt = db()->prepare($sql);
    $stmt->execute([':from' => $from, ':to' => $to]);
    return $stmt->fetchAll();
}
