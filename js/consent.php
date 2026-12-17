<?php
/**
 * Подключать как /js/consent.php — читает require_cookie_consent из config.php
 * и отдаёт consent.js с флагом. (Rewrite .js→.php на nginx/reg.ru не срабатывает.)
 */
header('Content-Type: application/javascript; charset=utf-8');
header('Cache-Control: private, no-cache, no-store, must-revalidate');
header('Pragma: no-cache');

$require = true;
$configPath = dirname(__DIR__) . '/config.php';
if (is_readable($configPath)) {
    $cfg = require $configPath;
    if (is_array($cfg) && array_key_exists('require_cookie_consent', $cfg)) {
        $require = (bool) $cfg['require_cookie_consent'];
    }
}

echo 'window.__REQUIRE_COOKIE_CONSENT__=' . ($require ? 'true' : 'false') . ";\n";
readfile(__DIR__ . '/consent.js');
