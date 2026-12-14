<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app-path.php';
require_once rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';

$user = require_approved_clinic();
$orderId = (int) ($_GET['id'] ?? 0);
$order = $orderId > 0 ? find_own_order($orderId, (int) $user['user_id']) : null;
if ($order === null || (string) $order['order_type'] !== 'clinic_bulk') {
    http_response_code(404);
    $pageTitle = 'Panda Pharmacy | Order not found';
    $activeNav = 'clinic';
    $useClinicDesk = true;
    $deskSection = 'history';
    $deskTitle = 'Order not found';
    $deskCrumbs = [['Clinic', url('clinic/index.php')], ['Orders', url('clinic/orders.php?scope=history')], ['Not found', null]];
    require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'header.php';
    echo '<section class="desk-panel"><h2>Order not found</h2><p class="mb-0">That order is not on this facility.</p></section>';
    require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'footer.php';
    exit;
}

$lines = order_line_rows((int) $order['order_id']);
$payments = order_payments((int) $order['order_id']);
$prescriptions = order_prescription_rows((int) $order['order_id']);
$presentation = pharmacist_status_presentation($order);

$pageTitle = 'Panda Pharmacy | ' . format_order_number((string) $order['order_ref']);
$activeNav = 'clinic';
$useClinicDesk = true;
$deskSection = 'history';
$deskTitle = format_order_number((string) $order['order_ref']);
$deskCrumbs = [['Clinic', url('clinic/index.php')], ['Orders', url('clinic/orders.php?scope=history')], [$deskTitle, null]];
require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'header.php';
?>
<section class="desk-panel">
    <h2>Order</h2>
    <p class="mb-1"><strong>Date:</strong> <?= e((string) $order['created_at']) ?></p>
    <p class="mb-1"><strong>Status:</strong> <span class="desk-badge desk-badge-<?= e($presentation['tone']) ?>"><?= e($presentation['label']) ?></span></p>
    <p class="mb-1"><strong>Payment:</strong> <span class="desk-badge desk-badge-<?= e(pharmacist_payment_tone((string) $order['payment_status'])) ?>"><?= e(payment_status_label((string) $order['payment_status'])) ?></span> · <?= e(payment_method_label((string) $order['payment_method'])) ?></p>
    <p class="mb-1"><strong>Receive by:</strong> <?= e(fulfilment_label((string) $order['fulfilment'])) ?></p>
    <?php if ((string) ($order['note'] ?? '') !== ''): ?>
        <p class="mb-1"><strong>Note:</strong> <?= e((string) $order['note']) ?></p>
    <?php endif; ?>
    <p class="mb-0"><strong>Total:</strong> <?= e(format_order_money($order)) ?></p>
</section>
<section class="desk-panel">
    <h2>Items</h2>
    <div class="table-responsive">
        <table class="table align-middle desk-table">
            <thead>
                <tr>
                    <th scope="col">Medicine</th>
                    <th scope="col">Qty</th>
                    <th scope="col">Price</th>
                    <th scope="col">Line total</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($lines as $line): ?>
                    <tr>
                        <td><?= e((string) $line['name']) ?><?php if ((int) $line['requires_prescription'] === 1): ?> <span class="desk-badge desk-badge-wait">Prescription required</span><?php endif; ?></td>
                        <td><?= e((string) $line['quantity']) ?></td>
                        <td><?= e(format_money((string) $line['unit_price'], row_currency($order))) ?></td>
                        <td><?= e(format_money((string) $line['line_total'], row_currency($order))) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>
<section class="desk-panel">
    <h2>Prescriptions and payment</h2>
    <?php if ($prescriptions === []): ?>
        <p>No prescription has been submitted for this order.</p>
    <?php else: ?>
        <ul>
            <?php foreach ($prescriptions as $prescription): ?>
                <li><?= e(prescription_status_label((string) $prescription['status'])) ?> · <?= e(prescription_submission_label($prescription)) ?></li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
    <p><strong>Payment:</strong> <?= e(customer_payment_summary($order, $payments)['message']) ?></p>
    <p class="mb-0"><a href="<?= e(url('order.php?id=' . (int) $order['order_id'])) ?>">Open this order to send a prescription or pay</a>.</p>
</section>
<?php require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
