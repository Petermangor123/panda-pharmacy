<?php

declare(strict_types=1);

require_once __DIR__ . '/app-path.php';
require_once rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_verify($_POST['_csrf'] ?? null)) {
        http_response_code(400);
        $pageTitle = 'Panda Pharmacy | Log out';
        $activeNav = '';
        require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'header.php';
        echo '<div class="container py-4"><div class="auth-card"><h1 class="h3">Log out</h1>';
        echo '<p>The form expired. Use the log out button in the menu.</p></div></div>';
        require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'footer.php';
        exit;
    }

    destroy_session();
    flash('success', 'You have logged out.');
    redirect(url('index.php'));
}

if (current_user() === null) {
    redirect(url('login.php'));
}

$pageTitle = 'Panda Pharmacy | Log out';
$activeNav = '';
require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'header.php';
?>
<div class="container py-4">
    <div class="auth-card mx-auto" style="max-width: 32rem;">
        <h1 class="h3">Log out</h1>
        <p>Log out of Panda Pharmacy on this browser.</p>
        <form method="post" action="<?= e(url('logout.php')) ?>">
            <?= csrf_field() ?>
            <button class="btn btn-success" type="submit">Log out</button>
            <a class="btn btn-outline-success" href="<?= e(url('account.php')) ?>">Stay signed in</a>
        </form>
    </div>
</div>
<?php require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
