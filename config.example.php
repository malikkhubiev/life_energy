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
    // Пуш в MAX: новая заявка + метрики (60 сек / встреча / форма)
    'notify' => [
        'enabled' => true,
        'timezone' => 'Europe/Moscow',
        'max' => [
            'token' => 'CHANGE_ME',
            'user_id' => 0, // твой user_id после /start боту
            'bot' => 'id090108917865_bot',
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
        'quiz_goal' => 'quiz_to_site', // офлайн из /quiz.php (галочка в админке)
        'oauth_token' => 'CHANGE_ME',
    ],
    // true = баннер cookie обязателен до Метрики/трекинга; false = трекинг сразу
    'require_cookie_consent' => false,
    // Защита формы заявки (без cookie): подписанный токен + Yandex SmartCaptcha + honeypot
    'form_guard' => [
        'secret' => 'CHANGE_ME_LONG_RANDOM_HEX',
        'token_ttl' => 86400, // 24 часа
    ],
    'smartcaptcha' => [
        'client_key' => 'ysc1_CHANGE_ME', // ключ клиента (виджет)
        'server_key' => 'ysc2_CHANGE_ME', // ключ сервера (validate)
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
