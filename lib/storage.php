<?php

require_once __DIR__ . '/db.php';

function leads_new_pay_token(): string
{
    return bin2hex(random_bytes(16));
}

function leads_create(array $data): int
{
    $token = trim((string)($data['pay_token'] ?? ''));
    if ($token === '') {
        $token = leads_new_pay_token();
    }
    $visitorKey = preg_replace('/[^a-zA-Z0-9_-]/', '', (string)($data['visitor_key'] ?? '')) ?: '';
    if (strlen($visitorKey) > 64) {
        $visitorKey = substr($visitorKey, 0, 64);
    }

    $consentAt = leads_normalize_consent_at((string)($data['consent_pd_at'] ?? ''));
    $sql = 'INSERT INTO leads (
        name, email, phone, yclid, client_id, visitor_key,
        utm_source, utm_medium, utm_campaign, utm_content, utm_term,
        landing_url, referrer, pay_token,
        consent_pd, consent_pd_at, consent_version, analytics_consent, consent_marketing,
        ip, user_agent, device_type, os_name, browser_name, timezone, country
    ) VALUES (
        :name, :email, :phone, :yclid, :client_id, :visitor_key,
        :utm_source, :utm_medium, :utm_campaign, :utm_content, :utm_term,
        :landing_url, :referrer, :pay_token,
        :consent_pd, :consent_pd_at, :consent_version, :analytics_consent, :consent_marketing,
        :ip, :user_agent, :device_type, :os_name, :browser_name, :timezone, :country
    )';
    $stmt = db()->prepare($sql);
    $stmt->execute([
        ':name' => mb_substr(trim((string)($data['name'] ?? '')), 0, 191),
        ':email' => mb_substr(trim((string)($data['email'] ?? '')), 0, 191),
        ':phone' => mb_substr(trim((string)($data['phone'] ?? '')), 0, 64),
        ':yclid' => mb_substr(trim((string)($data['yclid'] ?? '')), 0, 128),
        ':client_id' => mb_substr(trim((string)($data['client_id'] ?? '')), 0, 64),
        ':visitor_key' => $visitorKey,
        ':utm_source' => mb_substr(trim((string)($data['utm_source'] ?? '')), 0, 191),
        ':utm_medium' => mb_substr(trim((string)($data['utm_medium'] ?? '')), 0, 191),
        ':utm_campaign' => mb_substr(trim((string)($data['utm_campaign'] ?? '')), 0, 191),
        ':utm_content' => mb_substr(trim((string)($data['utm_content'] ?? '')), 0, 191),
        ':utm_term' => mb_substr(trim((string)($data['utm_term'] ?? '')), 0, 191),
        ':landing_url' => trim((string)($data['landing_url'] ?? '')),
        ':referrer' => trim((string)($data['referrer'] ?? '')),
        ':pay_token' => mb_substr($token, 0, 64),
        ':consent_pd' => !empty($data['consent_pd']) ? 1 : 0,
        ':consent_pd_at' => $consentAt,
        ':consent_version' => mb_substr(trim((string)($data['consent_version'] ?? '')), 0, 32),
        ':analytics_consent' => !empty($data['analytics_consent']) ? 1 : 0,
        ':consent_marketing' => !empty($data['consent_marketing']) ? 1 : 0,
        ':ip' => mb_substr(trim((string)($data['ip'] ?? '')), 0, 45),
        ':user_agent' => mb_substr(trim((string)($data['user_agent'] ?? '')), 0, 255),
        ':device_type' => mb_substr(trim((string)($data['device_type'] ?? '')), 0, 16),
        ':os_name' => mb_substr(trim((string)($data['os_name'] ?? '')), 0, 32),
        ':browser_name' => mb_substr(trim((string)($data['browser_name'] ?? '')), 0, 48),
        ':timezone' => mb_substr(trim((string)($data['timezone'] ?? '')), 0, 64),
        ':country' => mb_substr(trim((string)($data['country'] ?? '')), 0, 8),
    ]);
    return (int)db()->lastInsertId();
}

function leads_normalize_consent_at(string $raw): ?string
{
    $raw = trim($raw);
    if ($raw === '') {
        return date('Y-m-d H:i:s');
    }
    $ts = strtotime($raw);
    if ($ts === false) {
        return date('Y-m-d H:i:s');
    }
    return date('Y-m-d H:i:s', $ts);
}

/** @param array{consent_pd?:int,consent_pd_at?:string,consent_version?:string,analytics_consent?:int,consent_marketing?:int} $data */
function leads_touch_consent(int $id, array $data): void
{
    if ($id <= 0) {
        return;
    }
    $consentAt = leads_normalize_consent_at((string)($data['consent_pd_at'] ?? ''));
    $stmt = db()->prepare(
        'UPDATE leads
         SET consent_pd = :pd,
             consent_pd_at = :at,
             consent_version = :ver,
             analytics_consent = :an,
             consent_marketing = IF(:mkt = 1, 1, consent_marketing)
         WHERE id = :id'
    );
    $stmt->execute([
        ':pd' => !empty($data['consent_pd']) ? 1 : 0,
        ':at' => $consentAt,
        ':ver' => mb_substr(trim((string)($data['consent_version'] ?? '')), 0, 32),
        ':an' => !empty($data['analytics_consent']) ? 1 : 0,
        ':mkt' => !empty($data['consent_marketing']) ? 1 : 0,
        ':id' => $id,
    ]);
}

function leads_set_visitor_key(int $id, string $visitorKey): void
{
    $visitorKey = preg_replace('/[^a-zA-Z0-9_-]/', '', $visitorKey) ?: '';
    if ($id <= 0 || $visitorKey === '') {
        return;
    }
    if (strlen($visitorKey) > 64) {
        $visitorKey = substr($visitorKey, 0, 64);
    }
    $stmt = db()->prepare(
        "UPDATE leads SET visitor_key = :k
         WHERE id = :id AND (visitor_key = '' OR visitor_key IS NULL)"
    );
    $stmt->execute([':k' => $visitorKey, ':id' => $id]);
}

function leads_set_admin_comment(int $id, string $comment): bool
{
    if ($id <= 0) {
        return false;
    }
    $comment = trim($comment);
    if (mb_strlen($comment) > 4000) {
        $comment = mb_substr($comment, 0, 4000);
    }
    if (!leads_get($id)) {
        return false;
    }
    $stmt = db()->prepare('UPDATE leads SET admin_comment = :c WHERE id = :id');
    $stmt->execute([':c' => $comment === '' ? null : $comment, ':id' => $id]);
    return true;
}

/** @return array{ok:bool,url:?string} */
function leads_normalize_telemost_url(string $url): array
{
    $url = trim($url);
    if ($url === '') {
        return ['ok' => true, 'url' => null];
    }
    if (!preg_match('#^https?://#i', $url)) {
        $url = 'https://' . $url;
    }
    if (!filter_var($url, FILTER_VALIDATE_URL)) {
        return ['ok' => false, 'url' => null];
    }
    $scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));
    if ($scheme !== 'http' && $scheme !== 'https') {
        return ['ok' => false, 'url' => null];
    }
    if (mb_strlen($url) > 512) {
        $url = mb_substr($url, 0, 512);
    }
    return ['ok' => true, 'url' => $url];
}

function leads_set_telemost_url(int $id, string $url): bool
{
    if ($id <= 0) {
        return false;
    }
    $normalized = leads_normalize_telemost_url($url);
    if (!$normalized['ok']) {
        return false;
    }
    if (!leads_get($id)) {
        return false;
    }
    $stmt = db()->prepare('UPDATE leads SET telemost_url = :u WHERE id = :id');
    $stmt->execute([':u' => $normalized['url'], ':id' => $id]);
    return true;
}

function leads_get_by_pay_token(string $token): ?array
{
    $token = trim($token);
    if ($token === '') {
        return null;
    }
    $stmt = db()->prepare('SELECT * FROM leads WHERE pay_token = :t LIMIT 1');
    $stmt->execute([':t' => $token]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function leads_ensure_pay_token(array $lead): string
{
    $token = trim((string)($lead['pay_token'] ?? ''));
    if ($token !== '') {
        return $token;
    }
    $token = leads_new_pay_token();
    $stmt = db()->prepare('UPDATE leads SET pay_token = :t WHERE id = :id AND (pay_token = \'\' OR pay_token IS NULL)');
    $stmt->execute([':t' => $token, ':id' => (int)$lead['id']]);
    return $token;
}

/** Полная очистка всех таблиц приложения (leads, payments, visitors, quiz_leads). */
function db_wipe_all(): void
{
    $pdo = db();
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
    $pdo->exec('TRUNCATE TABLE payments');
    $pdo->exec('TRUNCATE TABLE leads');
    try {
        $pdo->exec('TRUNCATE TABLE visitors');
    } catch (Throwable $e) {
        // таблица может ещё не существовать на старом деплое
    }
    try {
        $pdo->exec('TRUNCATE TABLE quiz_leads');
    } catch (Throwable $e) {
        // таблица может ещё не существовать на старом деплое
    }
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
}

function leads_list(): array
{
    $stmt = db()->query(
        "SELECT * FROM leads ORDER BY
            CASE status WHEN 'new' THEN 0 ELSE 1 END,
            created_at DESC
         LIMIT 500"
    );
    return $stmt->fetchAll();
}

function leads_get(int $id): ?array
{
    $stmt = db()->prepare('SELECT * FROM leads WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $id]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function leads_delete(int $id): bool
{
    if ($id <= 0) {
        return false;
    }
    $stmt = db()->prepare('DELETE FROM leads WHERE id = :id');
    $stmt->execute([':id' => $id]);
    return $stmt->rowCount() > 0;
}

function leads_mark_converted(int $id): void
{
    $stmt = db()->prepare(
        "UPDATE leads
         SET status = 'converted', converted_at = NOW()
         WHERE id = :id AND status = 'new'"
    );
    $stmt->execute([':id' => $id]);
}

function leads_normalize_email(string $email): string
{
    return mb_strtolower(trim($email));
}

function leads_normalize_phone(string $phone): string
{
    $d = preg_replace('/\D+/', '', $phone) ?: '';
    if ($d !== '' && $d[0] === '8' && strlen($d) === 11) {
        $d = '7' . substr($d, 1);
    }
    return $d;
}

function leads_find_by_email(string $email): ?array
{
    $email = leads_normalize_email($email);
    if ($email === '') {
        return null;
    }
    $stmt = db()->prepare('SELECT * FROM leads WHERE LOWER(email) = :email ORDER BY id DESC LIMIT 1');
    $stmt->execute([':email' => $email]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function leads_find_by_phone(string $phone): ?array
{
    $digits = leads_normalize_phone($phone);
    if (strlen($digits) < 10) {
        return null;
    }
    $last10 = substr($digits, -10);
    // +7 (900)… и 8 900… считаем одним номером (по последним 10 цифрам).
    $expr = "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(phone,'+',''),' ',''),'-',''),'(',''),')',''),'.','')";
    $sql = "SELECT * FROM leads
            WHERE RIGHT({$expr}, 10) = :last10
            ORDER BY id DESC
            LIMIT 1";
    $stmt = db()->prepare($sql);
    $stmt->execute([':last10' => $last10]);
    $row = $stmt->fetch();
    return $row ?: null;
}

/** Есть ли уже заявка с таким email или телефоном. */
function leads_find_duplicate(string $email, string $phone): ?array
{
    $byEmail = leads_find_by_email($email);
    if ($byEmail) {
        return $byEmail;
    }
    return leads_find_by_phone($phone);
}

function quiz_leads_find_by_email(string $email): ?array
{
    $email = leads_normalize_email($email);
    if ($email === '') {
        return null;
    }
    $stmt = db()->prepare('SELECT * FROM quiz_leads WHERE email = :email LIMIT 1');
    $stmt->execute([':email' => $email]);
    $row = $stmt->fetch();
    return $row ?: null;
}

/**
 * Upsert квиз-лида по email. Возвращает id.
 * @param array<string,mixed> $data
 */
function quiz_leads_upsert(array $data): int
{
    $email = leads_normalize_email((string)($data['email'] ?? ''));
    if ($email === '') {
        throw new InvalidArgumentException('email required');
    }

    $pdo = db();
    ensure_quiz_leads_table($pdo);

    $visitorKey = preg_replace('/[^a-zA-Z0-9_-]/', '', (string)($data['visitor_key'] ?? '')) ?: '';
    if (strlen($visitorKey) > 64) {
        $visitorKey = substr($visitorKey, 0, 64);
    }

    $scoresJson = $data['scores_json'] ?? null;
    if (is_array($scoresJson)) {
        $scoresJson = json_encode($scoresJson, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    $answersJson = $data['answers_json'] ?? null;
    if (is_array($answersJson)) {
        $answersJson = json_encode($answersJson, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    $consentAt = leads_normalize_consent_at((string)($data['consent_pd_at'] ?? ''));
    $cut = static function (string $value, int $max): string {
        if (function_exists('mb_substr')) {
            return mb_substr($value, 0, $max);
        }
        return substr($value, 0, $max);
    };

    $row = [
        'email' => $cut($email, 191),
        'quiz' => $cut(trim((string)($data['quiz'] ?? 'energy-7-v2')), 64),
        'primary_profile' => $cut(trim((string)($data['primary_profile'] ?? '')), 191),
        'secondary_profile' => $cut(trim((string)($data['secondary_profile'] ?? '')), 191),
        'scores_json' => $scoresJson,
        'answers_json' => $answersJson,
        'consent_pd' => !empty($data['consent_pd']) ? 1 : 0,
        'consent_pd_at' => $consentAt,
        'consent_marketing' => !empty($data['consent_marketing']) ? 1 : 0,
        'yclid' => $cut(trim((string)($data['yclid'] ?? '')), 128),
        'client_id' => $cut(trim((string)($data['client_id'] ?? '')), 64),
        'visitor_key' => $visitorKey,
        'utm_source' => $cut(trim((string)($data['utm_source'] ?? '')), 191),
        'utm_medium' => $cut(trim((string)($data['utm_medium'] ?? '')), 191),
        'utm_campaign' => $cut(trim((string)($data['utm_campaign'] ?? '')), 191),
        'utm_content' => $cut(trim((string)($data['utm_content'] ?? '')), 191),
        'utm_term' => $cut(trim((string)($data['utm_term'] ?? '')), 191),
        'landing_url' => trim((string)($data['landing_url'] ?? '')),
        'referrer' => trim((string)($data['referrer'] ?? '')),
    ];

    $stmt = $pdo->prepare(
        'INSERT INTO quiz_leads (
            email, quiz, primary_profile, secondary_profile, scores_json, answers_json,
            consent_pd, consent_pd_at, consent_marketing,
            yclid, client_id, visitor_key,
            utm_source, utm_medium, utm_campaign, utm_content, utm_term,
            landing_url, referrer
        ) VALUES (
            :email, :quiz, :primary_profile, :secondary_profile, :scores_json, :answers_json,
            :consent_pd, :consent_pd_at, :consent_marketing,
            :yclid, :client_id, :visitor_key,
            :utm_source, :utm_medium, :utm_campaign, :utm_content, :utm_term,
            :landing_url, :referrer
        )
        ON DUPLICATE KEY UPDATE
            quiz = VALUES(quiz),
            primary_profile = VALUES(primary_profile),
            secondary_profile = VALUES(secondary_profile),
            scores_json = VALUES(scores_json),
            answers_json = VALUES(answers_json),
            consent_pd = VALUES(consent_pd),
            consent_pd_at = VALUES(consent_pd_at),
            consent_marketing = VALUES(consent_marketing),
            yclid = VALUES(yclid),
            client_id = VALUES(client_id),
            visitor_key = IF(VALUES(visitor_key) = \'\', visitor_key, VALUES(visitor_key)),
            utm_source = VALUES(utm_source),
            utm_medium = VALUES(utm_medium),
            utm_campaign = VALUES(utm_campaign),
            utm_content = VALUES(utm_content),
            utm_term = VALUES(utm_term),
            landing_url = VALUES(landing_url),
            referrer = VALUES(referrer)'
    );
    $stmt->execute([
        ':email' => $row['email'],
        ':quiz' => $row['quiz'],
        ':primary_profile' => $row['primary_profile'],
        ':secondary_profile' => $row['secondary_profile'],
        ':scores_json' => $row['scores_json'],
        ':answers_json' => $row['answers_json'],
        ':consent_pd' => $row['consent_pd'],
        ':consent_pd_at' => $row['consent_pd_at'],
        ':consent_marketing' => $row['consent_marketing'],
        ':yclid' => $row['yclid'],
        ':client_id' => $row['client_id'],
        ':visitor_key' => $row['visitor_key'],
        ':utm_source' => $row['utm_source'],
        ':utm_medium' => $row['utm_medium'],
        ':utm_campaign' => $row['utm_campaign'],
        ':utm_content' => $row['utm_content'],
        ':utm_term' => $row['utm_term'],
        ':landing_url' => $row['landing_url'],
        ':referrer' => $row['referrer'],
    ]);

    $id = (int)$pdo->lastInsertId();
    if ($id > 0) {
        return $id;
    }

    $existing = quiz_leads_find_by_email($email);
    if ($existing) {
        return (int)$existing['id'];
    }

    throw new RuntimeException('quiz lead upsert failed');
}

/** Первый клик/заход CTA результат→сайт. true только если отметили сейчас. */
function quiz_leads_mark_site_click(int $id): bool
{
    if ($id <= 0) {
        return false;
    }

    $pdo = db();
    ensure_quiz_leads_table($pdo);

    $lead = quiz_leads_get($id);
    if (!$lead) {
        return false;
    }
    if (trim((string)($lead['clicked_site_at'] ?? '')) !== '') {
        return false;
    }

    $stmt = $pdo->prepare(
        'UPDATE quiz_leads
         SET clicked_site_at = NOW()
         WHERE id = :id AND clicked_site_at IS NULL'
    );
    $stmt->execute([':id' => $id]);

    // Не полагаемся только на rowCount(): на части MySQL/PDO он врёт на UPDATE.
    $fresh = quiz_leads_get($id);
    return $fresh !== null && trim((string)($fresh['clicked_site_at'] ?? '')) !== '';
}

function quiz_leads_get(int $id): ?array
{
    if ($id <= 0) {
        return null;
    }
    $stmt = db()->prepare('SELECT * FROM quiz_leads WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $id]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function quiz_leads_delete(int $id): bool
{
    if ($id <= 0) {
        return false;
    }
    $stmt = db()->prepare('DELETE FROM quiz_leads WHERE id = :id');
    $stmt->execute([':id' => $id]);
    return $stmt->rowCount() > 0;
}

/** @return list<array{email:string,primary_profile:string,created_at:string}> */
function quiz_emails_unique_for_csv(): array
{
    $stmt = db()->query(
        "SELECT email, primary_profile, created_at
         FROM quiz_leads
         WHERE email <> ''
         ORDER BY created_at ASC"
    );
    return $stmt->fetchAll() ?: [];
}

/** Очистить только заявки квиза. */
function quiz_leads_wipe(): int
{
    $pdo = db();
    ensure_quiz_leads_table($pdo);
    $count = (int)$pdo->query('SELECT COUNT(*) FROM quiz_leads')->fetchColumn();
    $pdo->exec('TRUNCATE TABLE quiz_leads');
    return $count;
}

/**
 * Список квиз-лидов для админки + последняя заявка на встречу по тому же email.
 * @return list<array<string,mixed>>
 */
function quiz_leads_list_admin(): array
{
    $pdo = db();
    ensure_quiz_leads_table($pdo);

    $quizRows = $pdo->query(
        'SELECT * FROM quiz_leads ORDER BY created_at DESC, id DESC'
    )->fetchAll() ?: [];
    if (!$quizRows) {
        return [];
    }

    $emails = [];
    foreach ($quizRows as $row) {
        $email = leads_normalize_email((string)($row['email'] ?? ''));
        if ($email !== '') {
            $emails[$email] = true;
        }
    }
    $emailList = array_keys($emails);
    $leadsByEmail = [];
    if ($emailList) {
        $placeholders = implode(',', array_fill(0, count($emailList), '?'));
        $stmt = $pdo->prepare(
            "SELECT id, name, email, phone, created_at, yclid, client_id, status, visitor_key
             FROM leads
             WHERE email IN ($placeholders)
             ORDER BY id DESC"
        );
        $stmt->execute($emailList);
        foreach ($stmt->fetchAll() ?: [] as $lead) {
            $email = leads_normalize_email((string)($lead['email'] ?? ''));
            if ($email === '' || isset($leadsByEmail[$email])) {
                continue;
            }
            $leadsByEmail[$email] = $lead;
        }
    }

    foreach ($quizRows as &$row) {
        $email = leads_normalize_email((string)($row['email'] ?? ''));
        $meeting = ($email !== '' && isset($leadsByEmail[$email])) ? $leadsByEmail[$email] : null;
        $row['has_meeting'] = $meeting !== null;
        $row['meeting'] = $meeting;
    }
    unset($row);

    return $quizRows;
}

/**
 * Атрибуция для офлайн quiz_to_site: предпочитаем yclid/cid заявки на встречу.
 * @return array{yclid:string,client_id:string,created_at:string}
 */
function quiz_leads_conversion_payload(array $quizLead): array
{
    $meeting = is_array($quizLead['meeting'] ?? null) ? $quizLead['meeting'] : null;
    $yclid = trim((string)($meeting['yclid'] ?? ''));
    if ($yclid === '') {
        $yclid = trim((string)($quizLead['yclid'] ?? ''));
    }
    $clientId = trim((string)($meeting['client_id'] ?? ''));
    if ($clientId === '') {
        $clientId = trim((string)($quizLead['client_id'] ?? ''));
    }
    $createdAt = (string)($quizLead['created_at'] ?? '');
    if ($createdAt === '' && $meeting) {
        $createdAt = (string)($meeting['created_at'] ?? '');
    }
    return [
        'yclid' => $yclid,
        'client_id' => $clientId,
        'created_at' => $createdAt,
    ];
}

function quiz_leads_mark_conversion_sent(int $id, bool $ok, ?string $error = null): void
{
    if ($id <= 0) {
        return;
    }
    if ($ok) {
        $stmt = db()->prepare(
            'UPDATE quiz_leads
             SET conversion_sent = 1,
                 conversion_sent_at = NOW(),
                 conversion_error = NULL
             WHERE id = :id'
        );
        $stmt->execute([':id' => $id]);
        return;
    }
    $stmt = db()->prepare(
        'UPDATE quiz_leads
         SET conversion_error = :err
         WHERE id = :id'
    );
    $stmt->execute([
        ':id' => $id,
        ':err' => mb_substr(trim((string)$error), 0, 2000),
    ]);
}
