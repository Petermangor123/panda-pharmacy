<?php

declare(strict_types=1);

if (defined('PANDA_APP_ROOT') === false) {
    $frontControllerChoseRoot = isset($pandaAppRoot) && is_string($pandaAppRoot) && $pandaAppRoot !== '';
    if (!$frontControllerChoseRoot) {
        $locator = null;
        $script = (string) ($_SERVER['SCRIPT_FILENAME'] ?? '');
        if ($script !== '') {
            $dir = dirname($script);
            for ($i = 0; $i < 4; $i++) {
                if (is_file($dir . DIRECTORY_SEPARATOR . 'app-path.php')) {
                    $locator = $dir . DIRECTORY_SEPARATOR . 'app-path.php';
                    break;
                }
                $parent = dirname($dir);
                if ($parent === $dir) {
                    break;
                }
                $dir = $parent;
            }
        }
        if ($locator === null) {
            $here = getcwd();
            if (is_string($here) && is_file($here . DIRECTORY_SEPARATOR . 'app-path.php')) {
                $locator = $here . DIRECTORY_SEPARATOR . 'app-path.php';
            }
        }
        if ($locator !== null) {
            require $locator;
        }
    }
    if (isset($pandaAppRoot) && is_string($pandaAppRoot) && $pandaAppRoot !== '') {
        define('PANDA_APP_ROOT', $pandaAppRoot);
    }
    if (isset($pandaPublicRoot) && is_string($pandaPublicRoot) && $pandaPublicRoot !== '') {
        define('PANDA_PUBLIC_ROOT', $pandaPublicRoot);
    }
    if (isset($pandaEnvFile) && is_string($pandaEnvFile) && $pandaEnvFile !== '') {
        define('PANDA_ENV_FILE', $pandaEnvFile);
    }
}

require_once __DIR__ . '/env.php';

$configFile = panda_app_directory() . '/config/config.php';
if (!is_file($configFile)) {
    http_response_code(500);
    echo 'Application configuration is missing. Copy app/config/config.sample.php to app/config/config.php.';
    exit;
}

$GLOBALS['app_config'] = panda_apply_environment(
    require $configFile,
    panda_load_env(panda_env_file())
);

require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/db.php';

if ((string) config('app.env', 'local') === 'production' && panda_table_prefix() === '') {
    error_log('Panda Pharmacy DB_TABLE_PREFIX is empty. SQL is using unprefixed table names.');
}

date_default_timezone_set((string) config('app.timezone', 'Africa/Juba'));

$debug = (bool) config('app.debug', false);
ini_set('log_errors', '1');
ini_set('display_errors', $debug ? '1' : '0');
error_reporting(E_ALL);

$logDirectory = trim((string) config('logs.dir', ''));
if ($logDirectory === '') {
    $logDirectory = panda_app_directory() . '/logs';
}
if (!is_dir($logDirectory)) {
    mkdir($logDirectory, 0755, true);
}
ini_set('error_log', $logDirectory . '/php-error.log');

set_exception_handler(static function (Throwable $exception) use ($debug): void {
    error_log($exception->getMessage() . ' in ' . $exception->getFile() . ':' . $exception->getLine());
    if (!headers_sent()) {
        http_response_code(500);
    }
    echo $debug
        ? 'Application error: ' . htmlspecialchars($exception->getMessage(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
        : 'Something went wrong. Please try again later.';
    exit;
});

$httpsDecision = panda_https_decision(
    (bool) config('app.force_https', false),
    (bool) config('app.trust_proxy', false),
    $_SERVER
);
if ($httpsDecision['redirect'] && PHP_SAPI !== 'cli') {
    $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
    $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
    if (preg_match('/\A[A-Za-z0-9.-]+(?::\d{1,5})?\z/', $host) === 1 && str_starts_with($uri, '/')) {
        header('Location: https://' . $host . $uri, true, 301);
        exit;
    }
}

$secureCookie = $httpsDecision['https'];

$cookiePath = base_path();
if ($cookiePath === '') {
    $cookiePath = '/';
}

ini_set('session.use_strict_mode', '1');
session_name((string) config('app.session_name', 'PANDASESSID'));
session_set_cookie_params([
    'lifetime' => 0,
    'path' => $cookiePath,
    'secure' => $secureCookie,
    'httponly' => true,
    'samesite' => 'Lax',
]);

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

if (!headers_sent()) {
    if ($httpsDecision['https'] && (bool) config('app.force_https', false)) {
        header('Strict-Transport-Security: max-age=15552000; includeSubDomains');
    }
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: same-origin');
    header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; object-src 'none'; base-uri 'self'; frame-ancestors 'self'; form-action 'self' https://checkout.paystack.com https://paystack.com");
}

$now = time();
$idleLimit = (int) config('app.session_idle_seconds', 1800);
$lastActivity = (int) ($_SESSION['_last_activity'] ?? $now);
if ($idleLimit > 0 && ($now - $lastActivity) > $idleLimit) {
    $_SESSION = [];
    session_regenerate_id(true);
}
$_SESSION['_last_activity'] = $now;

require_once __DIR__ . '/csrf.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/addresses.php';
require_once __DIR__ . '/upload.php';
require_once __DIR__ . '/catalog.php';
require_once __DIR__ . '/cart.php';
require_once __DIR__ . '/cart_panel.php';
require_once __DIR__ . '/guest.php';
require_once __DIR__ . '/inventory.php';
require_once __DIR__ . '/prescriptions.php';
require_once __DIR__ . '/payments.php';
require_once __DIR__ . '/commissions.php';
require_once __DIR__ . '/paystack.php';
require_once __DIR__ . '/notifications.php';
require_once __DIR__ . '/reviews.php';
require_once __DIR__ . '/expiry_monitor.php';
require_once __DIR__ . '/clinics.php';
require_once __DIR__ . '/reports.php';
require_once __DIR__ . '/activity.php';
require_once __DIR__ . '/suppliers.php';
require_once __DIR__ . '/messages.php';
require_once __DIR__ . '/admin_nav.php';
require_once __DIR__ . '/pharmacist_nav.php';
require_once __DIR__ . '/clinic_nav.php';
