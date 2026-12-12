<?php

require_once __DIR__ . '/db.php';

/**
 * Письмо оператору о новой заявке. Ошибки mail() не роняют submit.
 */
function notify_new_lead(array $lead): bool
{
    $cfg = app_config();
    $notify = $cfg['notify'] ?? [];
    if (empty($notify['enabled'])) {
        return false;
    }

    $to = trim((string)($notify['to'] ?? ''));
    if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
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

    $subject = 'Новая заявка: ' . ($name !== '' ? $name : 'без имени');
    $body = "Новая заявка на «{$product}»\n\n"
        . "Имя: {$name}\n"
        . "Время: {$timeStr} ({$tzName})\n"
        . "Email: {$email}\n"
        . "Телефон: {$phone}\n"
        . ($id > 0 ? "ID: {$id}\n" : '')
        . "\nАдминка: {$adminUrl}\n";

    $from = trim((string)($notify['from'] ?? ''));
    if ($from === '' || !filter_var($from, FILTER_VALIDATE_EMAIL)) {
        $host = parse_url($siteUrl, PHP_URL_HOST) ?: 'malik-khubiev.ru';
        $from = 'noreply@' . $host;
    }

    $headers = [
        'MIME-Version: 1.0',
        'Content-Type: text/plain; charset=UTF-8',
        'Content-Transfer-Encoding: 8bit',
        'From: ' . $from,
        'Reply-To: ' . ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : $from),
        'X-Mailer: PHP/' . PHP_VERSION,
    ];

    $encodedSubject = '=?UTF-8?B?' . base64_encode($subject) . '?=';

    try {
        return @mail($to, $encodedSubject, $body, implode("\r\n", $headers));
    } catch (Throwable $e) {
        return false;
    }
}
