<?php

declare(strict_types=1);

require_once __DIR__ . '/app-path.php';
require_once rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';

$user = require_login();
if (support_is_staff($user)) {
    redirect(url('admin/messages.php'));
}

$threads = own_support_threads((int) $user['user_id']);
$pageTitle = 'Panda Pharmacy | Messages';
$activeNav = 'contact';
require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'header.php';
?>
<div class="container py-4">
    <h1 class="h3">Your messages</h1>
    <p>These are the messages sent from this account. Replies stay on this page. They are not sent by email or SMS.</p>
    <p><a class="btn btn-success" href="<?= e(url('contact.php')) ?>">New message</a></p>
    <div class="table-responsive auth-card">
        <table class="table align-middle mb-0">
            <thead>
                <tr>
                    <th scope="col">Subject</th>
                    <th scope="col">Status</th>
                    <th scope="col">Updated</th>
                    <th scope="col"><span class="visually-hidden">Open</span></th>
                </tr>
            </thead>
            <tbody>
                <?php if ($threads === []): ?>
                    <tr><td colspan="4">You have not sent a message yet.</td></tr>
                <?php endif; ?>
                <?php foreach ($threads as $thread): ?>
                    <tr>
                        <td><?= e((string) $thread['subject']) ?></td>
                        <td><?= e(support_status_label((string) $thread['status'])) ?></td>
                        <td><?= e((string) $thread['updated_at']) ?></td>
                        <td><a href="<?= e(url('message.php?id=' . (int) $thread['thread_id'])) ?>">Open</a></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
