<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app-path.php';
require_once rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';

$user = require_approved_clinic();
$history = ($_GET['scope'] ?? '') === 'history';
$orders = clinic_orders((int) $user['user_id'], $history ? 'all' : 'open');

$pageTitle = 'Panda Pharmacy | ' . ($history ? 'Order history' : 'Bulk orders');
$activeNav = 'clinic';
$useClinicDesk = true;
$deskSection = $history ? 'history' : 'bulk';
$deskTitle = $history ? 'Order history' : 'Bulk orders';
$deskCrumbs = [['Clinic', url('clinic/index.php')], [$deskTitle, null]];
require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'header.php';
?>
<section class="desk-panel">
    <h2><?= e($deskTitle) ?></h2>
    <?php if (!$history): ?>
        <p>Open bulk orders for this facility. Completed, cancelled, and rejected orders are listed in order history.</p>
    <?php else: ?>
        <p>Every bulk order placed by this facility.</p>
    <?php endif; ?>
    <?php if ($orders === []): ?>
        <p class="mb-0"><?= $history ? 'No bulk orders yet.' : 'No open bulk orders.' ?> <a href="<?= e(url('clinic/catalogue.php')) ?>">Open the medicine catalogue</a>.</p>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table align-middle desk-table">
                <thead>
                    <tr>
                        <th scope="col">Order</th>
                        <th scope="col">Date</th>
                        <th scope="col">Items</th>
                        <th scope="col">Total</th>
                        <th scope="col">Payment</th>
                        <th scope="col">Status</th>
                        <th scope="col">View</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($orders as $order): ?>
                        <?php $presentation = pharmacist_status_presentation($order); ?>
                        <tr>
                            <td><?= e(format_order_number((string) $order['order_ref'])) ?></td>
                            <td><?= e((string) $order['created_at']) ?></td>
                            <td><?= e((string) $order['item_count']) ?></td>
                            <td><?= e(format_order_money($order)) ?></td>
                            <td><span class="desk-badge desk-badge-<?= e(pharmacist_payment_tone((string) $order['payment_status'])) ?>"><?= e(payment_status_label((string) $order['payment_status'])) ?></span></td>
                            <td><span class="desk-badge desk-badge-<?= e($presentation['tone']) ?>"><?= e($presentation['label']) ?></span></td>
                            <td><a href="<?= e(url('clinic/order.php?id=' . (int) $order['order_id'])) ?>">View order</a></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>
<?php require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
