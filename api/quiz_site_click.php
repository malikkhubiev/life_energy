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

$limit = rate_limit_hit('api_quiz_site_click', 30, 10 * 60);
if (!$limit['ok']) {
    rate_limit_reject_json($limit, 'Слишком много запросов. Попробуйте позже.');
}

$raw = file_get_contents('php://input');
$data = json_decode($raw ?: '', true);
if (!is_array($data)) {
    $data = [];
}
// urlencoded / multipart → $_POST; JSON → $data. Приоритет у явного id.
$id = (int)($_POST['id'] ?? $data['id'] ?? 0);
if ($id <= 0 && is_string($raw) && $raw !== '') {
    parse_str($raw, $parsed);
    if (is_array($parsed)) {
        $id = (int)($parsed['id'] ?? 0);
    }
}
if ($id <= 0) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'message' => 'Некорректный id'], JSON_UNESCAPED_UNICODE);
    exit;
}

$lead = quiz_leads_get($id);
if (!$lead) {
    http_response_code(404);
    echo json_encode(['ok' => false, 'message' => 'Не найдено'], JSON_UNESCAPED_UNICODE);
    exit;
}

$marked = false;
$clickedAt = trim((string)($lead['clicked_site_at'] ?? ''));
try {
    $marked = quiz_leads_mark_site_click($id);
    $fresh = quiz_leads_get($id) ?: $lead;
    $clickedAt = trim((string)($fresh['clicked_site_at'] ?? ''));
    if ($marked) {
        notify_quiz_site_click($fresh);
    }
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'message' => 'temporary'], JSON_UNESCAPED_UNICODE);
    exit;
}

echo json_encode([
    'ok' => true,
    'marked' => $marked,
    'clicked_site_at' => $clickedAt !== '' ? $clickedAt : null,
], JSON_UNESCAPED_UNICODE);
