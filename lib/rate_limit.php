<?php

require_once __DIR__ . '/db.php';

function rate_limit_client_ip(): string
{
    $cf = trim((string)($_SERVER['HTTP_CF_CONNECTING_IP'] ?? ''));
    if ($cf !== '' && filter_var($cf, FILTER_VALIDATE_IP)) {
        return $cf;
    }
    $xff = trim((string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''));
    if ($xff !== '') {
        $first = trim(explode(',', $xff)[0]);
        if (filter_var($first, FILTER_VALIDATE_IP)) {
            return $first;
        }
    }
    $ip = trim((string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'));
    return $ip !== '' ? $ip : '0.0.0.0';
}

function ensure_rate_limits_table(PDO $pdo): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS rate_limits (
            rl_key VARCHAR(191) NOT NULL,
            window_start INT UNSIGNED NOT NULL,
            hits INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (rl_key)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    $done = true;
}

/**
 * Скользящее/оконное ограничение: не больше $maxHits за $windowSec.
 * @return array{ok:bool,remaining:int,retry_after:int}
 */
function rate_limit_hit(string $bucket, int $maxHits, int $windowSec): array
{
    $maxHits = max(1, $maxHits);
    $windowSec = max(1, $windowSec);
    $ip = rate_limit_client_ip();
    $key = mb_substr($bucket . ':' . $ip, 0, 191);
    $now = time();

    try {
        $pdo = db();
        ensure_rate_limits_table($pdo);

        $pdo->beginTransaction();
        $stmt = $pdo->prepare('SELECT window_start, hits FROM rate_limits WHERE rl_key = :k FOR UPDATE');
        $stmt->execute([':k' => $key]);
        $row = $stmt->fetch();

        if (!$row || ((int)$row['window_start'] + $windowSec) <= $now) {
            $ups = $pdo->prepare(
                'INSERT INTO rate_limits (rl_key, window_start, hits) VALUES (:k, :w, 1)
                 ON DUPLICATE KEY UPDATE window_start = VALUES(window_start), hits = 1'
            );
            $ups->execute([':k' => $key, ':w' => $now]);
            $pdo->commit();
            return ['ok' => true, 'remaining' => $maxHits - 1, 'retry_after' => $windowSec];
        }

        $hits = (int)$row['hits'];
        if ($hits >= $maxHits) {
            $pdo->commit();
            $retry = max(1, ((int)$row['window_start'] + $windowSec) - $now);
            return ['ok' => false, 'remaining' => 0, 'retry_after' => $retry];
        }

        $upd = $pdo->prepare('UPDATE rate_limits SET hits = hits + 1 WHERE rl_key = :k');
        $upd->execute([':k' => $key]);
        $pdo->commit();
        return [
            'ok' => true,
            'remaining' => max(0, $maxHits - $hits - 1),
            'retry_after' => max(1, ((int)$row['window_start'] + $windowSec) - $now),
        ];
    } catch (Throwable $e) {
        try {
            if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
        } catch (Throwable $ignore) {
        }
        // При сбое лимитера не блокируем сайт целиком.
        return ['ok' => true, 'remaining' => $maxHits, 'retry_after' => $windowSec];
    }
}

function rate_limit_reject_json(array $limit, string $message = 'Слишком много запросов. Попробуйте позже.'): void
{
    http_response_code(429);
    header('Content-Type: application/json; charset=utf-8');
    header('Retry-After: ' . (int)$limit['retry_after']);
    echo json_encode([
        'ok' => false,
        'message' => $message,
        'retry_after' => (int)$limit['retry_after'],
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

/** Сброс окна (например после успешного логина). */
function rate_limit_clear(string $bucket): void
{
    $ip = rate_limit_client_ip();
    $key = mb_substr($bucket . ':' . $ip, 0, 191);
    try {
        $pdo = db();
        ensure_rate_limits_table($pdo);
        $stmt = $pdo->prepare('DELETE FROM rate_limits WHERE rl_key = :k');
        $stmt->execute([':k' => $key]);
    } catch (Throwable $e) {
    }
}
