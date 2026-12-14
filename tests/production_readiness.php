<?php

declare(strict_types=1);

require_once __DIR__ . '/support/isolated_database.php';

if ((getenv('PANDA_DB_NAME') ?: '') !== panda_isolated_database('panda_pharmacy_ghs_test')) {
    fwrite(STDERR, "Refusing to run. Set PANDA_DB_NAME=" . panda_isolated_database('panda_pharmacy_ghs_test') . " so the live database is not used.\n");
    exit(1);
}

require dirname(__DIR__) . '/app/includes/bootstrap.php';

if ((string) config('db.name') !== panda_isolated_database('panda_pharmacy_ghs_test')) {
    fwrite(STDERR, "Unexpected database.\n");
    exit(1);
}

$failed = 0;

function check(string $name, bool $ok): void
{
    global $failed;
    echo ($ok ? 'PASS' : 'FAIL') . "\t" . $name . PHP_EOL;
    if (!$ok) {
        $failed++;
    }
}

$root = dirname(__DIR__);
$deny = [
    $root . '/.htaccess',
    $root . '/app/.htaccess',
    $root . '/database/.htaccess',
    $root . '/docs/.htaccess',
    $root . '/tests/.htaccess',
    $root . '/app/private_uploads/.htaccess',
];
foreach ($deny as $path) {
    $contents = is_file($path) ? (string) file_get_contents($path) : '';
    check('deny file exists ' . basename(dirname($path)) . '/' . basename($path), $contents !== '' && str_contains($contents, 'Require all denied'));
}

$sample = (string) file_get_contents($root . '/app/config/config.sample.php');
check('sample config keeps debug off', str_contains($sample, "'debug' => false"));
check('sample config does not force HTTPS on XAMPP', str_contains($sample, "'force_https' => false"));

check(
    'customer cannot follow an admin next URL',
    login_next_allowed_for_role('customer', '/panda-pharmacy/public/admin/users.php') === false
);
check(
    'pharmacist is not sent to account administration',
    login_next_allowed_for_role('pharmacist', '/panda-pharmacy/public/admin/users.php') === false
);
check(
    'administrator may open administration after login',
    login_next_allowed_for_role('admin', '/panda-pharmacy/public/admin/index.php') === true
);

$unpaid = order_status_label('awaiting_payment', ['payment_status' => 'unpaid']);
$paid = order_status_label('awaiting_payment', ['payment_status' => 'paid']);
$desk = pharmacist_status_presentation(['order_status' => 'awaiting_payment', 'payment_status' => 'paid']);
check('unpaid orders still read as awaiting payment', $unpaid === 'Awaiting payment');
check('paid unconfirmed orders read as paid awaiting fulfilment', $paid === 'Paid, awaiting fulfilment');
check('pharmacist desk uses the paid fulfilment label', ($desk['label'] ?? '') === 'Paid, awaiting fulfilment' && ($desk['tone'] ?? '') === 'ok');
check('cancelled stays cancelled', order_status_label('cancelled', ['payment_status' => 'paid']) === 'Cancelled');

check('commission is admin-only', user_can_view_platform_commissions(['role' => 'pharmacist', 'status' => 'active']) === false);
check('active administrator can view commission', user_can_view_platform_commissions(['role' => 'admin', 'status' => 'active']) === true);

$ghs = report_paid_sales(null, null, 'GHS');
$ssp = report_paid_sales(null, null, 'SSP');
check('paid sales functions return numeric strings', preg_match('/^-?\d+(?:\.\d{1,2})?$/', $ghs) === 1 && preg_match('/^-?\d+(?:\.\d{1,2})?$/', $ssp) === 1);

echo $failed === 0 ? "ALL PASS\n" : "FAILURES {$failed}\n";
exit($failed === 0 ? 0 : 1);
