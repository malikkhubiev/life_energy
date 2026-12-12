<?php

require_once __DIR__ . '/db.php';

/**
 * Письмо оператору о новой заявке через SMTP (Mail.ru).
 * Ошибки не роняют submit.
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

    $smtp = $notify['smtp'] ?? null;
    if (!is_array($smtp)) {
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

    $from = trim((string)($notify['from'] ?? ''));
    if ($from === '' || !filter_var($from, FILTER_VALIDATE_EMAIL)) {
        $from = trim((string)($smtp['user'] ?? ''));
    }
    if ($from === '' || !filter_var($from, FILTER_VALIDATE_EMAIL)) {
        return false;
    }

    $subject = 'Новая заявка: ' . ($name !== '' ? $name : 'без имени');
    $body = "Новая заявка на «{$product}»\n\n"
        . "Имя: {$name}\n"
        . "Время: {$timeStr} ({$tzName})\n"
        . "Email: {$email}\n"
        . "Телефон: {$phone}\n"
        . ($id > 0 ? "ID: {$id}\n" : '')
        . "\nАдминка: {$adminUrl}\n";

    $replyTo = ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) ? $email : $from;

    try {
        return smtp_send([
            'host' => (string)($smtp['host'] ?? 'smtp.mail.ru'),
            'port' => (int)($smtp['port'] ?? 465),
            'encryption' => (string)($smtp['encryption'] ?? 'ssl'),
            'user' => (string)($smtp['user'] ?? ''),
            'pass' => (string)($smtp['pass'] ?? ''),
            'from' => $from,
            'to' => $to,
            'reply_to' => $replyTo,
            'subject' => $subject,
            'body' => $body,
        ]);
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * Минимальный SMTP-клиент (AUTH LOGIN, SSL/TLS). Без внешних библиотек.
 *
 * @param array{
 *   host:string,port:int,encryption:string,user:string,pass:string,
 *   from:string,to:string,reply_to:string,subject:string,body:string
 * } $o
 */
function smtp_send(array $o): bool
{
    $user = trim($o['user']);
    $pass = (string)$o['pass'];
    if ($user === '' || $pass === '') {
        return false;
    }

    $host = trim($o['host']) ?: 'smtp.mail.ru';
    $port = (int)$o['port'] ?: 465;
    $enc = strtolower(trim($o['encryption'] ?? 'ssl'));

    $remote = ($enc === 'ssl' ? 'ssl://' : '') . $host . ':' . $port;
    $errno = 0;
    $errstr = '';
    $fp = @stream_socket_client(
        $remote,
        $errno,
        $errstr,
        20,
        STREAM_CLIENT_CONNECT,
        stream_context_create([
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
                'allow_self_signed' => false,
            ],
        ])
    );
    if (!$fp) {
        return false;
    }
    stream_set_timeout($fp, 20);

    $read = static function () use ($fp): string {
        $data = '';
        while (!feof($fp)) {
            $line = fgets($fp, 515);
            if ($line === false) {
                break;
            }
            $data .= $line;
            if (isset($line[3]) && $line[3] === ' ') {
                break;
            }
        }
        return $data;
    };
    $cmd = static function (string $line) use ($fp, $read): string {
        fwrite($fp, $line . "\r\n");
        return $read();
    };
    $ok = static function (string $resp, array $codes): bool {
        $code = (int)substr($resp, 0, 3);
        return in_array($code, $codes, true);
    };

    try {
        $banner = $read();
        if (!$ok($banner, [220])) {
            return false;
        }

        $ehloHost = 'malik-khubiev.ru';
        $resp = $cmd('EHLO ' . $ehloHost);
        if (!$ok($resp, [250])) {
            $resp = $cmd('HELO ' . $ehloHost);
            if (!$ok($resp, [250])) {
                return false;
            }
        }

        if ($enc === 'tls') {
            $resp = $cmd('STARTTLS');
            if (!$ok($resp, [220])) {
                return false;
            }
            if (!stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                return false;
            }
            $resp = $cmd('EHLO ' . $ehloHost);
            if (!$ok($resp, [250])) {
                return false;
            }
        }

        $resp = $cmd('AUTH LOGIN');
        if (!$ok($resp, [334])) {
            return false;
        }
        $resp = $cmd(base64_encode($user));
        if (!$ok($resp, [334])) {
            return false;
        }
        $resp = $cmd(base64_encode($pass));
        if (!$ok($resp, [235])) {
            return false;
        }

        $from = $o['from'];
        $to = $o['to'];
        $resp = $cmd('MAIL FROM:<' . $from . '>');
        if (!$ok($resp, [250])) {
            return false;
        }
        $resp = $cmd('RCPT TO:<' . $to . '>');
        if (!$ok($resp, [250, 251])) {
            return false;
        }
        $resp = $cmd('DATA');
        if (!$ok($resp, [354])) {
            return false;
        }

        $subject = '=?UTF-8?B?' . base64_encode($o['subject']) . '?=';
        $date = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format(DateTimeInterface::RFC2822);
        $messageId = sprintf(
            '<%s@%s>',
            bin2hex(random_bytes(12)),
            'malik-khubiev.ru'
        );

        $headers = [
            'Date: ' . $date,
            'From: Malik Khubiev <' . $from . '>',
            'To: <' . $to . '>',
            'Reply-To: <' . $o['reply_to'] . '>',
            'Subject: ' . $subject,
            'Message-ID: ' . $messageId,
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: 8bit',
            'X-Mailer: Verni-Notify/1.0',
        ];

        // Точки в начале строки экранируем (SMTP dot-stuffing).
        $body = preg_replace('/^\./m', '..', str_replace(["\r\n", "\r"], "\n", $o['body']));
        $body = str_replace("\n", "\r\n", $body);

        $data = implode("\r\n", $headers) . "\r\n\r\n" . $body . "\r\n.";
        $resp = $cmd($data);
        if (!$ok($resp, [250])) {
            return false;
        }

        $cmd('QUIT');
        return true;
    } finally {
        fclose($fp);
    }
}
