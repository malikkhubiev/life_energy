<?php

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'message' => 'Method not allowed'], JSON_UNESCAPED_UNICODE);
    exit;
}

require_once dirname(__DIR__) . '/lib/storage.php';
require_once dirname(__DIR__) . '/lib/rate_limit.php';
require_once dirname(__DIR__) . '/lib/notify.php';

$limit = rate_limit_hit('api_quiz_submit', 20, 10 * 60);
if (!$limit['ok']) {
    rate_limit_reject_json($limit, 'Слишком много попыток. Попробуйте позже.');
}

$raw = file_get_contents('php://input');
$data = json_decode($raw ?: '', true);
if (!is_array($data)) {
    $data = $_POST;
}

$email = leads_normalize_email((string)($data['email'] ?? ''));
if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'message' => 'Укажи корректный e-mail'], JSON_UNESCAPED_UNICODE);
    exit;
}

$consentRaw = $data['consent_personal_data'] ?? $data['consent_pd'] ?? false;
$consentPd = $consentRaw === true
    || $consentRaw === 1
    || $consentRaw === '1'
    || $consentRaw === 'true'
    || $consentRaw === 'on'
    || $consentRaw === 'yes';
if (!$consentPd) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'message' => 'Нужно согласие на обработку персональных данных'], JSON_UNESCAPED_UNICODE);
    exit;
}

$marketingRaw = $data['consent_marketing'] ?? false;
$consentMarketing = $marketingRaw === true
    || $marketingRaw === 1
    || $marketingRaw === '1'
    || $marketingRaw === 'true'
    || $marketingRaw === 'on'
    || $marketingRaw === 'yes';

$visitorKey = preg_replace('/[^a-zA-Z0-9_-]/', '', (string)($data['visitor_key'] ?? '')) ?: '';
if ($visitorKey === '' && isset($_COOKIE['vk'])) {
    $visitorKey = preg_replace('/[^a-zA-Z0-9_-]/', '', (string)$_COOKIE['vk']) ?: '';
}

try {
    $id = quiz_leads_upsert([
        'email' => $email,
        'quiz' => (string)($data['quiz'] ?? 'energy-7-v2'),
        'primary_profile' => (string)($data['primary_profile'] ?? ''),
        'secondary_profile' => (string)($data['secondary_profile'] ?? ''),
        'scores_json' => $data['scores'] ?? null,
        'answers_json' => $data['answers'] ?? null,
        'consent_pd' => 1,
        'consent_pd_at' => (string)($data['created_at'] ?? ''),
        'consent_marketing' => $consentMarketing ? 1 : 0,
        'yclid' => (string)($data['yclid'] ?? ''),
        'client_id' => (string)($data['client_id'] ?? ''),
        'visitor_key' => $visitorKey,
        'utm_source' => (string)($data['utm_source'] ?? ''),
        'utm_medium' => (string)($data['utm_medium'] ?? ''),
        'utm_campaign' => (string)($data['utm_campaign'] ?? ''),
        'utm_content' => (string)($data['utm_content'] ?? ''),
        'utm_term' => (string)($data['utm_term'] ?? ''),
        'landing_url' => (string)($data['landing_url'] ?? ($_SERVER['HTTP_REFERER'] ?? '')),
        'referrer' => (string)($data['referrer'] ?? ''),
    ]);
} catch (Throwable $e) {
    // Не блокируем UX сырым текстом ошибки; фронт всё равно откроет результат.
    http_response_code(500);
    echo json_encode([
        'ok' => false,
        'message' => 'temporary',
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

$lead = quiz_leads_get($id) ?: [
    'email' => $email,
    'primary_profile' => (string)($data['primary_profile'] ?? ''),
];
notify_quiz_email($lead);

echo json_encode([
    'ok' => true,
    'id' => $id,
], JSON_UNESCAPED_UNICODE);
