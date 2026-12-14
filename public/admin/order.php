<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app-path.php';
require_once rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';

$admin = require_role('admin', 'pharmacist');
$orderId = (int) ($_GET['id'] ?? $_POST['order_id'] ?? 0);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && (string) ($_POST['action'] ?? '') === 'confirm_cash') {
    if (!csrf_verify($_POST['_csrf'] ?? null)) {
        flash('danger', 'The form expired. Submit it again.');
        redirect(url('admin/order.php?id=' . $orderId));
    }
    $result = confirm_cash_receipt($orderId, (int) $admin['user_id'], [
        'amount' => (string) ($_POST['amount'] ?? ''),
        'reference' => (string) ($_POST['reference'] ?? ''),
        'note' => (string) ($_POST['note'] ?? ''),
    ]);
    flash($result['ok'] ? 'success' : 'danger', $result['ok'] ? (string) $result['message'] : (string) $result['error']);
    redirect(url('admin/order.php?id=' . $orderId));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_verify($_POST['_csrf'] ?? null)) {
        flash('danger', 'The form expired. Submit it again.');
        redirect(url('admin/order.php?id=' . $orderId));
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
            (int) $admin['user_id'],
            (string) ($_POST['note'] ?? '')
        );
    } elseif (!in_array($requested, $allowed, true)) {
        $result = ['ok' => false, 'error' => 'That status change is not available. Payment and stock were not changed.'];
    } else {
        $result = apply_order_status(
            $orderId,
            $requested,
            (int) $admin['user_id'],
            (string) ($_POST['note'] ?? '')
        );
    }
    flash($result['ok'] ? 'success' : 'danger', $result['ok'] ? 'The order status was updated.' : (string) $result['error']);
    redirect(url('admin/order.php?id=' . $orderId));
}

$order = $orderId > 0 ? find_admin_order($orderId) : null;
if ($order === null) {
    http_response_code(404);
    $pageTitle = 'Panda Pharmacy | Order not found';
    $activeNav = 'admin';
    $adminTitle = 'Order not found';
    require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'header.php';
    echo '<div class="container py-4">';
    admin_nav('orders');
    echo '<div class="auth-card"><h1 class="h3">Order not found</h1>';
    echo '<a class="btn btn-success" href="' . e(url('admin/orders.php')) . '">All orders</a></div></div>';
    require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'footer.php';
    exit;
}

$lines = order_line_rows((int) $order['order_id']);
$history = order_history_rows((int) $order['order_id']);
$prescriptions = order_prescription_rows((int) $order['order_id']);
$payments = order_payments((int) $order['order_id']);
$transitions = pharmacist_status_choices(
    (string) $order['order_status'],
    (string) $order['fulfilment'],
    (string) $order['payment_status'],
    paid_payment_matches_order(db(), $order, false)
);
$stockState = order_stock_state((int) $order['order_id']);
$pageTitle = 'Panda Pharmacy | ' . format_order_number((string) $order['order_ref']);
$activeNav = 'admin';
$adminTitle = format_order_number((string) $order['order_ref']);
$adminCrumbs = [
    ['Administration', url('admin/index.php')],
    ['Orders', url('admin/orders.php')],
    [format_order_number((string) $order['order_ref']), null],
];

$customerName = trim((string) ($order['full_name'] ?? ''));
if ($customerName === '') {
    $customerName = 'Guest';
}
if ((string) ($order['order_type'] ?? '') === 'clinic_bulk') {
    $accountKind = 'Clinic';
} elseif ($order['user_id'] === null || trim((string) ($order['email'] ?? '')) === '') {
    $accountKind = 'Guest';
} else {
    $accountKind = 'Customer';
}
$paymentStatus = (string) $order['payment_status'];
$paymentMethod = (string) $order['payment_method'];
$reference = 'Not recorded';
foreach ($payments as $payment) {
    $candidate = trim((string) ($payment['provider_reference'] ?? ''));
    if ($candidate !== '') {
        $reference = $candidate;
    }
    if ((string) ($payment['status'] ?? '') === 'paid' && $candidate !== '') {
        break;
    }
}
$receiptLabel = 'Not received';
if ($paymentStatus === 'paid') {
    $receiptLabel = 'Paid';
    foreach ($payments as $payment) {
        if ((string) ($payment['status'] ?? '') === 'paid' && $payment['confirmed_by'] !== null) {
            $receiptLabel = 'Receipt recorded';
            break;
        }
    }
}
$paystackRelevant = $paymentMethod === 'paystack';
foreach ($payments as $payment) {
    if ((string) ($payment['provider'] ?? '') === 'paystack') {
        $paystackRelevant = true;
    }
}
$stockLabel = $stockState['restored'] ? 'Restored' : ($stockState['deducted'] ? 'Reserved' : 'Not reserved');

require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'header.php';
?>
<?php admin_nav('orders'); ?>
<div class="ad-order-grid">
    <div class="ad-order-stack">
        <section class="ad-exp-panel ad-order-card">
            <h2>Order summary</h2>
            <dl class="ad-order-facts">
                <dt>Customer</dt>
                <dd><?= e($customerName) ?> <span class="ad-exp-badge ad-exp-badge-missing"><?= e($accountKind) ?></span></dd>
                <dt>Phone</dt>
                <dd><?= e((string) $order['contact_phone']) ?></dd>
                <dt>Status</dt>
                <dd><span class="ad-exp-badge ad-exp-badge-<?= e(admin_order_tone((string) $order['order_status'])) ?>"><?= e(order_status_label((string) $order['order_status'], $order)) ?></span></dd>
                <dt>Receive by</dt>
                <dd><?= e(fulfilment_label((string) $order['fulfilment'])) ?></dd>
                <?php if ($order['fulfilment'] === 'delivery' && trim((string) $order['delivery_address']) !== ''): ?>
                    <dt>Address</dt>
                    <dd><?= e((string) $order['delivery_address']) ?></dd>
                <?php endif; ?>
                <dt>Total</dt>
                <dd><?= e(format_order_money($order)) ?></dd>
            </dl>
        </section>
        <section class="ad-exp-panel ad-order-card">
            <h2>Medicines ordered</h2>
            <div class="table-responsive">
                <table class="table ad-exp-table">
                    <thead>
                        <tr>
                            <th scope="col">Medicine</th>
                            <th class="num" scope="col">Quantity</th>
                            <th class="num" scope="col">Unit price</th>
                            <th class="num" scope="col">Subtotal</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($lines as $line): ?>
                            <?php $rxLabel = admin_order_prescription_label((int) $line['requires_prescription'] === 1, $prescriptions); ?>
                            <tr>
                                <td class="ad-exp-name">
                                    <?= e((string) $line['name']) ?>
                                    <?php if ($rxLabel !== ''): ?>
                                        <span class="ad-order-rx">Prescription required · <?= e($rxLabel) ?></span>
                                    <?php endif; ?>
                                </td>
                                <td class="num"><?= e((string) $line['quantity']) ?></td>
                                <td class="num"><?= e(format_money((string) $line['unit_price'], row_currency($order))) ?></td>
                                <td class="num"><?= e(format_money((string) $line['line_total'], row_currency($order))) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>
    </div>
    <div class="ad-order-stack">
        <section class="ad-exp-panel ad-order-card">
            <h2>Payment</h2>
            <dl class="ad-order-facts">
                <dt>Method</dt>
                <dd><?= e(payment_method_label($paymentMethod)) ?></dd>
                <dt>Status</dt>
                <dd><span class="ad-exp-badge ad-exp-badge-<?= e(admin_order_payment_tone($paymentStatus)) ?>"><?= e(payment_status_label($paymentStatus)) ?></span></dd>
                <dt>Reference</dt>
                <dd><?= e($reference) ?></dd>
                <dt><?= $paymentStatus === 'paid' ? 'Amount' : 'Amount due' ?></dt>
                <dd><?= e(format_order_money($order)) ?></dd>
                <dt>Receipt</dt>
                <dd><?= e($receiptLabel) ?></dd>
            </dl>
            <?php if ($paystackRelevant && $paymentStatus !== 'paid'): ?>
                <p class="ad-order-note">Paystack cannot mark this payment paid from this page.</p>
            <?php elseif (in_array($paymentMethod, ['mobile_money', 'card'], true) && $paymentStatus !== 'paid'): ?>
                <p class="ad-order-note">This payment stays pending until a gateway verifies it.</p>
            <?php endif; ?>
            <?php if ($payments !== []): ?>
                <h2>Payment history</h2>
                <ul class="ad-order-history">
                    <?php foreach ($payments as $payment): ?>
                        <li>
                            <strong><?= e(payment_provider_label((string) $payment['provider'])) ?> · <?= e(payment_status_label((string) $payment['status'])) ?> · <?= e(format_money((string) $payment['amount'], row_currency($payment))) ?></strong>
                            <span>Reference <?= e((string) $payment['provider_reference']) ?></span>
                            <span><?= e((string) $payment['created_at']) ?> · <?= e(payment_confirmation_caption($payment)) ?></span>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
            <?php if (cash_receipt_allowed($order)): ?>
                <div class="ad-order-cash">
                    <p>Record the cash after it is received. The amount must match the amount due. Status and stock stay unchanged.</p>
                    <?php render_cash_receipt_form(url('admin/order.php?id=' . (int) $order['order_id']), (int) $order['order_id'], row_currency($order)); ?>
                </div>
            <?php endif; ?>
        </section>
        <section class="ad-exp-panel ad-order-card">
            <h2>Update status</h2>
            <p class="ad-order-note">Stock: <?= e($stockLabel) ?>. Confirmation needs a matching paid amount.</p>
            <?php if ((string) $order['order_status'] === 'completed'): ?>
                <p class="ad-order-note">This completed order cannot be changed.</p>
            <?php elseif ($transitions === []): ?>
                <p class="ad-order-note">No further status change is available.</p>
            <?php else: ?>
                <form class="ad-order-cash" method="post" action="<?= e(url('admin/order.php?id=' . (int) $order['order_id'])) ?>">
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
        <section class="ad-exp-panel ad-order-card">
            <h2>Order history</h2>
            <?php if ($history === []): ?>
                <p class="ad-order-note">No status history yet.</p>
            <?php else: ?>
                <ul class="ad-order-history">
                    <?php foreach ($history as $entry): ?>
                        <li>
                            <strong><?= e(order_status_label((string) $entry['new_status'])) ?></strong>
                            <span><?= e((string) $entry['changed_at']) ?><?= $entry['full_name'] ? ' · ' . e((string) $entry['full_name']) : '' ?></span>
                            <?php if ((string) ($entry['note'] ?? '') !== ''): ?>
                                <span><?= e((string) $entry['note']) ?></span>
                            <?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>
    </div>
</div>
<?php
require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'footer.php';

function admin_order_tone(string $status): string
{
    return match ($status) {
        'confirmed', 'processing', 'ready', 'out_for_delivery', 'completed' => 'green',
        'pending_prescription', 'awaiting_payment' => 'amber',
        'cancelled', 'rejected' => 'red',
        default => 'missing',
    };
}

function admin_order_payment_tone(string $status): string
{
    return match ($status) {
        'paid' => 'green',
        'unpaid', 'pending' => 'amber',
        'failed', 'cancelled' => 'red',
        default => 'missing',
    };
}

function admin_order_prescription_label(bool $required, array $prescriptions): string
{
    if (!$required) {
        return '';
    }

    $approved = false;
    $pending = false;
    $rejected = false;
    foreach ($prescriptions as $prescription) {
        $status = (string) ($prescription['status'] ?? '');
        if ($status === 'approved') {
            $approved = true;
        } elseif ($status === 'pending') {
            $pending = true;
        } elseif ($status === 'rejected') {
            $rejected = true;
        }
    }
    if ($pending) {
        return 'Waiting for review';
    }
    if ($approved) {
        return 'Approved';
    }
    if ($rejected) {
        return 'Rejected';
    }

    return 'Not uploaded';
}
