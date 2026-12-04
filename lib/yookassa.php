<?php

require_once __DIR__ . '/db.php';

const YOOKASSA_API = 'https://api.yookassa.ru/v3';

function yookassa_configured(): bool
{
    $y = app_config()['yookassa'] ?? [];
    return trim((string)($y['shop_id'] ?? '')) !== ''
        && trim((string)($y['secret_key'] ?? '')) !== '';
}

/**
 * @return array{ok:bool,data?:array,error?:string,http?:int}
 */
function yookassa_request(string $method, string $path, ?array $body = null, ?string $idempotenceKey = null): array
{
    if (!yookassa_configured()) {
        return ['ok' => false, 'error' => 'ЮKassa не настроена в config.php'];
    }
    $y = app_config()['yookassa'];
    $url = YOOKASSA_API . $path;
    $headers = [
        'Content-Type: application/json',
        'Authorization: Basic ' . base64_encode($y['shop_id'] . ':' . $y['secret_key']),
    ];
    if ($idempotenceKey) {
        $headers[] = 'Idempotence-Key: ' . $idempotenceKey;
    }

    $ch = curl_init($url);
    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => strtoupper($method),
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_TIMEOUT => 30,
    ];
    if ($body !== null) {
        $opts[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_UNICODE);
    }
    curl_setopt_array($ch, $opts);
    $raw = curl_exec($ch);
    $errno = curl_errno($ch);
    $err = curl_error($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    unset($ch);

    if ($errno) {
        return ['ok' => false, 'error' => 'cURL: ' . $err, 'http' => $code];
    }
    $data = json_decode((string)$raw, true);
    if (!is_array($data)) {
        return ['ok' => false, 'error' => 'Некорректный ответ ЮKassa', 'http' => $code];
    }
    if ($code >= 400) {
        $msg = (string)($data['description'] ?? $data['message'] ?? $raw);
        return ['ok' => false, 'error' => 'ЮKassa HTTP ' . $code . ': ' . $msg, 'data' => $data, 'http' => $code];
    }
    return ['ok' => true, 'data' => $data, 'http' => $code];
}

/**
 * @param array{
 *   amount_rubles:int,
 *   description:string,
 *   return_url:string,
 *   metadata?:array<string,string>,
 *   email?:string,
 *   phone?:string
 * } $opts
 * @return array{ok:bool,data?:array,error?:string}
 */
function yookassa_create_payment(array $opts): array
{
    $y = app_config()['yookassa'];
    $amount = number_format((int)$opts['amount_rubles'], 2, '.', '');
    $body = [
        'amount' => ['value' => $amount, 'currency' => 'RUB'],
        'capture' => !empty($y['capture']),
        'confirmation' => [
            'type' => 'redirect',
            'return_url' => (string)$opts['return_url'],
        ],
        'description' => mb_substr((string)$opts['description'], 0, 128),
        'metadata' => $opts['metadata'] ?? [],
    ];

    $email = trim((string)($opts['email'] ?? ''));
    $phone = preg_replace('/\D+/', '', (string)($opts['phone'] ?? '')) ?: '';
    if (isset($y['vat_code']) && $y['vat_code'] !== null && $y['vat_code'] !== '' && ($email !== '' || $phone !== '')) {
        $item = [
            'description' => mb_substr((string)($y['receipt_description'] ?: $opts['description']), 0, 128),
            'quantity' => '1.00',
            'amount' => ['value' => $amount, 'currency' => 'RUB'],
            'vat_code' => (int)$y['vat_code'],
            'payment_mode' => 'full_payment',
            'payment_subject' => (string)($y['payment_subject'] ?? 'intellectual_activity'),
        ];
        $customer = [];
        if ($email !== '') {
            $customer['email'] = $email;
        }
        if ($phone !== '') {
            $customer['phone'] = $phone;
        }
        $receipt = ['customer' => $customer, 'items' => [$item]];
        if (isset($y['tax_system_code']) && $y['tax_system_code'] !== null && $y['tax_system_code'] !== '') {
            $receipt['tax_system_code'] = (int)$y['tax_system_code'];
        }
        $body['receipt'] = $receipt;
    }

    $key = bin2hex(random_bytes(16));
    return yookassa_request('POST', '/payments', $body, $key);
}

function yookassa_get_payment(string $paymentId): array
{
    $paymentId = trim($paymentId);
    if ($paymentId === '') {
        return ['ok' => false, 'error' => 'Пустой payment id'];
    }
    return yookassa_request('GET', '/payments/' . rawurlencode($paymentId));
}
