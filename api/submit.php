<?php

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Methods: POST, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type');
    http_response_code(204);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'message' => 'Method not allowed'], JSON_UNESCAPED_UNICODE);
    exit;
}

require_once dirname(__DIR__) . '/lib/storage.php';

$raw = file_get_contents('php://input');
$data = json_decode($raw ?: '', true);
if (!is_array($data)) {
    $data = $_POST;
}

$name = trim((string)($data['name'] ?? ''));
$email = trim((string)($data['email'] ?? ''));
$phone = trim((string)($data['phone'] ?? ''));
$digits = preg_replace('/\D+/', '', $phone) ?: '';

if (mb_strlen($name) < 2) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'message' => 'Укажите имя'], JSON_UNESCAPED_UNICODE);
    exit;
}
if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'message' => 'Укажите корректный email'], JSON_UNESCAPED_UNICODE);
    exit;
}
if (strlen($digits) < 11) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'message' => 'Укажите телефон'], JSON_UNESCAPED_UNICODE);
    exit;
}

$clientId = trim((string)(
    $data['metrika_client_id']
    ?? $data['client_id']
    ?? $data['ClientID']
    ?? ''
));
$visitorKey = preg_replace('/[^a-zA-Z0-9_-]/', '', (string)($data['visitor_key'] ?? '')) ?: '';

try {
    $existing = leads_find_duplicate($email, $phone);
    if ($existing) {
        // Дубликат email/телефона — новую строку не создаём, клиенту всё равно «ок».
        if ($visitorKey !== '') {
            leads_set_visitor_key((int)$existing['id'], $visitorKey);
        }
        echo json_encode([
            'ok' => true,
            'id' => (int)$existing['id'],
            'duplicate' => true,
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $id = leads_create([
        'name' => $name,
        'email' => $email,
        'phone' => $phone,
        'yclid' => (string)($data['yclid'] ?? ''),
        'client_id' => $clientId,
        'visitor_key' => $visitorKey,
        'utm_source' => (string)($data['utm_source'] ?? ''),
        'utm_medium' => (string)($data['utm_medium'] ?? ''),
        'utm_campaign' => (string)($data['utm_campaign'] ?? ''),
        'utm_content' => (string)($data['utm_content'] ?? ''),
        'utm_term' => (string)($data['utm_term'] ?? ''),
        'landing_url' => (string)($data['landing_url'] ?? ''),
        'referrer' => (string)($data['referrer'] ?? ''),
    ]);
    echo json_encode(['ok' => true, 'id' => $id], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'ok' => false,
        'message' => 'Не удалось сохранить заявку',
        'hint' => 'submit',
    ], JSON_UNESCAPED_UNICODE);
}
