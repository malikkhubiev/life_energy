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
/**
 * @return array{id:int,dwell:int}|null
 */
function visitors_track(array $data): ?array
{
    $key = preg_replace('/[^a-zA-Z0-9_-]/', '', (string)($data['visitor_key'] ?? '')) ?: '';
    if ($key === '' || strlen($key) > 64) {
        return null;
    }

    $dwell = max(0, (int)($data['dwell_sec'] ?? 0));
    $hitVstrecha = !empty($data['hit_vstrecha']) ? 1 : 0;
    $touchedForm = !empty($data['touched_form']) ? 1 : 0;
    $landing = mb_substr(trim((string)($data['landing'] ?? '')), 0, 64);

    $pdo = db();
    $sel = $pdo->prepare(
        'SELECT id, max_dwell_sec, hit_vstrecha, touched_form, first_landing, last_landing
         FROM visitors WHERE visitor_key = :k LIMIT 1'
    );
    $sel->execute([':k' => $key]);
    $row = $sel->fetch();

    if (!$row) {
        $ins = $pdo->prepare(
            'INSERT INTO visitors (
                visitor_key, first_seen, last_seen, max_dwell_sec,
                hit_vstrecha, touched_form, first_landing, last_landing
            ) VALUES (
                :k, NOW(), NOW(), :dwell,
                :vstrecha, :form, :first_landing, :last_landing
            )'
        );
        $ins->execute([
            ':k' => $key,
            ':dwell' => $dwell,
            ':vstrecha' => $hitVstrecha,
            ':form' => $touchedForm,
            ':first_landing' => $landing,
            ':last_landing' => $landing,
        ]);
        return ['id' => (int)$pdo->lastInsertId(), 'dwell' => $dwell];
    }

    $newDwell = max((int)$row['max_dwell_sec'], $dwell);
    $upd = $pdo->prepare(
        'UPDATE visitors SET
            last_seen = NOW(),
            max_dwell_sec = :dwell,
            hit_vstrecha = :vstrecha,
            touched_form = :form,
            last_landing = :last_landing,
            first_landing = :first_landing
         WHERE id = :id'
    );
    $upd->execute([
        ':dwell' => $newDwell,
        ':vstrecha' => max((int)$row['hit_vstrecha'], $hitVstrecha),
        ':form' => max((int)$row['touched_form'], $touchedForm),
        ':last_landing' => $landing !== '' ? $landing : (string)$row['last_landing'],
        ':first_landing' => ((string)$row['first_landing'] === '' && $landing !== '')
            ? $landing
            : (string)$row['first_landing'],
        ':id' => (int)$row['id'],
    ]);
    return ['id' => (int)$row['id'], 'dwell' => $newDwell];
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
