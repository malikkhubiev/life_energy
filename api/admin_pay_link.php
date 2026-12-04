<?php

session_start();
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

if (empty($_SESSION['leads_auth'])) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'message' => 'Нужен вход в админку'], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'message' => 'Method not allowed'], JSON_UNESCAPED_UNICODE);
    exit;
}

require_once dirname(__DIR__) . '/lib/payments.php';

$raw = file_get_contents('php://input');
$data = json_decode($raw ?: '', true);
if (!is_array($data)) {
    $data = $_POST;
}

$leadId = (int)($data['lead_id'] ?? 0);
$lead = $leadId > 0 ? leads_get($leadId) : null;
if (!$lead) {
    http_response_code(404);
    echo json_encode(['ok' => false, 'message' => 'Заявка не найдена'], JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    $result = payments_generate_yookassa_link($lead);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'message' => 'Ошибка создания платежа'], JSON_UNESCAPED_UNICODE);
    exit;
}

if (empty($result['ok'])) {
    http_response_code(502);
    echo json_encode(['ok' => false, 'message' => $result['error'] ?? 'Ошибка'], JSON_UNESCAPED_UNICODE);
    exit;
}

echo json_encode([
    'ok' => true,
    'confirmation_url' => $result['confirmation_url'],
    'payment_id' => (int)($result['payment']['id'] ?? 0),
    'status' => (string)($result['payment']['status'] ?? 'pending'),
    'reused' => !empty($result['reused']),
], JSON_UNESCAPED_UNICODE);
