<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app-path.php';
require_once rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';

$admin = require_role('admin');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_verify($_POST['_csrf'] ?? null)) {
        flash('danger', 'The form expired. Submit it again.');
        redirect(url('admin/notifications.php'));
    }
    $one = (int) ($_POST['notification_id'] ?? 0);
    mark_admin_notifications_read((int) $admin['user_id'], $one > 0 ? $one : null);
    flash('success', $one > 0 ? 'The notification was marked read.' : 'All notifications were marked read.');
    redirect(url('admin/notifications.php'));
}

$notifications = admin_notification_rows((int) $admin['user_id']);
$pageTitle = 'Panda Pharmacy | Notifications';
$activeNav = 'admin';
require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'header.php';
?>
<div class="container py-4">
    <?php admin_nav('notifications'); ?>
    <h1 class="h3">Payment notifications</h1>
    <p>These are created when pharmacy staff record a cash receipt. Opening this page does not create a notification.</p>
    <?php if ($notifications === []): ?>
        <div class="auth-card">
            <p class="mb-0">No cash receipt has been recorded for an administrator yet.</p>
        </div>
    <?php else: ?>
        <form method="post" action="<?= e(url('admin/notifications.php')) ?>" class="mb-3">
            <?= csrf_field() ?>
            <button class="btn btn-outline-success" type="submit">Mark all read</button>
        </form>
        <div class="table-responsive auth-card">
            <table class="table align-middle mb-0">
                <thead>
                    <tr>
                        <th scope="col">When</th>
                        <th scope="col">Order</th>
                        <th scope="col">Account</th>
                        <th scope="col">Amount</th>
                        <th scope="col">Method</th>
                        <th scope="col">Reference</th>
                        <th scope="col">Recorded by</th>
                        <th scope="col">State</th>
                        <th scope="col"><span class="visually-hidden">Actions</span></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($notifications as $notification): ?>
                        <tr>
                            <td><?= e((string) $notification['created_at']) ?></td>
                            <td><a href="<?= e(url('admin/order.php?id=' . (int) $notification['order_id'])) ?>"><?= e(format_order_number((string) $notification['order_ref'])) ?></a></td>
                            <td><?= e((string) $notification['customer_name']) ?></td>
                            <td><?= e(format_money((string) $notification['amount'], row_currency($notification))) ?></td>
                            <td><?= e(payment_method_label((string) $notification['payment_method'])) ?></td>
                            <td><?= e((string) $notification['provider_reference']) ?></td>
                            <td><?= e((string) $notification['staff_name']) ?></td>
                            <td><?= $notification['read_at'] === null ? 'Unread' : 'Read' ?></td>
                            <td>
                                <?php if ($notification['read_at'] === null): ?>
                                    <form method="post" action="<?= e(url('admin/notifications.php')) ?>">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="notification_id" value="<?= e((string) $notification['notification_id']) ?>">
                                        <button class="btn btn-sm btn-success" type="submit">Mark read</button>
                                    </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>
<?php require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
