<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app-path.php';
require_once rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';

require_role('pharmacist');
$orders = admin_orders();
$counts = pharmacist_order_counts($orders);
$confirmedGroups = confirmed_order_groups($orders);
$prescriptionCounts = prescription_status_counts();
$lowStock = low_stock_rows();
$expiryRows = expiry_batch_rows();
sync_staff_expiry_alerts($expiryRows);
$expirySummary = expiry_summary($expiryRows);
$verificationReady = $confirmedGroups['verification_ready'] === true;
$eligibleCount = count($confirmedGroups['eligible']);
$eligibleIds = [];
foreach ($confirmedGroups['eligible'] as $eligibleOrder) {
    $eligibleIds[(int) $eligibleOrder['order_id']] = true;
}
$paymentRows = array_slice($confirmedGroups['all'], 0, 6);
$lowStockRows = array_slice($lowStock, 0, 6);

function pharmacist_dash_icon(string $name): string
{
    $paths = [
        'orders' => '<path d="M6 7h12l-1 11H7L6 7z"/><path d="M9 7V5h6v2"/>',
        'file' => '<path d="M7 3h7l4 4v14H7z"/><path d="M14 3v5h5"/>',
        'card' => '<rect x="3" y="6" width="18" height="12" rx="2"/><path d="M3 10h18"/>',
        'box' => '<path d="M3 8l9-4 9 4-9 4-9-4z"/><path d="M3 8v8l9 4 9-4V8"/><path d="M12 12v8"/>',
        'clock' => '<circle cx="12" cy="12" r="8"/><path d="M12 8v5l3 2"/>',
        'check' => '<circle cx="12" cy="12" r="8"/><path d="M8.5 12.5l2.2 2.2 4.8-5"/>',
        'x' => '<circle cx="12" cy="12" r="8"/><path d="M9 9l6 6M15 9l-6 6"/>',
        'package' => '<path d="M4 8l8-4 8 4v8l-8 4-8-4z"/><path d="M12 12v8M4 8l8 4 8-4"/>',
        'bag' => '<path d="M6 8h12l-1 12H7L6 8z"/><path d="M9 8V7a3 3 0 0 1 6 0v1"/>',
        'truck' => '<path d="M3 7h11v8H3z"/><path d="M14 10h4l3 3v2h-7z"/><circle cx="7" cy="17.5" r="1.4"/><circle cx="17" cy="17.5" r="1.4"/>',
        'alert' => '<path d="M12 4l8 14H4z"/><path d="M12 10v4M12 16.5v.5"/>',
        'calendar' => '<rect x="4" y="5" width="16" height="15" rx="2"/><path d="M8 3v4M16 3v4M4 10h16"/>',
        'help' => '<circle cx="12" cy="12" r="8"/><path d="M9.5 9.5a2.5 2.5 0 1 1 3.2 2.4c-.7.3-1.2.8-1.2 1.6V14"/><path d="M12 17h.01"/>',
    ];
    $body = $paths[$name] ?? $paths['orders'];

    return '<svg class="pharm-icon" viewBox="0 0 24 24" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">' . $body . '</svg>';
}

$pageTitle = 'Panda Pharmacy | Dashboard';
$activeNav = 'pharmacy';
$usePharmacistDesk = true;
$deskSection = 'dashboard';
$deskTitle = 'Dashboard';
$deskCrumbs = [['Pharmacy', url('pharmacist/dashboard.php')], ['Dashboard', null]];
require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'header.php';

$catalogue = stock_catalogue();
$activeMedicines = 0;
$availableMedicines = 0;
$lowMedicines = 0;
$outMedicines = 0;
foreach ($catalogue as $product) {
    if ((int) $product['is_active'] !== 1) {
        continue;
    }
    $activeMedicines++;
    $quantity = (int) $product['stock_qty'];
    $priced = strtoupper((string) ($product['price_currency'] ?? '')) === 'GHS';
    if ($quantity < 1) {
        $outMedicines++;
    } elseif ($quantity <= (int) $product['reorder_level']) {
        $lowMedicines++;
        if ($priced) {
            $availableMedicines++;
        }
    } elseif ($priced) {
        $availableMedicines++;
    }
}
$pendingOrders = 0;
foreach ($orders as $order) {
    if (!in_array((string) ($order['order_status'] ?? ''), ['completed', 'cancelled', 'rejected'], true)) {
        $pendingOrders++;
    }
}
$openOrders = [];
foreach ($orders as $order) {
    if (in_array((string) ($order['order_status'] ?? ''), ['completed', 'cancelled', 'rejected'], true)) {
        continue;
    }
    $openOrders[] = $order;
    if (count($openOrders) >= 6) {
        break;
    }
}

$kpis = [
    ['Active medicines', (string) $activeMedicines, 'green', url('admin/products.php')],
    ['Available to sell', (string) $availableMedicines, 'green', url('admin/products.php?stock=in')],
    ['Low stock', (string) $lowMedicines, 'amber', url('admin/products.php?stock=low')],
    ['Out of stock', (string) $outMedicines, 'red', url('admin/products.php?stock=out')],
    ['Expired batches', (string) $expirySummary['expired']['batches'], 'red', url('pharmacist/expiry.php?band=expired')],
    ['Open orders', (string) $pendingOrders, 'amber', url('pharmacist/orders.php')],
    ['Prescriptions to review', (string) $prescriptionCounts['pending'], 'amber', url('pharmacist/index.php?status=pending')],
];
?>
<section class="pharm-block">
    <h2 class="visually-hidden">Summary</h2>
    <div class="row g-2">
        <?php foreach ($kpis as $card): ?>
            <div class="col-6 col-md-4 col-xl">
                <a class="pharm-kpi pharm-kpi-<?= e($card[2]) ?>" href="<?= e($card[3]) ?>">
                    <span>
                        <strong><?= e($card[1]) ?></strong>
                        <span><?= e($card[0]) ?></span>
                    </span>
                </a>
            </div>
        <?php endforeach; ?>
    </div>
</section>

<section class="pharm-block">
    <h2>Open orders</h2>
    <div class="pharm-panel">
        <div class="table-responsive">
            <table class="table table-sm align-middle mb-0">
                <thead>
                    <tr>
                        <th scope="col">Order</th>
                        <th scope="col">Customer</th>
                        <th scope="col">Amount</th>
                        <th scope="col">Status</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($openOrders === []): ?>
                        <tr><td colspan="4">No open orders.</td></tr>
                    <?php else: ?>
                        <?php foreach ($openOrders as $order): ?>
                            <?php $presentation = pharmacist_status_presentation($order); ?>
                            <tr>
                                <td><a href="<?= e(url('pharmacist/order.php?id=' . (int) $order['order_id'])) ?>"><?= e(format_order_number((string) $order['order_ref'])) ?></a></td>
                                <td><?= e((string) ($order['full_name'] ?? $order['guest_name'] ?? '')) ?></td>
                                <td><?= e(format_order_money($order)) ?></td>
                                <td><span class="desk-badge desk-badge-<?= e($presentation['tone']) ?>"><?= e($presentation['label']) ?></span></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</section>
<?php require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
