<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app-path.php';
require_once rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';

$user = require_approved_clinic();
$threads = guest_table_exists(db(), 'support_threads') ? own_support_threads((int) $user['user_id']) : [];

$pageTitle = 'Panda Pharmacy | Messages';
$activeNav = 'clinic';
$useClinicDesk = true;
$deskSection = 'messages';
$deskTitle = 'Messages';
$deskCrumbs = [['Clinic', url('clinic/index.php')], ['Messages', null]];
require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'header.php';
?>
<section class="desk-panel">
    <h2>Messages</h2>
    <p>Messages stay on this account. They are not sent by email or SMS. <a href="<?= e(url('contact.php')) ?>">Write a new message</a>.</p>
    <?php if ($threads === []): ?>
        <p class="mb-0">No messages yet.</p>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table align-middle desk-table">
                <thead>
                    <tr>
                        <th scope="col">Subject</th>
                        <th scope="col">Status</th>
                        <th scope="col">Updated</th>
                        <th scope="col">Open</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($threads as $thread): ?>
                        <tr>
                            <td><?= e((string) $thread['subject']) ?></td>
                            <td><?= e((string) $thread['status']) ?></td>
                            <td><?= e((string) $thread['updated_at']) ?></td>
                            <td><a href="<?= e(url('message.php?id=' . (int) $thread['thread_id'])) ?>">Open</a></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>
<?php require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
