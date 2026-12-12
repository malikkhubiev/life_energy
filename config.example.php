<?php
/**
 * Скопируйте в config.php и заполните секреты.
 * config.php не коммитится.
 */
return [
    'db' => [
        'host' => 'localhost',
        'name' => 'u3688846_course_db',
        'user' => 'u3688846_Malik',
        'pass' => 'CHANGE_ME',
        'charset' => 'utf8mb4',
    ],
    'admin_password' => 'CHANGE_ME',
    'site_url' => 'https://malik-khubiev.ru',
    // Письмо себе при новой заявке (SMTP Mail.ru, пароль внешнего приложения)
    'notify' => [
        'enabled' => true,
        'to' => 'malik.hubiev@mail.ru',
        'from' => 'malik.hubiev@mail.ru',
        'timezone' => 'Europe/Moscow',
        'smtp' => [
            'host' => 'smtp.mail.ru',
            'port' => 465,
            'encryption' => 'ssl',
            'user' => 'malik.hubiev@mail.ru',
            'pass' => 'CHANGE_ME',
        ],
    ],
    'product' => [
        'title' => 'Верни себе себя',
        'price_rubles' => 65000,
        'description' => 'Программа «Верни себе себя»',
    ],
    'metrika' => [
        'counter_id' => 114593555,
        'goal' => 'booked_meeting',
        'oauth_token' => 'CHANGE_ME',
    ],
    'yookassa' => [
        'shop_id' => 'CHANGE_ME',
        'secret_key' => 'CHANGE_ME',
        'capture' => true,
        'vat_code' => 1,
        'tax_system_code' => 2,
        'receipt_description' => 'Лицензия на цифровые материалы',
        'payment_subject' => 'intellectual_activity',
        // «Чеки от ЮKassa»: +1% (не СБП) / +1.5% (СБП), минимум 0.65 ₽
        'receipt_fee_pct' => 1.0,
        'receipt_fee_pct_sbp' => 1.5,
        'receipt_fee_min' => 0.65,
    ],
];
