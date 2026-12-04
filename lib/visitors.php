<?php

require_once __DIR__ . '/db.php';

/**
 * Upsert визитора и флаги поведения.
 * @param array{
 *   visitor_key:string,
 *   dwell_sec?:int,
 *   hit_vstrecha?:bool,
 *   touched_form?:bool,
 *   landing?:string
 * } $data
 */
function visitors_track(array $data): void
{
    $key = preg_replace('/[^a-zA-Z0-9_-]/', '', (string)($data['visitor_key'] ?? '')) ?: '';
    if ($key === '' || strlen($key) > 64) {
        return;
    }

    $dwell = max(0, (int)($data['dwell_sec'] ?? 0));
    $hitVstrecha = !empty($data['hit_vstrecha']) ? 1 : 0;
    $touchedForm = !empty($data['touched_form']) ? 1 : 0;
    $landing = mb_substr(trim((string)($data['landing'] ?? '')), 0, 64);

    $sql = 'INSERT INTO visitors (
        visitor_key, first_seen, last_seen, max_dwell_sec,
        hit_vstrecha, touched_form, first_landing, last_landing
    ) VALUES (
        :k, NOW(), NOW(), :dwell,
        :vstrecha, :form, :landing, :landing
    )
    ON DUPLICATE KEY UPDATE
        last_seen = NOW(),
        max_dwell_sec = GREATEST(max_dwell_sec, VALUES(max_dwell_sec)),
        hit_vstrecha = GREATEST(hit_vstrecha, VALUES(hit_vstrecha)),
        touched_form = GREATEST(touched_form, VALUES(touched_form)),
        last_landing = IF(VALUES(last_landing) = \'\', last_landing, VALUES(last_landing)),
        first_landing = IF(first_landing = \'\' AND VALUES(first_landing) != \'\', VALUES(first_landing), first_landing)';

    $stmt = db()->prepare($sql);
    $stmt->execute([
        ':k' => $key,
        ':dwell' => $dwell,
        ':vstrecha' => $hitVstrecha,
        ':form' => $touchedForm,
        ':landing' => $landing,
    ]);
}

function traffic_stats(): array
{
    $unique = (int)db()->query('SELECT COUNT(*) FROM visitors')->fetchColumn();
    $d10 = (int)db()->query('SELECT COUNT(*) FROM visitors WHERE max_dwell_sec >= 10')->fetchColumn();
    $d60 = (int)db()->query('SELECT COUNT(*) FROM visitors WHERE max_dwell_sec >= 60')->fetchColumn();
    $vstrecha = (int)db()->query('SELECT COUNT(*) FROM visitors WHERE hit_vstrecha = 1')->fetchColumn();
    $form = (int)db()->query('SELECT COUNT(*) FROM visitors WHERE touched_form = 1')->fetchColumn();

    $pct = static function (int $part, int $whole): float {
        if ($whole <= 0) {
            return 0.0;
        }
        return round($part * 1000 / $whole) / 10;
    };

    return [
        'unique' => $unique,
        'dwell_10' => $d10,
        'dwell_60' => $d60,
        'vstrecha' => $vstrecha,
        'vstrecha_pct' => $pct($vstrecha, $unique),
        'form' => $form,
        'form_pct' => $pct($form, $unique),
        'form_pct_of_vstrecha' => $pct($form, $vstrecha),
        'dwell_10_pct' => $pct($d10, $unique),
        'dwell_60_pct' => $pct($d60, $unique),
    ];
}
