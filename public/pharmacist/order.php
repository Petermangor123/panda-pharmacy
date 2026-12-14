<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app-path.php';
require_once rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';

$pharmacist = require_role('pharmacist');
$orderId = (int) ($_GET['id'] ?? $_POST['order_id'] ?? 0);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && (string) ($_POST['action'] ?? '') === 'confirm_cash') {
    if (!csrf_verify($_POST['_csrf'] ?? null)) {
        flash('danger', 'The form expired. Submit it again.');
        redirect(url('pharmacist/order.php?id=' . $orderId));
    }
    $result = confirm_cash_receipt($orderId, (int) $pharmacist['user_id'], [
        'amount' => (string) ($_POST['amount'] ?? ''),
        'reference' => (string) ($_POST['reference'] ?? ''),
        'note' => (string) ($_POST['note'] ?? ''),
    ]);
    flash($result['ok'] ? 'success' : 'danger', $result['ok'] ? (string) $result['message'] : (string) $result['error']);
    redirect(url('pharmacist/order.php?id=' . $orderId));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_verify($_POST['_csrf'] ?? null)) {
        flash('danger', 'The form expired. Submit it again.');
        redirect(url('pharmacist/order.php?id=' . $orderId));
    }

    $requested = (string) ($_POST['order_status'] ?? '');
    $currentOrder = $orderId > 0 ? find_admin_order($orderId) : null;
    $allowed = $currentOrder === null ? [] : pharmacist_status_choices(
        (string) $currentOrder['order_status'],
        (string) $currentOrder['fulfilment'],
        (string) $currentOrder['payment_status'],
        paid_payment_matches_order(db(), $currentOrder, false)
    );
    if ($currentOrder === null) {
        $result = ['ok' => false, 'error' => 'That order was not found.'];
    } elseif ((string) $currentOrder['order_status'] === 'completed') {
        $result = apply_order_status(
            $orderId,
            $requested,
            (int) $pharmacist['user_id'],
            (string) ($_POST['note'] ?? '')
        );
    } elseif (!in_array($requested, $allowed, true)) {
        $result = ['ok' => false, 'error' => 'That status change is not available from the pharmacy desk. Payment and stock were not changed.'];
    } else {
        $result = apply_order_status(
            $orderId,
            $requested,
            (int) $pharmacist['user_id'],
            (string) ($_POST['note'] ?? '')
        );
    }
    flash($result['ok'] ? 'success' : 'danger', $result['ok'] ? 'The order status was updated.' : (string) $result['error']);
    redirect(url('pharmacist/order.php?id=' . $orderId));
}

$order = $orderId > 0 ? find_admin_order($orderId) : null;
if ($order === null) {
    http_response_code(404);
    $pageTitle = 'Panda Pharmacy | Order not found';
    $activeNav = 'pharmacy';
    $usePharmacistDesk = true;
    $deskSection = 'orders';
    $deskTitle = 'Order not found';
    $deskCrumbs = [['Pharmacy', url('pharmacist/dashboard.php')], ['Orders', url('pharmacist/orders.php')], ['Not found', null]];
    require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'header.php';
    echo '<section class="desk-panel"><h2>Order not found</h2>';
    echo '<a class="btn btn-success" href="' . e(url('pharmacist/orders.php')) . '">All orders</a></section>';
    require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'footer.php';
    exit;
}

$lines = order_line_rows((int) $order['order_id']);
$history = order_history_rows((int) $order['order_id']);
$paymentAuthorizesFulfilment = paid_payment_matches_order(db(), $order, false);
$transitions = pharmacist_status_choices(
    (string) $order['order_status'],
    (string) $order['fulfilment'],
    (string) $order['payment_status'],
    $paymentAuthorizesFulfilment
);
$stockState = order_stock_state((int) $order['order_id']);
$prescriptionSummary = order_prescription_summary((int) $order['order_id']);
$statusPresentation = pharmacist_status_presentation($order);
$pageTitle = 'Panda Pharmacy | ' . format_order_number((string) $order['order_ref']);
$activeNav = 'pharmacy';
$usePharmacistDesk = true;
$deskSection = 'orders';
$deskTitle = format_order_number((string) $order['order_ref']);
$deskCrumbs = [
    ['Pharmacy', url('pharmacist/dashboard.php')],
    ['Orders', url('pharmacist/orders.php')],
    [format_order_number((string) $order['order_ref']), null],
];
require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'header.php';
?>
<div class="row g-3">
        <div class="col-lg-7">
            <section class="desk-panel">
                <h2>Customer</h2>
                <p class="mb-1"><strong>Account:</strong> <?= e(order_account_label($order)) ?></p>
                <p class="mb-1"><strong>Phone:</strong> <?= e((string) $order['contact_phone']) ?></p>
                <p class="mb-1"><strong>Status:</strong> <span class="desk-badge desk-badge-<?= e($statusPresentation['tone']) ?>"><?= e($statusPresentation['label']) ?></span></p>
                <?php if ((string) ($order['note'] ?? '') !== ''): ?>
                    <p class="mb-0"><strong>Note:</strong> <?= e((string) $order['note']) ?></p>
                <?php endif; ?>
            </section>
            <section class="desk-panel">
                <h2>Fulfilment</h2>
                <p class="mb-1"><strong>Method:</strong> <?= e(fulfilment_label((string) $order['fulfilment'])) ?></p>
                <?php if ($order['fulfilment'] === 'delivery'): ?>
                    <p class="mb-0"><strong>Address:</strong> <?= e((string) $order['delivery_address']) ?></p>
                <?php else: ?>
                    <p class="mb-0">The customer collects this order from the pharmacy.</p>
                <?php endif; ?>
            </section>
            <section class="desk-panel">
                <h2>Payment</h2>
                <p class="mb-1"><strong>Status:</strong> <span class="desk-badge desk-badge-<?= e(pharmacist_payment_tone((string) $order['payment_status'])) ?>"><?= e(payment_status_label((string) $order['payment_status'])) ?></span></p>
                <p class="mb-1"><strong>Method:</strong> <?= e(payment_method_label((string) $order['payment_method'])) ?></p>
                <p class="mb-1"><strong>Total:</strong> <?= e(format_order_money($order)) ?></p>
                <?php $staffPayments = order_payments((int) $order['order_id']); ?>
                <?php $paidReceipt = null; ?>
                <?php foreach ($staffPayments as $payment) {
                    if ((string) $payment['status'] === 'paid') {
                        $paidReceipt = $payment;
                    }
                } ?>
                <?php if ($paidReceipt !== null): ?>
                    <p class="mb-1"><strong>Amount paid:</strong> <?= e(format_money((string) $paidReceipt['amount'], row_currency($paidReceipt))) ?></p>
                    <p class="mb-1"><strong>Record:</strong> <?= e(payment_provider_label((string) $paidReceipt['provider'])) ?></p>
                    <p class="mb-1"><strong>Reference:</strong> <?= e((string) $paidReceipt['provider_reference']) ?></p>
                    <p class="mb-1"><strong>Confirmed by:</strong> <?= e(payment_confirmation_caption($paidReceipt)) ?></p>
                    <p class="mb-0"><strong>Recorded:</strong> <?= e((string) ($paidReceipt['confirmed_by'] !== null ? $paidReceipt['updated_at'] : $paidReceipt['created_at'])) ?></p>
                <?php elseif (cash_receipt_allowed($order)): ?>
                    <p class="mb-1"><strong>Amount due:</strong> <?= e(format_order_money($order)) ?></p>
                    <p>Record this only after the cash has actually been received. The amount must match the amount due. This does not change the order status and does not change stock.</p>
                    <?php render_cash_receipt_form(url('pharmacist/order.php?id=' . (int) $order['order_id']), (int) $order['order_id'], row_currency($order)); ?>
                <?php elseif (in_array((string) $order['payment_method'], ['mobile_money', 'card'], true)): ?>
                    <p class="mb-0">This digital payment stays pending until a payment gateway verifies it. Pharmacy staff cannot mark it paid.</p>
                <?php elseif ($staffPayments === []): ?>
                    <p class="mb-0">No payment record yet.</p>
                <?php else: ?>
                    <ul class="list-unstyled mb-0">
                        <?php foreach ($staffPayments as $payment): ?>
                            <li class="mb-1">
                                <?= e(payment_provider_label((string) $payment['provider'])) ?>
                                · <?= e(payment_status_label((string) $payment['status'])) ?>
                                · <?= e(format_money((string) $payment['amount'], row_currency($payment))) ?>
                                <span class="d-block small">Reference <?= e((string) $payment['provider_reference']) ?></span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </section>
            <section class="desk-panel">
                <h2>Order items</h2>
            <div class="table-responsive">
                <table class="table mb-0">
                    <thead>
                        <tr>
                            <th scope="col">Medicine</th>
                            <th scope="col">Qty</th>
                            <th scope="col">Line total</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($lines as $line): ?>
                            <tr>
                                <td>
                                    <div class="d-flex align-items-center gap-2">
                                        <span class="product-frame line-thumb"><?php render_product_image(isset($line['image_path']) ? (string) $line['image_path'] : null, (string) $line['name']); ?></span>
                                        <span><?= e((string) $line['name']) ?></span>
                                    </div>
                                </td>
                                <td><?= e((string) $line['quantity']) ?></td>
                                <td><?= e(format_money((string) $line['line_total'], row_currency($order))) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            </section>
            <section class="desk-panel">
                <h2>Prescription</h2>
                <?php if ($prescriptionSummary === null): ?>
                    <p class="mb-0">No prescription has been submitted for this order.</p>
                <?php else: ?>
                    <p class="mb-1"><strong>Review:</strong> <?= e(prescription_status_label((string) $prescriptionSummary['status'])) ?></p>
                    <p class="mb-1"><strong>Submission:</strong> <?= e(prescription_submission_label($prescriptionSummary)) ?></p>
                    <?php if ((string) ($prescriptionSummary['submission_kind'] ?? '') === 'written'): ?>
                        <ul class="mb-2">
                            <li>Doctor: <?= e((string) $prescriptionSummary['doctor_name']) ?></li>
                            <li>Hospital or clinic: <?= e((string) $prescriptionSummary['facility_name']) ?></li>
                            <li>Date: <?= e((string) $prescriptionSummary['prescribed_on']) ?></li>
                            <li>Medicine: <?= e((string) $prescriptionSummary['medicine_text']) ?></li>
                            <li>Strength and dosage: <?= e((string) $prescriptionSummary['strength_dosage']) ?></li>
                            <li>Frequency and duration: <?= e((string) $prescriptionSummary['frequency_duration']) ?></li>
                            <?php if (trim((string) ($prescriptionSummary['instructions'] ?? '')) !== ''): ?>
                                <li>Instructions: <?= e((string) $prescriptionSummary['instructions']) ?></li>
                            <?php endif; ?>
                        </ul>
                        <p class="small">Written details were entered by the customer and still need pharmacist verification.</p>
                    <?php endif; ?>
                    <p class="mb-1"><strong>Submitted:</strong> <?= e((string) $prescriptionSummary['uploaded_at']) ?></p>
                    <?php if ((string) ($prescriptionSummary['review_note'] ?? '') !== ''): ?>
                        <p class="mb-1"><strong>Note:</strong> <?= e((string) $prescriptionSummary['review_note']) ?></p>
                    <?php endif; ?>
                    <a href="<?= e(url('pharmacist/review.php?id=' . (int) $prescriptionSummary['prescription_id'])) ?>">Open the prescription review</a>
                <?php endif; ?>
            </section>
        </div>
        <div class="col-lg-5">
            <section class="desk-panel">
                <h2>Fulfilment update</h2>
                <?php if (!$paymentAuthorizesFulfilment && !in_array((string) $order['order_status'], ['cancelled', 'rejected', 'completed'], true)): ?>
                    <p>Fulfilment stays closed until a cash receipt or a verified Paystack payment matches this order in <?= e(row_currency($order)) ?>.</p>
                <?php endif; ?>
                <p class="mb-2">Stock record: <?= $stockState['deducted'] ? 'reserved at checkout' : 'not reserved' ?><?= $stockState['restored'] ? ', then restored once' : '' ?>.</p>
                <?php if ((string) $order['order_status'] === 'completed'): ?>
                    <p class="mb-0">This order is completed and cannot be changed.</p>
                <?php elseif ($transitions === []): ?>
                    <p class="mb-0">No further status change is available.</p>
                <?php else: ?>
                    <form method="post" action="<?= e(url('pharmacist/order.php?id=' . (int) $order['order_id'])) ?>">
                        <?= csrf_field() ?>
                        <input type="hidden" name="order_id" value="<?= e((string) $order['order_id']) ?>">
                        <div class="mb-3">
                            <label class="form-label" for="order-status">New status</label>
                            <select class="form-select" id="order-status" name="order_status" required>
                                <?php foreach ($transitions as $status): ?>
                                    <option value="<?= e($status) ?>"><?= e(order_status_label($status)) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="mb-3">
                            <label class="form-label" for="status-note">Note</label>
                            <input class="form-control" id="status-note" name="note" maxlength="255">
                        </div>
                        <button class="btn btn-success" type="submit">Update status</button>
                    </form>
                <?php endif; ?>
            </section>
            <section class="desk-panel">
                <h2>History</h2>
                <ul class="list-unstyled mb-0">
                    <?php foreach ($history as $entry): ?>
                        <li class="mb-2">
                            <strong><?= e(order_status_label((string) $entry['new_status'])) ?></strong>
                            <span class="d-block small"><?= e((string) $entry['changed_at']) ?><?= $entry['full_name'] ? ' · ' . e((string) $entry['full_name']) : '' ?></span>
                            <?php if ((string) ($entry['note'] ?? '') !== ''): ?>
                                <span class="d-block small"><?= e((string) $entry['note']) ?></span>
                            <?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </section>
        </div>
    </div>
<?php require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
