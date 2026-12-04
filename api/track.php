<?php

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Methods: POST, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type');
    http_response_code(204);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'message' => 'POST only']);
    exit;
}

require_once dirname(__DIR__) . '/lib/visitors.php';

$raw = file_get_contents('php://input');
$data = json_decode($raw ?: '', true);
if (!is_array($data) || $data === []) {
    $data = $_POST;
}
if ((!is_array($data) || $data === []) && is_string($raw) && $raw !== '') {
    // Иногда body приходит как query-string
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
    echo json_encode(['ok' => false, 'message' => 'visitor_key required'], JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    visitors_track([
        'visitor_key' => $key,
        'dwell_sec' => (int)($data['dwell_sec'] ?? 0),
        'hit_vstrecha' => !empty($data['hit_vstrecha']),
        'touched_form' => !empty($data['touched_form']),
        'landing' => (string)($data['landing'] ?? ''),
    ]);
    echo json_encode(['ok' => true]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'message' => 'track failed'], JSON_UNESCAPED_UNICODE);
}
