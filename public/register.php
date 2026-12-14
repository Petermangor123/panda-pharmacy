<?php

declare(strict_types=1);

require_once __DIR__ . '/app-path.php';
require_once rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';

if (current_user() !== null) {
    redirect(url('account.php'));
}

$errors = [];
$values = [
    'full_name' => '',
    'email' => '',
    'phone' => '',
];
$next = safe_internal_path($_POST['next'] ?? $_GET['next'] ?? null);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_verify($_POST['_csrf'] ?? null)) {
        $errors['form'] = 'The form expired. Submit it again.';
        $values['full_name'] = clean_text($_POST['full_name'] ?? '', 150);
        $values['email'] = strtolower(clean_text($_POST['email'] ?? '', 190));
        $values['phone'] = clean_text($_POST['phone'] ?? '', 30);
    } else {
        [$errors, $clean] = validate_account_input($_POST, false);
        $values['full_name'] = $clean['full_name'];
        $values['email'] = $clean['email'];
        $values['phone'] = $clean['phone'];

        if ($errors === [] && email_taken($clean['email'])) {
            $errors['email'] = 'An account with this email already exists.';
        }

        if ($errors === []) {
            $created = register_customer_account($clean['full_name'], $clean['email'], $clean['phone'], $clean['password']);
            if ($created['ok'] !== true) {
                $errors['email'] = (string) $created['error'];
            } else {
                establish_session((int) $created['user_id']);
                flash('success', 'Your customer account is ready.');
                redirect($next ?? url('account.php'));
            }
        }
    }
}

$pageTitle = 'Panda Pharmacy | Register';
$activeNav = 'register';
$loginHref = url('login.php' . ($next !== null ? '?next=' . rawurlencode($next) : ''));
require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'header.php';
?>
<div class="account-gate">
    <a class="account-brand" href="<?= e(url('index.php')) ?>">
        <img src="<?= e(asset('img/logo.svg')) ?>" width="40" height="40" alt="">
        <span>Panda Pharmacy</span>
    </a>
    <div class="account-card">
        <h1>Create an account</h1>
        <?php if (isset($errors['form'])): ?>
            <div class="alert alert-danger" role="alert"><?= e($errors['form']) ?></div>
        <?php endif; ?>
        <form method="post" action="<?= e(url('register.php')) ?>" novalidate>
            <?= csrf_field() ?>
            <?php if ($next !== null): ?>
                <input type="hidden" name="next" value="<?= e($next) ?>">
            <?php endif; ?>
            <div class="mb-3">
                <label class="form-label" for="full_name">Full name</label>
                <input class="form-control<?= e(invalid_class($errors, 'full_name')) ?>" id="full_name" name="full_name" value="<?= e($values['full_name']) ?>" maxlength="150" autocomplete="name" required>
                <?= field_message($errors, 'full_name') ?>
            </div>
            <div class="mb-3">
                <label class="form-label" for="email">Email address</label>
                <input class="form-control<?= e(invalid_class($errors, 'email')) ?>" id="email" name="email" type="email" value="<?= e($values['email']) ?>" maxlength="190" autocomplete="username" required>
                <?= field_message($errors, 'email') ?>
            </div>
            <div class="mb-3">
                <label class="form-label" for="phone"><?= e(phone_field_label()) ?></label>
                <input class="form-control<?= e(invalid_class($errors, 'phone')) ?>" id="phone" name="phone" type="tel" value="<?= e($values['phone']) ?>" maxlength="30" inputmode="tel" autocomplete="tel" data-international-phone>
                <?= field_message($errors, 'phone') ?>
            </div>
            <div class="mb-3">
                <label class="form-label" for="password">Password</label>
                <div class="password-field">
                    <input class="form-control<?= e(invalid_class($errors, 'password')) ?>" id="password" name="password" type="password" minlength="8" maxlength="72" autocomplete="new-password" required>
                    <button class="password-toggle" type="button" data-password-toggle="password" aria-pressed="false">Show</button>
                </div>
                <?= field_message($errors, 'password') ?>
            </div>
            <div class="mb-3">
                <label class="form-label" for="password_confirm">Confirm password</label>
                <div class="password-field">
                    <input class="form-control<?= e(invalid_class($errors, 'password_confirm')) ?>" id="password_confirm" name="password_confirm" type="password" minlength="8" maxlength="72" autocomplete="new-password" required>
                    <button class="password-toggle" type="button" data-password-toggle="password_confirm" aria-pressed="false">Show</button>
                </div>
                <?= field_message($errors, 'password_confirm') ?>
            </div>
            <button class="btn btn-success w-100" type="submit">Create account</button>
        </form>
        <p class="account-switch">Already registered? <a href="<?= e($loginHref) ?>">Sign in</a></p>
        <p class="account-switch mb-0">Healthcare facility? <a href="<?= e(url('clinic/register.php')) ?>">Register a clinic</a></p>
    </div>
</div>
<script src="<?= e(asset('js/phone.js')) ?>?v=<?= e((string) filemtime(panda_public_asset_path('assets/js/phone.js'))) ?>"></script>
<?php require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
