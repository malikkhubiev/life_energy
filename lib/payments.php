<?php

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/storage.php';
require_once __DIR__ . '/metrika.php';

function payments_create(array $data): int
{
    $sql = 'INSERT INTO payments (
        lead_id, yookassa_id, status, amount_rubles,
        name, email, phone, yclid, client_id,
        utm_source, utm_medium, utm_campaign, confirmation_url
    ) VALUES (
        :lead_id, :yookassa_id, :status, :amount_rubles,
        :name, :email, :phone, :yclid, :client_id,
        :utm_source, :utm_medium, :utm_campaign, :confirmation_url
    )';
    $stmt = db()->prepare($sql);
    $stmt->execute([
        ':lead_id' => $data['lead_id'] ?? null,
        ':yookassa_id' => mb_substr(trim((string)($data['yookassa_id'] ?? '')), 0, 64),
        ':status' => mb_substr(trim((string)($data['status'] ?? 'pending')), 0, 32),
        ':amount_rubles' => (int)($data['amount_rubles'] ?? 0),
        ':name' => mb_substr(trim((string)($data['name'] ?? '')), 0, 191),
        ':email' => mb_substr(trim((string)($data['email'] ?? '')), 0, 191),
        ':phone' => mb_substr(trim((string)($data['phone'] ?? '')), 0, 64),
        ':yclid' => mb_substr(trim((string)($data['yclid'] ?? '')), 0, 128),
        ':client_id' => mb_substr(trim((string)($data['client_id'] ?? '')), 0, 64),
        ':utm_source' => mb_substr(trim((string)($data['utm_source'] ?? '')), 0, 191),
        ':utm_medium' => mb_substr(trim((string)($data['utm_medium'] ?? '')), 0, 191),
        ':utm_campaign' => mb_substr(trim((string)($data['utm_campaign'] ?? '')), 0, 191),
        ':confirmation_url' => trim((string)($data['confirmation_url'] ?? '')),
    ]);
    return (int)db()->lastInsertId();
}

function payments_get(int $id): ?array
{
    $stmt = db()->prepare('SELECT * FROM payments WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $id]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function payments_get_by_yookassa_id(string $yookassaId): ?array
{
    $stmt = db()->prepare('SELECT * FROM payments WHERE yookassa_id = :id LIMIT 1');
    $stmt->execute([':id' => $yookassaId]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function payments_list(int $limit = 300): array
{
    $limit = max(1, min(500, $limit));
    $stmt = db()->query(
        "SELECT * FROM payments ORDER BY
            CASE status WHEN 'pending' THEN 0 WHEN 'waiting_for_capture' THEN 1 WHEN 'succeeded' THEN 2 ELSE 3 END,
            created_at DESC
         LIMIT {$limit}"
    );
    return $stmt->fetchAll();
}

function payments_latest_for_lead(int $leadId): ?array
{
    $stmt = db()->prepare(
        'SELECT * FROM payments WHERE lead_id = :id ORDER BY id DESC LIMIT 1'
    );
    $stmt->execute([':id' => $leadId]);
    $row = $stmt->fetch();
    return $row ?: null;
}

/**
 * Создаёт платёж в ЮKassa для заявки и сохраняет confirmation_url.
 * @return array{ok:bool,payment?:array,confirmation_url?:string,error?:string}
 */
function payments_generate_yookassa_link(array $lead): array
{
    require_once __DIR__ . '/yookassa.php';

    $leadId = (int)$lead['id'];
    $existing = payments_latest_for_lead($leadId);
    if ($existing
        && !empty($existing['confirmation_url'])
        && in_array((string)$existing['status'], ['pending', 'waiting_for_capture'], true)
    ) {
        return [
            'ok' => true,
            'payment' => $existing,
            'confirmation_url' => (string)$existing['confirmation_url'],
            'reused' => true,
        ];
    }
    if ($existing && (string)$existing['status'] === 'succeeded') {
        return ['ok' => false, 'error' => 'Заявка уже оплачена'];
    }

    $cfg = app_config();
    $product = $cfg['product'];
    $amount = (int)$product['price_rubles'];
    $siteUrl = rtrim((string)$cfg['site_url'], '/');

    $localId = payments_create([
        'lead_id' => $leadId,
        'yookassa_id' => 'tmp_' . bin2hex(random_bytes(8)),
        'status' => 'pending',
        'amount_rubles' => $amount,
        'name' => (string)$lead['name'],
        'email' => (string)$lead['email'],
        'phone' => (string)$lead['phone'],
        'yclid' => (string)($lead['yclid'] ?? ''),
        'client_id' => (string)($lead['client_id'] ?? ''),
        'utm_source' => (string)($lead['utm_source'] ?? ''),
        'utm_medium' => (string)($lead['utm_medium'] ?? ''),
        'utm_campaign' => (string)($lead['utm_campaign'] ?? ''),
        'confirmation_url' => '',
    ]);

    $returnUrl = $siteUrl . '/pay_success.php?pid=' . $localId;
    $result = yookassa_create_payment([
        'amount_rubles' => $amount,
        'description' => (string)$product['description'],
        'return_url' => $returnUrl,
        'email' => (string)$lead['email'],
        'phone' => (string)$lead['phone'],
        'metadata' => [
            'local_payment_id' => (string)$localId,
            'lead_id' => (string)$leadId,
            'product' => 'course',
        ],
    ]);

    if (empty($result['ok'])) {
        $del = db()->prepare('DELETE FROM payments WHERE id = :id');
        $del->execute([':id' => $localId]);
        return ['ok' => false, 'error' => $result['error'] ?? 'Ошибка ЮKassa'];
    }

    $yk = $result['data'];
    $ykId = (string)($yk['id'] ?? '');
    $confirmUrl = (string)($yk['confirmation']['confirmation_url'] ?? '');
    if ($ykId === '' || $confirmUrl === '') {
        $del = db()->prepare('DELETE FROM payments WHERE id = :id');
        $del->execute([':id' => $localId]);
        return ['ok' => false, 'error' => 'ЮKassa не вернула ссылку'];
    }

    $upd = db()->prepare(
        'UPDATE payments
         SET yookassa_id = :yk, confirmation_url = :url, status = :status, raw_json = :raw
         WHERE id = :id'
    );
    $upd->execute([
        ':yk' => $ykId,
        ':url' => $confirmUrl,
        ':status' => (string)($yk['status'] ?? 'pending'),
        ':raw' => json_encode($yk, JSON_UNESCAPED_UNICODE),
        ':id' => $localId,
    ]);

    $payment = payments_get($localId);
    return [
        'ok' => true,
        'payment' => $payment,
        'confirmation_url' => $confirmUrl,
    ];
}

function payments_apply_yookassa_status(array $paymentRow, array $ykPayment): array
{
    $status = (string)($ykPayment['status'] ?? $paymentRow['status']);
    $raw = json_encode($ykPayment, JSON_UNESCAPED_UNICODE);
    $paidAt = null;
    if ($status === 'succeeded') {
        $paidAt = date('Y-m-d H:i:s');
        if (!empty($ykPayment['captured_at'])) {
            $ts = strtotime((string)$ykPayment['captured_at']);
            if ($ts) {
                $paidAt = date('Y-m-d H:i:s', $ts);
            }
        }
    }

    $stmt = db()->prepare(
        'UPDATE payments
         SET status = :status,
             raw_json = :raw_json,
             paid_at = CASE
                 WHEN :status_paid = \'succeeded\' THEN COALESCE(paid_at, :paid_at)
                 ELSE paid_at
             END
         WHERE id = :id'
    );
    $stmt->execute([
        ':status' => mb_substr($status, 0, 32),
        ':raw_json' => $raw,
        ':status_paid' => $status,
        ':paid_at' => $paidAt ?: date('Y-m-d H:i:s'),
        ':id' => (int)$paymentRow['id'],
    ]);

    $updated = payments_get((int)$paymentRow['id']);
    if (!$updated) {
        return ['ok' => false, 'error' => 'Платёж не найден после обновления'];
    }

    if ($status === 'succeeded' && empty($updated['metrika_sent'])) {
        $metrikaPayload = [
            'yclid' => $updated['yclid'],
            'client_id' => $updated['client_id'],
            'created_at' => $updated['paid_at'] ?: $updated['created_at'],
        ];
        if (!empty($updated['lead_id'])) {
            $lead = leads_get((int)$updated['lead_id']);
            if ($lead) {
                if ($metrikaPayload['yclid'] === '' && !empty($lead['yclid'])) {
                    $metrikaPayload['yclid'] = $lead['yclid'];
                }
                if ($metrikaPayload['client_id'] === '' && !empty($lead['client_id'])) {
                    $metrikaPayload['client_id'] = $lead['client_id'];
                }
            }
        }
        $sent = metrika_send_booked_meeting($metrikaPayload);
        if (!empty($sent['ok'])) {
            $m = db()->prepare('UPDATE payments SET metrika_sent = 1 WHERE id = :id');
            $m->execute([':id' => (int)$updated['id']]);
            if (!empty($updated['lead_id'])) {
                leads_mark_converted((int)$updated['lead_id']);
            }
        }
        $updated = payments_get((int)$paymentRow['id']) ?: $updated;
        $updated['_metrika'] = $sent;
    }

    return ['ok' => true, 'payment' => $updated];
}

function funnel_stats(): array
{
    $leadsTotal = (int)db()->query('SELECT COUNT(*) FROM leads')->fetchColumn();
    $leadsNew = (int)db()->query("SELECT COUNT(*) FROM leads WHERE status = 'new'")->fetchColumn();
    $leadsConverted = (int)db()->query("SELECT COUNT(*) FROM leads WHERE status = 'converted'")->fetchColumn();
    $payPending = (int)db()->query("SELECT COUNT(*) FROM payments WHERE status IN ('pending','waiting_for_capture')")->fetchColumn();
    $paySucceeded = (int)db()->query("SELECT COUNT(*) FROM payments WHERE status = 'succeeded'")->fetchColumn();
    $payCanceled = (int)db()->query("SELECT COUNT(*) FROM payments WHERE status IN ('canceled','cancelled')")->fetchColumn();
    $revenue = (int)db()->query("SELECT COALESCE(SUM(amount_rubles),0) FROM payments WHERE status = 'succeeded'")->fetchColumn();
    $metrikaFromPay = (int)db()->query('SELECT COUNT(*) FROM payments WHERE metrika_sent = 1')->fetchColumn();

    return [
        'leads_total' => $leadsTotal,
        'leads_new' => $leadsNew,
        'leads_converted' => $leadsConverted,
        'pay_pending' => $payPending,
        'pay_succeeded' => $paySucceeded,
        'pay_canceled' => $payCanceled,
        'revenue' => $revenue,
        'metrika_sent' => $metrikaFromPay,
    ];
}
