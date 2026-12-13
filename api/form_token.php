<?php

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET' && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'message' => 'Method not allowed'], JSON_UNESCAPED_UNICODE);
    exit;
}

require_once dirname(__DIR__) . '/lib/form_guard.php';
require_once dirname(__DIR__) . '/lib/rate_limit.php';

$limit = rate_limit_hit('api_form_token', 30, 10 * 60);
if (!$limit['ok']) {
    rate_limit_reject_json($limit, 'Слишком много запросов. Попробуйте позже.');
}

try {
    $g = form_guard_cfg();
    if ($g['secret'] === '' || $g['client_key'] === '') {
        http_response_code(503);
        echo json_encode([
            'ok' => false,
            'message' => 'Защита формы не настроена',
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    echo json_encode([
        'ok' => true,
        'form_token' => form_guard_issue_token(),
        'smartcaptcha_client_key' => $g['client_key'],
        'ttl' => $g['token_ttl'],
    ], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'ok' => false,
        'message' => 'Не удалось выдать токен формы',
    ], JSON_UNESCAPED_UNICODE);
}
