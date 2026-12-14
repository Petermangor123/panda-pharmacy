<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app-path.php';
require_once rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';

require_role('admin', 'pharmacist');

$from = clean_text($_GET['from'] ?? '', 10);
$to = clean_text($_GET['to'] ?? '', 10);
$range = report_bounds($from, $to);
$orders = [];
$paidSales = '0.00';
$confirmedSales = '0.00';
$orderCount = 0;
$products = [
    'products' => [],
    'by_quantity' => [],
    'categories' => [],
    'trend' => [],
    'units' => 0,
    'revenue' => '0.00',
    'orders' => 0,
    'cancelled_units' => 0,
    'cancelled_revenue' => '0.00',
    'cancelled_orders' => 0,
];
if ($range['errors'] === []) {
    $paidSales = report_paid_sales($range['start'], $range['end'], 'GHS');
    $paidSalesSsp = report_paid_sales($range['start'], $range['end'], 'SSP');
    $confirmedSales = report_confirmed_sales($range['start'], $range['end'], 'GHS');
    $confirmedSalesSsp = report_confirmed_sales($range['start'], $range['end'], 'SSP');
    $orderCount = report_order_count($range['start'], $range['end']);
    $orders = report_rows($range['start'], $range['end']);
    $products = report_product_sales(
        $range['start'],
        $range['end'],
        $range['from'] !== '' ? $range['from'] : null,
        $range['to'] !== '' ? $range['to'] : null
    );
    $productsSsp = report_product_sales(
        $range['start'],
        $range['end'],
        $range['from'] !== '' ? $range['from'] : null,
        $range['to'] !== '' ? $range['to'] : null,
        'SSP'
    );
    $exportKind = (string) ($_GET['export'] ?? '');
    if ($exportKind === 'products' || $exportKind === 'products_ssp') {
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . ($exportKind === 'products_ssp' ? 'panda-product-sales-ssp.csv' : 'panda-product-sales-ghs.csv') . '"');
        header('X-Content-Type-Options: nosniff');
        echo report_product_csv($exportKind === 'products_ssp' ? $productsSsp : $products);
        exit;
    }
}
$exportQuery = ['export' => 'products'];
if ($range['from'] !== '') {
    $exportQuery['from'] = $range['from'];
}
if ($range['to'] !== '') {
    $exportQuery['to'] = $range['to'];
}

$pageTitle = 'Panda Pharmacy | Reports';
$activeNav = 'admin';
require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'header.php';
?>
<div class="container py-4">
    <?php admin_nav('reports'); ?>
    <h1 class="h3">Sales report</h1>
    <p>Totals are in GH₵. Historical SSP totals are shown separately and are not added to the cedi figures. Leave both dates empty for every order.</p>
    <form class="auth-card mb-4" method="get" action="<?= e(url('admin/reports.php')) ?>">
        <div class="row g-3 align-items-end">
            <div class="col-sm-4">
                <label class="form-label" for="report-from">From</label>
                <input class="form-control<?= e(invalid_class($range['errors'], 'from')) ?>" id="report-from" name="from" type="date" value="<?= e($range['from']) ?>">
                <?= field_message($range['errors'], 'from') ?>
            </div>
            <div class="col-sm-4">
                <label class="form-label" for="report-to">To</label>
                <input class="form-control<?= e(invalid_class($range['errors'], 'to')) ?>" id="report-to" name="to" type="date" value="<?= e($range['to']) ?>">
                <?= field_message($range['errors'], 'to') ?>
            </div>
            <div class="col-sm-4">
                <button class="btn btn-success" type="submit">Show report</button>
            </div>
        </div>
    </form>
    <?php if ($range['errors'] === []): ?>
        <div class="row g-3 mb-4">
            <div class="col-md-4">
                <div class="auth-card h-100">
                    <h2 class="h6">Paid sales (GH₵)</h2>
                    <p class="h4 mb-0"><?= e(format_money($paidSales, 'GHS')) ?></p>
                    <p class="mb-0">Historical SSP <?= e(format_money($paidSalesSsp ?? '0.00', 'SSP')) ?></p>
                </div>
            </div>
            <div class="col-md-4">
                <div class="auth-card h-100">
                    <h2 class="h6">Confirmed orders (GH₵)</h2>
                    <p class="h4 mb-0"><?= e(format_money($confirmedSales, 'GHS')) ?></p>
                    <p class="mb-0">Historical SSP <?= e(format_money($confirmedSalesSsp ?? '0.00', 'SSP')) ?></p>
                </div>
            </div>
            <div class="col-md-4">
                <div class="auth-card h-100">
                    <h2 class="h6">Orders in range</h2>
                    <p class="h4 mb-0"><?= e((string) $orderCount) ?></p>
                </div>
            </div>
        </div>
        <div class="table-responsive auth-card">
            <table class="table align-middle mb-0">
                <thead>
                    <tr>
                        <th scope="col">Number</th>
                        <th scope="col">Account</th>
                        <th scope="col">Placed</th>
                        <th scope="col">Total</th>
                        <th scope="col">Payment</th>
                        <th scope="col">Status</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($orders === []): ?>
                        <tr>
                            <td colspan="6">No orders fall in this range.</td>
                        </tr>
                    <?php endif; ?>
                    <?php foreach ($orders as $order): ?>
                        <tr>
                            <td><a href="<?= e(url('admin/order.php?id=' . (int) $order['order_id'])) ?>"><?= e(format_order_number((string) $order['order_ref'])) ?></a></td>
                            <td><?= e((string) $order['full_name']) ?></td>
                            <td><?= e((string) $order['created_at']) ?></td>
                            <td><?= e(format_order_money($order)) ?></td>
                            <td><?= e(payment_status_label((string) $order['payment_status'])) ?></td>
                            <td><?= e(order_status_label((string) $order['order_status'], $order)) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <h2 class="h4 mt-5">Product sales</h2>
        <p>GH₵ product revenue, excluding delivery and historical SSP orders. Cancelled paid orders are listed separately and are not refunds. Historical SSP product revenue in this range is <?= e(format_money($productsSsp['revenue'] ?? '0.00', 'SSP')) ?>.</p>
        <p>
            <a class="btn btn-outline-success" href="<?= e(url('admin/reports.php?' . http_build_query($exportQuery))) ?>">Download GH₵ product sales</a>
            <a class="btn btn-outline-success" href="<?= e(url('admin/reports.php?' . http_build_query(array_merge($exportQuery, ['export' => 'products_ssp'])))) ?>">Download historical SSP product sales</a>
        </p>
        <div class="row g-3 mb-4">
            <div class="col-md-3">
                <div class="auth-card h-100">
                    <h3 class="h6">Product revenue</h3>
                    <p class="h4 mb-0"><?= e(format_money($products['revenue'])) ?></p>
                </div>
            </div>
            <div class="col-md-3">
                <div class="auth-card h-100">
                    <h3 class="h6">Units sold</h3>
                    <p class="h4 mb-0"><?= e((string) $products['units']) ?></p>
                </div>
            </div>
            <div class="col-md-3">
                <div class="auth-card h-100">
                    <h3 class="h6">Paid orders with lines</h3>
                    <p class="h4 mb-0"><?= e((string) $products['orders']) ?></p>
                </div>
            </div>
            <div class="col-md-3">
                <div class="auth-card h-100">
                    <h3 class="h6">Paid, then cancelled</h3>
                    <p class="h4 mb-0"><?= e(format_money($products['cancelled_revenue'])) ?></p>
                    <p class="mb-0"><?= e((string) $products['cancelled_orders']) ?> orders, <?= e((string) $products['cancelled_units']) ?> units. No refund was recorded.</p>
                </div>
            </div>
        </div>
        <?php
        $trendMax = 0;
        foreach ($products['trend'] as $point) {
            $trendMax = max($trendMax, ssp_cents($point['revenue']) ?? 0);
        }
        $categoryMax = 0;
        foreach ($products['categories'] as $category) {
            $categoryMax = max($categoryMax, ssp_cents((string) $category['revenue']) ?? 0);
        }
        ?>
        <div class="auth-card mb-4">
            <h3 class="h6">Product revenue by day</h3>
            <?php if ($products['trend'] === []): ?>
                <p class="mb-0">No paid product sales fall in this range.</p>
            <?php else: ?>
                <div class="ad-chart" role="img" aria-label="Product revenue <?= e(format_money($products['revenue'])) ?>">
                    <?php foreach ($products['trend'] as $point): ?>
                        <?php $height = $trendMax > 0 ? max(2, (int) round((((ssp_cents($point['revenue']) ?? 0) / $trendMax) * 100))) : 2; ?>
                        <div class="ad-bar">
                            <span class="ad-bar-value" style="height: <?= e((string) $height) ?>%" title="<?= e($point['day'] . ' ' . format_money($point['revenue'])) ?>"></span>
                            <span class="ad-bar-label"><?= e((new DateTimeImmutable($point['day']))->format('j M')) ?></span>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
        <div class="row g-4">
            <div class="col-lg-7">
                <div class="table-responsive auth-card">
                    <table class="table align-middle mb-0">
                        <caption>Revenue by product</caption>
                        <thead>
                            <tr>
                                <th scope="col">Medicine</th>
                                <th scope="col">Category</th>
                                <th scope="col">Units</th>
                                <th scope="col">Revenue</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if ($products['products'] === []): ?>
                                <tr><td colspan="4">No paid product sales fall in this range.</td></tr>
                            <?php endif; ?>
                            <?php foreach ($products['products'] as $row): ?>
                                <tr>
                                    <td><?= e((string) $row['name']) ?></td>
                                    <td><?= e((string) $row['category_name']) ?></td>
                                    <td><?= e((string) $row['units']) ?></td>
                                    <td><?= e(format_money((string) $row['revenue'])) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
            <div class="col-lg-5">
                <div class="auth-card mb-4">
                    <h3 class="h6">Best sellers by quantity</h3>
                    <?php if ($products['by_quantity'] === []): ?>
                        <p class="mb-0">No paid product sales fall in this range.</p>
                    <?php endif; ?>
                    <ol class="mb-0">
                        <?php foreach (array_slice($products['by_quantity'], 0, 5) as $row): ?>
                            <li><?= e((string) $row['name']) ?> — <?= e((string) $row['units']) ?> units</li>
                        <?php endforeach; ?>
                    </ol>
                </div>
                <div class="auth-card">
                    <h3 class="h6">Revenue by category</h3>
                    <?php if ($products['categories'] === []): ?>
                        <p class="mb-0">No paid product sales fall in this range.</p>
                    <?php endif; ?>
                    <?php foreach ($products['categories'] as $category): ?>
                        <?php $width = $categoryMax > 0 ? max(4, (int) round((((ssp_cents((string) $category['revenue']) ?? 0) / $categoryMax) * 100))) : 0; ?>
                        <p class="mb-1"><?= e((string) $category['name']) ?> — <?= e(format_money((string) $category['revenue'])) ?></p>
                        <div class="report-track" role="img" aria-label="<?= e((string) $category['name'] . ' ' . format_money((string) $category['revenue'])) ?>">
                            <span class="report-fill" style="width: <?= e((string) $width) ?>%"></span>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
    <?php endif; ?>
</div>
<?php require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
