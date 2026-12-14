<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app-path.php';
require_once rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';

require_role('admin', 'pharmacist');
$orders = admin_orders();
$pageTitle = 'Panda Pharmacy | Orders';
$activeNav = 'admin';
require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'header.php';
?>
<div class="container py-4">
    <?php admin_nav('orders'); ?>
    <h1 class="h3">Orders</h1>
    <?php if ($orders === []): ?>
        <div class="auth-card">
            <p class="mb-0">No orders have been placed.</p>
        </div>
    <?php else: ?>
        <div class="table-responsive auth-card">
            <table class="table align-middle mb-0">
                <thead>
                    <tr>
                        <th scope="col">Reference</th>
                        <th scope="col">Customer</th>
                        <th scope="col">Placed</th>
                        <th scope="col">Total</th>
                        <th scope="col">Payment</th>
                        <th scope="col">Status</th>
                        <th scope="col"><span class="visually-hidden">Open</span></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($orders as $order): ?>
                        <tr>
                            <td><?= e(format_order_number((string) $order['order_ref'])) ?></td>
                            <td>
                                <?= e((string) $order['full_name']) ?>
                                <?php if ($order['order_type'] === 'clinic_bulk'): ?>
                                    <div class="small">Bulk order</div>
                                <?php endif; ?>
                            </td>
                            <td><?= e((string) $order['created_at']) ?></td>
                            <td><?= e(format_order_money($order)) ?></td>
                            <td><?= e(payment_status_label((string) $order['payment_status'])) ?></td>
                            <td><?= e(order_status_label((string) $order['order_status'], $order)) ?></td>
                            <td><a href="<?= e(url('admin/order.php?id=' . (int) $order['order_id'])) ?>">Open</a></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>
<?php require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
