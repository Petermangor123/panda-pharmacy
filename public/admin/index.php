<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app-path.php';
require_once rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';

require_role('admin');
if ($_SERVER['REQUEST_METHOD'] === 'POST' && (string) ($_POST['action'] ?? '') === 'delivery_fee') {
    if (!csrf_verify($_POST['_csrf'] ?? null)) {
        flash('danger', 'The form expired. The delivery fee was not changed.');
    } else {
        $savedFee = save_ghs_delivery_fee((string) ($_POST['delivery_fee'] ?? ''));
        flash(($savedFee['ok'] ?? false) === true ? 'success' : 'danger', ($savedFee['ok'] ?? false) === true ? (string) $savedFee['message'] : (string) $savedFee['error']);
    }
    redirect(url('admin/index.php'));
}
$preset = (string) ($_GET['range'] ?? '7');
$from = clean_text($_GET['from'] ?? '', 10);
$to = clean_text($_GET['to'] ?? '', 10);
$chart = admin_dashboard_range($preset, $from, $to);
$today = new DateTimeImmutable('today');
$todaySales = report_paid_sales($today->format('Y-m-d') . ' 00:00:00', $today->modify('+1 day')->format('Y-m-d') . ' 00:00:00');
$yesterday = $today->modify('-1 day');
$yesterdaySales = report_paid_sales($yesterday->format('Y-m-d') . ' 00:00:00', $today->format('Y-m-d') . ' 00:00:00');
$paidSales = report_paid_sales(null, null, 'GHS');
$historicalSsp = report_paid_sales(null, null, 'SSP');
$orderCount = report_order_count(null, null);
$counts = admin_register_counts();
$recent = recent_orders(8);
$prescriptions = pending_prescription_rows();
$prescriptionCounts = prescription_status_counts();
$clinics = pending_clinic_rows();
$lowStock = low_stock_rows();
sync_staff_expiry_alerts();
$expirySummary = expiry_summary(expiry_batch_rows());
$expiryAlerts = staff_alert_rows(5);
$activity = recent_order_activity(6);
$unpaidConfirmed = confirmed_unpaid_orders();
$maxCents = 0;
foreach ($chart['points'] as $point) {
    $cents = ssp_cents($point['amount']);
    if ($cents !== null && $cents > $maxCents) {
        $maxCents = $cents;
    }
}

$pageTitle = 'Panda Pharmacy | Administrator Dashboard';
$activeNav = 'admin';
$adminTitle = 'Administrator Dashboard';
$adminCrumbs = [
    ['Administration', url('admin/index.php')],
    ['Dashboard', null],
];
$paidDays = array_values(array_filter(
    $chart['points'],
    static function (array $point): bool {
        return (ssp_cents($point['amount']) ?? 0) > 0;
    }
));
require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'header.php';
?>
<?php $deliveryIsGhs = strtoupper((string) setting('delivery_fee_currency', '')) === 'GHS'; ?>
<div class="ad-exp-grid ad-dash-kpis">
    <a class="ad-exp-card ad-exp-card-green" href="<?= e(url('admin/orders.php')) ?>">
        <span>Total orders</span>
        <strong><?= e((string) $orderCount) ?></strong>
        <span class="ad-dash-note">All orders</span>
    </a>
    <a class="ad-exp-card ad-exp-card-green" href="<?= e(url('admin/reports.php')) ?>">
        <span>Paid sales (GH₵)</span>
        <strong><?= e(format_money($paidSales, 'GHS')) ?></strong>
        <span class="ad-dash-note">Today <?= e(format_money($todaySales, 'GHS')) ?> · Yesterday <?= e(format_money($yesterdaySales, 'GHS')) ?></span>
        <span class="ad-dash-ssp">Historical SSP <?= e(format_money($historicalSsp, 'SSP')) ?>. Not included in GH₵ sales.</span>
    </a>
    <div class="ad-exp-card">
        <span>Delivery fee</span>
        <strong><?= e($deliveryIsGhs ? format_money((string) setting('delivery_fee', '0.00'), 'GHS') : 'Not set') ?></strong>
        <span class="ad-dash-note"><?= $deliveryIsGhs ? 'Current GH₵ delivery fee' : 'Set a GH₵ delivery fee' ?></span>
        <form class="ad-dash-fee" method="post" action="<?= e(url('admin/index.php')) ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="delivery_fee">
            <label class="visually-hidden" for="delivery-fee">Delivery fee in GH₵</label>
            <input class="form-control form-control-sm" id="delivery-fee" name="delivery_fee" inputmode="decimal" placeholder="0.00" autocomplete="off">
            <button class="btn btn-success btn-sm" type="submit">Save</button>
        </form>
        <span class="ad-dash-ssp">Historical SSP fee <?= e(format_money((string) setting('delivery_fee_archived_ssp', setting('delivery_fee', '0.00')), 'SSP')) ?> is not used.</span>
    </div>
    <a class="ad-exp-card" href="<?= e(url('admin/products.php')) ?>">
        <span>Active products</span>
        <strong><?= e((string) $counts['products']) ?></strong>
        <span class="ad-dash-note">In the catalogue</span>
    </a>
    <a class="ad-exp-card <?= count($lowStock) > 0 ? 'ad-exp-card-amber' : 'ad-exp-card-green' ?>" href="<?= e(url('admin/stock.php')) ?>">
        <span>Low-stock products</span>
        <strong><?= e((string) count($lowStock)) ?></strong>
        <span class="ad-dash-note">At or below reorder</span>
    </a>
    <a class="ad-exp-card" href="<?= e(url('admin/users.php')) ?>">
        <span>Registered customers</span>
        <strong><?= e((string) $counts['customers']) ?></strong>
        <span class="ad-dash-note">Customer accounts</span>
    </a>
    <a class="ad-exp-card" href="<?= e(url('admin/clinics.php')) ?>">
        <span>Registered clinics</span>
        <strong><?= e((string) $counts['clinics']) ?></strong>
        <span class="ad-dash-note"><?= e((string) $counts['clinics_approved']) ?> approved</span>
    </a>
</div>

<section class="ad-exp-block ad-dash-section">
    <div class="ad-stock-head">
        <h2>Expiry monitoring</h2>
        <a href="<?= e(url('admin/expiry.php')) ?>">Expiry management</a>
    </div>
    <div class="ad-exp-grid ad-dash-expiry">
        <a class="ad-exp-card ad-exp-card-red" href="<?= e(url('admin/expiry.php?band=expired')) ?>"><span>Expired</span><strong><?= e((string) $expirySummary['expired']['batches']) ?></strong><span class="ad-exp-unit"><?= (int) $expirySummary['expired']['batches'] === 1 ? 'batch' : 'batches' ?></span><span><?= e((string) $expirySummary['expired']['quantity']) ?> packs</span></a>
        <a class="ad-exp-card ad-exp-card-hot" href="<?= e(url('admin/expiry.php?band=within_30')) ?>"><span>Within <?= e((string) expiry_warning_days()) ?> days</span><strong><?= e((string) $expirySummary['within_30']['batches']) ?></strong><span class="ad-exp-unit"><?= (int) $expirySummary['within_30']['batches'] === 1 ? 'batch' : 'batches' ?></span><span><?= e((string) $expirySummary['within_30']['quantity']) ?> packs</span></a>
        <a class="ad-exp-card ad-exp-card-amber" href="<?= e(url('admin/expiry.php?band=within_60')) ?>"><span>31–60 days</span><strong><?= e((string) $expirySummary['within_60']['batches']) ?></strong><span class="ad-exp-unit"><?= (int) $expirySummary['within_60']['batches'] === 1 ? 'batch' : 'batches' ?></span><span><?= e((string) $expirySummary['within_60']['quantity']) ?> packs</span></a>
        <a class="ad-exp-card ad-exp-card-gold" href="<?= e(url('admin/expiry.php?band=within_90')) ?>"><span>61–90 days</span><strong><?= e((string) $expirySummary['within_90']['batches']) ?></strong><span class="ad-exp-unit"><?= (int) $expirySummary['within_90']['batches'] === 1 ? 'batch' : 'batches' ?></span><span><?= e((string) $expirySummary['within_90']['quantity']) ?> packs</span></a>
        <a class="ad-exp-card ad-exp-card-grey" href="<?= e(url('admin/expiry.php?band=unknown')) ?>"><span>Missing dates</span><strong><?= e((string) $expirySummary['unknown']['batches']) ?></strong><span class="ad-exp-unit"><?= (int) $expirySummary['unknown']['batches'] === 1 ? 'batch' : 'batches' ?></span><span><?= e((string) $expirySummary['unknown']['quantity']) ?> packs</span></a>
        <a class="ad-exp-card ad-exp-card-green" href="<?= e(url('admin/expiry.php?band=later')) ?>"><span>More than 90 days</span><strong><?= e((string) $expirySummary['later']['batches']) ?></strong><span class="ad-exp-unit"><?= (int) $expirySummary['later']['batches'] === 1 ? 'batch' : 'batches' ?></span><span><?= e((string) $expirySummary['later']['quantity']) ?> packs</span></a>
    </div>
    <?php if ($expiryAlerts === []): ?>
        <p class="ad-dash-empty">No expiry alerts at the moment.</p>
    <?php else: ?>
        <ul class="ad-list ad-dash-list">
            <?php foreach ($expiryAlerts as $alert): ?>
                <li>
                    <a href="<?= e(url('admin/expiry.php')) ?>"><?= e((string) $alert['title']) ?></a>
                    <span><?= e((string) $alert['body']) ?></span>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
</section>

<section class="ad-exp-panel ad-order-card ad-dash-section">
    <div class="ad-stock-head ad-dash-head">
        <h2>Paid Sales</h2>
        <?php if ($chart['errors'] === []): ?>
            <p class="ad-range-total"><?= e($chart['label']) ?><strong><?= e(format_money($chart['total'])) ?></strong></p>
        <?php endif; ?>
    </div>
    <form class="ad-filters" method="get" action="<?= e(url('admin/index.php')) ?>">
        <?php
        $choices = ['today' => 'Today', '7' => 'Last 7 days', '30' => 'Last 30 days', 'month' => 'This month', 'custom' => 'Custom'];
        foreach ($choices as $value => $label):
        ?>
            <button class="ad-filter<?= $chart['preset'] === $value ? ' is-active' : '' ?>" type="submit" name="range" value="<?= e($value) ?>"><?= e($label) ?></button>
        <?php endforeach; ?>
    </form>
    <?php if ($chart['preset'] === 'custom'): ?>
        <form class="ad-custom" method="get" action="<?= e(url('admin/index.php')) ?>">
            <input type="hidden" name="range" value="custom">
            <div>
                <label for="chart-from">From</label>
                <input id="chart-from" name="from" type="date" value="<?= e($chart['from']) ?>" required>
            </div>
            <div>
                <label for="chart-to">To</label>
                <input id="chart-to" name="to" type="date" value="<?= e($chart['to']) ?>" required>
            </div>
            <button type="submit">Apply</button>
        </form>
        <?php if ($chart['errors'] !== []): ?>
            <p class="ad-error"><?= e((string) reset($chart['errors'])) ?></p>
        <?php endif; ?>
    <?php endif; ?>
    <?php if ($chart['errors'] === [] && $chart['points'] !== []): ?>
        <div class="ad-chart ad-dash-chart" role="img" aria-label="Paid sales from <?= e($chart['label']) ?>, total <?= e(format_money($chart['total'])) ?>">
            <?php foreach ($chart['points'] as $point): ?>
                <?php
                $cents = ssp_cents($point['amount']) ?? 0;
                $height = $maxCents > 0 ? max(2, (int) round(($cents / $maxCents) * 100)) : 2;
                ?>
                <div class="ad-bar">
                    <span class="ad-bar-value" style="height: <?= e((string) $height) ?>%" title="<?= e($point['day'] . ' ' . format_money($point['amount'])) ?>"></span>
                    <span class="ad-bar-label"><?= e((new DateTimeImmutable($point['day']))->format('j')) ?></span>
                </div>
            <?php endforeach; ?>
        </div>
        <?php if ($paidDays === []): ?>
            <p class="ad-dash-empty">No paid sales in this period.</p>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table ad-exp-table">
                    <caption class="ad-dash-caption">Days with paid sales</caption>
                    <thead>
                        <tr>
                            <th scope="col">Day</th>
                            <th class="num" scope="col">Paid sales</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($paidDays as $point): ?>
                            <tr>
                                <td><?= e((new DateTimeImmutable($point['day']))->format('j M Y')) ?></td>
                                <td class="num"><?= e(format_money($point['amount'])) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    <?php endif; ?>
</section>

<section class="ad-exp-panel ad-order-card ad-dash-section">
    <div class="ad-stock-head ad-dash-head">
        <h2>Recent Orders</h2>
        <a href="<?= e(url('admin/orders.php')) ?>">All orders</a>
    </div>
    <?php if ($recent === []): ?>
        <p class="ad-dash-empty">No orders have been placed.</p>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table ad-exp-table">
                <thead>
                    <tr>
                        <th scope="col">Order</th>
                        <th scope="col">Customer/Clinic</th>
                        <th scope="col">Date</th>
                        <th scope="col">Fulfilment</th>
                        <th scope="col">Payment</th>
                        <th scope="col">Status</th>
                        <th class="num" scope="col">Total</th>
                        <th scope="col">Action</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($recent as $order): ?>
                        <?php
                        $presentation = pharmacist_status_presentation($order);
                        $isClinic = (string) ($order['order_type'] ?? '') === 'clinic_bulk';
                        $facility = trim((string) ($order['facility_name'] ?? ''));
                        $party = $isClinic && $facility !== '' ? $facility : trim((string) $order['full_name']);
                        if ($party === '') {
                            $party = $isClinic ? 'Clinic' : 'Guest';
                        }
                        $partyKind = $isClinic ? 'Clinic' : ($order['user_id'] === null ? 'Guest' : 'Customer');
                        $orderWhen = (string) $order['created_at'];
                        try {
                            $orderWhen = (new DateTimeImmutable($orderWhen))->format('j M Y');
                        } catch (Exception) {
                            $orderWhen = (string) $order['created_at'];
                        }
                        ?>
                        <tr>
                            <td><?= e(format_order_number((string) $order['order_ref'])) ?></td>
                            <td class="ad-exp-name"><?= e($party) ?> <span class="ad-exp-badge ad-exp-badge-missing"><?= e($partyKind) ?></span></td>
                            <td class="ad-exp-date"><?= e($orderWhen) ?></td>
                            <td><?= e(fulfilment_label((string) $order['fulfilment'])) ?></td>
                            <td><span class="ad-exp-badge ad-exp-badge-<?= e(admin_dash_tone(pharmacist_payment_tone((string) $order['payment_status']))) ?>"><?= e(payment_status_label((string) $order['payment_status'])) ?></span></td>
                            <td><span class="ad-exp-badge ad-exp-badge-<?= e(admin_dash_tone($presentation['tone'])) ?>"><?= e($presentation['label']) ?></span></td>
                            <td class="num"><?= e(format_order_money($order)) ?></td>
                            <td><a href="<?= e(url('admin/order.php?id=' . (int) $order['order_id'])) ?>">View</a></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>

<div class="ad-dash-alerts">
    <section class="ad-exp-panel ad-order-card">
        <h2>Low Stock <span><?= e((string) count($lowStock)) ?></span></h2>
        <?php if ($lowStock === []): ?>
            <p class="ad-dash-empty">No active product is at or below its reorder level.</p>
        <?php else: ?>
            <ul class="ad-order-history">
                <?php foreach ($lowStock as $product): ?>
                    <li>
                        <a href="<?= e(url('admin/stock.php')) ?>"><?= e((string) $product['name']) ?></a>
                        <span><?= e((string) $product['stock_qty']) ?> in stock · reorder at <?= e((string) $product['reorder_level']) ?></span>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>
    <section class="ad-exp-panel ad-order-card">
        <h2>Pending Clinic Approvals <span><?= e((string) count($clinics)) ?></span></h2>
        <?php if ($clinics === []): ?>
            <p class="ad-dash-empty">No clinic is waiting for approval.</p>
        <?php else: ?>
            <ul class="ad-order-history">
                <?php foreach ($clinics as $clinic): ?>
                    <li>
                        <a href="<?= e(url('admin/clinics.php')) ?>"><?= e((string) $clinic['facility_name']) ?></a>
                        <span><?= e((string) $clinic['email']) ?></span>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>
    <section class="ad-exp-panel ad-order-card">
        <h2>Prescription Activity</h2>
        <p class="ad-dash-counts">
            <span class="ad-exp-badge ad-exp-badge-amber">Waiting <?= e((string) $prescriptionCounts['pending']) ?></span>
            <span class="ad-exp-badge ad-exp-badge-amber">More information <?= e((string) ($prescriptionCounts['info_requested'] ?? 0)) ?></span>
            <span class="ad-exp-badge ad-exp-badge-green">Approved <?= e((string) $prescriptionCounts['approved']) ?></span>
            <span class="ad-exp-badge ad-exp-badge-red">Rejected <?= e((string) $prescriptionCounts['rejected']) ?></span>
        </p>
        <p class="ad-dash-empty">A pharmacist approves or rejects. This list is for oversight. <a href="<?= e(url('pharmacist/index.php')) ?>">Open the queue</a>.</p>
        <?php if ($prescriptions === []): ?>
            <p class="ad-dash-empty">No prescription is waiting for review.</p>
        <?php else: ?>
            <ul class="ad-order-history">
                <?php foreach ($prescriptions as $prescription): ?>
                    <li>
                        <a href="<?= e(url('pharmacist/review.php?id=' . (int) $prescription['prescription_id'])) ?>"><?= e(format_order_number((string) $prescription['order_ref'])) ?></a>
                        <span><?= e((string) $prescription['full_name']) ?></span>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>
    <section class="ad-exp-panel ad-order-card">
        <h2>Confirmed, unpaid <span><?= e((string) count($unpaidConfirmed)) ?></span></h2>
        <p class="ad-dash-empty">Fulfilment stays closed until payment is recorded.</p>
        <?php if ($unpaidConfirmed === []): ?>
            <p class="ad-dash-empty">No confirmed order is waiting for payment.</p>
        <?php else: ?>
            <ul class="ad-order-history">
                <?php foreach ($unpaidConfirmed as $order): ?>
                    <li>
                        <a href="<?= e(url('admin/order.php?id=' . (int) $order['order_id'])) ?>"><?= e(format_order_number((string) $order['order_ref'])) ?></a>
                        <span><?= e((string) $order['full_name']) ?> · <?= e(format_order_money($order)) ?></span>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>
    <section class="ad-exp-panel ad-order-card ad-dash-wide">
        <h2>Recent Order History</h2>
        <?php if ($activity === []): ?>
            <p class="ad-dash-empty">No order status history is recorded.</p>
        <?php else: ?>
            <ul class="ad-order-history">
                <?php foreach ($activity as $entry): ?>
                    <?php
                    $when = (string) $entry['changed_at'];
                    try {
                        $when = (new DateTimeImmutable($when))->format('j M Y');
                    } catch (Exception) {
                        $when = (string) $entry['changed_at'];
                    }
                    ?>
                    <li>
                        <a href="<?= e(url('admin/order.php?id=' . (int) $entry['order_id'])) ?>"><?= e(format_order_number((string) $entry['order_ref'])) ?></a>
                        <span><?= e(order_status_label((string) $entry['new_status'])) ?> · <?= e($when) ?><?= $entry['full_name'] ? ' · ' . e((string) $entry['full_name']) : '' ?></span>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>
</div>
<?php
require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'footer.php';

function admin_dash_tone(string $tone): string
{
    return match ($tone) {
        'ok' => 'green',
        'wait', 'work' => 'amber',
        'danger' => 'red',
        default => 'missing',
    };
}
