<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app-path.php';
require_once rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';

$admin = require_role('admin');
if (!user_can_view_platform_commissions($admin)) {
    render_forbidden('You do not have permission to open this page.');
}

$from = clean_text($_GET['from'] ?? '', 10);
$to = clean_text($_GET['to'] ?? '', 10);
$range = report_bounds($from, $to);
$report = [
    'ready' => false,
    'orders' => 0,
    'medicine_sales' => '0.00',
    'commission' => '0.00',
    'rates' => [],
    'rows' => [],
];
if ($range['errors'] === []) {
    $report = platform_commission_report($range['start'], $range['end']);
}

$rateSummary = 'Not recorded in this range';
if (count($report['rates']) === 1) {
    $only = (int) $report['rates'][0];
    $rateSummary = commission_rate_label($only) . ' (' . $only . ' basis points)';
} elseif (count($report['rates']) > 1) {
    $rateSummary = 'Each order keeps the rate saved when it was completed';
}

$pageTitle = 'Panda Pharmacy | Platform commission';
$activeNav = 'admin';
require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'header.php';
?>
<div class="container py-4">
    <?php admin_nav('commissions'); ?>
    <h1 class="h3">Platform commission</h1>
    <p>Internal record of the seller-paid commission on completed GH₵ retail orders. Customers are not charged this amount. The base is the medicine subtotal. Delivery, clinic bulk orders, and SSP orders are excluded. Each row keeps the rate saved when the order was completed.</p>
    <form class="auth-card mb-4" method="get" action="<?= e(url('admin/commissions.php')) ?>">
        <div class="row g-3 align-items-end">
            <div class="col-sm-4">
                <label class="form-label" for="commission-from">From</label>
                <input class="form-control<?= e(invalid_class($range['errors'], 'from')) ?>" id="commission-from" name="from" type="date" value="<?= e($range['from']) ?>">
                <?= field_message($range['errors'], 'from') ?>
            </div>
            <div class="col-sm-4">
                <label class="form-label" for="commission-to">To</label>
                <input class="form-control<?= e(invalid_class($range['errors'], 'to')) ?>" id="commission-to" name="to" type="date" value="<?= e($range['to']) ?>">
                <?= field_message($range['errors'], 'to') ?>
            </div>
            <div class="col-sm-4">
                <button class="btn btn-success" type="submit">Show commission</button>
            </div>
        </div>
    </form>
    <?php if ($report['ready'] !== true): ?>
        <div class="auth-card">
            <p class="mb-0">The commission ledger is not installed on this database yet. Apply <code>database/migrate_platform_commissions.sql</code>. Until then, an eligible GH₵ retail order cannot be marked completed.</p>
        </div>
    <?php elseif ($range['errors'] === []): ?>
        <div class="row g-3 mb-4">
            <div class="col-md-3">
                <div class="auth-card h-100">
                    <h2 class="h6">Eligible medicine sales</h2>
                    <p class="h4 mb-0"><?= e(format_money($report['medicine_sales'], 'GHS')) ?></p>
                </div>
            </div>
            <div class="col-md-3">
                <div class="auth-card h-100">
                    <h2 class="h6">Commission earned</h2>
                    <p class="h4 mb-0"><?= e(format_money($report['commission'], 'GHS')) ?></p>
                </div>
            </div>
            <div class="col-md-3">
                <div class="auth-card h-100">
                    <h2 class="h6">Commission rate</h2>
                    <p class="h4 mb-0"><?= e($rateSummary) ?></p>
                </div>
            </div>
            <div class="col-md-3">
                <div class="auth-card h-100">
                    <h2 class="h6">Orders</h2>
                    <p class="h4 mb-0"><?= e((string) $report['orders']) ?></p>
                </div>
            </div>
        </div>
        <div class="table-responsive auth-card">
            <table class="table align-middle mb-0">
                <thead>
                    <tr>
                        <th scope="col">Recorded</th>
                        <th scope="col">Order</th>
                        <th scope="col">Medicine subtotal</th>
                        <th scope="col">Delivery excluded</th>
                        <th scope="col">Rate</th>
                        <th scope="col">Commission</th>
                        <th scope="col">Status</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($report['rows'] === []): ?>
                        <tr><td colspan="7">No commission was recorded in this range.</td></tr>
                    <?php endif; ?>
                    <?php foreach ($report['rows'] as $row): ?>
                        <tr>
                            <td><?= e((new DateTimeImmutable((string) $row['created_at']))->format('M j, Y H:i')) ?></td>
                            <td><?= e((string) $row['order_ref']) ?></td>
                            <td><?= e(format_money((string) $row['commission_base'], 'GHS')) ?></td>
                            <td><?= e(format_money((string) $row['delivery_fee'], 'GHS')) ?></td>
                            <td><?= e(commission_rate_label((int) $row['commission_rate_bps'])) ?> (<?= e((string) $row['commission_rate_bps']) ?> bps)</td>
                            <td><?= e(format_money((string) $row['commission_amount'], 'GHS')) ?></td>
                            <td><?= e((string) $row['earning_status']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>
<?php require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
