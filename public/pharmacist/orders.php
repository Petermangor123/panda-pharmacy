<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app-path.php';
require_once rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';

require_role('pharmacist');

$filters = [
    '' => 'All orders',
    'pending_prescription' => 'Pending prescription review',
    'awaiting_payment' => 'Awaiting payment',
    'confirmed' => 'Confirmed',
    'processing' => 'Processing',
    'ready' => 'Ready for collection',
    'out_for_delivery' => 'Out for delivery',
    'completed' => 'Completed',
    'cancelled' => 'Cancelled',
    'rejected' => 'Rejected',
];
$filter = (string) ($_GET['status'] ?? '');
if (!array_key_exists($filter, $filters)) {
    $filter = '';
}
$payFilters = [
    '' => 'Any payment',
    'awaiting' => 'Confirmed, awaiting payment',
    'eligible' => 'Confirmed, eligible to prepare',
    'unverified' => 'Confirmed, paid but not verified',
];
$pay = (string) ($_GET['pay'] ?? '');
if (!array_key_exists($pay, $payFilters)) {
    $pay = '';
}
$search = trim((string) ($_GET['q'] ?? ''));
if (strlen($search) > 100) {
    $search = substr($search, 0, 100);
}

$allOrders = admin_orders();
$confirmedGroups = confirmed_order_groups($allOrders);
$eligibilityUnavailable = $pay === 'eligible' && $confirmedGroups['verification_ready'] !== true;
$orders = $allOrders;
if ($pay !== '') {
    $filter = 'confirmed';
    $payRows = match ($pay) {
        'awaiting' => $confirmedGroups['awaiting'],
        'eligible' => $confirmedGroups['eligible'],
        default => $confirmedGroups['paid_unverified'],
    };
    $payIds = [];
    foreach ($payRows as $payRow) {
        $payIds[(int) $payRow['order_id']] = true;
    }
    $orders = array_values(array_filter(
        $orders,
        static function (array $order) use ($payIds): bool {
            return isset($payIds[(int) $order['order_id']]);
        }
    ));
} elseif ($filter !== '') {
    $orders = array_values(array_filter(
        $orders,
        static function (array $order) use ($filter): bool {
            return (string) $order['order_status'] === $filter;
        }
    ));
}
if ($search !== '') {
    $needle = mb_strtolower($search);
    $orders = array_values(array_filter(
        $orders,
        static function (array $order) use ($needle): bool {
            $haystack = mb_strtolower(
                format_order_number((string) $order['order_ref']) . ' '
                . (string) $order['order_ref'] . ' '
                . (string) $order['full_name'] . ' '
                . (string) ($order['email'] ?? '') . ' '
                . (string) ($order['contact_phone'] ?? '')
            );

            return str_contains($haystack, $needle);
        }
    ));
}

$pageTitle = 'Panda Pharmacy | Orders';
$activeNav = 'pharmacy';
$usePharmacistDesk = true;
$deskSection = 'orders';
$deskTitle = 'Orders';
$deskCrumbs = [['Pharmacy', url('pharmacist/dashboard.php')], ['Orders', null]];
$deskSearch = [
    'action' => url('pharmacist/orders.php'),
    'value' => $search,
    'label' => 'Search orders',
    'placeholder' => 'Order number or name',
    'hidden' => array_filter([
        'status' => $filter,
        'pay' => $pay,
    ], static function (string $value): bool {
        return $value !== '';
    }),
];
require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'header.php';
?>
<form class="desk-filters" method="get" action="<?= e(url('pharmacist/orders.php')) ?>">
    <?php if ($search !== ''): ?>
        <input type="hidden" name="q" value="<?= e($search) ?>">
    <?php endif; ?>
    <div>
        <label class="form-label" for="order-filter">Status</label>
        <select class="form-select" id="order-filter" name="status">
            <?php foreach ($filters as $value => $label): ?>
                <option value="<?= e($value) ?>"<?= $filter === $value ? ' selected' : '' ?>><?= e($label) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div>
        <label class="form-label" for="pay-filter">Confirmed payment</label>
        <select class="form-select" id="pay-filter" name="pay">
            <?php foreach ($payFilters as $value => $label): ?>
                <option value="<?= e($value) ?>"<?= $pay === $value ? ' selected' : '' ?>><?= e($label) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <button class="btn btn-success" type="submit">Show</button>
</form>
<section class="desk-panel">
    <?php if ($eligibilityUnavailable): ?>
        <p class="mb-0">Eligible orders cannot be listed. Payment verification columns are not in this database, so a paid status is not treated as money received and no confirmed order is marked ready to prepare.</p>
    <?php elseif ($orders === []): ?>
        <p class="mb-0">No orders match this list.</p>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table align-middle desk-table">
                <thead>
                    <tr>
                        <th scope="col">Order</th>
                        <th scope="col">Customer / clinic</th>
                        <th scope="col">Date</th>
                        <th scope="col">Fulfilment</th>
                        <th scope="col">Payment</th>
                        <th scope="col">Status</th>
                        <th scope="col">Total</th>
                        <th scope="col"><span class="visually-hidden">View</span></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($orders as $order): ?>
                        <?php
                        $presentation = pharmacist_status_presentation($order);
                        $paymentTone = pharmacist_payment_tone((string) $order['payment_status']);
                        ?>
                        <tr>
                            <td><?= e(format_order_number((string) $order['order_ref'])) ?></td>
                            <td>
                                <?= e((string) $order['full_name']) ?>
                                <?php if ($order['order_type'] === 'clinic_bulk'): ?>
                                    <div class="small">Clinic bulk order</div>
                                <?php elseif (trim((string) ($order['email'] ?? '')) === ''): ?>
                                    <div class="small">Guest checkout</div>
                                <?php endif; ?>
                            </td>
                            <td><?= e((string) $order['created_at']) ?></td>
                            <td><?= e(fulfilment_label((string) $order['fulfilment'])) ?></td>
                            <td><span class="desk-badge desk-badge-<?= e($paymentTone) ?>"><?= e(payment_status_label((string) $order['payment_status'])) ?></span></td>
                            <td><span class="desk-badge desk-badge-<?= e($presentation['tone']) ?>"><?= e($presentation['label']) ?></span></td>
                            <td><?= e(format_order_money($order)) ?></td>
                            <td><a href="<?= e(url('pharmacist/order.php?id=' . (int) $order['order_id'])) ?>">View</a></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>
<?php require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
