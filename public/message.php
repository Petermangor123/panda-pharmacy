<?php

declare(strict_types=1);

require_once __DIR__ . '/app-path.php';
require_once rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';

$user = require_login();
$threadId = (int) ($_GET['id'] ?? 0);
$thread = $threadId > 0 ? find_support_thread($threadId) : null;
if ($thread === null || !support_can_view($thread, $user) || support_is_staff($user)) {
    if (support_is_staff($user) && $thread !== null) {
        redirect(url('admin/message.php?id=' . $threadId));
    }
    http_response_code(404);
    $pageTitle = 'Panda Pharmacy | Message not found';
    $activeNav = 'contact';
    require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'header.php';
    echo '<div class="container py-4"><h1 class="h3">Message not found</h1><p>That message is not available on this account.</p></div>';
    require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'footer.php';
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_verify($_POST['_csrf'] ?? null)) {
        flash('danger', 'The form expired. Submit it again.');
    } else {
        $result = add_support_reply($threadId, $user, (string) ($_POST['body'] ?? ''));
        flash($result['ok'] ? 'success' : 'danger', $result['ok'] ? (string) $result['message'] : (string) $result['error']);
    }
    redirect(url('message.php?id=' . $threadId));
}

$posts = support_posts($threadId);
$pageTitle = 'Panda Pharmacy | Message';
$activeNav = 'contact';
require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'header.php';
?>
<div class="container py-4">
    <p><a href="<?= e(url('messages.php')) ?>">Your messages</a></p>
    <h1 class="h3"><?= e((string) $thread['subject']) ?></h1>
    <p>Status: <?= e(support_status_label((string) $thread['status'])) ?>. Replies are stored here and are not sent by email or SMS.</p>
    <?php foreach ($posts as $post): ?>
        <article class="auth-card mb-3">
            <p class="mb-1"><strong><?= e((string) $post['author_name']) ?></strong> · <?= e(support_role_label((string) $post['author_role'])) ?></p>
            <p class="mb-1"><?= nl2br(e((string) $post['body'])) ?></p>
            <p class="mb-0"><?= e((string) $post['created_at']) ?></p>
        </article>
    <?php endforeach; ?>
    <form class="auth-card" method="post" action="<?= e(url('message.php?id=' . $threadId)) ?>">
        <?= csrf_field() ?>
        <label class="form-label" for="reply-body">Add to this conversation</label>
        <textarea class="form-control mb-3" id="reply-body" name="body" rows="4" maxlength="2000" required></textarea>
        <button class="btn btn-success" type="submit">Save reply</button>
    </form>
</div>
<?php require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
