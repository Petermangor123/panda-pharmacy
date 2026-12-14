<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app-path.php';
require_once rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';

$admin = require_role('admin');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_verify($_POST['_csrf'] ?? null)) {
        flash('danger', 'The form expired. Submit it again.');
        redirect(url('admin/users.php'));
    }
    $result = set_account_status((int) ($_POST['user_id'] ?? 0), (string) ($_POST['status'] ?? ''), (int) $admin['user_id']);
    flash($result['ok'] ? 'success' : 'danger', $result['ok'] ? (string) $result['message'] : (string) $result['error']);
    redirect(url('admin/users.php'));
}

$accounts = managed_accounts();
$pageTitle = 'Panda Pharmacy | Accounts';
$activeNav = 'admin';
require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'header.php';
?>
<div class="container py-4">
    <?php admin_nav('accounts'); ?>
    <h1 class="h3">Accounts</h1>
    <p>Suspend or reactivate a customer, clinic, or pharmacist. Clinic approval stays on the Clinics page. Accounts are not deleted.</p>
    <div class="table-responsive auth-card">
        <table class="table align-middle mb-0">
            <thead>
                <tr>
                    <th scope="col">Name</th>
                    <th scope="col">Email</th>
                    <th scope="col">Role</th>
                    <th scope="col">Status</th>
                    <th scope="col">Facility</th>
                    <th scope="col">Action</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($accounts as $account): ?>
                    <tr>
                        <td><?= e((string) $account['full_name']) ?></td>
                        <td><?= e((string) $account['email']) ?></td>
                        <td><?= e(role_label((string) $account['role'])) ?></td>
                        <td><?= e(account_status_label((string) $account['status'])) ?></td>
                        <td>
                            <?php if ($account['facility_name'] === null): ?>
                                —
                            <?php else: ?>
                                <?= e((string) $account['facility_name']) ?>
                                (<?= $account['approved_at'] === null ? 'not approved' : 'approved' ?>)
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if ((int) $account['user_id'] === (int) $admin['user_id'] || $account['role'] === 'admin'): ?>
                                —
                            <?php else: ?>
                                <form method="post" action="<?= e(url('admin/users.php')) ?>">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="user_id" value="<?= e((string) $account['user_id']) ?>">
                                    <?php if ($account['status'] === 'active'): ?>
                                        <button class="btn btn-outline-danger btn-sm" type="submit" name="status" value="suspended">Suspend</button>
                                    <?php elseif ($account['role'] !== 'clinic' || $account['approved_at'] !== null): ?>
                                        <button class="btn btn-outline-success btn-sm" type="submit" name="status" value="active">Reactivate</button>
                                    <?php else: ?>
                                        <a href="<?= e(url('admin/clinics.php')) ?>">Review clinic</a>
                                    <?php endif; ?>
                                </form>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
