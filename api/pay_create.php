<?php

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'message' => 'Method not allowed'], JSON_UNESCAPED_UNICODE);
    exit;
}

require_once dirname(__DIR__) . '/lib/yookassa.php';
require_once dirname(__DIR__) . '/lib/payments.php';
require_once dirname(__DIR__) . '/lib/rate_limit.php';

$limit = rate_limit_hit('api_pay_create', 10, 10 * 60);
if (!$limit['ok']) {
    rate_limit_reject_json($limit, 'Слишком много попыток оплаты. Попробуйте позже.');
}

$raw = file_get_contents('php://input');
$data = json_decode($raw ?: '', true);
if (!is_array($data)) {
    $data = $_POST;
}

$leadId = (int)($data['lead_id'] ?? 0);
$payToken = trim((string)($data['pay_token'] ?? ''));
$lead = null;

if ($payToken !== '') {
    $lead = leads_get_by_pay_token($payToken);
}
if (!$lead && $leadId > 0) {
    $lead = leads_get($leadId);
}

if (!$lead) {
    http_response_code(404);
    echo json_encode(['ok' => false, 'message' => 'Заявка не найдена'], JSON_UNESCAPED_UNICODE);
    exit;
}

// Персональная ссылка: токен обязателен и должен совпасть.
if ($payToken === '' || !hash_equals((string)$lead['pay_token'], $payToken)) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'message' => 'Недействительная ссылка оплаты'], JSON_UNESCAPED_UNICODE);
    exit;
}

$leadId = (int)$lead['id'];
$name = (string)$lead['name'];
$email = (string)$lead['email'];
$phone = (string)$lead['phone'];

$paid = db()->prepare("SELECT id FROM payments WHERE lead_id = :id AND status = 'succeeded' LIMIT 1");
$paid->execute([':id' => $leadId]);
if ($paid->fetch()) {
    http_response_code(409);
    echo json_encode(['ok' => false, 'message' => 'Эта заявка уже оплачена'], JSON_UNESCAPED_UNICODE);
    exit;
}

$cfg = app_config();
$product = $cfg['product'];
$amount = (int)$product['price_rubles'];
$siteUrl = rtrim((string)$cfg['site_url'], '/');

$clientId = trim((string)($data['metrika_client_id'] ?? $data['client_id'] ?? ''));
if ($clientId === '') {
    $clientId = (string)($lead['client_id'] ?? '');
}

$localId = 0;
try {
    $localId = payments_create([
        'lead_id' => $leadId,
        'yookassa_id' => 'tmp_' . bin2hex(random_bytes(8)),
        'status' => 'pending',
        'amount_rubles' => $amount,
        'name' => $name,
        'email' => $email,
        'phone' => $phone,
        'yclid' => (string)($lead['yclid'] ?? ''),
        'client_id' => $clientId,
        'utm_source' => (string)($lead['utm_source'] ?? ''),
        'utm_medium' => (string)($lead['utm_medium'] ?? ''),
        'utm_campaign' => (string)($lead['utm_campaign'] ?? ''),
        'confirmation_url' => '',
    ]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'message' => 'Не удалось создать платёж'], JSON_UNESCAPED_UNICODE);
    exit;
}

$returnUrl = $siteUrl . '/pay_success.php?pid=' . $localId;
$result = yookassa_create_payment([
    'amount_rubles' => $amount,
    'description' => (string)$product['description'],
    'return_url' => $returnUrl,
    'email' => $email,
    'phone' => $phone,
    'metadata' => [
        'local_payment_id' => (string)$localId,
        'lead_id' => (string)$leadId,
        'pay_token' => (string)$lead['pay_token'],
        'product' => 'course',
    ],
]);

if (empty($result['ok'])) {
    $del = db()->prepare('DELETE FROM payments WHERE id = :id');
    $del->execute([':id' => $localId]);
    http_response_code(502);
    echo json_encode(['ok' => false, 'message' => $result['error'] ?? 'Ошибка ЮKassa'], JSON_UNESCAPED_UNICODE);
    exit;
}

$yk = $result['data'];
$ykId = (string)($yk['id'] ?? '');
$confirmUrl = (string)($yk['confirmation']['confirmation_url'] ?? '');
if ($ykId === '' || $confirmUrl === '') {
    http_response_code(502);
    echo json_encode(['ok' => false, 'message' => 'ЮKassa не вернула ссылку на оплату'], JSON_UNESCAPED_UNICODE);
    exit;
}

$upd = db()->prepare(
    'UPDATE payments
     SET yookassa_id = :yk, confirmation_url = :url, status = :status, raw_json = :raw
     WHERE id = :id'
);
$upd->execute([
    ':yk' => $ykId,
    ':url' => $confirmUrl,
    ':status' => (string)($yk['status'] ?? 'pending'),
    ':raw' => json_encode($yk, JSON_UNESCAPED_UNICODE),
    ':id' => $localId,
]);

echo json_encode([
    'ok' => true,
    'id' => $localId,
    'confirmation_url' => $confirmUrl,
], JSON_UNESCAPED_UNICODE);
