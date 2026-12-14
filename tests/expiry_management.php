<?php

declare(strict_types=1);

require_once __DIR__ . '/support/isolated_database.php';

if ((getenv('PANDA_DB_NAME') ?: '') !== panda_isolated_database('panda_pharmacy_phase3_test')) {
    fwrite(STDERR, "Refusing to run. Set PANDA_DB_NAME=" . panda_isolated_database('panda_pharmacy_phase3_test') . " so the live database is not used.\n");
    exit(1);
}

require dirname(__DIR__) . '/app/includes/bootstrap.php';

if ((string) config('db.name') !== panda_isolated_database('panda_pharmacy_phase3_test')) {
    fwrite(STDERR, "Refusing to run against " . (string) config('db.name') . ".\n");
    exit(1);
}

require_once __DIR__ . '/support/fixture_cleanup.php';
panda_install_fixture_cleanup(panda_isolated_database('panda_pharmacy_phase3_test'), [
    'category_names' => ['Expiry refine'],
    'product_prefixes' => ['Expiry refine '],
]);

$failed = 0;

function check(string $name, bool $ok): void
{
    global $failed;
    echo ($ok ? 'PASS' : 'FAIL') . "\t" . $name . PHP_EOL;
    if (!$ok) {
        $failed++;
    }
}

function source_has(string $path, string $needle): bool
{
    $contents = file_get_contents(dirname(__DIR__) . '/' . $path);

    return is_string($contents) && str_contains($contents, $needle);
}

$warningBefore = db()->query("SELECT setting_value FROM " . panda_table('settings') . " WHERE setting_key = 'expiry_warning_days'")->fetchColumn();
$hadWarning = $warningBefore !== false;
save_expiry_warning_days(30);
register_shutdown_function(static function () use ($hadWarning, $warningBefore): void {
    $ids = db()->query(
        "SELECT b.batch_id
         FROM " . panda_table('product_batches') . " b
         INNER JOIN " . panda_table('products') . " p ON p.product_id = b.product_id
         WHERE p.name LIKE 'Expiry refine %'"
    )->fetchAll(PDO::FETCH_COLUMN);
    $delete = db()->prepare('DELETE FROM ' . panda_table('staff_alerts') . ' WHERE event_key LIKE :event_key');
    foreach ($ids as $id) {
        $delete->execute(['event_key' => 'expiry:' . (int) $id . ':%']);
    }
    if ($hadWarning) {
        $restore = db()->prepare(
            'UPDATE ' . panda_table('settings') . ' SET setting_value = :setting_value WHERE setting_key = \'expiry_warning_days\''
        );
        $restore->execute(['setting_value' => (string) $warningBefore]);
    } else {
        db()->exec("DELETE FROM " . panda_table('settings') . " WHERE setting_key = 'expiry_warning_days'");
    }
});

$today = new DateTimeImmutable('today');
$bandFor = static function (string $modifier) use ($today): string {
    return expiry_band($today->modify($modifier)->format('Y-m-d'), $today);
};
check('expired batch classification', $bandFor('-1 day') === 'expired' && expiry_status_label('expired') === 'Expired');
check('within 30-day classification', $bandFor('+0 days') === 'within_30' && $bandFor('+30 days') === 'within_30');
check('31–60-day classification', $bandFor('+31 days') === 'within_60' && $bandFor('+60 days') === 'within_60');
check('61–90-day classification', $bandFor('+61 days') === 'within_90' && $bandFor('+90 days') === 'within_90');
check('missing expiry classification', expiry_band(null, $today) === 'unknown' && expiry_band('', $today) === 'unknown');
check('more-than-90-day classification', $bandFor('+91 days') === 'later');
$seen = [];
$overlap = false;
foreach (['-1 day', '+0 days', '+30 days', '+31 days', '+60 days', '+61 days', '+90 days', '+91 days'] as $modifier) {
    $band = $bandFor($modifier);
    if (isset($seen[$modifier])) {
        $overlap = true;
    }
    $seen[$modifier] = $band;
}
check('expiry categories do not overlap', !$overlap && count(array_unique($seen)) === 5);

db()->exec("INSERT INTO " . panda_table('categories') . " (name, description, is_active) VALUES ('Expiry refine', 'Isolated expiry test', 1)");
$categoryId = (int) db()->lastInsertId();
$insertProduct = db()->prepare(
    'INSERT INTO ' . panda_table('products') . ' (
        category_id, name, description, price, price_currency, stock_qty, reorder_level,
        requires_prescription, is_active, catalogue_state
     ) VALUES (
        :category_id, :name, :description, 10.00, \'GHS\', 0, 5, 0, 1, :catalogue_state
     )'
);
$insertProduct->execute([
    'category_id' => $categoryId,
    'name' => 'Expiry refine current',
    'description' => 'Temporary current medicine for expiry monitoring.',
    'catalogue_state' => 'current',
]);
$currentId = (int) db()->lastInsertId();
$insertProduct->execute([
    'category_id' => $categoryId,
    'name' => 'Expiry refine archived',
    'description' => 'Temporary archived medicine for expiry monitoring.',
    'catalogue_state' => 'archived',
]);
$archivedId = (int) db()->lastInsertId();

$insertBatch = db()->prepare(
    'INSERT INTO ' . panda_table('product_batches') . ' (product_id, batch_code, expiry_date, quantity)
     VALUES (:product_id, :batch_code, :expiry_date, :quantity)'
);
$dated = [
    'EXP-OLD' => ['-1 day', 3],
    'EXP-30' => ['+30 days', 4],
    'EXP-45' => ['+45 days', 5],
    'EXP-75' => ['+75 days', 6],
    'EXP-SAFE' => ['+120 days', 8],
    'EXP-ZERO' => ['+10 days', 0],
];
foreach ($dated as $code => [$modifier, $quantity]) {
    $insertBatch->execute([
        'product_id' => $currentId,
        'batch_code' => $code,
        'expiry_date' => $today->modify($modifier)->format('Y-m-d'),
        'quantity' => $quantity,
    ]);
}
$insertBatch->execute([
    'product_id' => $currentId,
    'batch_code' => 'EXP-MISS',
    'expiry_date' => null,
    'quantity' => 7,
]);
$insertBatch->execute([
    'product_id' => $archivedId,
    'batch_code' => 'EXP-ARCH',
    'expiry_date' => null,
    'quantity' => 11,
]);

$ours = array_values(array_filter(
    expiry_batch_rows(),
    static fn (array $row): bool => str_starts_with((string) $row['product_name'], 'Expiry refine ')
));
$summary = expiry_summary($ours);
$expected = [
    'expired' => [1, 3],
    'within_30' => [1, 4],
    'within_60' => [1, 5],
    'within_90' => [1, 6],
    'unknown' => [1, 7],
    'later' => [1, 8],
];
$countsMatch = true;
foreach ($expected as $band => [$batches, $quantity]) {
    if ($summary[$band]['batches'] !== $batches || $summary[$band]['quantity'] !== $quantity) {
        $countsMatch = false;
    }
}
$archivedPresent = false;
foreach ($ours as $row) {
    if ((string) $row['batch_code'] === 'EXP-ARCH') {
        $archivedPresent = true;
    }
}
check('correct batch counts and pack totals', $countsMatch && $summary['empty']['batches'] === 1);
check('archived inventory is excluded', !$archivedPresent && $summary['unknown']['quantity'] === 7);
check(
    'zero-quantity batches do not inflate expiry totals',
    $summary['within_30']['batches'] === 1
        && $summary['within_30']['quantity'] === 4
        && expiry_filter_rows($ours, 'within_30', '', false)[0]['batch_code'] === 'EXP-30'
        && count(expiry_filter_rows($ours, 'within_30', '', true)) === 2
);

$nameSearch = expiry_filter_rows($ours, 'all', 'refine current', false);
$batchSearch = expiry_filter_rows($ours, 'all', 'exp-miss', false);
$combined = expiry_filter_rows($ours, 'expired', 'refine', false);
$combinedMiss = expiry_filter_rows($ours, 'later', 'EXP-OLD', false);
check('search by medicine name', count($nameSearch) === 6 && $nameSearch[0]['product_name'] === 'Expiry refine current');
check('search by batch number', count($batchSearch) === 1 && $batchSearch[0]['batch_code'] === 'EXP-MISS');
$byQuantity = array_map(
    static fn (array $row): int => (int) $row['quantity'],
    expiry_sort_rows(expiry_filter_rows($ours, 'all', '', false), 'quantity')
);
$byBatch = array_map(
    static fn (array $row): string => (string) $row['batch_code'],
    expiry_sort_rows(expiry_filter_rows($ours, 'all', '', false), 'batch')
);
check('sorting by quantity and batch number', $byQuantity === [8, 7, 6, 5, 4, 3] && $byBatch === ['EXP-30', 'EXP-45', 'EXP-75', 'EXP-MISS', 'EXP-OLD', 'EXP-SAFE']);
check('combined filters', count($combined) === 1 && $combined[0]['batch_code'] === 'EXP-OLD' && $combinedMiss === []);

$alerts = expiry_operational_alerts($ours);
$titles = array_column($alerts, 'title');
$before = (int) db()->query('SELECT COUNT(*) FROM ' . panda_table('staff_alerts') . '')->fetchColumn();
$created = sync_staff_expiry_alerts($ours);
$afterFirst = (int) db()->query('SELECT COUNT(*) FROM ' . panda_table('staff_alerts') . '')->fetchColumn();
sync_staff_expiry_alerts($ours);
$afterSecond = (int) db()->query('SELECT COUNT(*) FROM ' . panda_table('staff_alerts') . '')->fetchColumn();
check(
    'staff alerts cover operational expiry risks once',
    count($alerts) === 5
        && in_array('Medicine batch has expired', $titles, true)
        && in_array('Medicine batch is approaching expiry', $titles, true)
        && in_array('Batch expiry date is missing', $titles, true)
        && $created === 5
        && $afterFirst === $before + 5
        && $afterSecond === $afterFirst
);
$safeAlert = false;
$zeroAlert = false;
foreach ($alerts as $alert) {
    if ($alert['batch_label'] === 'EXP-SAFE' || $alert['batch_label'] === 'EXP-ZERO' || $alert['batch_label'] === 'EXP-ARCH') {
        $safeAlert = true;
    }
    if ($alert['quantity'] < 1) {
        $zeroAlert = true;
    }
}
check('safe, empty, and archived batches do not raise alerts', !$safeAlert && !$zeroAlert);

check(
    'administrator expiry page is limited to an administrator',
    source_has('public/admin/expiry.php', "require_role('admin')")
        && !source_has('public/admin/expiry.php', "require_role('admin', 'pharmacist')")
        && source_has('public/admin/expiry.php', 'Expiry Management')
        && source_has('public/admin/expiry.php', 'Monitor medicine batches and identify stock approaching expiry.')
        && source_has('public/admin/expiry.php', 'No expiry alerts at the moment.')
);
check(
    'pharmacist expiry page uses the same calculations',
    source_has('public/pharmacist/expiry.php', "require_role('pharmacist')")
        && source_has('public/pharmacist/expiry.php', 'expiry_batch_rows()')
        && source_has('public/pharmacist/expiry.php', 'expiry_summary(')
        && source_has('public/admin/expiry.php', 'expiry_batch_rows()')
        && source_has('public/admin/expiry.php', 'expiry_summary(')
        && !source_has('app/includes/pharmacist_nav.php', 'admin/suppliers.php')
        && !source_has('app/includes/pharmacist_nav.php', 'admin/stock.php')
);
check(
    'mobile expiry layout keeps a two-column card grid',
    source_has('public/assets/css/admin.css', '.ad-expiry-head')
        && source_has('public/assets/css/admin.css', 'flex-direction: column')
        && source_has('public/assets/css/admin.css', 'grid-template-columns: repeat(2, minmax(0, 1fr));')
);

echo 'DONE' . "\t" . $failed . ' failed checks' . PHP_EOL;
exit($failed === 0 ? 0 : 1);
