<?php

/**
 * Контекст устройства/ОС/браузера/таймзоны/страны (Cloudflare).
 * Язык не собираем.
 *
 * @param array<string,mixed>|null $fromClient
 * @return array{
 *   device_type:string,
 *   os_name:string,
 *   browser_name:string,
 *   timezone:string,
 *   country:string,
 *   user_agent:string,
 *   ip:string
 * }
 */
function client_context_collect(?array $fromClient = null): array
{
    $ua = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
    $parsed = client_context_parse_ua($ua);

    $timezone = '';
    if (is_array($fromClient)) {
        $timezone = client_context_sanitize_timezone((string)($fromClient['timezone'] ?? ''));
    }

    return [
        'device_type' => $parsed['device_type'],
        'os_name' => $parsed['os_name'],
        'browser_name' => $parsed['browser_name'],
        'timezone' => $timezone,
        'country' => client_context_country(),
        'user_agent' => function_exists('mb_substr')
            ? mb_substr($ua, 0, 250)
            : substr($ua, 0, 250),
        'ip' => client_context_ip(),
    ];
}

/**
 * @return array{device_type:string,os_name:string,browser_name:string}
 */
function client_context_parse_ua(string $ua): array
{
    $device = 'pc';
    if (preg_match('/ipad|tablet|kindle|silk|playbook|(android(?!.*mobile))/i', $ua)) {
        $device = 'tablet';
    } elseif (preg_match('/mobi|iphone|ipod|android.*mobile|windows phone|blackberry|opera mini|iemobile/i', $ua)) {
        $device = 'phone';
    }

    $os = 'other';
    if (preg_match('/android/i', $ua)) {
        $os = 'Android';
    } elseif (preg_match('/iphone|ipad|ipod/i', $ua)) {
        $os = 'iOS';
    } elseif (preg_match('/windows nt/i', $ua)) {
        $os = 'Windows';
    } elseif (preg_match('/mac os x|macintosh/i', $ua)) {
        $os = 'macOS';
    } elseif (preg_match('/linux/i', $ua)) {
        $os = 'Linux';
    }

    $browser = 'other';
    if (preg_match('/edg\//i', $ua)) {
        $browser = 'Edge';
    } elseif (preg_match('/opr\/|opera/i', $ua)) {
        $browser = 'Opera';
    } elseif (preg_match('/chrome|crios/i', $ua) && !preg_match('/edg\//i', $ua)) {
        $browser = 'Chrome';
    } elseif (preg_match('/firefox|fxios/i', $ua)) {
        $browser = 'Firefox';
    } elseif (preg_match('/safari/i', $ua) && !preg_match('/chrome|crios|android/i', $ua)) {
        $browser = 'Safari';
    } elseif (preg_match('/msie|trident/i', $ua)) {
        $browser = 'IE';
    }

    return [
        'device_type' => $device,
        'os_name' => $os,
        'browser_name' => $browser,
    ];
}

function client_context_sanitize_timezone(string $raw): string
{
    $raw = trim($raw);
    if ($raw === '' || strlen($raw) > 64) {
        return '';
    }
    if (!preg_match('/^[A-Za-z0-9_+\-\/]+$/', $raw)) {
        return '';
    }
    return $raw;
}

function client_context_country(): string
{
    $country = strtoupper(trim((string)($_SERVER['HTTP_CF_IPCOUNTRY'] ?? '')));
    if ($country === '' || $country === 'XX' || $country === 'T1') {
        return '';
    }
    if (!preg_match('/^[A-Z]{2}$/', $country)) {
        return '';
    }
    return $country;
}

function client_context_ip(): string
{
    if (function_exists('rate_limit_client_ip')) {
        return rate_limit_client_ip();
    }
    $cf = trim((string)($_SERVER['HTTP_CF_CONNECTING_IP'] ?? ''));
    if ($cf !== '' && filter_var($cf, FILTER_VALIDATE_IP)) {
        return $cf;
    }
    $ip = trim((string)($_SERVER['REMOTE_ADDR'] ?? ''));
    return $ip !== '' ? $ip : '';
}

/**
 * Короткая строка для Max / админки.
 * Пример: «телефон · Android · Chrome · Europe/Moscow · RU»
 */
function client_context_label(array $ctx): string
{
    $deviceMap = [
        'phone' => 'телефон',
        'tablet' => 'планшет',
        'pc' => 'ПК',
    ];
    $device = $deviceMap[(string)($ctx['device_type'] ?? '')] ?? '';
    $parts = array_values(array_filter([
        $device,
        trim((string)($ctx['os_name'] ?? '')),
        trim((string)($ctx['browser_name'] ?? '')),
        trim((string)($ctx['timezone'] ?? '')),
        trim((string)($ctx['country'] ?? '')),
    ], static function ($v) {
        return $v !== '' && $v !== 'other';
    }));

    return implode(' · ', $parts);
}

function client_context_normalize_device(?string $raw): string
{
    $raw = strtolower(trim((string)$raw));
    if ($raw === 'phone' || $raw === 'tablet' || $raw === 'pc') {
        return $raw;
    }
    return '';
}
