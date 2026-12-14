<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app-path.php';
require_once rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';

$admin = require_role('admin');

$editId = (int) ($_GET['id'] ?? 0);
$editing = null;
if ($editId > 0 && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    $editing = find_supplier($editId);
    if ($editing === null) {
        flash('danger', 'That supplier was not found.');
        redirect(url('admin/suppliers.php'));
    }
}

$errors = [];
$values = [
    'supplier_name' => (string) ($editing['supplier_name'] ?? ''),
    'contact_person' => (string) ($editing['contact_person'] ?? ''),
    'phone' => (string) ($editing['phone'] ?? ''),
    'email' => (string) ($editing['email'] ?? ''),
    'address' => (string) ($editing['address'] ?? ''),
    'notes' => (string) ($editing['notes'] ?? ''),
    'is_active' => $editing === null ? true : (int) $editing['is_active'] === 1,
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_verify($_POST['_csrf'] ?? null)) {
        flash('danger', 'The form expired. Submit it again.');
        redirect(url('admin/suppliers.php'));
    }

    $action = (string) ($_POST['action'] ?? 'save');
    $supplierId = (int) ($_POST['supplier_id'] ?? 0);
    if ($action === 'toggle') {
        $result = set_supplier_active((int) $admin['user_id'], $supplierId, (string) ($_POST['active'] ?? '') === '1');
        flash($result['ok'] ? 'success' : 'danger', $result['ok'] ? (string) $result['message'] : (string) $result['error']);
        redirect(url('admin/suppliers.php'));
    }
    if ($action === 'delete') {
        $result = delete_supplier((int) $admin['user_id'], $supplierId);
        flash($result['ok'] ? 'success' : 'danger', $result['ok'] ? (string) $result['message'] : (string) $result['error']);
        redirect(url('admin/suppliers.php'));
    }

    $result = save_supplier((int) $admin['user_id'], $supplierId, $_POST);
    if ($result['ok'] === true) {
        flash('success', (string) $result['message']);
        redirect(url('admin/suppliers.php'));
    }
    $errors = is_array($result['errors'] ?? null) ? $result['errors'] : [];
    if (isset($result['error'])) {
        $errors['form'] = (string) $result['error'];
    }
    $values = is_array($result['values'] ?? null) ? $result['values'] : supplier_form_values($_POST);
    $editId = $supplierId;
    if ($editId > 0) {
        $editing = find_supplier($editId);
    }
}

$search = clean_text($_GET['q'] ?? '', 100);
$status = (string) ($_GET['status'] ?? '');
if (!in_array($status, ['', 'active', 'inactive'], true)) {
    $status = '';
}
$suppliers = supplier_rows($search, $status);

$pageTitle = 'Panda Pharmacy | Suppliers';
$activeNav = 'admin';
$adminTitle = 'Suppliers';
require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'header.php';
?>
<p class="ad-lead">Suppliers deliver stock to Panda Pharmacy. Deactivate a supplier to stop it being chosen for a new delivery. Earlier receipts keep that supplier.</p>
<?php if (isset($errors['form'])): ?>
    <div class="alert alert-danger" role="alert"><?= e((string) $errors['form']) ?></div>
<?php endif; ?>

<section class="ad-exp-block">
    <div class="row g-3">
        <div class="col-lg-4">
            <div class="ad-exp-panel">
                <h2><?= $editing === null ? 'New supplier' : 'Edit supplier' ?></h2>
                <form method="post" action="<?= e(url('admin/suppliers.php')) ?>" novalidate>
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="save">
                    <input type="hidden" name="supplier_id" value="<?= e((string) ($editing['supplier_id'] ?? 0)) ?>">
                    <div class="mb-3">
                        <label class="form-label" for="supplier-name">Supplier name</label>
                        <input class="form-control<?= e(invalid_class($errors, 'supplier_name')) ?>" id="supplier-name" name="supplier_name" value="<?= e((string) $values['supplier_name']) ?>" maxlength="180" required>
                        <?= field_message($errors, 'supplier_name') ?>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="supplier-contact">Contact person</label>
                        <input class="form-control<?= e(invalid_class($errors, 'contact_person')) ?>" id="supplier-contact" name="contact_person" value="<?= e((string) $values['contact_person']) ?>" maxlength="150">
                        <?= field_message($errors, 'contact_person') ?>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="supplier-phone">Phone</label>
                        <input class="form-control<?= e(invalid_class($errors, 'phone')) ?>" id="supplier-phone" name="phone" value="<?= e((string) $values['phone']) ?>" maxlength="30">
                        <?= field_message($errors, 'phone') ?>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="supplier-email">Email</label>
                        <input class="form-control<?= e(invalid_class($errors, 'email')) ?>" id="supplier-email" name="email" type="email" value="<?= e((string) $values['email']) ?>" maxlength="190">
                        <?= field_message($errors, 'email') ?>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="supplier-address">Address</label>
                        <input class="form-control<?= e(invalid_class($errors, 'address')) ?>" id="supplier-address" name="address" value="<?= e((string) $values['address']) ?>" maxlength="255">
                        <?= field_message($errors, 'address') ?>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="supplier-notes">Notes</label>
                        <textarea class="form-control" id="supplier-notes" name="notes" rows="3" maxlength="500"><?= e((string) $values['notes']) ?></textarea>
                    </div>
                    <div class="form-check mb-3">
                        <input class="form-check-input" id="supplier-active" name="is_active" type="checkbox" value="1"<?= !empty($values['is_active']) ? ' checked' : '' ?>>
                        <label class="form-check-label" for="supplier-active">Active for new deliveries</label>
                    </div>
                    <button class="btn btn-success" type="submit">Save supplier</button>
                    <?php if ($editing !== null): ?>
                        <a class="btn btn-outline-success" href="<?= e(url('admin/suppliers.php')) ?>">Cancel</a>
                    <?php endif; ?>
                </form>
            </div>
        </div>
        <div class="col-lg-8">
            <h2>Suppliers</h2>
            <form class="ad-exp-filters" method="get" action="<?= e(url('admin/suppliers.php')) ?>">
                <div class="row g-2 align-items-end">
                    <div class="col-md-6">
                        <label class="form-label" for="supplier-search">Search</label>
                        <input class="form-control" id="supplier-search" type="search" name="q" value="<?= e($search) ?>" maxlength="100">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label" for="supplier-status">Status</label>
                        <select class="form-select" id="supplier-status" name="status">
                            <option value="">All</option>
                            <option value="active"<?= $status === 'active' ? ' selected' : '' ?>>Active</option>
                            <option value="inactive"<?= $status === 'inactive' ? ' selected' : '' ?>>Inactive</option>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <button class="btn btn-success w-100" type="submit">Search</button>
                    </div>
                </div>
            </form>
            <div class="ad-exp-panel">
                <div class="table-responsive">
                    <table class="table table-sm align-middle ad-exp-table mb-0">
                        <thead>
                            <tr>
                                <th scope="col">Name</th>
                                <th scope="col">Contact</th>
                                <th class="num" scope="col">Receipts</th>
                                <th scope="col">Status</th>
                                <th scope="col">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if ($suppliers === []): ?>
                                <tr><td colspan="5">No suppliers match this filter.</td></tr>
                            <?php else: ?>
                                <?php foreach ($suppliers as $supplier): ?>
                                    <?php $active = (int) $supplier['is_active'] === 1; ?>
                                    <tr>
                                        <td><?= e((string) $supplier['supplier_name']) ?></td>
                                        <td>
                                            <?= trim((string) $supplier['contact_person']) !== '' ? e((string) $supplier['contact_person']) : '—' ?>
                                            <?php if (trim((string) $supplier['phone']) !== ''): ?>
                                                <span class="d-block small"><?= e((string) $supplier['phone']) ?></span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="num"><?= e((string) $supplier['receipt_count']) ?></td>
                                        <td><span class="ad-exp-badge <?= $active ? 'ad-exp-badge-green' : 'ad-exp-badge-muted' ?>"><?= $active ? 'Active' : 'Inactive' ?></span></td>
                                        <td>
                                            <a class="btn btn-outline-success btn-sm" href="<?= e(url('admin/suppliers.php?id=' . (int) $supplier['supplier_id'])) ?>">Edit</a>
                                            <form class="d-inline" method="post" action="<?= e(url('admin/suppliers.php')) ?>">
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="action" value="toggle">
                                                <input type="hidden" name="supplier_id" value="<?= e((string) $supplier['supplier_id']) ?>">
                                                <input type="hidden" name="active" value="<?= $active ? '0' : '1' ?>">
                                                <button class="btn btn-outline-success btn-sm" type="submit"><?= $active ? 'Deactivate' : 'Activate' ?></button>
                                            </form>
                                            <form class="d-inline" method="post" action="<?= e(url('admin/suppliers.php')) ?>">
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="action" value="delete">
                                                <input type="hidden" name="supplier_id" value="<?= e((string) $supplier['supplier_id']) ?>">
                                                <button class="btn btn-outline-danger btn-sm" type="submit">Delete</button>
                                            </form>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</section>
<?php require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
