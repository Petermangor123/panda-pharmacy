<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app-path.php';
require_once rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';

$admin = require_role('admin', 'pharmacist');
$productId = catalogue_category_id($_GET['id'] ?? $_POST['product_id'] ?? 0);
$existing = null;

if ($productId > 0 && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    $statement = db()->prepare('SELECT * FROM ' . panda_table('products') . ' WHERE product_id = :product_id');
    $statement->bindValue(':product_id', $productId, PDO::PARAM_INT);
    $statement->execute();
    $existing = $statement->fetch();
    if ($existing === false) {
        flash('danger', 'That product was not found.');
        redirect(url('admin/products.php'));
    }
    if ((string) ($existing['catalogue_state'] ?? 'current') === 'archived') {
        flash('danger', 'This medicine is archived with its order history.');
        redirect(url('admin/products.php'));
    }
}

$categoryRows = db()->query('SELECT category_id, name, is_active FROM ' . panda_table('categories') . ' ORDER BY name ASC')->fetchAll();
$errors = [];
$values = [
    'name' => $existing['name'] ?? '',
    'description' => $existing['description'] ?? '',
    'category_id' => (string) ($existing['category_id'] ?? ''),
    'price' => ($existing !== null && product_priced_in_ghs($existing)) ? number_format((float) $existing['price'], 2, '.', '') : '',
    'stock_qty' => $existing === null ? '0' : (string) sellable_stock_for_product((int) $existing['product_id']),
    'batch_code' => '',
    'received_on' => '',
    'expiry_date' => '',
    'reorder_level' => (string) ($existing['reorder_level'] ?? '10'),
    'requires_prescription' => (int) ($existing['requires_prescription'] ?? 0) === 1,
    'is_active' => $existing === null ? true : (int) $existing['is_active'] === 1,
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_verify($_POST['_csrf'] ?? null)) {
        $errors['form'] = 'The form expired. Submit it again.';
    }

    $values['name'] = clean_text($_POST['name'] ?? '', 180);
    $values['description'] = clean_text($_POST['description'] ?? '', 5000, false);
    $values['category_id'] = (string) catalogue_category_id($_POST['category_id'] ?? 0);
    $values['price'] = trim((string) ($_POST['price'] ?? ''));
    $values['batch_code'] = strtoupper(trim((string) ($_POST['batch_code'] ?? '')));
    $values['received_on'] = trim((string) ($_POST['received_on'] ?? ''));
    $values['expiry_date'] = trim((string) ($_POST['expiry_date'] ?? ''));
    $values['reorder_level'] = trim((string) ($_POST['reorder_level'] ?? ''));
    $values['requires_prescription'] = isset($_POST['requires_prescription']);
    $values['is_active'] = isset($_POST['is_active']);

    if ($productId > 0) {
        $statement = db()->prepare('SELECT * FROM ' . panda_table('products') . ' WHERE product_id = :product_id');
        $statement->bindValue(':product_id', $productId, PDO::PARAM_INT);
        $statement->execute();
        $existing = $statement->fetch();
        if ($existing === false) {
            flash('danger', 'That product was not found.');
            redirect(url('admin/products.php'));
        }
    }
    if (isset($_POST['stock_qty'])) {
        $values['stock_qty'] = trim((string) $_POST['stock_qty']);
    } elseif ($existing === null) {
        $values['stock_qty'] = '0';
    } else {
        $values['stock_qty'] = (string) sellable_stock_for_product((int) $existing['product_id']);
    }

    if (mb_strlen($values['name']) < 2) {
        $errors['name'] = 'Enter the product name.';
    }
    if (mb_strlen(trim($values['description'])) < 10) {
        $errors['description'] = 'Enter a description of at least 10 characters.';
    }

    $categoryOk = false;
    foreach ($categoryRows as $category) {
        if ((string) $category['category_id'] === $values['category_id']) {
            $categoryOk = true;
            break;
        }
    }
    if (!$categoryOk) {
        $errors['category_id'] = 'Choose a category.';
    }

    $price = parse_ssp_price($values['price']);
    if ($price === null) {
        $errors['price'] = 'Enter a selling price in GH₵ greater than zero, such as 12.50. The previous SSP figure is not reused.';
    }
    $stock = parse_quantity($values['stock_qty']);
    if ($stock === null) {
        $errors['stock_qty'] = 'Enter a stock quantity of 0 or more.';
    }
    $batchTouched = $values['batch_code'] !== '' || $values['expiry_date'] !== '';
    if (($existing === null && $stock !== null && $stock > 0) || $batchTouched) {
        if (normalize_batch_code($values['batch_code']) === null) {
            $errors['batch_code'] = 'Enter a batch code using letters, numbers, and hyphens.';
        }
        if (normalize_expiry_date($values['expiry_date']) === null) {
            $errors['expiry_date'] = 'Enter an expiry date that is today or later.';
        }
    }
    if ($values['received_on'] !== '' && normalize_received_date($values['received_on']) === null) {
        $errors['received_on'] = 'Enter a received date that is not in the future.';
    }
    $reorder = parse_quantity($values['reorder_level']);
    if ($reorder === null) {
        $errors['reorder_level'] = 'Enter a reorder level of 0 or more.';
    }

    $upload = ['ok' => false, 'filename' => '', 'error' => ''];
    if (isset($_FILES['image']) && is_array($_FILES['image']) && (int) ($_FILES['image']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        $upload = store_product_image($_FILES['image']);
        if ($upload['error'] !== '') {
            $errors['image'] = $upload['error'];
        }
    }

    if ($errors === [] && $price !== null && $stock !== null && $reorder !== null) {
        $saved = save_catalog_product((int) $admin['user_id'], $existing === null ? null : $productId, [
            'category_id' => (int) $values['category_id'],
            'name' => $values['name'],
            'description' => $values['description'],
            'price' => $price,
            'reorder_level' => $reorder,
            'requires_prescription' => $values['requires_prescription'] ? 1 : 0,
            'is_active' => $values['is_active'] ? 1 : 0,
            'image_path' => $upload['filename'] !== '' ? $upload['filename'] : null,
            'stock_qty' => $stock,
            'batch_code' => $values['batch_code'],
            'received_on' => $values['received_on'] === '' ? '' : (normalize_received_date($values['received_on']) ?? ''),
            'expiry_date' => $values['expiry_date'],
        ]);
        if ($saved['ok'] === true) {
            if (!empty($saved['replaced_image'])) {
                delete_product_image((string) $saved['replaced_image']);
            }
            flash('success', $existing === null ? 'The product was added.' : 'The product was updated.');
            redirect(url('admin/products.php'));
        }
        if ($upload['filename'] !== '') {
            delete_product_image($upload['filename']);
        }
        $errors['form'] = (string) ($saved['error'] ?? 'The product could not be saved.');
    } elseif ($upload['filename'] !== '') {
        delete_product_image($upload['filename']);
    }
}

$isPharmacist = (string) ($admin['role'] ?? '') === 'pharmacist';
$pageTitle = $existing === null ? 'Panda Pharmacy | Add medicine' : 'Panda Pharmacy | Edit medicine';
$activeNav = $isPharmacist ? 'pharmacy' : 'admin';
require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'header.php';
$archivedPrice = is_array($existing) ? format_archived_ssp_price($existing) : '';
?>
<div class="<?= $isPharmacist ? 'med-form' : 'container py-4' ?>">
    <?php if (!$isPharmacist): ?>
        <?php admin_nav('products'); ?>
    <?php endif; ?>
    <form class="med-form-card" method="post" action="<?= e(url('admin/product_form.php' . ($productId > 0 ? '?id=' . $productId : ''))) ?>" enctype="multipart/form-data" novalidate>
        <?= csrf_field() ?>
        <input type="hidden" name="product_id" value="<?= e((string) $productId) ?>">
        <?php if (isset($errors['form'])): ?>
            <div class="alert alert-danger" role="alert"><?= e($errors['form']) ?></div>
        <?php endif; ?>
        <section class="med-section">
            <h2>Medicine information</h2>
            <div class="mb-3">
                <label class="form-label" for="name">Medicine name</label>
                <input class="form-control<?= e(invalid_class($errors, 'name')) ?>" id="name" name="name" value="<?= e($values['name']) ?>" maxlength="180" required>
                <?= field_message($errors, 'name') ?>
            </div>
            <div class="row">
                <div class="col-md-6 mb-3">
                    <label class="form-label" for="category_id">Category</label>
                    <select class="form-select<?= e(invalid_class($errors, 'category_id')) ?>" id="category_id" name="category_id" required>
                        <option value="">Choose a category</option>
                        <?php foreach ($categoryRows as $category): ?>
                            <option value="<?= e((string) $category['category_id']) ?>"<?= $values['category_id'] === (string) $category['category_id'] ? ' selected' : '' ?>>
                                <?= e((string) $category['name']) ?><?= (int) $category['is_active'] === 1 ? '' : ' (hidden)' ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <?= field_message($errors, 'category_id') ?>
                </div>
                <div class="col-md-6 mb-3">
                    <label class="form-label" for="price">Selling price (GH₵)</label>
                    <input class="form-control<?= e(invalid_class($errors, 'price')) ?>" id="price" name="price" inputmode="decimal" value="<?= e($values['price']) ?>" required>
                    <?php if ($archivedPrice !== '' && !product_priced_in_ghs($existing)): ?>
                        <div class="form-text">Previous catalogue <?= e($archivedPrice) ?>. Enter the GH₵ price.</div>
                    <?php endif; ?>
                    <?= field_message($errors, 'price') ?>
                </div>
            </div>
            <div class="mb-3">
                <label class="form-label" for="description">Description</label>
                <textarea class="form-control<?= e(invalid_class($errors, 'description')) ?>" id="description" name="description" rows="3" maxlength="5000" required><?= e($values['description']) ?></textarea>
                <?= field_message($errors, 'description') ?>
            </div>
            <div class="mb-3">
                <label class="form-label" for="image">Product image</label>
                <input class="form-control<?= e(invalid_class($errors, 'image')) ?>" id="image" name="image" type="file" accept="image/jpeg,image/png,image/gif,image/webp">
                <?= field_message($errors, 'image') ?>
                <?php if ($existing !== null && !empty($existing['image_path']) && product_image_conflicts((string) $existing['image_path'], (string) ($existing['name'] ?? ''))): ?>
                    <div class="form-text">The saved file is a photograph of a different medicine, so the shop shows the pharmacy mark instead. There is no separate image approval. Upload a photo of this medicine to replace it.</div>
                <?php endif; ?>
                <?php if ($existing !== null && !empty($existing['image_path'])): ?>
                    <span class="product-frame product-preview"><?php render_product_image((string) $existing['image_path'], (string) ($existing['name'] ?? 'Pharmacy product')); ?></span>
                <?php endif; ?>
            </div>
            <div class="form-check mb-2">
                <input class="form-check-input" id="requires_prescription" name="requires_prescription" type="checkbox" value="1"<?= $values['requires_prescription'] ? ' checked' : '' ?>>
                <label class="form-check-label" for="requires_prescription">Prescription required</label>
            </div>
            <div class="form-check mb-3">
                <input class="form-check-input" id="is_active" name="is_active" type="checkbox" value="1"<?= $values['is_active'] ? ' checked' : '' ?>>
                <label class="form-check-label" for="is_active">Active</label>
            </div>
        </section>
        <section class="med-section">
            <h2><?= $existing === null ? 'Opening inventory' : 'Stock' ?></h2>
            <div class="row">
                <div class="col-md-4 mb-3">
                    <label class="form-label" for="stock_qty"><?= $existing === null ? 'Initial quantity' : 'Available quantity' ?></label>
                    <input class="form-control<?= e(invalid_class($errors, 'stock_qty')) ?>" id="stock_qty" name="stock_qty" inputmode="numeric" value="<?= e($values['stock_qty']) ?>" required>
                    <?= field_message($errors, 'stock_qty') ?>
                </div>
                <div class="col-md-4 mb-3">
                    <label class="form-label" for="batch_code">Batch number</label>
                    <input class="form-control<?= e(invalid_class($errors, 'batch_code')) ?>" id="batch_code" name="batch_code" value="<?= e($values['batch_code']) ?>" maxlength="40">
                    <?= field_message($errors, 'batch_code') ?>
                </div>
                <div class="col-md-4 mb-3">
                    <label class="form-label" for="reorder_level">Reorder level</label>
                    <input class="form-control<?= e(invalid_class($errors, 'reorder_level')) ?>" id="reorder_level" name="reorder_level" inputmode="numeric" value="<?= e($values['reorder_level']) ?>" required>
                    <?= field_message($errors, 'reorder_level') ?>
                </div>
            </div>
            <div class="row">
                <div class="col-md-6 mb-3">
                    <label class="form-label" for="received_on">Date received</label>
                    <input class="form-control<?= e(invalid_class($errors, 'received_on')) ?>" id="received_on" name="received_on" type="date" value="<?= e($values['received_on']) ?>">
                    <?= field_message($errors, 'received_on') ?>
                </div>
                <div class="col-md-6 mb-3">
                    <label class="form-label" for="expiry_date">Expiry date</label>
                    <input class="form-control<?= e(invalid_class($errors, 'expiry_date')) ?>" id="expiry_date" name="expiry_date" type="date" value="<?= e($values['expiry_date']) ?>">
                    <?= field_message($errors, 'expiry_date') ?>
                </div>
            </div>
        </section>
        <div class="med-actions">
            <button class="btn btn-success" type="submit"><?= $existing === null ? 'Save medicine' : 'Save changes' ?></button>
            <a class="btn btn-outline-success" href="<?= e(url('admin/products.php')) ?>">Cancel</a>
        </div>
    </form>
</div>
<?php require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
