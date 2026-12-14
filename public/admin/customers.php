<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app-path.php';
require_once rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';

$staff = require_role('admin', 'pharmacist');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_verify($_POST['_csrf'] ?? null)) {
        flash('danger', 'The form expired. Submit it again.');
        redirect(url('admin/customers.php'));
    }
    $result = set_customer_account_status((int) ($_POST['user_id'] ?? 0), (string) ($_POST['status'] ?? ''), (int) $staff['user_id']);
    flash($result['ok'] ? 'success' : 'danger', $result['ok'] ? (string) $result['message'] : (string) $result['error']);
    redirect(url('admin/customers.php'));
}

$accounts = managed_customer_accounts();
$pageTitle = 'Panda Pharmacy | Customers';
$activeNav = 'admin';
require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'header.php';
?>
<div class="container py-4">
    <?php admin_nav('customers'); ?>
    <h1 class="h3">Customers</h1>
    <p>Suspend or reactivate a customer account. Staff accounts and clinic approval stay with an administrator.</p>
    <div class="table-responsive auth-card">
        <table class="table align-middle mb-0">
            <thead>
                <tr>
                    <th scope="col">Name</th>
                    <th scope="col">Email</th>
                    <th scope="col">Status</th>
                    <th scope="col">Action</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($accounts === []): ?>
                    <tr>
                        <td colspan="4">No customer accounts yet.</td>
                    </tr>
                <?php endif; ?>
                <?php foreach ($accounts as $account): ?>
                    <tr>
                        <td><?= e((string) $account['full_name']) ?></td>
                        <td><?= e((string) $account['email']) ?></td>
                        <td><?= e(account_status_label((string) $account['status'])) ?></td>
                        <td>
                            <?php if ((int) $account['user_id'] === (int) $staff['user_id']): ?>
                                —
                            <?php else: ?>
                                <form method="post" action="<?= e(url('admin/customers.php')) ?>">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="user_id" value="<?= e((string) $account['user_id']) ?>">
                                    <?php if ($account['status'] === 'active'): ?>
                                        <button class="btn btn-outline-danger btn-sm" type="submit" name="status" value="suspended">Suspend</button>
                                    <?php else: ?>
                                        <button class="btn btn-outline-success btn-sm" type="submit" name="status" value="active">Reactivate</button>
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
