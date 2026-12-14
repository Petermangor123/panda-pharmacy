<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app-path.php';
require_once rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';

$user = require_role('admin', 'pharmacist');
$threadId = (int) ($_GET['id'] ?? $_POST['thread_id'] ?? 0);
$thread = $threadId > 0 ? find_support_thread($threadId) : null;
if ($thread === null) {
    http_response_code(404);
    $pageTitle = 'Panda Pharmacy | Message not found';
    $activeNav = 'admin';
    require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'header.php';
    echo '<div class="container py-4"><h1 class="h3">Message not found</h1></div>';
    require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'footer.php';
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_verify($_POST['_csrf'] ?? null)) {
        flash('danger', 'The form expired. Submit it again.');
    } elseif (($_POST['action'] ?? '') === 'status') {
        $result = set_support_status($threadId, $user, (string) ($_POST['status'] ?? ''));
        flash($result['ok'] ? 'success' : 'danger', $result['ok'] ? (string) $result['message'] : (string) $result['error']);
    } else {
        $status = (string) ($_POST['status'] ?? '');
        $result = add_support_reply($threadId, $user, (string) ($_POST['body'] ?? ''), $status === '' ? null : $status);
        flash($result['ok'] ? 'success' : 'danger', $result['ok'] ? (string) $result['message'] : (string) $result['error']);
    }
    redirect(url('admin/message.php?id=' . $threadId));
}

$thread = find_support_thread($threadId);
$posts = support_posts($threadId);
$pageTitle = 'Panda Pharmacy | Message';
$activeNav = 'admin';
$usePharmacistDesk = $user['role'] === 'pharmacist';
$deskSection = 'messages';
$deskTitle = 'Message';
$deskCrumbs = [['Pharmacy', url('pharmacist/dashboard.php')], ['Messages', url('admin/messages.php')], ['Message', null]];
require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'header.php';
?>
<div class="container py-4">
    <?php if ($user['role'] === 'admin') {
        admin_nav('messages');
    } ?>
    <p><a href="<?= e(url('admin/messages.php')) ?>">Support inbox</a></p>
    <h1 class="h3"><?= e((string) $thread['subject']) ?></h1>
    <p><?= e((string) $thread['sender_name']) ?> · <?= e((string) $thread['sender_email']) ?> · <?= e(support_status_label((string) $thread['status'])) ?></p>
    <?php foreach ($posts as $post): ?>
        <article class="auth-card mb-3">
            <p class="mb-1"><strong><?= e((string) $post['author_name']) ?></strong> · <?= e(support_role_label((string) $post['author_role'])) ?></p>
            <p class="mb-1"><?= nl2br(e((string) $post['body'])) ?></p>
            <p class="mb-0"><?= e((string) $post['created_at']) ?></p>
        </article>
    <?php endforeach; ?>
    <form class="auth-card mb-3" method="post" action="<?= e(url('admin/message.php?id=' . $threadId)) ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="thread_id" value="<?= e((string) $threadId) ?>">
        <div class="mb-3">
            <label class="form-label" for="reply-body">Reply</label>
            <textarea class="form-control" id="reply-body" name="body" rows="4" maxlength="2000" required></textarea>
        </div>
        <div class="mb-3">
            <label class="form-label" for="reply-status">Status after this reply</label>
            <select class="form-select" id="reply-status" name="status">
                <?php foreach (['pending', 'in_progress', 'resolved'] as $status): ?>
                    <option value="<?= e($status) ?>"<?= $thread['status'] === $status ? ' selected' : '' ?>><?= e(support_status_label($status)) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <button class="btn btn-success" type="submit">Save reply</button>
    </form>
    <form class="auth-card" method="post" action="<?= e(url('admin/message.php?id=' . $threadId)) ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="status">
        <input type="hidden" name="thread_id" value="<?= e((string) $threadId) ?>">
        <label class="form-label" for="only-status">Update status only</label>
        <div class="d-flex gap-2">
            <select class="form-select" id="only-status" name="status">
                <?php foreach (['pending', 'in_progress', 'resolved'] as $status): ?>
                    <option value="<?= e($status) ?>"<?= $thread['status'] === $status ? ' selected' : '' ?>><?= e(support_status_label($status)) ?></option>
                <?php endforeach; ?>
            </select>
            <button class="btn btn-outline-success" type="submit">Update</button>
        </div>
    </form>
</div>
<?php require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
