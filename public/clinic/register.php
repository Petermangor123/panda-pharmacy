<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app-path.php';
require_once rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';

if (current_user() !== null) {
    redirect(url('account.php'));
}

$facilityTypes = ['Clinic', 'Hospital', 'Health centre', 'Dispensary'];
$errors = [];
$values = [
    'facility_name' => '',
    'facility_type' => '',
    'registration_no' => '',
    'contact_person' => '',
    'address' => '',
    'phone' => '',
    'email' => '',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    foreach ($values as $key => $unused) {
        $values[$key] = $key === 'address'
            ? clean_text($_POST[$key] ?? '', 255, false)
            : ($key === 'email'
                ? strtolower(clean_text($_POST[$key] ?? '', 190))
                : clean_text($_POST[$key] ?? '', 180));
    }

    if (!csrf_verify($_POST['_csrf'] ?? null)) {
        $errors['form'] = 'The form expired. Submit it again.';
    } else {
        [$errors, $clean] = validate_account_input($_POST, true);
        $values['facility_name'] = $clean['facility_name'];
        $values['facility_type'] = $clean['facility_type'];
        $values['registration_no'] = $clean['registration_no'];
        $values['contact_person'] = $clean['contact_person'];
        $values['address'] = $clean['address'];
        $values['phone'] = $clean['phone'];
        $values['email'] = $clean['email'];

        if (!isset($errors['email']) && email_taken($clean['email'])) {
            $errors['email'] = 'An account with this email already exists.';
        }
        if (!isset($errors['registration_no']) && registration_number_taken($clean['registration_no'])) {
            $errors['registration_no'] = 'This registration number is already on file.';
        }

        if ($errors === []) {
            $created = register_clinic_account($clean, $clean['password']);
            if ($created['ok'] !== true) {
                $errors['form'] = (string) $created['error'];
            } else {
                $token = (string) ($created['status_token'] ?? '');
                if ($token !== '') {
                    flash('success', 'The registration was received. Save this status page. It is the only link that shows the decision.');
                    redirect(url('clinic/status.php?t=' . rawurlencode($token)));
                }
                flash('success', 'The clinic registration was received. You can sign in after an administrator approves the facility.');
                redirect(url('login.php'));
            }
        }
    }
}

$pageTitle = 'Panda Pharmacy | Register a clinic';
$activeNav = 'register';
require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'header.php';
?>
<div class="container py-4">
    <div class="auth-card mx-auto" style="max-width: 40rem;">
        <h1 class="h3">Register a clinic</h1>
        <p class="text-secondary">The account stays pending until an administrator approves it. Pending facilities cannot sign in or place orders.</p>
        <?php if (isset($errors['form'])): ?>
            <div class="alert alert-danger" role="alert"><?= e($errors['form']) ?></div>
        <?php endif; ?>
        <form method="post" action="<?= e(url('clinic/register.php')) ?>" novalidate>
            <?= csrf_field() ?>
            <div class="mb-3">
                <label class="form-label" for="facility_name">Facility name</label>
                <input class="form-control<?= e(invalid_class($errors, 'facility_name')) ?>" id="facility_name" name="facility_name" value="<?= e($values['facility_name']) ?>" maxlength="180" required>
                <?= field_message($errors, 'facility_name') ?>
            </div>
            <div class="mb-3">
                <label class="form-label" for="facility_type">Facility type</label>
                <select class="form-select<?= e(invalid_class($errors, 'facility_type')) ?>" id="facility_type" name="facility_type" required>
                    <option value="">Choose a type</option>
                    <?php foreach ($facilityTypes as $type): ?>
                        <option value="<?= e($type) ?>"<?= $values['facility_type'] === $type ? ' selected' : '' ?>><?= e($type) ?></option>
                    <?php endforeach; ?>
                </select>
                <?= field_message($errors, 'facility_type') ?>
            </div>
            <div class="mb-3">
                <label class="form-label" for="registration_no">Registration number</label>
                <input class="form-control<?= e(invalid_class($errors, 'registration_no')) ?>" id="registration_no" name="registration_no" value="<?= e($values['registration_no']) ?>" maxlength="80" required>
                <?= field_message($errors, 'registration_no') ?>
            </div>
            <div class="mb-3">
                <label class="form-label" for="contact_person">Contact person</label>
                <input class="form-control<?= e(invalid_class($errors, 'contact_person')) ?>" id="contact_person" name="contact_person" value="<?= e($values['contact_person']) ?>" maxlength="150" autocomplete="name" required>
                <?= field_message($errors, 'contact_person') ?>
            </div>
            <div class="mb-3">
                <label class="form-label" for="address">Address</label>
                <textarea class="form-control<?= e(invalid_class($errors, 'address')) ?>" id="address" name="address" rows="3" maxlength="255" required><?= e($values['address']) ?></textarea>
                <?= field_message($errors, 'address') ?>
            </div>
            <div class="mb-3">
                <label class="form-label" for="phone"><?= e(phone_field_label()) ?></label>
                <input class="form-control<?= e(invalid_class($errors, 'phone')) ?>" id="phone" name="phone" type="tel" value="<?= e($values['phone']) ?>" maxlength="30" inputmode="tel" autocomplete="tel" data-international-phone>
                <?= field_message($errors, 'phone') ?>
            </div>
            <div class="mb-3">
                <label class="form-label" for="email">Email</label>
                <input class="form-control<?= e(invalid_class($errors, 'email')) ?>" id="email" name="email" type="email" value="<?= e($values['email']) ?>" maxlength="190" autocomplete="username" required>
                <?= field_message($errors, 'email') ?>
            </div>
            <div class="mb-3">
                <label class="form-label" for="password">Password</label>
                <input class="form-control<?= e(invalid_class($errors, 'password')) ?>" id="password" name="password" type="password" minlength="8" maxlength="72" autocomplete="new-password" required>
                <?= field_message($errors, 'password') ?>
            </div>
            <div class="mb-3">
                <label class="form-label" for="password_confirm">Confirm password</label>
                <input class="form-control<?= e(invalid_class($errors, 'password_confirm')) ?>" id="password_confirm" name="password_confirm" type="password" minlength="8" maxlength="72" autocomplete="new-password" required>
                <?= field_message($errors, 'password_confirm') ?>
            </div>
            <button class="btn btn-success" type="submit">Submit registration</button>
        </form>
        <p class="mt-3 mb-0">Individual customer? <a href="<?= e(url('register.php')) ?>">Create a customer account</a>.</p>
    </div>
</div>
<script src="<?= e(asset('js/phone.js')) ?>?v=<?= e((string) filemtime(panda_public_asset_path('assets/js/phone.js'))) ?>"></script>
<?php require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
