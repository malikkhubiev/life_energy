<?php

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/rate_limit.php';

function form_guard_cfg_value(string $value): string
{
    $value = trim($value);
    if ($value === '' || str_contains($value, 'CHANGE_ME')) {
        return '';
    }
    return $value;
}

function form_guard_cfg(): array
{
    $cfg = app_config();
    $guard = is_array($cfg['form_guard'] ?? null) ? $cfg['form_guard'] : [];
    $captcha = is_array($cfg['smartcaptcha'] ?? null) ? $cfg['smartcaptcha'] : [];
    return [
        'secret' => form_guard_cfg_value((string)($guard['secret'] ?? '')),
        'token_ttl' => max(60, (int)($guard['token_ttl'] ?? 1800)),
        'client_key' => form_guard_cfg_value((string)($captcha['client_key'] ?? '')),
        'server_key' => form_guard_cfg_value((string)($captcha['server_key'] ?? '')),
    ];
}

function form_guard_b64url_encode(string $raw): string
{
    return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
}

function form_guard_b64url_decode(string $raw): string|false
{
    $pad = 4 - (strlen($raw) % 4);
    if ($pad < 4) {
        $raw .= str_repeat('=', $pad);
    }
    return base64_decode(strtr($raw, '-_', '+/'), true);
}

/** Подписанный токен без cookie: живёт token_ttl секунд. */
function form_guard_issue_token(): string
{
    $g = form_guard_cfg();
    if ($g['secret'] === '') {
        throw new RuntimeException('form_guard.secret is not configured');
    }
    $now = time();
    $payload = [
        'iat' => $now,
        'exp' => $now + $g['token_ttl'],
        'n' => bin2hex(random_bytes(8)),
    ];
    $body = form_guard_b64url_encode(json_encode($payload, JSON_UNESCAPED_UNICODE));
    $sig = form_guard_b64url_encode(hash_hmac('sha256', $body, $g['secret'], true));
    return $body . '.' . $sig;
}

function form_guard_verify_token(string $token): bool
{
    $g = form_guard_cfg();
    if ($g['secret'] === '' || $token === '') {
        return false;
    }
    $parts = explode('.', $token, 2);
    if (count($parts) !== 2) {
        return false;
    }
    [$body, $sig] = $parts;
    $expected = form_guard_b64url_encode(hash_hmac('sha256', $body, $g['secret'], true));
    if (!hash_equals($expected, $sig)) {
        return false;
    }
    $json = form_guard_b64url_decode($body);
    if ($json === false) {
        return false;
    }
    $payload = json_decode($json, true);
    if (!is_array($payload)) {
        return false;
    }
    $exp = (int)($payload['exp'] ?? 0);
    return $exp >= time();
}

/**
 * Проверка Yandex SmartCaptcha.
 * При сбое сети/сервиса (не HTTP 200) — пропускаем, как в доке Яндекса.
 */
function form_guard_verify_smartcaptcha(string $token, string $ip = ''): bool
{
    $g = form_guard_cfg();
    if ($g['server_key'] === '') {
        return false;
    }
    $token = trim($token);
    if ($token === '') {
        return false;
    }
    if ($ip === '') {
        $ip = rate_limit_client_ip();
    }

    $ch = curl_init('https://smartcaptcha.cloud.yandex.ru/validate');
    if ($ch === false) {
        return true;
    }
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query([
            'secret' => $g['server_key'],
            'token' => $token,
            'ip' => $ip,
        ]),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 3,
        CURLOPT_CONNECTTIMEOUT => 2,
    ]);
    $out = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($out === false || $code !== 200) {
        // Сбой сервиса — не блокируем живых людей.
        return true;
    }
    $resp = json_decode($out, true);
    return is_array($resp) && (($resp['status'] ?? '') === 'ok');
}

/** Honeypot заполнен → бот. */
function form_guard_honeypot_tripped(array $data): bool
{
    $hp = trim((string)($data['website'] ?? $data['fax'] ?? ''));
    return $hp !== '';
}
