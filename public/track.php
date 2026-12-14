<?php

declare(strict_types=1);

require_once __DIR__ . '/app-path.php';
require_once rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';

if (!guest_checkout_ready()) {
    flash('warning', 'Order tracking is not available yet.');
    redirect(url('index.php'));
}

$grantedId = guest_granted_order_id();

if (isset($_GET['prescription']) && $grantedId > 0) {
    $prescriptionId = (int) $_GET['prescription'];
    $statement = db()->prepare(
        'SELECT p.file_path, p.original_name
         FROM ' . panda_table('prescriptions') . ' p
         INNER JOIN ' . panda_table('orders') . ' o ON o.order_id = p.order_id
         WHERE p.prescription_id = :prescription_id AND p.order_id = :order_id AND o.user_id IS NULL'
    );
    $statement->bindValue(':prescription_id', $prescriptionId, PDO::PARAM_INT);
    $statement->bindValue(':order_id', $grantedId, PDO::PARAM_INT);
    $statement->execute();
    $file = $statement->fetch();
    $path = $file === false ? null : prescription_file_path((string) $file['file_path']);
    if ($path === null) {
        http_response_code(404);
        $pageTitle = 'Panda Pharmacy | Prescription not found';
        require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'header.php';
        echo '<div class="container py-4"><div class="auth-card"><h1 class="h3">Prescription not found</h1><p>That file is not available for this order.</p></div></div>';
        require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'footer.php';
        exit;
    }
    $downloadName = prescription_download_filename((string) $file['original_name'], $path);
    $inline = ($_GET['view'] ?? '') === '1';
    header('Content-Type: ' . prescription_mime($path));
    header('X-Content-Type-Options: nosniff');
    header('Content-Length: ' . (string) filesize($path));
    header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . str_replace(['"', "\r", "\n"], '', $downloadName) . '"');
    header('Referrer-Policy: no-referrer');
    readfile($path);
    exit;
}

$errors = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_verify($_POST['_csrf'] ?? null)) {
        flash('danger', 'The form expired. Submit it again.');
        redirect(url('track.php'));
    }
    $action = (string) ($_POST['action'] ?? 'lookup');
    if ($action === 'check_payment') {
        if ($grantedId < 1 || (int) ($_POST['order_id'] ?? 0) !== $grantedId) {
            flash('danger', 'Open the order with its access code before checking payment.');
            redirect(url('track.php'));
        }
        $result = paystack_check_order_payment($grantedId, ['user_id' => 0, 'role' => 'guest']);
        flash($result['ok'] ? 'success' : 'warning', $result['ok'] ? (string) $result['message'] : (string) $result['error']);
        redirect(url('track.php'));
    }
    if ($action === 'hide_code') {
        guest_hide_code();
        redirect(url('track.php'));
    }
    if ($action === 'lookup') {
        $result = guest_access_redeem((string) ($_POST['order_ref'] ?? ''), (string) ($_POST['access_code'] ?? ''));
        if ($result['ok'] !== true) {
            $errors['form'] = (string) $result['error'];
        } else {
            redirect(url('track.php'));
        }
    } elseif ($grantedId < 1 || (int) ($_POST['order_id'] ?? 0) !== $grantedId) {
        flash('danger', 'Open the order with its access code before changing it.');
        redirect(url('track.php'));
    } elseif ($action === 'pay') {
        $result = simulate_order_payment($grantedId, 0, $_POST, true);
        flash($result['ok'] ? 'success' : 'danger', $result['ok'] ? (string) $result['message'] : (string) $result['error']);
        redirect(url('track.php'));
    } elseif ($action === 'cash') {
        $result = arrange_cash_payment($grantedId, 0, true);
        flash($result['ok'] ? 'success' : 'danger', $result['ok'] ? (string) $result['message'] : (string) $result['error']);
        redirect(url('track.php'));
    } elseif ($action === 'cancel') {
        $result = cancel_customer_order($grantedId, null, true);
        flash($result['ok'] ? 'success' : 'danger', $result['ok'] ? (string) $result['message'] : (string) $result['error']);
        redirect(url('track.php'));
    } elseif ($action === 'prescription') {
        $result = submit_customer_prescription(
            $grantedId,
            0,
            (string) ($_POST['submission'] ?? ''),
            $_POST,
            is_array($_FILES['prescription'] ?? null) ? $_FILES['prescription'] : [],
            true
        );
        flash($result['ok'] ? 'success' : 'danger', $result['ok'] ? (string) $result['message'] : (string) $result['error']);
        redirect(url('track.php'));
    } else {
        flash('danger', 'That tracking action is not available.');
        redirect(url('track.php'));
    }
}

$order = $grantedId > 0 ? guest_order_for_grant($grantedId) : null;
if ($order === null) {
    $grantedId = 0;
}
$lines = $order === null ? [] : order_line_rows((int) $order['order_id']);
$history = $order === null ? [] : order_history_rows((int) $order['order_id']);
$prescriptions = $order === null ? [] : order_prescription_rows((int) $order['order_id']);
$payments = $order === null ? [] : order_payments((int) $order['order_id']);
$needsPrescription = false;
foreach ($lines as $line) {
    if ((int) $line['requires_prescription'] === 1) {
        $needsPrescription = true;
        break;
    }
}
$accessCode = $order === null ? '' : guest_saved_code((int) $order['order_id']);
$codeDismissed = $order !== null && guest_code_dismissed((int) $order['order_id']);

$pageTitle = 'Panda Pharmacy | Track order';
$activeNav = 'track';
require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'header.php';
?>
<div class="container py-4 track-page">
    <?php if ($order === null): ?>
        <h1 class="h3">Track an order</h1>
        <p>Enter the order number and the access code from when you placed the order.</p>
        <form class="auth-card" method="post" action="<?= e(url('track.php')) ?>" autocomplete="off">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="lookup">
            <?php if (isset($errors['form'])): ?>
                <div class="alert alert-danger" role="alert"><?= e($errors['form']) ?></div>
            <?php endif; ?>
            <div class="mb-3">
                <label class="form-label" for="order-ref">Order number</label>
                <input class="form-control" id="order-ref" name="order_ref" inputmode="numeric" maxlength="20" autocomplete="off" required>
            </div>
            <div class="mb-3">
                <label class="form-label" for="access-code">Access code</label>
                <input class="form-control" id="access-code" name="access_code" maxlength="64" placeholder="PANDA-K7M4-2026" autocomplete="off" autocapitalize="characters" spellcheck="false" required>
            </div>
            <button class="btn btn-success" type="submit">View order</button>
        </form>
    <?php else: ?>
        <h1 class="h3"><?= e(format_order_number((string) $order['order_ref'])) ?></h1>
        <?php if ($accessCode !== ''): ?>
            <?php render_guest_access_card($accessCode); ?>
        <?php elseif (!$codeDismissed): ?>
            <div class="access-card">
                <p class="mb-0">Use the access code you saved with order <?= e(format_order_number((string) $order['order_ref'])) ?> to open this order again.</p>
            </div>
        <?php endif; ?>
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
                                        <?= e((string) $line['name']) ?>
                                        <?php if ((int) $line['requires_prescription'] === 1): ?>
                                            <div><span class="badge badge-rx">Prescription required</span></div>
                                        <?php endif; ?>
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
                <div class="auth-card">
                    <p class="mb-1"><strong>Name:</strong> <?= e((string) $order['guest_name']) ?></p>
                    <p class="mb-1"><strong>Order number:</strong> <?= e(format_order_number((string) $order['order_ref'])) ?></p>
                    <p class="mb-1"><strong>Order status:</strong> <?= e(order_status_label((string) $order['order_status'], $order)) ?></p>
                    <p class="mb-1"><strong>Fulfilment:</strong> <?= e(fulfilment_label((string) $order['fulfilment'])) ?></p>
                    <?php if ($order['fulfilment'] === 'delivery'): ?>
                        <p class="mb-1"><strong>Address:</strong> <?= e((string) $order['delivery_address']) ?></p>
                    <?php else: ?>
                        <p class="mb-1"><strong>Collection:</strong> <?= e(pharmacy_contact()['address']) ?></p>
                    <?php endif; ?>
                    <?php if (trim((string) $order['contact_phone']) !== ''): ?>
                        <p class="mb-1"><strong>Phone number:</strong> <?= e((string) $order['contact_phone']) ?></p>
                    <?php endif; ?>
                    <p class="mb-1">Subtotal: <?= e(format_order_money($order, 'subtotal')) ?></p>
                    <p class="mb-1">Delivery fee: <?= e(format_order_money($order, 'delivery_fee')) ?></p>
                    <p class="mb-3"><strong>Total: <?= e(format_order_money($order)) ?></strong></p>
                    <?php render_customer_payment_block($order, $payments, url('track.php')); ?>
                    <?php if (customer_order_cancellable($order)): ?>
                        <p>You can cancel this order while it is still awaiting review or payment.</p>
                        <?php render_customer_cancel_control((int) $order['order_id'], url('track.php')); ?>
                    <?php endif; ?>
                    <?php render_customer_prescription_panel($order, $prescriptions, $needsPrescription, url('track.php'), true); ?>
                    <?php if ($order['order_status'] === 'awaiting_payment' && (string) $order['payment_method'] !== 'paystack'): ?>
                        <?php if (in_array((string) $order['payment_method'], ['mobile_money', 'card'], true)): ?>
                            <?php payment_simulation_notice(); ?>
                            <form method="post" action="<?= e(url('track.php')) ?>">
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
                                    </div>
                                <?php endif; ?>
                                <p>This does not confirm payment.</p>
                                <button class="btn btn-success" type="submit">Record payment attempt</button>
                            </form>
                        <?php else: ?>
                            <p>Pay in cash <?= $order['payment_method'] === 'cash_on_delivery' ? 'when the order is delivered' : 'when you collect the order' ?>. The pharmacy confirms payment when the cash is received.</p>
                            <form method="post" action="<?= e(url('track.php')) ?>">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="cash">
                                <input type="hidden" name="order_id" value="<?= e((string) $order['order_id']) ?>">
                                <button class="btn btn-success" type="submit">Arrange cash payment</button>
                            </form>
                        <?php endif; ?>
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
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    <?php endif; ?>
</div>
<?php if ($accessCode !== ''): ?>
<script src="<?= e(asset('js/access-code.js')) ?>?v=<?= e((string) filemtime(panda_public_asset_path('assets/js/access-code.js'))) ?>"></script>
<?php endif; ?>
<?php require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
