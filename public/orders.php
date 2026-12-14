<?php

declare(strict_types=1);

require_once __DIR__ . '/app-path.php';
require_once rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';

$user = require_can_order();
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_verify($_POST['_csrf'] ?? null)) {
        flash('danger', 'The form expired. Submit it again.');
        redirect(url('orders.php'));
    }
    $result = reorder_into_cart((int) ($_POST['order_id'] ?? 0), (int) $user['user_id']);
    flash($result['ok'] ? 'success' : 'danger', $result['ok'] ? (string) $result['message'] : (string) $result['error']);
    redirect($result['ok'] ? url('cart.php') : url('orders.php'));
}

$orders = own_orders((int) $user['user_id']);
$previews = order_item_previews(array_column($orders, 'order_id'));
$pageTitle = 'Panda Pharmacy | Orders';
$activeNav = 'orders';
require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'header.php';
?>
<div class="container py-4">
    <h1 class="h3"><?= $user['role'] === 'clinic' ? 'Clinic order history' : 'Your orders' ?></h1>
    <?php if ($user['role'] === 'clinic'): ?>
        <p><a href="<?= e(url('clinic/index.php')) ?>">Back to the facility</a></p>
    <?php endif; ?>
    <?php if ($orders === []): ?>
        <div class="auth-card">
            <p>You have not placed an order yet.</p>
            <a class="btn btn-success" href="<?= e(url('products.php')) ?>">Browse the shop</a>
        </div>
    <?php else: ?>
        <div class="table-responsive auth-card">
            <table class="table align-middle mb-0">
                <thead>
                    <tr>
                        <th scope="col">Reference</th>
                        <th scope="col">Medicines</th>
                        <th scope="col">Placed</th>
                        <th scope="col">Receive by</th>
                        <?php if ($user['role'] === 'clinic'): ?>
                            <th scope="col">Note</th>
                        <?php endif; ?>
                        <th scope="col">Total</th>
                        <th scope="col">Status</th>
                        <th scope="col">Prescription</th>
                        <th scope="col"><span class="visually-hidden">Open</span></th>
                        <th scope="col"><span class="visually-hidden">Reorder</span></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($orders as $order): ?>
                        <tr>
                            <td><?= e(format_order_number((string) $order['order_ref'])) ?></td>
                            <td>
                                <div class="d-flex flex-wrap gap-1">
                                    <?php foreach ($previews[(int) $order['order_id']] ?? [] as $item): ?>
                                        <span class="product-frame line-thumb"><?php render_product_image(isset($item['image_path']) ? (string) $item['image_path'] : null, (string) ($item['name'] ?? 'Pharmacy product')); ?></span>
                                    <?php endforeach; ?>
                                </div>
                            </td>
                            <td><?= e((string) $order['created_at']) ?></td>
                            <td><?= e(fulfilment_label((string) $order['fulfilment'])) ?></td>
                            <?php if ($user['role'] === 'clinic'): ?>
                                <td><?= e((string) ($order['note'] ?? '')) ?></td>
                            <?php endif; ?>
                            <td><?= e(format_order_money($order)) ?></td>
                            <td><?= e(order_status_label((string) $order['order_status'], $order)) ?></td>
                            <td><?= $order['prescription_status'] === null ? '—' : e(prescription_status_label((string) $order['prescription_status'])) ?></td>
                            <td><a href="<?= e(url('order.php?id=' . (int) $order['order_id'])) ?>">View</a></td>
                            <td>
                                <form method="post" action="<?= e(url('orders.php')) ?>">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="order_id" value="<?= e((string) $order['order_id']) ?>">
                                    <button class="btn btn-sm btn-outline-success" type="submit">Reorder</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>
<?php require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
