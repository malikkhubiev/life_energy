<?php

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'message' => 'POST only']);
    exit;
}

require_once dirname(__DIR__) . '/lib/visitors.php';
require_once dirname(__DIR__) . '/lib/rate_limit.php';

$limit = rate_limit_hit('api_track', 60, 60);
if (!$limit['ok']) {
    rate_limit_reject_json($limit, 'Too many track requests');
}

$raw = file_get_contents('php://input');
$data = json_decode($raw ?: '', true);
if (!is_array($data) || !$data) {
    $data = $_POST;
}
if ((!is_array($data) || !$data) && is_string($raw) && strpos($raw, '=') !== false) {
    parse_str($raw, $parsed);
    if (is_array($parsed) && $parsed) {
        $data = $parsed;
    }
}
if (!is_array($data)) {
    $data = [];
}

$key = preg_replace('/[^a-zA-Z0-9_-]/', '', (string)($data['visitor_key'] ?? '')) ?: '';
if ($key === '') {
    http_response_code(400);
    echo json_encode([
        'ok' => false,
        'message' => 'visitor_key required',
        'hint' => 'track',
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

$sections = $data['sections'] ?? ($data['scroll_sections'] ?? '');
if (is_string($sections) && $sections === '' && !empty($data['section'])) {
    $sections = (string)$data['section'];
}

try {
    $saved = visitors_track([
        'visitor_key' => $key,
        'dwell_sec' => (int)($data['dwell_sec'] ?? 0),
        'hit_vstrecha' => !empty($data['hit_vstrecha']) && $data['hit_vstrecha'] !== '0',
        'hit_programma' => !empty($data['hit_programma']) && $data['hit_programma'] !== '0',
        'touched_form' => !empty($data['touched_form']) && $data['touched_form'] !== '0',
        'landing' => (string)($data['landing'] ?? ''),
        'sections' => $sections,
    ]);
    if (!$saved) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'message' => 'not saved', 'hint' => 'track'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    // hint=track — чтобы в Network не путать с submit.php {"ok":true,"id":N}
    echo json_encode([
        'ok' => true,
        'hint' => 'track',
        'visitor_id' => $saved['id'],
        'dwell' => $saved['dwell'],
    ], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'message' => 'track failed', 'hint' => 'track'], JSON_UNESCAPED_UNICODE);
}
