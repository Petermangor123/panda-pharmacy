<?php

declare(strict_types=1);

require_once __DIR__ . '/app-path.php';
require_once rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';

$user = require_can_order();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedId = (int) ($_POST['order_id'] ?? 0);
    if (!csrf_verify($_POST['_csrf'] ?? null)) {
        flash('danger', 'The form expired. Submit it again.');
        redirect(url('order.php?id=' . $postedId));
    }
    $action = (string) ($_POST['action'] ?? '');
    if ($action === 'pay') {
        $result = simulate_order_payment($postedId, (int) $user['user_id'], $_POST);
    } elseif ($action === 'cash') {
        $result = arrange_cash_payment($postedId, (int) $user['user_id']);
    } elseif ($action === 'cancel') {
        if ((string) ($user['role'] ?? '') !== 'customer') {
            $result = ['ok' => false, 'error' => 'This account cannot cancel an order from this page.'];
        } else {
            $result = cancel_customer_order($postedId, (int) $user['user_id'], false);
        }
    } elseif ($action === 'check_payment') {
        $result = paystack_check_order_payment($postedId, $user);
        flash($result['ok'] ? 'success' : 'warning', $result['ok'] ? (string) $result['message'] : (string) $result['error']);
        redirect(url('order.php?id=' . $postedId));
    } elseif ($action === 'reorder') {
        $result = reorder_into_cart($postedId, (int) $user['user_id']);
        flash($result['ok'] ? 'success' : 'danger', $result['ok'] ? (string) $result['message'] : (string) $result['error']);
        redirect($result['ok'] ? url('cart.php') : url('order.php?id=' . $postedId));
    } else {
        $result = submit_customer_prescription(
            $postedId,
            (int) $user['user_id'],
            (string) ($_POST['submission'] ?? ''),
            $_POST,
            is_array($_FILES['prescription'] ?? null) ? $_FILES['prescription'] : []
        );
    }
    flash($result['ok'] ? 'success' : 'danger', $result['ok'] ? (string) $result['message'] : (string) $result['error']);
    redirect(url('order.php?id=' . $postedId));
}

$orderId = (int) ($_GET['id'] ?? 0);
$order = $orderId > 0 ? find_own_order($orderId, (int) $user['user_id']) : null;

if ($order === null) {
    http_response_code(404);
    $pageTitle = 'Panda Pharmacy | Order not found';
    $activeNav = 'orders';
    require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'header.php';
    echo '<div class="container py-4"><div class="auth-card">';
    echo '<h1 class="h3">Order not found</h1>';
    echo '<p>That order is not on this account.</p>';
    echo '<a class="btn btn-success" href="' . e(url('orders.php')) . '">Your orders</a>';
    echo '</div></div>';
    require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'footer.php';
    exit;
}

$lines = order_line_rows((int) $order['order_id']);
$history = order_history_rows((int) $order['order_id']);
$prescriptions = order_prescription_rows((int) $order['order_id']);
$payments = order_payments((int) $order['order_id']);
$needsPrescription = false;
foreach ($lines as $line) {
    if ((int) $line['requires_prescription'] === 1) {
        $needsPrescription = true;
        break;
    }
}
$pageTitle = 'Panda Pharmacy | ' . format_order_number((string) $order['order_ref']);
$activeNav = 'orders';
require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'header.php';
?>
<div class="container py-4 order-detail">
    <p class="mb-2"><a href="<?= e(url('orders.php')) ?>">Your orders</a></p>
    <h1 class="h3"><?= e(format_order_number((string) $order['order_ref'])) ?></h1>
    <div class="row g-4">
        <div class="col-lg-7">
            <div class="table-responsive auth-card">
                <table class="table mb-0">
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
                                <td>
                                    <div class="d-flex align-items-center gap-2">
                                        <span class="product-frame line-thumb"><?php render_product_image(isset($line['image_path']) ? (string) $line['image_path'] : null, (string) $line['name']); ?></span>
                                        <div>
                                    <?= e((string) $line['name']) ?>
                                    <?php if ((int) $line['requires_prescription'] === 1): ?>
                                        <div><span class="badge badge-rx">Prescription required</span></div>
                                    <?php endif; ?>
                                        </div>
                                    </div>
                                </td>
                                <td><?= e((string) $line['quantity']) ?></td>
                                <td><?= e(format_money((string) $line['unit_price'], row_currency($order))) ?></td>
                                <td><?= e(format_money((string) $line['line_total'], row_currency($order))) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
        <div class="col-lg-5">
            <div class="auth-card order-summary">
                <h2 class="h5">Order summary</h2>
                <dl class="order-facts">
                    <div>
                        <dt>Order number</dt>
                        <dd><?= e(format_order_number((string) $order['order_ref'])) ?></dd>
                    </div>
                    <div>
                        <dt>Order status</dt>
                        <dd><?= e(order_status_label((string) $order['order_status'], $order)) ?></dd>
                    </div>
                    <div>
                        <dt>Fulfilment</dt>
                        <dd><?= e(fulfilment_label((string) $order['fulfilment'])) ?></dd>
                    </div>
                    <?php if ($order['fulfilment'] === 'delivery'): ?>
                        <div>
                            <dt>Address</dt>
                            <dd><?= e((string) $order['delivery_address']) ?></dd>
                        </div>
                    <?php endif; ?>
                    <?php if (trim((string) $order['contact_phone']) !== ''): ?>
                    <div>
                        <dt>Phone number</dt>
                        <dd><?= e((string) $order['contact_phone']) ?></dd>
                    </div>
                    <?php endif; ?>
                    <?php if ((string) ($order['note'] ?? '') !== ''): ?>
                        <div>
                            <dt>Note</dt>
                            <dd><?= e((string) $order['note']) ?></dd>
                        </div>
                    <?php endif; ?>
                    <?php if ($order['order_type'] === 'clinic_bulk'): ?>
                        <div>
                            <dt>Account</dt>
                            <dd>Clinic bulk order</dd>
                        </div>
                    <?php endif; ?>
                    <div>
                        <dt>Subtotal</dt>
                        <dd><?= e(format_order_money($order, 'subtotal')) ?></dd>
                    </div>
                    <div>
                        <dt>Delivery fee</dt>
                        <dd><?= e(format_order_money($order, 'delivery_fee')) ?></dd>
                    </div>
                    <div class="order-facts-total">
                        <dt>Total</dt>
                        <dd><?= e(format_order_money($order)) ?></dd>
                    </div>
                </dl>
                <?php render_customer_payment_block($order, $payments, url('order.php?id=' . (int) $order['order_id'])); ?>
                <?php if ((string) ($user['role'] ?? '') === 'customer' && customer_order_cancellable($order)): ?>
                    <p>You can cancel this order while it is still awaiting review or payment.</p>
                    <?php render_customer_cancel_control((int) $order['order_id'], url('order.php?id=' . (int) $order['order_id'])); ?>
                <?php endif; ?>
                <form method="post" action="<?= e(url('order.php?id=' . (int) $order['order_id'])) ?>" class="mb-3">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="reorder">
                    <input type="hidden" name="order_id" value="<?= e((string) $order['order_id']) ?>">
                    <button class="btn btn-outline-success" type="submit">Reorder available medicines</button>
                </form>
                <p class="small">Adds available medicines to your basket at today’s price.</p>
                <?php render_customer_prescription_panel($order, $prescriptions, $needsPrescription, url('order.php?id=' . (int) $order['order_id']), false); ?>
                <?php if ($order['order_status'] === 'awaiting_payment' && (string) $order['payment_method'] !== 'paystack'): ?>
                    <?php if (in_array((string) $order['payment_method'], ['mobile_money', 'card'], true)): ?>
                        <?php payment_simulation_notice(); ?>
                        <form method="post" action="<?= e(url('order.php?id=' . (int) $order['order_id'])) ?>">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="pay">
                            <input type="hidden" name="order_id" value="<?= e((string) $order['order_id']) ?>">
                            <input type="hidden" name="amount" value="<?= e((string) $order['total']) ?>">
                            <?php if ($order['payment_method'] === 'mobile_money'): ?>
                                <div class="mb-3">
                                    <label class="form-label" for="momo-phone">MTN MoMo phone</label>
                                    <input class="form-control" id="momo-phone" name="phone" value="<?= e((string) $order['contact_phone']) ?>" maxlength="30" required>
                                </div>
                            <?php else: ?>
                                <div class="mb-3">
                                    <label class="form-label" for="card-last4">Card, last four digits</label>
                                    <input class="form-control" id="card-last4" name="card_last4" inputmode="numeric" maxlength="4" pattern="\d{4}" required>
                                    <div class="form-text">The full card number is not stored.</div>
                                </div>
                            <?php endif; ?>
                            <p>This does not confirm payment.</p>
                            <button class="btn btn-success" type="submit">Record payment attempt</button>
                        </form>
                    <?php else: ?>
                        <p>Pay in cash <?= $order['payment_method'] === 'cash_on_delivery' ? 'when the order is delivered' : 'when you collect the order' ?>. The pharmacy confirms payment when the cash is received.</p>
                        <form method="post" action="<?= e(url('order.php?id=' . (int) $order['order_id'])) ?>">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="cash">
                            <input type="hidden" name="order_id" value="<?= e((string) $order['order_id']) ?>">
                            <button class="btn btn-success" type="submit">Arrange cash payment</button>
                        </form>
                    <?php endif; ?>
                <?php elseif (in_array($order['order_status'], ['cancelled', 'rejected'], true)): ?>
                    <p class="mb-0">This order is closed.</p>
                <?php endif; ?>
            </div>
            <?php if ($history !== []): ?>
                <div class="auth-card mt-3">
                    <h2 class="h5">Updates</h2>
                    <ul class="list-unstyled mb-0">
                        <?php foreach ($history as $entry): ?>
                            <li class="mb-2">
                                <strong><?= e(order_status_label((string) $entry['new_status'])) ?></strong>
                                <span class="d-block small"><?= e((string) $entry['changed_at']) ?></span>
                                <?php if ((string) ($entry['note'] ?? '') !== ''): ?>
                                    <span class="d-block small"><?= e((string) $entry['note']) ?></span>
                                <?php endif; ?>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>
<?php require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
