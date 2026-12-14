<?php

declare(strict_types=1);

if ((getenv('PANDA_DB_NAME') ?: '') === '' || (getenv('PANDA_DB_NAME') ?: '') === 'panda_pharmacy') {
    fwrite(STDERR, "Refusing to run. Set PANDA_DB_NAME to a test database so this file is not aimed at the live database.\n");
    exit(1);
}

$_SERVER['REMOTE_ADDR'] = '203.0.113.21';
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['SCRIPT_NAME'] = '/panda-pharmacy/public/index.php';
$_SERVER['HTTPS'] = 'off';

require dirname(__DIR__) . '/app/includes/bootstrap.php';

$failed = 0;
$probe = 'lock-reset-probe@example.test';

function check(string $name, bool $ok): void
{
    global $failed;
    echo ($ok ? 'PASS' : 'FAIL') . "\t" . $name . PHP_EOL;
    if (!$ok) {
        $failed++;
    }
}

try {
    login_clear_recorded_failures($probe);
    unset($_SESSION['login_failures'], $_SESSION['login_locked_until']);

    for ($attempt = 0; $attempt < 5; $attempt++) {
        login_record_failure($probe);
    }
    $lockedFor = login_lock_remaining($probe);
    check('five failures lock the probe', $lockedFor > 0 && $lockedFor <= 900);

    $_SESSION['login_locked_until'] = time() - 5;
    $path = login_throttle_path();
    $data = json_decode((string) file_get_contents($path), true);
    if (!is_array($data)) {
        $data = [];
    }
    foreach ([login_throttle_key(), login_account_key($probe)] as $key) {
        if (!isset($data[$key]) || !is_array($data[$key])) {
            continue;
        }
        $data[$key]['locked_until'] = time() - 5;
        $data[$key]['count'] = 5;
    }
    file_put_contents($path, json_encode($data) ?: '{}');

    check('an expired lock no longer blocks', login_lock_remaining($probe) === 0);
    login_record_failure($probe);
    check('one failure after expiry does not lock again', login_lock_remaining($probe) === 0);

    $after = json_decode((string) file_get_contents($path), true);
    $account = is_array($after) ? ($after[login_account_key($probe)] ?? null) : null;
    check(
        'the failure count starts again at one',
        is_array($account) && (int) ($account['count'] ?? 0) === 1 && (int) ($account['locked_until'] ?? 0) === 0
    );
} finally {
    login_clear_recorded_failures($probe);
    unset($_SESSION['login_failures'], $_SESSION['login_locked_until']);
}

echo $failed === 0 ? "ALL PASS\n" : "FAILURES {$failed}\n";
exit($failed === 0 ? 0 : 1);
