<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app-path.php';
require_once rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';

$user = require_approved_clinic();
$stats = clinic_dashboard_stats((int) $user['user_id']);
$orders = array_slice(clinic_orders((int) $user['user_id']), 0, 8);

$pageTitle = 'Panda Pharmacy | Clinic overview';
$activeNav = 'clinic';
$useClinicDesk = true;
$deskSection = 'overview';
$deskTitle = 'Overview';
$deskCrumbs = [['Clinic', url('clinic/index.php')], ['Overview', null]];
require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'header.php';
?>
<p class="desk-note">Figures are for this facility. GH₵ and historical SSP payments are shown separately.</p>
<div class="desk-grid">
    <a class="desk-stat" href="<?= e(url('clinic/orders.php?scope=history')) ?>"><span>Total clinic orders</span><strong><?= e((string) $stats['total_orders']) ?></strong></a>
    <a class="desk-stat" href="<?= e(url('clinic/orders.php')) ?>"><span>Pending orders</span><strong><?= e((string) $stats['pending_orders']) ?></strong><span>Still being handled, apart from those waiting for payment</span></a>
    <a class="desk-stat" href="<?= e(url('clinic/orders.php')) ?>"><span>Awaiting payment</span><strong><?= e((string) $stats['awaiting_payment']) ?></strong></a>
    <a class="desk-stat" href="<?= e(url('clinic/orders.php?scope=history')) ?>"><span>Completed orders</span><strong><?= e((string) $stats['completed_orders']) ?></strong></a>
    <a class="desk-stat" href="<?= e(url('clinic/payments.php')) ?>"><span>Verified payments (GH₵)</span><strong><?= e(format_money($stats['verified_payments'], 'GHS')) ?></strong><span>Historical SSP <?= e(format_money($stats['verified_payments_ssp'] ?? '0.00', 'SSP')) ?></span></a>
</div>
<div class="row g-4">
    <div class="col-lg-8">
        <section class="desk-panel">
            <h2>Recent orders</h2>
            <?php if ($orders === []): ?>
                <p class="mb-0">No bulk orders yet. <a href="<?= e(url('clinic/catalogue.php')) ?>">Open the medicine catalogue</a>.</p>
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
    </div>
    <div class="col-lg-4">
        <section class="desk-panel">
            <h2>Facility</h2>
            <p class="mb-1"><strong>Name:</strong> <?= e((string) $user['facility_name']) ?></p>
            <p class="mb-1"><strong>Type:</strong> <?= e((string) $user['facility_type']) ?></p>
            <p class="mb-1"><strong>Registration:</strong> <?= e((string) $user['registration_no']) ?></p>
            <p class="mb-1"><strong>Contact:</strong> <?= e((string) $user['contact_person']) ?></p>
            <p class="mb-1"><strong>Phone:</strong> <?= e((string) ($user['phone'] ?? '')) ?></p>
            <p class="mb-1"><strong>Email:</strong> <?= e((string) $user['email']) ?></p>
            <p class="mb-1"><strong>Address:</strong> <?= e((string) $user['clinic_address']) ?></p>
            <p class="mb-0"><strong>Verification:</strong> Approved<?= $user['approved_at'] !== null ? ' ' . e((string) $user['approved_at']) : '' ?></p>
        </section>
    </div>
</div>
<?php require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
