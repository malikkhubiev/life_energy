<?php

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    // Только same-origin форма; preflight с чужих доменов не открываем.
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
require_once dirname(__DIR__) . '/lib/form_guard.php';
require_once dirname(__DIR__) . '/lib/client_context.php';
require_once dirname(__DIR__) . '/lib/visitors.php';

$limit = rate_limit_hit('api_submit', 10, 10 * 60);
if (!$limit['ok']) {
    rate_limit_reject_json($limit, 'Слишком много заявок с вашего адреса. Попробуйте позже.');
}

$raw = file_get_contents('php://input');
$data = json_decode($raw ?: '', true);
if (!is_array($data)) {
    $data = $_POST;
}

// Honeypot: бот заполнил скрытое поле — тихо «принимаем», ничего не сохраняем.
if (form_guard_honeypot_tripped($data)) {
    echo json_encode(['ok' => true, 'id' => 0], JSON_UNESCAPED_UNICODE);
    exit;
}

$formToken = trim((string)($data['form_token'] ?? ''));
if (!form_guard_verify_token($formToken)) {
    http_response_code(400);
    echo json_encode([
        'ok' => false,
        'message' => 'Обнови страницу и отправь заявку ещё раз',
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

$smartToken = trim((string)(
    $data['smart-token']
    ?? $data['smart_token']
    ?? $data['smartcaptcha_token']
    ?? ''
));
if (!form_guard_verify_smartcaptcha($smartToken)) {
    http_response_code(400);
    echo json_encode([
        'ok' => false,
        'message' => 'Подтверди, что ты не робот',
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

$name = trim((string)($data['name'] ?? ''));
$email = trim((string)($data['email'] ?? ''));
$phone = trim((string)($data['phone'] ?? ''));
$digits = preg_replace('/\D+/', '', $phone) ?: '';

$consentRaw = $data['consent_pd'] ?? false;
$consentPd = $consentRaw === true
    || $consentRaw === 1
    || $consentRaw === '1'
    || $consentRaw === 'true'
    || $consentRaw === 'on'
    || $consentRaw === 'yes';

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
// Телефон необязателен: если передан — проверяем формат, иначе сохраняем пустым.
if ($phone !== '' && strlen($digits) < 11) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'message' => 'Укажите корректный телефон'], JSON_UNESCAPED_UNICODE);
    exit;
}
if ($phone === '') {
    $digits = '';
}
if (!$consentPd) {
    http_response_code(400);
    echo json_encode([
        'ok' => false,
        'message' => 'Нужно согласие на обработку персональных данных',
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

$clientId = trim((string)(
    $data['metrika_client_id']
    ?? $data['client_id']
    ?? $data['ClientID']
    ?? ''
));
$visitorKey = preg_replace('/[^a-zA-Z0-9_-]/', '', (string)($data['visitor_key'] ?? '')) ?: '';

$consentAt = trim((string)($data['consent_pd_at'] ?? ''));
if ($consentAt === '' || strtotime($consentAt) === false) {
    $consentAt = gmdate('c');
}
$consentVersion = mb_substr(trim((string)($data['consent_version'] ?? '2026-12-07')), 0, 32);
$analyticsConsentRaw = $data['analytics_consent'] ?? false;
$analyticsConsent = $analyticsConsentRaw === true
    || $analyticsConsentRaw === 1
    || $analyticsConsentRaw === '1'
    || $analyticsConsentRaw === 'true';

// Связь по заявке/встрече — в рамках согласия на ПДн, не рекламная рассылка.
$consentMarketing = false;

try {
    $existing = leads_find_duplicate($email, $phone);
    if ($existing) {
        // Дубликат email/телефона — новую строку не создаём, клиенту всё равно «ок».
        if ($visitorKey !== '') {
            leads_set_visitor_key((int)$existing['id'], $visitorKey);
            try {
                visitors_track([
                    'visitor_key' => $visitorKey,
                    'left_lead' => true,
                    'touched_form' => true,
                ]);
            } catch (Throwable $e) {
            }
        }
        leads_touch_consent((int)$existing['id'], [
            'consent_pd' => 1,
            'consent_pd_at' => $consentAt,
            'consent_version' => $consentVersion,
            'analytics_consent' => $analyticsConsent ? 1 : 0,
            'consent_marketing' => $consentMarketing ? 1 : 0,
        ]);
        echo json_encode([
            'ok' => true,
            'id' => (int)$existing['id'],
            'duplicate' => true,
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $clientPayload = $data['client'] ?? null;
    if (!is_array($clientPayload)) {
        $clientPayload = [];
    }
    $ctx = client_context_collect($clientPayload);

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
        'consent_pd' => 1,
        'consent_pd_at' => $consentAt,
        'consent_version' => $consentVersion,
        'analytics_consent' => $analyticsConsent ? 1 : 0,
        'consent_marketing' => $consentMarketing ? 1 : 0,
        'ip' => $ctx['ip'],
        'user_agent' => $ctx['user_agent'],
        'device_type' => $ctx['device_type'],
        'os_name' => $ctx['os_name'],
        'browser_name' => $ctx['browser_name'],
        'timezone' => $ctx['timezone'],
        'country' => $ctx['country'],
    ]);

    if ($visitorKey !== '') {
        try {
            visitors_track([
                'visitor_key' => $visitorKey,
                'left_lead' => true,
                'touched_form' => true,
                'device_type' => $ctx['device_type'],
                'country' => $ctx['country'],
            ]);
        } catch (Throwable $e) {
        }
    }

    require_once dirname(__DIR__) . '/lib/notify.php';
    notify_new_lead([
        'id' => $id,
        'name' => $name,
        'email' => $email,
        'phone' => $phone,
        'device_type' => $ctx['device_type'],
        'os_name' => $ctx['os_name'],
        'browser_name' => $ctx['browser_name'],
        'timezone' => $ctx['timezone'],
        'country' => $ctx['country'],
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
