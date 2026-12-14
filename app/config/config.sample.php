<?php

declare(strict_types=1);

/**
 * Copy this file to config.php. config.php is git-ignored.
 *
 * On the school server, prefer the environment variables in .env.example.
 * A non-empty environment value replaces the matching value below.
 * Leave these defaults in place for XAMPP. Do not put live Paystack keys here.
 *
 * Leave base_path empty to detect it from the URL
 * (for example /panda-pharmacy/public on XAMPP).
 * Set APP_BASE_PATH only when auto-detect misses a fixed mount path.
 *
 * Leave force_https false on XAMPP. Set APP_FORCE_HTTPS=true only on a host
 * that already serves this site over HTTPS. Set APP_TRUST_PROXY=true only
 * when a reverse proxy sets X-Forwarded-Proto. Do not set that on XAMPP.
 */
return [
    'db' => [
        'host' => '127.0.0.1',
        'port' => '3306',
        'name' => 'panda_pharmacy',
        'user' => 'root',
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
        // 64 hex characters. Used only to hash new PANDA-XXXX-2026 access codes.
        'guest_access_pepper' => '',
    ],
];
