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

function payments_delete(int $id): bool
{
    if ($id <= 0) {
        return false;
    }
    $stmt = db()->prepare('DELETE FROM payments WHERE id = :id');
    $stmt->execute([':id' => $id]);
    return $stmt->rowCount() > 0;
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

/**
 * Комиссия ЮKassa из объекта платежа: amount − income_amount.
 * В income_amount с 2026 уже вычтены эквайринг и НДС с комиссии.
 * Комиссия за чеки в API не приходит — считаем по тарифу «Чеки от ЮKassa».
 * @return array{amount:?float,income:?float,fee:?float,receipt_fee:?float,method:?string}
 */
function payments_extract_yookassa_money(array $ykPayment): array
{
    $amount = null;
    if (isset($ykPayment['amount']['value'])) {
        $amount = round((float)$ykPayment['amount']['value'], 2);
    }
    $income = null;
    if (isset($ykPayment['income_amount']['value'])) {
        $income = round((float)$ykPayment['income_amount']['value'], 2);
    }
    $fee = null;
    if ($amount !== null && $income !== null) {
        $fee = round(max(0, $amount - $income), 2);
    }
    $method = null;
    if (!empty($ykPayment['payment_method']['type'])) {
        $method = (string)$ykPayment['payment_method']['type'];
    } elseif (!empty($ykPayment['payment_method']['card']['card_type'])) {
        $method = 'bank_card';
    }
    $receiptFee = null;
    if ($amount !== null && $amount > 0) {
        $receiptFee = payments_estimate_receipt_fee($amount, $method);
    }
    return [
        'amount' => $amount,
        'income' => $income,
        'fee' => $fee,
        'receipt_fee' => $receiptFee,
        'method' => $method,
    ];
}

/** Тариф «Чеки от ЮKassa»: 1% (мин. 0.65), СБП — 1.5%. */
function payments_estimate_receipt_fee(float $amount, ?string $methodType = null): float
{
    $y = app_config()['yookassa'] ?? [];
    $isSbp = strtolower((string)$methodType) === 'sbp';
    $pct = $isSbp
        ? (float)($y['receipt_fee_pct_sbp'] ?? 1.5)
        : (float)($y['receipt_fee_pct'] ?? 1.0);
    $min = (float)($y['receipt_fee_min'] ?? 0.65);
    if ($pct < 0) {
        $pct = 0;
    }
    if ($min < 0) {
        $min = 0;
    }
    return round(max($min, $amount * $pct / 100.0), 2);
}

function payments_apply_yookassa_status(array $paymentRow, array $ykPayment): array
{
    $status = (string)($ykPayment['status'] ?? $paymentRow['status']);
    $raw = json_encode($ykPayment, JSON_UNESCAPED_UNICODE);
    $money = payments_extract_yookassa_money($ykPayment);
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
             amount_rubles = CASE
                 WHEN :amount_set = 1 THEN :amount_rubles
                 ELSE amount_rubles
             END,
             income_rubles = CASE
                 WHEN :income_set = 1 THEN :income_rubles
                 ELSE income_rubles
             END,
             fee_rubles = CASE
                 WHEN :fee_set = 1 THEN :fee_rubles
                 ELSE fee_rubles
             END,
             receipt_fee_rubles = CASE
                 WHEN :receipt_set = 1 THEN :receipt_fee_rubles
                 ELSE receipt_fee_rubles
             END,
             paid_at = CASE
                 WHEN :status_paid = \'succeeded\' THEN COALESCE(paid_at, :paid_at)
                 ELSE paid_at
             END
         WHERE id = :id'
    );
    $stmt->execute([
        ':status' => mb_substr($status, 0, 32),
        ':raw_json' => $raw,
        ':amount_set' => $money['amount'] !== null ? 1 : 0,
        ':amount_rubles' => $money['amount'] !== null ? (int)round($money['amount']) : 0,
        ':income_set' => $money['income'] !== null ? 1 : 0,
        ':income_rubles' => $money['income'],
        ':fee_set' => $money['fee'] !== null ? 1 : 0,
        ':fee_rubles' => $money['fee'],
        ':receipt_set' => $money['receipt_fee'] !== null ? 1 : 0,
        ':receipt_fee_rubles' => $money['receipt_fee'],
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
    $revenue = (float)db()->query(
        "SELECT COALESCE(SUM(amount_rubles),0) FROM payments WHERE status = 'succeeded'"
    )->fetchColumn();
    $income = (float)db()->query(
        "SELECT COALESCE(SUM(income_rubles),0) FROM payments
         WHERE status = 'succeeded' AND income_rubles IS NOT NULL"
    )->fetchColumn();
    $fees = (float)db()->query(
        "SELECT COALESCE(SUM(fee_rubles),0) FROM payments
         WHERE status = 'succeeded' AND fee_rubles IS NOT NULL"
    )->fetchColumn();
    $receiptFees = (float)db()->query(
        "SELECT COALESCE(SUM(receipt_fee_rubles),0) FROM payments
         WHERE status = 'succeeded' AND receipt_fee_rubles IS NOT NULL"
    )->fetchColumn();
    $withIncome = (int)db()->query(
        "SELECT COUNT(*) FROM payments
         WHERE status = 'succeeded' AND income_rubles IS NOT NULL"
    )->fetchColumn();
    $profit = null;
    if ($withIncome > 0) {
        $profit = round($income - $receiptFees, 2);
    }
    $metrikaFromPay = (int)db()->query('SELECT COUNT(*) FROM payments WHERE metrika_sent = 1')->fetchColumn();

    return [
        'leads_total' => $leadsTotal,
        'leads_new' => $leadsNew,
        'leads_converted' => $leadsConverted,
        'pay_pending' => $payPending,
        'pay_succeeded' => $paySucceeded,
        'pay_canceled' => $payCanceled,
        'revenue' => $revenue,
        'income' => $income,
        'fees' => $fees,
        'receipt_fees' => $receiptFees,
        'profit' => $profit ?? 0.0,
        'fees_known' => $withIncome,
        'metrika_sent' => $metrikaFromPay,
    ];
}

/**
 * Подтянуть income_amount / комиссию: сначала из raw_json, иначе из API.
 * @return array{ok:bool,updated:int,skipped:int,errors:list<string>}
 */
function payments_sync_fees_from_yookassa(int $limit = 50): array
{
    require_once __DIR__ . '/yookassa.php';

    $limit = max(1, min(100, $limit));
    $stmt = db()->query(
        "SELECT id, yookassa_id, raw_json, amount_rubles FROM payments
         WHERE status = 'succeeded'
           AND yookassa_id <> ''
           AND yookassa_id NOT LIKE 'tmp_%'
           AND (
             income_rubles IS NULL
             OR fee_rubles IS NULL
             OR receipt_fee_rubles IS NULL
           )
         ORDER BY id DESC
         LIMIT {$limit}"
    );
    $rows = $stmt->fetchAll();
    $updated = 0;
    $skipped = 0;
    $errors = [];

    foreach ($rows as $row) {
        $payment = payments_get((int)$row['id']);
        if (!$payment) {
            $skipped++;
            continue;
        }

        $ykPayment = null;
        $cached = json_decode((string)($row['raw_json'] ?? ''), true);
        if (is_array($cached) && (
            isset($cached['income_amount']['value'])
            || isset($cached['amount']['value'])
            || !empty($cached['payment_method']['type'])
        )) {
            $ykPayment = $cached;
        }

        $needsApi = !is_array($ykPayment) || !isset($ykPayment['income_amount']['value']);
        if ($needsApi) {
            $ykId = (string)$row['yookassa_id'];
            $fetched = yookassa_get_payment($ykId);
            if (empty($fetched['ok']) || empty($fetched['data'])) {
                // Хотя бы чек посчитать от локальной суммы.
                if ((float)($payment['receipt_fee_rubles'] ?? 0) <= 0 && (int)$row['amount_rubles'] > 0) {
                    $rf = payments_estimate_receipt_fee((float)$row['amount_rubles'], null);
                    $u = db()->prepare('UPDATE payments SET receipt_fee_rubles = :r WHERE id = :id');
                    $u->execute([':r' => $rf, ':id' => (int)$row['id']]);
                    $updated++;
                    continue;
                }
                $errors[] = $ykId . ': ' . (string)($fetched['error'] ?? 'ошибка');
                $skipped++;
                continue;
            }
            $ykPayment = $fetched['data'];
        }

        $result = payments_apply_yookassa_status($payment, $ykPayment);
        if (!empty($result['ok'])) {
            $updated++;
        } else {
            $skipped++;
        }
    }

    return [
        'ok' => true,
        'updated' => $updated,
        'skipped' => $skipped,
        'errors' => $errors,
    ];
}
