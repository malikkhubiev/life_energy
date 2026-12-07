<?php

header('Content-Type: application/json; charset=utf-8');

require_once dirname(__DIR__) . '/lib/yookassa.php';
require_once dirname(__DIR__) . '/lib/payments.php';
require_once dirname(__DIR__) . '/lib/rate_limit.php';

$limit = rate_limit_hit('api_yookassa_webhook', 120, 60);
if (!$limit['ok']) {
    rate_limit_reject_json($limit, 'webhook rate limit');
}

$raw = file_get_contents('php://input');
$event = json_decode($raw ?: '', true);
if (!is_array($event)) {
    http_response_code(400);
    echo json_encode(['ok' => false]);
    exit;
}

$object = $event['object'] ?? null;
$ykId = is_array($object) ? (string)($object['id'] ?? '') : '';
if ($ykId === '') {
    http_response_code(400);
    echo json_encode(['ok' => false, 'message' => 'no payment id']);
    exit;
}

// Проверяем статус у ЮKassa, не доверяем телу уведомления целиком.
$fetched = yookassa_get_payment($ykId);
if (empty($fetched['ok'])) {
    http_response_code(502);
    echo json_encode(['ok' => false, 'message' => $fetched['error'] ?? 'fetch failed']);
    exit;
}
$ykPayment = $fetched['data'];

$payment = payments_get_by_yookassa_id($ykId);
if (!$payment) {
    $metaLocal = (int)($ykPayment['metadata']['local_payment_id'] ?? 0);
    if ($metaLocal > 0) {
        $payment = payments_get($metaLocal);
    }
}
if (!$payment) {
    // Не наша оплата / ещё не записали — 200, чтобы ЮKassa не долбила.
    echo json_encode(['ok' => true, 'skipped' => true]);
    exit;
}

$result = payments_apply_yookassa_status($payment, $ykPayment);
echo json_encode(['ok' => !empty($result['ok'])], JSON_UNESCAPED_UNICODE);
