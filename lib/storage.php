<?php

require_once __DIR__ . '/db.php';

function leads_create(array $data): int
{
    $sql = 'INSERT INTO leads (
        name, email, phone, yclid, client_id,
        utm_source, utm_medium, utm_campaign, utm_content, utm_term,
        landing_url, referrer
    ) VALUES (
        :name, :email, :phone, :yclid, :client_id,
        :utm_source, :utm_medium, :utm_campaign, :utm_content, :utm_term,
        :landing_url, :referrer
    )';
    $stmt = db()->prepare($sql);
    $stmt->execute([
        ':name' => mb_substr(trim((string)($data['name'] ?? '')), 0, 191),
        ':email' => mb_substr(trim((string)($data['email'] ?? '')), 0, 191),
        ':phone' => mb_substr(trim((string)($data['phone'] ?? '')), 0, 64),
        ':yclid' => mb_substr(trim((string)($data['yclid'] ?? '')), 0, 128),
        ':client_id' => mb_substr(trim((string)($data['client_id'] ?? '')), 0, 64),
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
