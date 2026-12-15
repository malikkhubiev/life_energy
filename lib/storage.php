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
        consent_pd, consent_pd_at, consent_version, analytics_consent
    ) VALUES (
        :name, :email, :phone, :yclid, :client_id, :visitor_key,
        :utm_source, :utm_medium, :utm_campaign, :utm_content, :utm_term,
        :landing_url, :referrer, :pay_token,
        :consent_pd, :consent_pd_at, :consent_version, :analytics_consent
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

/** @param array{consent_pd?:int,consent_pd_at?:string,consent_version?:string,analytics_consent?:int} $data */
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
             analytics_consent = :an
         WHERE id = :id'
    );
    $stmt->execute([
        ':pd' => !empty($data['consent_pd']) ? 1 : 0,
        ':at' => $consentAt,
        ':ver' => mb_substr(trim((string)($data['consent_version'] ?? '')), 0, 32),
        ':an' => !empty($data['analytics_consent']) ? 1 : 0,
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
    $existing = quiz_leads_find_by_email($email);

    if ($existing) {
        $stmt = db()->prepare(
            'UPDATE quiz_leads SET
                quiz = :quiz,
                primary_profile = :primary_profile,
                secondary_profile = :secondary_profile,
                scores_json = :scores_json,
                answers_json = :answers_json,
                consent_pd = :consent_pd,
                consent_pd_at = :consent_pd_at,
                consent_marketing = :consent_marketing,
                yclid = :yclid,
                client_id = :client_id,
                visitor_key = CASE WHEN :visitor_key = \'\' THEN visitor_key ELSE :visitor_key2 END,
                utm_source = :utm_source,
                utm_medium = :utm_medium,
                utm_campaign = :utm_campaign,
                utm_content = :utm_content,
                utm_term = :utm_term,
                landing_url = :landing_url,
                referrer = :referrer
             WHERE id = :id'
        );
        $vk = $visitorKey;
        $stmt->execute([
            ':quiz' => mb_substr(trim((string)($data['quiz'] ?? 'energy-7-v2')), 0, 64),
            ':primary_profile' => mb_substr(trim((string)($data['primary_profile'] ?? '')), 0, 191),
            ':secondary_profile' => mb_substr(trim((string)($data['secondary_profile'] ?? '')), 0, 191),
            ':scores_json' => $scoresJson,
            ':answers_json' => $answersJson,
            ':consent_pd' => !empty($data['consent_pd']) ? 1 : 0,
            ':consent_pd_at' => $consentAt,
            ':consent_marketing' => !empty($data['consent_marketing']) ? 1 : 0,
            ':yclid' => mb_substr(trim((string)($data['yclid'] ?? '')), 0, 128),
            ':client_id' => mb_substr(trim((string)($data['client_id'] ?? '')), 0, 64),
            ':visitor_key' => $vk,
            ':visitor_key2' => $vk,
            ':utm_source' => mb_substr(trim((string)($data['utm_source'] ?? '')), 0, 191),
            ':utm_medium' => mb_substr(trim((string)($data['utm_medium'] ?? '')), 0, 191),
            ':utm_campaign' => mb_substr(trim((string)($data['utm_campaign'] ?? '')), 0, 191),
            ':utm_content' => mb_substr(trim((string)($data['utm_content'] ?? '')), 0, 191),
            ':utm_term' => mb_substr(trim((string)($data['utm_term'] ?? '')), 0, 191),
            ':landing_url' => trim((string)($data['landing_url'] ?? '')),
            ':referrer' => trim((string)($data['referrer'] ?? '')),
            ':id' => (int)$existing['id'],
        ]);
        return (int)$existing['id'];
    }

    $stmt = db()->prepare(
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
        )'
    );
    $stmt->execute([
        ':email' => mb_substr($email, 0, 191),
        ':quiz' => mb_substr(trim((string)($data['quiz'] ?? 'energy-7-v2')), 0, 64),
        ':primary_profile' => mb_substr(trim((string)($data['primary_profile'] ?? '')), 0, 191),
        ':secondary_profile' => mb_substr(trim((string)($data['secondary_profile'] ?? '')), 0, 191),
        ':scores_json' => $scoresJson,
        ':answers_json' => $answersJson,
        ':consent_pd' => !empty($data['consent_pd']) ? 1 : 0,
        ':consent_pd_at' => $consentAt,
        ':consent_marketing' => !empty($data['consent_marketing']) ? 1 : 0,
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
    ]);
    return (int)db()->lastInsertId();
}

/** Первый клик CTA результат→сайт. true если отметили сейчас. */
function quiz_leads_mark_site_click(int $id): bool
{
    if ($id <= 0) {
        return false;
    }
    $stmt = db()->prepare(
        'UPDATE quiz_leads
         SET clicked_site_at = NOW()
         WHERE id = :id AND clicked_site_at IS NULL'
    );
    $stmt->execute([':id' => $id]);
    return $stmt->rowCount() > 0;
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
