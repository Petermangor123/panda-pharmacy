<?php

declare(strict_types=1);

require_once __DIR__ . '/app-path.php';
require_once rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';

$signedIn = current_user();
if ($signedIn !== null) {
    redirect(url(role_landing_path($signedIn)));
}

$errors = [];
$email = '';
$next = safe_internal_path($_POST['next'] ?? $_GET['next'] ?? null);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = strtolower(clean_text($_POST['email'] ?? '', 190));
    $password = is_string($_POST['password'] ?? null) ? (string) $_POST['password'] : '';

    if (!csrf_verify($_POST['_csrf'] ?? null)) {
        $errors['form'] = 'The form expired. Submit it again.';
    } elseif ($email === '' || $password === '') {
        $errors['form'] = 'Enter your email and password.';
    } else {
        $result = attempt_login($email, $password);
        if ($result['ok'] === true) {
            $user = $result['user'];
            $landing = url(role_landing_path($user));
            if ($next !== null && !login_next_allowed_for_role((string) ($user['role'] ?? ''), $next)) {
                $next = $landing;
            }
            flash('success', 'Welcome back, ' . $user['full_name'] . '.');
            redirect($next ?? $landing);
        }
        $errors['form'] = (string) $result['error'];
    }
}

$pageTitle = 'Panda Pharmacy | Sign in';
$activeNav = 'login';
$registerHref = url('register.php' . ($next !== null ? '?next=' . rawurlencode($next) : ''));
require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'header.php';
?>
<div class="account-gate">
    <a class="account-brand" href="<?= e(url('index.php')) ?>">
        <img src="<?= e(asset('img/logo.svg')) ?>" width="40" height="40" alt="">
        <span>Panda Pharmacy</span>
    </a>
    <div class="account-card">
        <h1>Sign in</h1>
        <?php if (isset($errors['form'])): ?>
            <div class="alert alert-danger" role="alert"><?= e($errors['form']) ?></div>
        <?php endif; ?>
        <form method="post" action="<?= e(url('login.php')) ?>" novalidate>
            <?= csrf_field() ?>
            <?php if ($next !== null): ?>
                <input type="hidden" name="next" value="<?= e($next) ?>">
            <?php endif; ?>
            <div class="mb-3">
                <label class="form-label" for="email">Email address</label>
                <input class="form-control" id="email" name="email" type="email" value="<?= e($email) ?>" maxlength="190" autocomplete="username" required>
            </div>
            <div class="mb-3">
                <label class="form-label" for="password">Password</label>
                <div class="password-field">
                    <input class="form-control" id="password" name="password" type="password" maxlength="72" autocomplete="current-password" required>
                    <button class="password-toggle" type="button" data-password-toggle="password" aria-pressed="false">Show</button>
                </div>
            </div>
            <button class="btn btn-success w-100" type="submit">Sign in</button>
        </form>
        <p class="account-switch">No account yet? <a href="<?= e($registerHref) ?>">Create one</a></p>
        <p class="account-switch mb-0">Healthcare facility? <a href="<?= e(url('clinic/register.php')) ?>">Register a clinic</a></p>
    </div>
</div>
<?php require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
