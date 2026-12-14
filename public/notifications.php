<?php

declare(strict_types=1);

require_once __DIR__ . '/app-path.php';
require_once rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';

$user = require_login();
if (!in_array((string) $user['role'], ['customer', 'clinic'], true)) {
    render_forbidden('Order notices are available to customer and clinic accounts.');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_verify($_POST['_csrf'] ?? null)) {
        flash('danger', 'The form expired. Submit it again.');
        redirect(url('notifications.php'));
    }

    $action = (string) ($_POST['action'] ?? '');
    if ($action === 'read_all') {
        mark_all_customer_notifications_read((int) $user['user_id']);
        flash('success', 'All notices are marked as read.');
    } elseif ($action === 'read') {
        $updated = mark_customer_notification_read((int) $user['user_id'], (int) ($_POST['notification_id'] ?? 0));
        flash($updated ? 'success' : 'danger', $updated ? 'The notice is marked as read.' : 'That notice is not on this account.');
    } else {
        flash('danger', 'That notice action is not available.');
    }
    redirect(url('notifications.php'));
}

$notifications = customer_notification_rows((int) $user['user_id']);
$unread = unread_customer_notification_count((int) $user['user_id']);
$pageTitle = 'Panda Pharmacy | Notices';
$activeNav = 'notices';
require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'header.php';
?>
<div class="container py-4">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
        <div>
            <h1 class="h3 mb-1">Notices</h1>
            <p class="mb-0 text-secondary">These messages stay in your account. Panda Pharmacy does not send them by email or SMS.</p>
        </div>
        <?php if ($unread > 0): ?>
            <form method="post" action="<?= e(url('notifications.php')) ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="read_all">
                <button class="btn btn-outline-success" type="submit">Mark all as read</button>
            </form>
        <?php endif; ?>
    </div>

    <?php if ($notifications === []): ?>
        <div class="auth-card">
            <p class="mb-0">You have no notices yet. A notice is saved when you place an order or the pharmacy updates it.</p>
        </div>
    <?php else: ?>
        <div class="d-grid gap-3">
            <?php foreach ($notifications as $notice): ?>
                <?php $isUnread = ($notice['read_at'] ?? null) === null; ?>
                <article class="auth-card">
                    <div class="d-flex flex-wrap justify-content-between gap-2">
                        <h2 class="h5 mb-1"><?= e((string) $notice['title']) ?></h2>
                        <time datetime="<?= e((string) $notice['created_at']) ?>"><?= e(format_notification_time((string) $notice['created_at'])) ?></time>
                    </div>
                    <p class="mb-2"><?= e((string) $notice['body']) ?></p>
                    <div class="d-flex flex-wrap gap-2 align-items-center">
                        <?php if (!empty($notice['order_id'])): ?>
                            <a href="<?= e(url('order.php?id=' . (int) $notice['order_id'])) ?>">Open order <?= e(format_order_number((string) ($notice['order_ref'] ?? ''))) ?></a>
                        <?php endif; ?>
                        <?php if ($isUnread): ?>
                            <span class="badge text-bg-success">Unread</span>
                            <form method="post" action="<?= e(url('notifications.php')) ?>">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="read">
                                <input type="hidden" name="notification_id" value="<?= e((string) $notice['notification_id']) ?>">
                                <button class="btn btn-outline-success btn-sm" type="submit">Mark as read</button>
                            </form>
                        <?php else: ?>
                            <span class="text-secondary small">Read <?= e(format_notification_time((string) $notice['read_at'])) ?></span>
                        <?php endif; ?>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>
<?php require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
