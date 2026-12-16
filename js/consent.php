<?php
/**
 * Отдаёт consent.js с флагом из config.php (require_cookie_consent).
 * URL остаётся /js/consent.js через rewrite в .htaccess.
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
