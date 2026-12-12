<?php

declare(strict_types=1);

/**
 * Ashesi template. Copy to config.php on the server, then put real values in .env.
 * Leave passwords and Paystack keys out of this file.
 */
return [
    'db' => [
        'host' => '127.0.0.1',
        'port' => '3306',
        'name' => 'panda_pharmacy',
        'user' => '',
        'pass' => '',
        'charset' => 'utf8mb4',
    ],
    'app' => [
        'name' => 'Panda Pharmacy',
        'location' => 'Juba, South Sudan',
        'timezone' => 'Africa/Juba',
        'currency_code' => 'GHS',
        'currency_name' => 'Ghanaian Cedi',
        'currency_symbol' => 'GH₵',
        'currency_minor' => 'pesewas',
        'currency_minor_units' => 100,
        'base_path' => '',
        'debug' => false,
        'force_https' => false,
        'trust_proxy' => false,
        'session_name' => 'PANDASESSID',
        'session_idle_seconds' => 1800,
        'guest_access_pepper' => '',
    ],
];
