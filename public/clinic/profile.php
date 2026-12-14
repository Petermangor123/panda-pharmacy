<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app-path.php';
require_once rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';

$user = require_approved_clinic();
$errors = [];
$values = clinic_profile_form_values($user);
$savedAddresses = addresses_for_user((int) $user['user_id']);
$preferred = null;
foreach ($savedAddresses as $address) {
    if ((int) $address['is_default'] === 1) {
        $preferred = $address;
        break;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_verify($_POST['_csrf'] ?? null)) {
        $errors['form'] = 'The form expired. Submit it again.';
        $values = clinic_profile_form_values($user, $_POST);
    } else {
        $result = update_own_clinic_profile($user, $_POST);
        if ($result['ok'] === true) {
            flash('success', 'The facility profile has been saved.');
            redirect(url('clinic/profile.php'));
        }
        $errors = $result['errors'];
        $values = $result['values'];
    }
}

$pageTitle = 'Panda Pharmacy | Clinic profile';
$activeNav = 'clinic';
$useClinicDesk = true;
$deskSection = 'profile';
$deskTitle = 'Clinic profile';
$deskCrumbs = [['Clinic', url('clinic/index.php')], ['Profile', null]];
require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'header.php';
?>
<div class="row g-3">
    <div class="col-lg-8">
        <form method="post" action="<?= e(url('clinic/profile.php')) ?>" novalidate>
            <?= csrf_field() ?>
            <?php if (isset($errors['form'])): ?>
                <div class="alert alert-danger" role="alert"><?= e($errors['form']) ?></div>
            <?php endif; ?>

            <section class="desk-panel">
                <h2>Facility information</h2>
                <div class="row g-3">
                    <div class="col-md-6">
                        <label class="form-label" for="facility_name">Facility name</label>
                        <input class="form-control<?= e(invalid_class($errors, 'facility_name')) ?>" id="facility_name" name="facility_name" value="<?= e($values['facility_name']) ?>" maxlength="180" required>
                        <?= field_message($errors, 'facility_name') ?>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="facility_type">Facility type</label>
                        <select class="form-select<?= e(invalid_class($errors, 'facility_type')) ?>" id="facility_type" name="facility_type" required>
                            <option value="">Choose a type</option>
                            <?php foreach (clinic_facility_types() as $type): ?>
                                <option value="<?= e($type) ?>"<?= $values['facility_type'] === $type ? ' selected' : '' ?>><?= e($type) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <?= field_message($errors, 'facility_type') ?>
                    </div>
                    <div class="col-12">
                        <label class="form-label" for="registration_no">Registration number</label>
                        <input class="form-control<?= e(invalid_class($errors, 'registration_no')) ?>" id="registration_no" name="registration_no" value="<?= e($values['registration_no']) ?>" maxlength="80" required>
                        <?= field_message($errors, 'registration_no') ?>
                    </div>
                </div>
            </section>

            <section class="desk-panel">
                <h2>Contact information</h2>
                <div class="row g-3">
                    <div class="col-md-6">
                        <label class="form-label" for="contact_person">Contact person</label>
                        <input class="form-control<?= e(invalid_class($errors, 'contact_person')) ?>" id="contact_person" name="contact_person" value="<?= e($values['contact_person']) ?>" maxlength="150" autocomplete="name" required>
                        <?= field_message($errors, 'contact_person') ?>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="phone"><?= e(phone_field_label()) ?></label>
                        <input class="form-control<?= e(invalid_class($errors, 'phone')) ?>" id="phone" name="phone" type="tel" value="<?= e($values['phone']) ?>" maxlength="30" inputmode="tel" autocomplete="tel" data-international-phone>
                        <?= field_message($errors, 'phone') ?>
                    </div>
                    <div class="col-12">
                        <label class="form-label" for="email">Email</label>
                        <input class="form-control<?= e(invalid_class($errors, 'email')) ?>" id="email" name="email" type="email" value="<?= e($values['email']) ?>" maxlength="190" autocomplete="email" required>
                        <?= field_message($errors, 'email') ?>
                    </div>
                </div>
            </section>

            <section class="desk-panel">
                <h2>Address</h2>
                <div class="mb-3">
                    <label class="form-label" for="address">Physical address</label>
                    <textarea class="form-control<?= e(invalid_class($errors, 'address')) ?>" id="address" name="address" rows="3" maxlength="255" required><?= e($values['address']) ?></textarea>
                    <?= field_message($errors, 'address') ?>
                </div>
                <?php if ($preferred !== null): ?>
                    <p class="mb-2"><strong>Current preferred delivery address:</strong> <?= e((string) $preferred['address_line']) ?></p>
                <?php else: ?>
                    <p class="mb-2">No preferred delivery address is saved yet.</p>
                <?php endif; ?>
                <?php if ($savedAddresses !== []): ?>
                    <div class="mb-3">
                        <label class="form-label" for="preferred_address_id">Use a saved delivery address</label>
                        <select class="form-select<?= e(invalid_class($errors, 'preferred_address_id')) ?>" id="preferred_address_id" name="preferred_address_id">
                            <option value="">Keep the current preferred address</option>
                            <?php foreach ($savedAddresses as $address): ?>
                                <option value="<?= e((string) $address['address_id']) ?>"<?= $values['preferred_address_id'] === (string) $address['address_id'] ? ' selected' : '' ?>><?= e((string) $address['label']) ?> — <?= e((string) $address['address_line']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                <?php endif; ?>
                <?= field_message($errors, 'preferred_address_id') ?>
                <div class="mb-0">
                    <label class="form-label" for="delivery_address">New preferred delivery address</label>
                    <textarea class="form-control<?= e(invalid_class($errors, 'delivery_address')) ?>" id="delivery_address" name="delivery_address" rows="2" maxlength="255"><?= e($values['delivery_address']) ?></textarea>
                    <div class="form-text">Leave this blank to keep the current delivery address. A new address is saved for this facility only.</div>
                    <?= field_message($errors, 'delivery_address') ?>
                </div>
            </section>

            <button class="btn btn-success" type="submit">Save changes</button>
        </form>
    </div>
    <div class="col-lg-4">
        <section class="desk-panel">
            <h2>Verification</h2>
            <p class="mb-1"><strong>Status:</strong> Approved</p>
            <p class="mb-1"><strong>Registered:</strong> <?= e((string) $user['created_at']) ?></p>
            <p class="mb-0"><strong>Approved:</strong> <?= e((string) $user['approved_at']) ?></p>
        </section>
        <p class="desk-note">Password changes stay on <a href="<?= e(url('account.php')) ?>">My account</a>. Approval and account role cannot be changed here.</p>
    </div>
</div>
<script src="<?= e(asset('js/phone.js')) ?>?v=<?= e((string) filemtime(panda_public_asset_path('assets/js/phone.js'))) ?>"></script>
<?php require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
