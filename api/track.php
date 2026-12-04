<?php

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false]);
    exit;
}

require_once dirname(__DIR__) . '/lib/visitors.php';

$raw = file_get_contents('php://input');
$data = json_decode($raw ?: '', true);
if (!is_array($data)) {
    // sendBeacon иногда шлёт как form field
    $data = $_POST;
}

try {
    visitors_track([
        'visitor_key' => (string)($data['visitor_key'] ?? ''),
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
