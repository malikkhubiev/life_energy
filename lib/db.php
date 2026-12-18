<?php

function app_config(): array
{
    static $cfg = null;
    if ($cfg === null) {
        $path = dirname(__DIR__) . '/config.php';
        if (!is_file($path)) {
            throw new RuntimeException('Missing config.php');
        }
        $cfg = require $path;
    }
    return $cfg;
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $c = app_config()['db'];
    $dsn = sprintf(
        'mysql:host=%s;dbname=%s;charset=%s',
        $c['host'],
        $c['name'],
        $c['charset'] ?? 'utf8mb4'
    );
    $pdo = new PDO($dsn, $c['user'], $c['pass'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    ensure_leads_table($pdo);
    ensure_payments_table($pdo);
    ensure_visitors_table($pdo);
    ensure_quiz_leads_table($pdo);
    return $pdo;
}

function db_has_column(PDO $pdo, string $table, string $column): bool
{
    $stmt = $pdo->prepare(
        'SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c'
    );
    $stmt->execute([':t' => $table, ':c' => $column]);
    return (int)$stmt->fetchColumn() > 0;
}

function ensure_leads_table(PDO $pdo): void
{
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS leads (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            name VARCHAR(191) NOT NULL DEFAULT '',
            email VARCHAR(191) NOT NULL DEFAULT '',
            phone VARCHAR(64) NOT NULL DEFAULT '',
            yclid VARCHAR(128) NOT NULL DEFAULT '',
            client_id VARCHAR(64) NOT NULL DEFAULT '',
            utm_source VARCHAR(191) NOT NULL DEFAULT '',
            utm_medium VARCHAR(191) NOT NULL DEFAULT '',
            utm_campaign VARCHAR(191) NOT NULL DEFAULT '',
            utm_content VARCHAR(191) NOT NULL DEFAULT '',
            utm_term VARCHAR(191) NOT NULL DEFAULT '',
            landing_url TEXT NULL,
            referrer TEXT NULL,
            pay_token VARCHAR(64) NULL DEFAULT NULL,
            status ENUM('new','converted') NOT NULL DEFAULT 'new',
            converted_at DATETIME NULL DEFAULT NULL,
            consent_pd TINYINT(1) NOT NULL DEFAULT 0,
            consent_pd_at DATETIME NULL DEFAULT NULL,
            consent_version VARCHAR(32) NOT NULL DEFAULT '',
            analytics_consent TINYINT(1) NOT NULL DEFAULT 0,
            PRIMARY KEY (id),
            KEY idx_status_created (status, created_at),
            KEY idx_created (created_at),
            KEY idx_email (email),
            UNIQUE KEY uq_pay_token (pay_token)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    if (!db_has_column($pdo, 'leads', 'pay_token')) {
        $pdo->exec('ALTER TABLE leads ADD COLUMN pay_token VARCHAR(64) NULL DEFAULT NULL AFTER referrer');
        try {
            $pdo->exec('ALTER TABLE leads ADD UNIQUE KEY uq_pay_token (pay_token)');
        } catch (Throwable $e) {
            // индекс уже есть
        }
    }

    if (!db_has_column($pdo, 'leads', 'visitor_key')) {
        $pdo->exec(
            "ALTER TABLE leads ADD COLUMN visitor_key VARCHAR(64) NOT NULL DEFAULT '' AFTER client_id"
        );
        try {
            $pdo->exec('ALTER TABLE leads ADD KEY idx_visitor_key (visitor_key)');
        } catch (Throwable $e) {
            // индекс уже есть
        }
    }

    if (!db_has_column($pdo, 'leads', 'admin_comment')) {
        $pdo->exec(
            'ALTER TABLE leads ADD COLUMN admin_comment TEXT NULL AFTER converted_at'
        );
    }

    if (!db_has_column($pdo, 'leads', 'telemost_url')) {
        $pdo->exec(
            'ALTER TABLE leads ADD COLUMN telemost_url VARCHAR(512) NULL DEFAULT NULL AFTER admin_comment'
        );
    }

    if (!db_has_column($pdo, 'leads', 'consent_pd')) {
        $pdo->exec(
            'ALTER TABLE leads ADD COLUMN consent_pd TINYINT(1) NOT NULL DEFAULT 0 AFTER telemost_url'
        );
    }
    if (!db_has_column($pdo, 'leads', 'consent_pd_at')) {
        $pdo->exec(
            'ALTER TABLE leads ADD COLUMN consent_pd_at DATETIME NULL DEFAULT NULL AFTER consent_pd'
        );
    }
    if (!db_has_column($pdo, 'leads', 'consent_version')) {
        $pdo->exec(
            "ALTER TABLE leads ADD COLUMN consent_version VARCHAR(32) NOT NULL DEFAULT '' AFTER consent_pd_at"
        );
    }
    if (!db_has_column($pdo, 'leads', 'analytics_consent')) {
        $pdo->exec(
            'ALTER TABLE leads ADD COLUMN analytics_consent TINYINT(1) NOT NULL DEFAULT 0 AFTER consent_version'
        );
    }
    if (!db_has_column($pdo, 'leads', 'consent_marketing')) {
        $pdo->exec(
            'ALTER TABLE leads ADD COLUMN consent_marketing TINYINT(1) NOT NULL DEFAULT 0 AFTER analytics_consent'
        );
    }

    $leadCtx = [
        'ip' => "VARCHAR(45) NOT NULL DEFAULT ''",
        'user_agent' => "VARCHAR(255) NOT NULL DEFAULT ''",
        'device_type' => "VARCHAR(16) NOT NULL DEFAULT ''",
        'os_name' => "VARCHAR(32) NOT NULL DEFAULT ''",
        'browser_name' => "VARCHAR(48) NOT NULL DEFAULT ''",
        'timezone' => "VARCHAR(64) NOT NULL DEFAULT ''",
        'country' => "VARCHAR(8) NOT NULL DEFAULT ''",
    ];
    foreach ($leadCtx as $col => $definition) {
        if (!db_has_column($pdo, 'leads', $col)) {
            $pdo->exec("ALTER TABLE leads ADD COLUMN {$col} {$definition}");
        }
    }

    // Старым заявкам без токена — выдать уникальный.
    $missing = $pdo->query(
        "SELECT id FROM leads WHERE pay_token IS NULL OR pay_token = ''"
    )->fetchAll();
    foreach ($missing as $row) {
        $tok = bin2hex(random_bytes(16));
        $upd = $pdo->prepare('UPDATE leads SET pay_token = :t WHERE id = :id');
        $upd->execute([':t' => $tok, ':id' => (int)$row['id']]);
    }
}

function lead_pay_url(string $token): string
{
    $base = rtrim((string)(app_config()['site_url'] ?? ''), '/');
    return $base . '/oplata.php?t=' . rawurlencode($token);
}

function ensure_payments_table(PDO $pdo): void
{
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS payments (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            lead_id INT UNSIGNED NULL DEFAULT NULL,
            yookassa_id VARCHAR(64) NOT NULL DEFAULT '',
            status VARCHAR(32) NOT NULL DEFAULT 'pending',
            amount_rubles INT UNSIGNED NOT NULL DEFAULT 0,
            income_rubles DECIMAL(12,2) NULL DEFAULT NULL,
            fee_rubles DECIMAL(12,2) NULL DEFAULT NULL,
            receipt_fee_rubles DECIMAL(12,2) NULL DEFAULT NULL,
            name VARCHAR(191) NOT NULL DEFAULT '',
            email VARCHAR(191) NOT NULL DEFAULT '',
            phone VARCHAR(64) NOT NULL DEFAULT '',
            yclid VARCHAR(128) NOT NULL DEFAULT '',
            client_id VARCHAR(64) NOT NULL DEFAULT '',
            utm_source VARCHAR(191) NOT NULL DEFAULT '',
            utm_medium VARCHAR(191) NOT NULL DEFAULT '',
            utm_campaign VARCHAR(191) NOT NULL DEFAULT '',
            confirmation_url TEXT NULL,
            paid_at DATETIME NULL DEFAULT NULL,
            metrika_sent TINYINT(1) NOT NULL DEFAULT 0,
            raw_json MEDIUMTEXT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY uq_yookassa_id (yookassa_id),
            KEY idx_status_created (status, created_at),
            KEY idx_lead (lead_id),
            KEY idx_email (email)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    if (!db_has_column($pdo, 'payments', 'income_rubles')) {
        $pdo->exec(
            'ALTER TABLE payments ADD COLUMN income_rubles DECIMAL(12,2) NULL DEFAULT NULL AFTER amount_rubles'
        );
    }
    if (!db_has_column($pdo, 'payments', 'fee_rubles')) {
        $pdo->exec(
            'ALTER TABLE payments ADD COLUMN fee_rubles DECIMAL(12,2) NULL DEFAULT NULL AFTER income_rubles'
        );
    }
    if (!db_has_column($pdo, 'payments', 'receipt_fee_rubles')) {
        $pdo->exec(
            'ALTER TABLE payments ADD COLUMN receipt_fee_rubles DECIMAL(12,2) NULL DEFAULT NULL AFTER fee_rubles'
        );
    }
}

function visitor_scroll_columns(): array
{
    return [
        'scroll_problem_at',
        'scroll_invite_at',
        'scroll_stages_at',
        'scroll_format_at',
        'scroll_book_at',
    ];
}

/** key PAGE_SECTIONS → колонка visitors */
function visitor_scroll_key_map(): array
{
    return [
        'problem' => 'scroll_problem_at',
        'invite' => 'scroll_invite_at',
        'stages' => 'scroll_stages_at',
        'format' => 'scroll_format_at',
        'book' => 'scroll_book_at',
    ];
}

/** PAGE_LANDING → колонка hit_* (кроме home) */
function visitor_page_hit_map(): array
{
    return [
        'vstrecha' => 'hit_vstrecha',
        'programma' => 'hit_programma',
        'komu' => 'hit_komu',
        'faq' => 'hit_faq',
        'offer' => 'hit_offer',
        'privacy' => 'hit_privacy',
        'consent' => 'hit_consent',
    ];
}

function visitor_extra_page_columns(): array
{
    return [
        'hit_programma',
        'hit_komu',
        'hit_faq',
        'hit_offer',
        'hit_privacy',
        'hit_consent',
    ];
}

function ensure_visitors_table(PDO $pdo): void
{
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS visitors (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            visitor_key VARCHAR(64) NOT NULL,
            first_seen DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            last_seen DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            max_dwell_sec INT UNSIGNED NOT NULL DEFAULT 0,
            hit_vstrecha TINYINT(1) NOT NULL DEFAULT 0,
            hit_programma TINYINT(1) NOT NULL DEFAULT 0,
            hit_komu TINYINT(1) NOT NULL DEFAULT 0,
            hit_faq TINYINT(1) NOT NULL DEFAULT 0,
            hit_offer TINYINT(1) NOT NULL DEFAULT 0,
            hit_privacy TINYINT(1) NOT NULL DEFAULT 0,
            hit_consent TINYINT(1) NOT NULL DEFAULT 0,
            touched_form TINYINT(1) NOT NULL DEFAULT 0,
            left_lead TINYINT(1) NOT NULL DEFAULT 0,
            device_type VARCHAR(16) NOT NULL DEFAULT '',
            country VARCHAR(8) NOT NULL DEFAULT '',
            first_landing VARCHAR(64) NOT NULL DEFAULT '',
            last_landing VARCHAR(64) NOT NULL DEFAULT '',
            scroll_principle_at DATETIME NULL DEFAULT NULL,
            scroll_problem_at DATETIME NULL DEFAULT NULL,
            scroll_invite_at DATETIME NULL DEFAULT NULL,
            scroll_stages_at DATETIME NULL DEFAULT NULL,
            scroll_format_at DATETIME NULL DEFAULT NULL,
            scroll_book_at DATETIME NULL DEFAULT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY uq_visitor_key (visitor_key),
            KEY idx_dwell (max_dwell_sec),
            KEY idx_vstrecha (hit_vstrecha),
            KEY idx_programma (hit_programma),
            KEY idx_form (touched_form),
            KEY idx_lead (left_lead),
            KEY idx_device (device_type),
            KEY idx_first_seen (first_seen)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    $visitorExtra = [
        'left_lead' => 'TINYINT(1) NOT NULL DEFAULT 0',
        'device_type' => "VARCHAR(16) NOT NULL DEFAULT ''",
        'country' => "VARCHAR(8) NOT NULL DEFAULT ''",
    ];
    foreach ($visitorExtra as $col => $definition) {
        if (!db_has_column($pdo, 'visitors', $col)) {
            $pdo->exec("ALTER TABLE visitors ADD COLUMN {$col} {$definition}");
        }
    }

    // Подтянуть left_lead из уже сохранённых заявок с visitor_key.
    try {
        $pdo->exec(
            "UPDATE visitors v
             INNER JOIN leads l ON l.visitor_key = v.visitor_key AND l.visitor_key <> ''
             SET v.left_lead = 1
             WHERE v.left_lead = 0"
        );
    } catch (Throwable $e) {
    }

    $after = 'hit_vstrecha';
    $addedPageCols = [];
    foreach (visitor_extra_page_columns() as $col) {
        if (!db_has_column($pdo, 'visitors', $col)) {
            $pdo->exec(
                "ALTER TABLE visitors ADD COLUMN {$col} TINYINT(1) NOT NULL DEFAULT 0 AFTER {$after}"
            );
            $addedPageCols[] = $col;
        }
        $after = $col;
    }

    foreach (visitor_scroll_columns() as $col) {
        if (!db_has_column($pdo, 'visitors', $col)) {
            $pdo->exec("ALTER TABLE visitors ADD COLUMN {$col} DATETIME NULL DEFAULT NULL");
        }
    }

    // Один раз после ADD COLUMN — подтянуть флаги из уже сохранённых landing.
    if ($addedPageCols) {
        $pageByCol = array_flip(visitor_page_hit_map());
        foreach ($addedPageCols as $col) {
            $page = $pageByCol[$col] ?? '';
            if ($page === '') {
                continue;
            }
            try {
                $pdo->exec(
                    "UPDATE visitors SET {$col} = 1
                     WHERE {$col} = 0 AND (first_landing = " . $pdo->quote($page) . "
                        OR last_landing = " . $pdo->quote($page) . ")"
                );
            } catch (Throwable $e) {
            }
        }
    }

    try {
        $pdo->exec('ALTER TABLE visitors ADD KEY idx_first_seen (first_seen)');
    } catch (Throwable $e) {
        // индекс уже есть
    }
}

function ensure_quiz_leads_table(PDO $pdo): void
{
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS quiz_leads (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            email VARCHAR(191) NOT NULL DEFAULT '',
            quiz VARCHAR(64) NOT NULL DEFAULT 'energy-7-v2',
            primary_profile VARCHAR(191) NOT NULL DEFAULT '',
            secondary_profile VARCHAR(191) NOT NULL DEFAULT '',
            scores_json TEXT NULL,
            answers_json MEDIUMTEXT NULL,
            consent_pd TINYINT(1) NOT NULL DEFAULT 0,
            consent_pd_at DATETIME NULL DEFAULT NULL,
            consent_marketing TINYINT(1) NOT NULL DEFAULT 0,
            yclid VARCHAR(128) NOT NULL DEFAULT '',
            client_id VARCHAR(64) NOT NULL DEFAULT '',
            visitor_key VARCHAR(64) NOT NULL DEFAULT '',
            utm_source VARCHAR(191) NOT NULL DEFAULT '',
            utm_medium VARCHAR(191) NOT NULL DEFAULT '',
            utm_campaign VARCHAR(191) NOT NULL DEFAULT '',
            utm_content VARCHAR(191) NOT NULL DEFAULT '',
            utm_term VARCHAR(191) NOT NULL DEFAULT '',
            landing_url TEXT NULL,
            referrer TEXT NULL,
            clicked_site_at DATETIME NULL DEFAULT NULL,
            conversion_sent TINYINT(1) NOT NULL DEFAULT 0,
            conversion_sent_at DATETIME NULL DEFAULT NULL,
            conversion_error TEXT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY uq_quiz_email (email),
            KEY idx_quiz_created (created_at),
            KEY idx_quiz_visitor (visitor_key)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    if (!db_has_column($pdo, 'quiz_leads', 'clicked_site_at')) {
        $pdo->exec(
            'ALTER TABLE quiz_leads
             ADD COLUMN clicked_site_at DATETIME NULL DEFAULT NULL AFTER referrer'
        );
    }

    if (!db_has_column($pdo, 'quiz_leads', 'conversion_sent')) {
        $after = db_has_column($pdo, 'quiz_leads', 'clicked_site_at')
            ? ' AFTER clicked_site_at'
            : '';
        $pdo->exec(
            'ALTER TABLE quiz_leads
             ADD COLUMN conversion_sent TINYINT(1) NOT NULL DEFAULT 0' . $after . ',
             ADD COLUMN conversion_sent_at DATETIME NULL DEFAULT NULL AFTER conversion_sent,
             ADD COLUMN conversion_error TEXT NULL AFTER conversion_sent_at'
        );
    }
}
