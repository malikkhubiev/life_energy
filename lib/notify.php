<?php

require_once __DIR__ . '/db.php';

/**
 * Пуш оператору в MAX о новой заявке.
 * Ошибки API не роняют submit.
 */
function notify_new_lead(array $lead): bool
{
    $cfg = app_config();
    $product = (string)(($cfg['product']['title'] ?? '') ?: 'Верни себе себя');
    $siteUrl = rtrim((string)($cfg['site_url'] ?? 'https://malik-khubiev.ru'), '/');
    $adminUrl = $siteUrl . '/leads.php';

    require_once __DIR__ . '/client_context.php';
    $ctxLine = client_context_label($lead);

    $name = trim((string)($lead['name'] ?? ''));
    $email = trim((string)($lead['email'] ?? ''));
    $phone = trim((string)($lead['phone'] ?? ''));

    [$dateStr, $timeStr] = notify_now_parts();
    $text = "Новая заявка на «{$product}»\n"
        . ($name !== '' ? "Имя: {$name}\n" : '')
        . ($email !== '' ? "Email: {$email}\n" : '')
        . ($phone !== '' ? "Телефон: {$phone}\n" : '')
        . ($ctxLine !== '' ? "Устройство: {$ctxLine}\n" : '')
        . "Дата: {$dateStr}\n"
        . "Время: {$timeStr}";

    return notify_max_push($text, $adminUrl, 'Открыть заявки');
}

/**
 * Пуш в MAX: почта оставлена в квизе.
 */
function notify_quiz_email(array $lead): bool
{
    $email = trim((string)($lead['email'] ?? ''));
    $profile = trim((string)($lead['primary_profile'] ?? ''));
    $cfg = app_config();
    $siteUrl = rtrim((string)($cfg['site_url'] ?? 'https://malik-khubiev.ru'), '/');
    $adminUrl = $siteUrl . '/leads.php';

    [$dateStr, $timeStr] = notify_now_parts();
    $text = "Квиз: девушка оставила почту\n"
        . ($email !== '' ? "Email: {$email}\n" : '')
        . ($profile !== '' ? "Профиль: {$profile}\n" : '')
        . "Дата: {$dateStr}\n"
        . "Время: {$timeStr}";

    return notify_max_push($text, $adminUrl, 'Открыть заявки');
}

/**
 * Пуш в MAX: переход с результата квиза на главную.
 */
function notify_quiz_site_click(array $lead): bool
{
    $email = trim((string)($lead['email'] ?? ''));
    $profile = trim((string)($lead['primary_profile'] ?? ''));
    $cfg = app_config();
    $siteUrl = rtrim((string)($cfg['site_url'] ?? 'https://malik-khubiev.ru'), '/');
    $adminUrl = $siteUrl . '/leads.php';

    [$dateStr, $timeStr] = notify_now_parts();
    $text = "Квиз: перешла на сайт с результата\n"
        . ($email !== '' ? "Email: {$email}\n" : '')
        . ($profile !== '' ? "Профиль: {$profile}\n" : '')
        . "Дата: {$dateStr}\n"
        . "Время: {$timeStr}";

    return notify_max_push($text, $adminUrl, 'Открыть заявки');
}

/**
 * Пуш в MAX по поведенческим метрикам (один раз на визитора на событие).
 * kind: dwell_60 | vstrecha | form
 */
function notify_traffic_signal(string $kind): bool
{
    $labels = [
        'dwell_60' => 'На сайте больше 60 секунд',
        'vstrecha' => 'Перешёл на страницу личной встречи',
        'form' => 'Прикоснулся к форме',
    ];
    if (!isset($labels[$kind])) {
        return false;
    }

    $cfg = app_config();
    $siteUrl = rtrim((string)($cfg['site_url'] ?? 'https://malik-khubiev.ru'), '/');
    $adminUrl = $siteUrl . '/traffic.php';

    [$dateStr, $timeStr] = notify_now_parts();
    $text = $labels[$kind] . "\n"
        . "Дата: {$dateStr}\n"
        . "Время: {$timeStr}";

    return notify_max_push($text, $adminUrl, 'Открыть трафик');
}

/**
 * @return array{0:string,1:string} [дата, время]
 */
function notify_now_parts(): array
{
    $cfg = app_config();
    $notify = $cfg['notify'] ?? [];
    $tzName = (string)($notify['timezone'] ?? 'Europe/Moscow');
    try {
        $tz = new DateTimeZone($tzName);
    } catch (Throwable $e) {
        $tz = new DateTimeZone('Europe/Moscow');
    }
    $when = new DateTimeImmutable('now', $tz);
    return [$when->format('d.m.Y'), $when->format('H:i')];
}

/**
 * Общая отправка в MAX. Без токена / при ошибке — false, без исключений наружу.
 */
function notify_max_push(string $text, string $adminUrl = '', string $buttonText = 'Открыть'): bool
{
    $cfg = app_config();
    $notify = $cfg['notify'] ?? [];
    if (empty($notify['enabled'])) {
        return false;
    }

    $token = trim((string)($notify['max']['token'] ?? ''));
    $userId = (int)($notify['max']['user_id'] ?? 0);
    if ($token === '' || $userId <= 0) {
        return false;
    }

    try {
        return max_send_message($token, $userId, $text, $adminUrl, $buttonText);
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * POST /messages в MAX Bot API.
 * @see https://dev.max.ru/docs-api/methods/POST/messages/
 */
function max_send_message(
    string $token,
    int $userId,
    string $text,
    string $adminUrl = '',
    string $buttonText = 'Открыть заявки'
): bool {
    $payload = [
        'text' => $text,
        'notify' => true,
    ];

    if ($adminUrl !== '') {
        $payload['attachments'] = [[
            'type' => 'inline_keyboard',
            'payload' => [
                'buttons' => [[
                    [
                        'type' => 'link',
                        'text' => $buttonText !== '' ? $buttonText : 'Открыть',
                        'url' => $adminUrl,
                    ],
                ]],
            ],
        ]];
    }

    $url = 'https://platform-api2.max.ru/messages?user_id=' . $userId;
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        return false;
    }

    $ch = curl_init($url);
    if ($ch === false) {
        return false;
    }

    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => [
            'Authorization: ' . $token,
            'Content-Type: application/json',
        ],
        CURLOPT_POSTFIELDS => $json,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_CONNECTTIMEOUT => 10,
    ]);

    $raw = curl_exec($ch);
    $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($raw === false || $http < 200 || $http >= 300) {
        return false;
    }

    $data = json_decode($raw, true);
    if (!is_array($data)) {
        return false;
    }
    if (array_key_exists('success', $data) && $data['success'] === false) {
        return false;
    }

    return true;
}
