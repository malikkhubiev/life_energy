<?php

require_once __DIR__ . '/db.php';

/** Окно атрибуции офлайн-конверсий Метрики (дни от клика/визита). */
const METRIKA_OFFLINE_WINDOW_DAYS = 21;

/** Цель квиза для офлайн-загрузки (идентификатор в Метрике). */
const METRIKA_QUIZ_GOAL = 'quiz_to_site';

/**
 * Сколько полных дней осталось до конца окна офлайн-конверсии.
 * Якорь — created_at заявки (когда зафиксировали yclid/ClientID).
 * null — дата неизвестна; <= 0 — окно истекло.
 */
function metrika_offline_days_left(?string $createdAt, int $windowDays = METRIKA_OFFLINE_WINDOW_DAYS): ?int
{
    if ($createdAt === null || trim($createdAt) === '') {
        return null;
    }
    $created = strtotime($createdAt);
    if ($created === false) {
        return null;
    }
    $deadline = $created + ($windowDays * 86400);
    return (int)floor(($deadline - time()) / 86400);
}

/** Подпись «осталось N дн.» / «истекло» для админки. */
function metrika_offline_days_label(?string $createdAt): string
{
    $left = metrika_offline_days_left($createdAt);
    if ($left === null) {
        return '';
    }
    if ($left <= 0) {
        return 'офлайн: истекло';
    }
    $n = $left % 100;
    $n1 = $n % 10;
    if ($n > 10 && $n < 20) {
        $word = 'дней';
    } elseif ($n1 === 1) {
        $word = 'день';
    } elseif ($n1 >= 2 && $n1 <= 4) {
        $word = 'дня';
    } else {
        $word = 'дней';
    }
    return 'офлайн: ' . $left . ' ' . $word;
}

/**
 * Офлайн-конверсия booked_meeting по yclid или ClientID заявки.
 * @return array{ok:bool,error?:string,raw?:string}
 */
function metrika_send_booked_meeting(array $lead): array
{
    $cfg = app_config()['metrika'];
    $goal = (string)($cfg['goal'] ?? 'booked_meeting');
    return metrika_send_offline_conversion($lead, $goal);
}

/**
 * Офлайн-конверсия quiz_to_site по yclid / ClientID квиз-лида (или заявки на встречу).
 * @return array{ok:bool,error?:string,raw?:string}
 */
function metrika_send_quiz_to_site(array $lead): array
{
    $cfg = app_config()['metrika'] ?? [];
    $goal = trim((string)($cfg['quiz_goal'] ?? METRIKA_QUIZ_GOAL));
    if ($goal === '') {
        $goal = METRIKA_QUIZ_GOAL;
    }
    return metrika_send_offline_conversion($lead, $goal);
}

/**
 * Загрузка офлайн-конверсии в Метрику.
 * @param array{yclid?:string,client_id?:string,created_at?:string} $lead
 * @return array{ok:bool,error?:string,raw?:string}
 */
function metrika_send_offline_conversion(array $lead, string $goal): array
{
    $goal = trim($goal);
    if ($goal === '') {
        return ['ok' => false, 'error' => 'Пустое имя цели Метрики'];
    }

    $cfg = app_config()['metrika'];
    $counter = (int)$cfg['counter_id'];
    $token = (string)$cfg['oauth_token'];

    if ($counter <= 0 || $token === '') {
        return ['ok' => false, 'error' => 'Metrika не настроена в config.php'];
    }

    $yclid = trim((string)($lead['yclid'] ?? ''));
    $clientId = trim((string)($lead['client_id'] ?? ''));
    if ($yclid === '' && $clientId === '') {
        return ['ok' => false, 'error' => 'Нет yclid и ClientID — не к чему привязать конверсию'];
    }

    // DateTime только в прошлом (требование API).
    $ts = time() - 60;
    if (!empty($lead['created_at'])) {
        $created = strtotime((string)$lead['created_at']);
        if ($created !== false && $created < time()) {
            $ts = $created;
        }
    }

    if ($yclid !== '') {
        $clientIdType = 'YCLID';
        $csv = "Yclid,Target,DateTime\n" . $yclid . ',' . $goal . ',' . $ts . "\n";
    } else {
        $clientIdType = 'CLIENT_ID';
        $csv = "ClientId,Target,DateTime\n" . $clientId . ',' . $goal . ',' . $ts . "\n";
    }

    $url = sprintf(
        'https://api-metrika.yandex.net/management/v1/counter/%d/offline_conversions/upload?client_id_type=%s',
        $counter,
        rawurlencode($clientIdType)
    );

    $tmp = tempnam(sys_get_temp_dir(), 'ymcsv');
    if ($tmp === false) {
        return ['ok' => false, 'error' => 'Не удалось создать временный файл'];
    }
    file_put_contents($tmp, $csv);

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => [
            'Authorization: OAuth ' . $token,
        ],
        CURLOPT_POSTFIELDS => [
            'file' => new CURLFile($tmp, 'text/csv', 'conversions.csv'),
        ],
        CURLOPT_TIMEOUT => 30,
    ]);
    $raw = curl_exec($ch);
    $errno = curl_errno($ch);
    $err = curl_error($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    unset($ch);
    @unlink($tmp);

    if ($errno) {
        return ['ok' => false, 'error' => 'cURL: ' . $err, 'raw' => (string)$raw];
    }

    $json = json_decode((string)$raw, true);
    if ($code >= 200 && $code < 300) {
        return ['ok' => true, 'raw' => (string)$raw];
    }

    $msg = is_array($json)
        ? (string)($json['message'] ?? $json['errors'][0]['message'] ?? $raw)
        : (string)$raw;
    return ['ok' => false, 'error' => 'Метрика HTTP ' . $code . ': ' . $msg, 'raw' => (string)$raw];
}
