<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app-path.php';
require_once rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';

$user = require_role('admin', 'pharmacist');
$status = (string) ($_GET['status'] ?? '');
if (!in_array($status, ['pending', 'in_progress', 'resolved'], true)) {
    $status = '';
}
$threads = support_threads($status === '' ? null : $status);
$pageTitle = 'Panda Pharmacy | Messages';
$activeNav = 'admin';
$usePharmacistDesk = $user['role'] === 'pharmacist';
$deskSection = 'messages';
$deskTitle = 'Messages';
$deskCrumbs = [['Pharmacy', url('pharmacist/dashboard.php')], ['Messages', null]];
require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'header.php';
?>
<div class="container py-4">
    <?php if ($user['role'] === 'admin') {
        admin_nav('messages');
    } ?>
    <h1 class="h3">Support inbox</h1>
    <p>Messages from customers and guests. Nothing on this page is sent by email or SMS.</p>
    <p>
        <a href="<?= e(url('admin/messages.php')) ?>">All</a>
        · <a href="<?= e(url('admin/messages.php?status=pending')) ?>">Pending</a>
        · <a href="<?= e(url('admin/messages.php?status=in_progress')) ?>">In progress</a>
        · <a href="<?= e(url('admin/messages.php?status=resolved')) ?>">Resolved</a>
    </p>
    <div class="table-responsive auth-card">
        <table class="table align-middle mb-0">
            <thead>
                <tr>
                    <th scope="col">Subject</th>
                    <th scope="col">Sender</th>
                    <th scope="col">Received</th>
                    <th scope="col">Status</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($threads === []): ?>
                    <tr><td colspan="4">No messages in this view.</td></tr>
                <?php endif; ?>
                <?php foreach ($threads as $thread): ?>
                    <tr>
                        <td><a href="<?= e(url('admin/message.php?id=' . (int) $thread['thread_id'])) ?>"><?= e((string) $thread['subject']) ?></a></td>
                        <td><?= e((string) $thread['sender_name']) ?><br><?= e((string) $thread['sender_email']) ?></td>
                        <td><?= e((string) $thread['created_at']) ?></td>
                        <td><?= e(support_status_label((string) $thread['status'])) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
