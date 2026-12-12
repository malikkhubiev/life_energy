<?php

require_once __DIR__ . '/db.php';

/**
 * Пуш оператору в MAX о новой заявке.
 * Ошибки API не роняют submit.
 */
function notify_new_lead(array $lead): bool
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

    $name = trim((string)($lead['name'] ?? ''));
    $email = trim((string)($lead['email'] ?? ''));
    $phone = trim((string)($lead['phone'] ?? ''));
    $id = (int)($lead['id'] ?? 0);

    $tzName = (string)($notify['timezone'] ?? 'Europe/Moscow');
    try {
        $tz = new DateTimeZone($tzName);
    } catch (Throwable $e) {
        $tz = new DateTimeZone('Europe/Moscow');
    }
    $timeStr = (new DateTimeImmutable('now', $tz))->format('d.m.Y H:i');

    $product = (string)(($cfg['product']['title'] ?? '') ?: 'Верни себе себя');
    $siteUrl = rtrim((string)($cfg['site_url'] ?? 'https://malik-khubiev.ru'), '/');
    $adminUrl = $siteUrl . '/leads.php';

    $text = "Новая заявка на «{$product}»\n\n"
        . "Имя: {$name}\n"
        . "Время: {$timeStr}\n"
        . "Email: {$email}\n"
        . "Телефон: {$phone}\n"
        . ($id > 0 ? "ID: {$id}\n" : '')
        . "\nАдминка: {$adminUrl}";

    try {
        return max_send_message($token, $userId, $text, $adminUrl);
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * POST /messages в MAX Bot API.
 * @see https://dev.max.ru/docs-api/methods/POST/messages/
 */
function max_send_message(string $token, int $userId, string $text, string $adminUrl = ''): bool
{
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
                        'text' => 'Открыть заявки',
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
