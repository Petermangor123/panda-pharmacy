<?php

declare(strict_types=1);

require_once __DIR__ . '/app-path.php';
require_once rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';

$user = require_login();
$errors = [];
$addressErrors = [];
$addressValues = ['label' => '', 'recipient_name' => (string) $user['full_name'], 'phone' => (string) ($user['phone'] ?? ''), 'address_line' => ''];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string) ($_POST['action'] ?? 'password');
    if (!csrf_verify($_POST['_csrf'] ?? null)) {
        $errors['form'] = 'The form expired. Submit it again.';
    } elseif ($action === 'save_address') {
        $result = save_address((int) $user['user_id'], $_POST);
        if ($result['ok'] === true) {
            flash('success', 'The delivery address has been saved.');
            redirect(url('account.php'));
        }
        $addressErrors = $result['errors'];
        $addressValues = $result['values'];
    } elseif ($action === 'delete_address') {
        $result = delete_address((int) $user['user_id'], (int) ($_POST['address_id'] ?? 0));
        flash($result['ok'] ? 'success' : 'danger', $result['ok'] ? 'The delivery address has been removed.' : (string) $result['error']);
        redirect(url('account.php'));
    } elseif ($action === 'default_address') {
        $result = set_default_address((int) $user['user_id'], (int) ($_POST['address_id'] ?? 0));
        flash($result['ok'] ? 'success' : 'danger', $result['ok'] ? 'The default delivery address has been updated.' : (string) $result['error']);
        redirect(url('account.php'));
    } else {
        $result = change_own_password(
            (int) $user['user_id'],
            is_string($_POST['current_password'] ?? null) ? (string) $_POST['current_password'] : '',
            is_string($_POST['password'] ?? null) ? (string) $_POST['password'] : '',
            is_string($_POST['password_confirm'] ?? null) ? (string) $_POST['password_confirm'] : ''
        );
        if ($result['ok'] === true) {
            flash('success', 'Your password has been changed.');
            redirect(url('account.php'));
        }
        $errors = $result['errors'];
    }
}

$savedAddresses = addresses_for_user((int) $user['user_id']);

$pageTitle = 'Panda Pharmacy | My account';
$activeNav = 'account';
require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'header.php';
?>
<div class="container py-4">
    <div class="auth-card">
        <h1 class="h3">My account</h1>
        <p><a href="<?= e(url('messages.php')) ?>">Your messages</a></p>
        <p class="mb-1"><strong>Name:</strong> <?= e($user['full_name']) ?></p>
        <p class="mb-1"><strong>Email:</strong> <?= e($user['email']) ?></p>
        <p class="mb-1"><strong>Phone number:</strong> <?= e((string) ($user['phone'] ?? '')) ?></p>
        <p class="mb-1"><strong>Role:</strong> <?= e(role_label((string) $user['role'])) ?></p>
        <p class="mb-3"><strong>Status:</strong> <?= e(account_status_label((string) $user['status'])) ?></p>

        <?php if ($user['role'] === 'admin'): ?>
            <p class="mb-0"><a class="btn btn-success" href="<?= e(url('admin/index.php')) ?>">Administration dashboard</a></p>
        <?php elseif ($user['role'] === 'pharmacist'): ?>
            <p class="mb-0">
                <a class="btn btn-success" href="<?= e(url('pharmacist/dashboard.php')) ?>">Pharmacy dashboard</a>
                <a class="btn btn-outline-success" href="<?= e(url('pharmacist/index.php')) ?>">Review prescriptions</a>
            </p>
        <?php elseif ($user['role'] === 'clinic'): ?>
            <h2 class="h5">Facility</h2>
            <p class="mb-1"><strong>Name:</strong> <?= e((string) $user['facility_name']) ?></p>
            <p class="mb-1"><strong>Type:</strong> <?= e((string) $user['facility_type']) ?></p>
            <p class="mb-1"><strong>Registration number:</strong> <?= e((string) $user['registration_no']) ?></p>
            <p class="mb-1"><strong>Contact person:</strong> <?= e((string) $user['contact_person']) ?></p>
            <p class="mb-3"><strong>Address:</strong> <?= e((string) $user['clinic_address']) ?></p>
            <p class="mb-3"><a class="btn btn-success" href="<?= e(url('clinic/index.php')) ?>">Facility dashboard</a></p>
            <h2 class="h5">Ordering</h2>
            <?php if (can_order($user)): ?>
                <p>This account is allowed to place orders.</p>
                <a class="btn btn-success" href="<?= e(url('cart.php')) ?>">Open basket</a>
                <a class="btn btn-outline-success" href="<?= e(url('orders.php')) ?>">Your orders</a>
            <?php else: ?>
                <p class="mb-0">This facility is not approved, so bulk ordering stays closed.</p>
            <?php endif; ?>
        <?php else: ?>
            <h2 class="h5">Ordering</h2>
            <?php if (can_order($user)): ?>
                <p>This account is allowed to place orders.</p>
                <a class="btn btn-success" href="<?= e(url('cart.php')) ?>">Open basket</a>
                <a class="btn btn-outline-success" href="<?= e(url('orders.php')) ?>">Your orders</a>
            <?php else: ?>
                <p class="mb-0">This account cannot place orders.</p>
            <?php endif; ?>
        <?php endif; ?>
    </div>

    <div class="auth-card mt-4" style="max-width: 32rem;">
        <h2 class="h4">Change password</h2>
        <?php if (isset($errors['form'])): ?>
            <div class="alert alert-danger" role="alert"><?= e($errors['form']) ?></div>
        <?php endif; ?>
        <form method="post" action="<?= e(url('account.php')) ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="password">
            <div class="mb-3">
                <label class="form-label" for="current-password">Current password</label>
                <input class="form-control<?= e(invalid_class($errors, 'current_password')) ?>" id="current-password" name="current_password" type="password" maxlength="72" autocomplete="current-password" required>
                <?= field_message($errors, 'current_password') ?>
            </div>
            <div class="mb-3">
                <label class="form-label" for="new-password">New password</label>
                <input class="form-control<?= e(invalid_class($errors, 'password')) ?>" id="new-password" name="password" type="password" maxlength="72" autocomplete="new-password" required>
                <?= field_message($errors, 'password') ?>
            </div>
            <div class="mb-3">
                <label class="form-label" for="confirm-password">Confirm new password</label>
                <input class="form-control<?= e(invalid_class($errors, 'password_confirm')) ?>" id="confirm-password" name="password_confirm" type="password" maxlength="72" autocomplete="new-password" required>
                <?= field_message($errors, 'password_confirm') ?>
            </div>
            <button class="btn btn-success" type="submit">Save password</button>
        </form>
    </div>

    <div class="auth-card mt-4">
        <h2 class="h4">Delivery addresses</h2>
        <p class="text-secondary">Use a saved address when you choose delivery at checkout.</p>
        <?php if ($savedAddresses === []): ?>
            <p>No delivery address is saved yet.</p>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table align-middle">
                    <thead>
                        <tr>
                            <th scope="col">Label</th>
                            <th scope="col">Address</th>
                            <th scope="col">Phone</th>
                            <th scope="col"><span class="visually-hidden">Actions</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($savedAddresses as $address): ?>
                            <tr>
                                <td><?= e((string) $address['label']) ?><?= (int) $address['is_default'] === 1 ? ' (default)' : '' ?></td>
                                <td><?= e((string) $address['recipient_name']) ?><br><?= e((string) $address['address_line']) ?></td>
                                <td><?= e((string) $address['phone']) ?></td>
                                <td class="text-nowrap">
                                    <?php if ((int) $address['is_default'] !== 1): ?>
                                        <form class="d-inline" method="post" action="<?= e(url('account.php')) ?>">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="action" value="default_address">
                                            <input type="hidden" name="address_id" value="<?= e((string) $address['address_id']) ?>">
                                            <button class="btn btn-outline-success btn-sm" type="submit">Make default</button>
                                        </form>
                                    <?php endif; ?>
                                    <form class="d-inline" method="post" action="<?= e(url('account.php')) ?>">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="delete_address">
                                        <input type="hidden" name="address_id" value="<?= e((string) $address['address_id']) ?>">
                                        <button class="btn btn-outline-danger btn-sm" type="submit">Remove</button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
        <h3 class="h5">Add an address</h3>
        <form method="post" action="<?= e(url('account.php')) ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="save_address">
            <div class="row g-3">
                <div class="col-md-4">
                    <label class="form-label" for="address-label">Label</label>
                    <input class="form-control<?= e(invalid_class($addressErrors, 'label')) ?>" id="address-label" name="label" value="<?= e($addressValues['label']) ?>" maxlength="80" required>
                    <?= field_message($addressErrors, 'label') ?>
                </div>
                <div class="col-md-4">
                    <label class="form-label" for="address-recipient">Recipient</label>
                    <input class="form-control<?= e(invalid_class($addressErrors, 'recipient_name')) ?>" id="address-recipient" name="recipient_name" value="<?= e($addressValues['recipient_name']) ?>" maxlength="150" required>
                    <?= field_message($addressErrors, 'recipient_name') ?>
                </div>
                <div class="col-md-4">
                    <label class="form-label" for="address-phone"><?= e(phone_field_label()) ?></label>
                    <input class="form-control<?= e(invalid_class($addressErrors, 'phone')) ?>" id="address-phone" name="phone" type="tel" value="<?= e($addressValues['phone']) ?>" maxlength="30" inputmode="tel" autocomplete="tel" data-international-phone>
                    <?= field_message($addressErrors, 'phone') ?>
                </div>
                <div class="col-12">
                    <label class="form-label" for="address-line">Delivery address</label>
                    <textarea class="form-control<?= e(invalid_class($addressErrors, 'address_line')) ?>" id="address-line" name="address_line" rows="2" maxlength="255" required><?= e($addressValues['address_line']) ?></textarea>
                    <?= field_message($addressErrors, 'address_line') ?>
                </div>
            </div>
            <div class="form-check my-3">
                <input class="form-check-input" type="checkbox" id="address-default" name="is_default" value="1">
                <label class="form-check-label" for="address-default">Use as the default delivery address</label>
            </div>
            <button class="btn btn-success" type="submit">Save address</button>
        </form>
    </div>
</div>
<script src="<?= e(asset('js/phone.js')) ?>?v=<?= e((string) filemtime(panda_public_asset_path('assets/js/phone.js'))) ?>"></script>
<?php require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
