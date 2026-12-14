<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app-path.php';
require_once rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';

$admin = require_role('admin', 'pharmacist');
$isPharmacist = (string) ($admin['role'] ?? '') === 'pharmacist';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_verify($_POST['_csrf'] ?? null)) {
        flash('danger', 'The form expired. Submit it again.');
        redirect(url('admin/products.php'));
    }

    $productId = catalogue_category_id($_POST['product_id'] ?? 0);
    $action = (string) ($_POST['action'] ?? '');
    $statement = db()->prepare('SELECT product_id, name, image_path, is_active, catalogue_state FROM ' . panda_table('products') . ' WHERE product_id = :product_id');
    $statement->bindValue(':product_id', $productId, PDO::PARAM_INT);
    $statement->execute();
    $product = $statement->fetch();

    if ($product === false) {
        flash('danger', 'That product was not found.');
        redirect(url('admin/products.php'));
    }

    if ($action === 'toggle') {
        $result = toggle_catalog_product((int) $admin['user_id'], $productId);
        flash($result['ok'] ? 'success' : 'danger', $result['ok'] ? (string) $result['message'] : (string) $result['error']);
        redirect(url('admin/products.php'));
    }

    if ($action === 'delete' && !$isPharmacist) {
        $result = delete_catalog_product((int) $admin['user_id'], $productId);
        if ($result['ok'] === true) {
            delete_product_image(isset($result['image_path']) ? (string) $result['image_path'] : null);
        }
        flash($result['ok'] ? 'success' : 'danger', $result['ok'] ? (string) $result['message'] : (string) $result['error']);
        redirect(url('admin/products.php'));
    }

    flash('danger', 'That action is not available.');
    redirect(url('admin/products.php'));
}

$search = trim((string) ($_GET['q'] ?? ''));
if (strlen($search) > 100) {
    $search = substr($search, 0, 100);
}
$stock = (string) ($_GET['stock'] ?? '');
if (!in_array($stock, ['', 'in', 'low', 'out'], true)) {
    $stock = '';
}

$products = db()->query(
    'SELECT p.product_id, p.name, p.price, p.price_currency, p.archived_ssp_price, p.reorder_level, ' . sellable_stock_expression('p') . ' AS stock_qty, p.requires_prescription, p.image_path, p.is_active, p.catalogue_state,
            c.name AS category_name
     FROM ' . panda_table('products') . ' p
     INNER JOIN ' . panda_table('categories') . ' c ON c.category_id = p.category_id
     ORDER BY p.catalogue_state ASC, p.is_active DESC, p.name ASC'
)->fetchAll();

$archivedCount = 0;
$visible = [];
foreach ($products as $product) {
    if ((string) ($product['catalogue_state'] ?? 'current') === 'archived') {
        $archivedCount++;
        continue;
    }
    if ($isPharmacist && $search !== '') {
        $haystack = mb_strtolower((string) $product['name'] . ' ' . (string) $product['category_name']);
        if (!str_contains($haystack, mb_strtolower($search))) {
            continue;
        }
    }
    if ($isPharmacist && $stock !== '') {
        $quantity = (int) $product['stock_qty'];
        $reorder = (int) $product['reorder_level'];
        $matches = match ($stock) {
            'out' => $quantity < 1,
            'low' => (int) $product['is_active'] === 1 && $quantity > 0 && $quantity <= $reorder,
            'in' => $quantity > $reorder,
            default => true,
        };
        if (!$matches) {
            continue;
        }
    }
    $visible[] = $product;
}

$pageTitle = 'Panda Pharmacy | Medicines';
$activeNav = $isPharmacist ? 'pharmacy' : 'admin';
require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'header.php';

function medicine_stock_label(int $quantity, int $reorder, int $active): string
{
    if ($active !== 1) {
        return 'Inactive';
    }
    if ($quantity < 1) {
        return 'Out of stock';
    }
    if ($quantity <= $reorder) {
        return 'Low stock';
    }

    return 'Active';
}
?>
<?php if ($isPharmacist): ?>
<div class="med-page">
    <div class="med-toolbar">
        <form class="med-search" method="get" action="<?= e(url('admin/products.php')) ?>" role="search">
            <label class="visually-hidden" for="medicine-search">Search medicines</label>
            <input id="medicine-search" type="search" name="q" value="<?= e($search) ?>" maxlength="100" placeholder="Search medicines">
            <select name="stock" aria-label="Stock">
                <option value="">All stock</option>
                <option value="in"<?= $stock === 'in' ? ' selected' : '' ?>>In stock</option>
                <option value="low"<?= $stock === 'low' ? ' selected' : '' ?>>Low stock</option>
                <option value="out"<?= $stock === 'out' ? ' selected' : '' ?>>Out of stock</option>
            </select>
            <button type="submit">Search</button>
        </form>
        <a class="btn btn-success" href="<?= e(url('admin/product_form.php')) ?>">Add medicine</a>
    </div>
    <?php if ($archivedCount > 0): ?>
        <p class="med-note"><?= e((string) $archivedCount) ?> historical medicines are kept for past orders and stock records and are not in this list.</p>
    <?php endif; ?>
    <div class="pharm-panel">
        <div class="table-responsive">
            <table class="table table-sm align-middle med-table mb-0">
                <thead>
                    <tr>
                        <th scope="col">Medicine</th>
                        <th scope="col">Category</th>
                        <th scope="col">Selling price</th>
                        <th class="num" scope="col">Available stock</th>
                        <th scope="col">Status</th>
                        <th scope="col">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($visible === []): ?>
                        <tr>
                            <td colspan="6">No medicines yet.</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($visible as $product): ?>
                            <?php
                            $productId = (int) $product['product_id'];
                            $quantity = (int) $product['stock_qty'];
                            $active = (int) $product['is_active'] === 1;
                            $status = medicine_stock_label($quantity, (int) $product['reorder_level'], $active ? 1 : 0);
                            $tone = match ($status) {
                                'Active' => 'ok',
                                'Low stock' => 'wait',
                                'Out of stock' => 'danger',
                                default => 'muted',
                            };
                            ?>
                            <tr>
                                <td>
                                    <span class="med-name">
                                        <span class="product-frame admin-thumb"><?php render_product_image(isset($product['image_path']) ? (string) $product['image_path'] : null, (string) $product['name']); ?></span>
                                        <span>
                                            <a href="<?= e(url('admin/product_form.php?id=' . $productId)) ?>"><?= e((string) $product['name']) ?></a>
                                            <?php if ((int) $product['requires_prescription'] === 1): ?>
                                                <span class="med-rx">Prescription</span>
                                            <?php endif; ?>
                                        </span>
                                    </span>
                                </td>
                                <td><?= e((string) $product['category_name']) ?></td>
                                <td><?= e(format_product_price($product)) ?></td>
                                <td class="num"><?= e((string) $quantity) ?></td>
                                <td><span class="desk-badge desk-badge-<?= e($tone) ?>"><?= e($status) ?></span></td>
                                <td>
                                    <div class="dropdown med-actions">
                                        <button class="btn btn-outline-success btn-sm dropdown-toggle" type="button" data-bs-toggle="dropdown" data-bs-display="static" aria-expanded="false">Actions</button>
                                        <ul class="dropdown-menu dropdown-menu-end">
                                            <li><a class="dropdown-item" href="<?= e(url('admin/product_form.php?id=' . $productId)) ?>">Edit</a></li>
                                            <?php if ($active): ?>
                                                <li><a class="dropdown-item" href="<?= e(url('product.php?id=' . $productId)) ?>">View in shop</a></li>
                                            <?php endif; ?>
                                            <li>
                                                <form method="post" action="<?= e(url('admin/products.php')) ?>">
                                                    <?= csrf_field() ?>
                                                    <input type="hidden" name="product_id" value="<?= e((string) $productId) ?>">
                                                    <input type="hidden" name="action" value="toggle">
                                                    <button class="dropdown-item" type="submit"><?= $active ? 'Deactivate' : 'Activate' ?></button>
                                                </form>
                                            </li>
                                        </ul>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php $movements = recent_stock_movements(6); ?>
    <section class="pharm-block mt-3">
        <h2>Recent stock changes</h2>
        <div class="pharm-panel">
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0">
                    <thead>
                        <tr>
                            <th scope="col">Date</th>
                            <th scope="col">Medicine</th>
                            <th class="num" scope="col">Change</th>
                            <th scope="col">Record</th>
                            <th scope="col">Staff</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if ($movements === []): ?>
                            <tr><td colspan="5">No stock changes yet.</td></tr>
                        <?php else: ?>
                            <?php foreach (array_slice($movements, 0, 5) as $movement): ?>
                                <?php $change = (int) $movement['change_qty']; ?>
                                <tr>
                                    <td><?= e(substr((string) $movement['created_at'], 0, 16)) ?></td>
                                    <td><?= e((string) $movement['name']) ?></td>
                                    <td class="num"><?= e(($change > 0 ? '+' : '') . (string) $change) ?></td>
                                    <td><?= e(stock_movement_label((string) $movement['reason'], $movement['receipt_id'] ?? null)) ?></td>
                                    <td><?= $movement['full_name'] !== null ? e((string) $movement['full_name']) : '—' ?></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </section>
</div>
<?php else: ?>
<div class="container py-4">
    <?php admin_nav('products'); ?>
    <div class="d-flex justify-content-between align-items-center mb-3">
        <h1 class="h3 mb-0">Products</h1>
        <a class="btn btn-success" href="<?= e(url('admin/product_form.php')) ?>">Add product</a>
    </div>
    <?php if ($archivedCount > 0): ?>
        <p class="text-secondary"><?= e((string) $archivedCount) ?> historical medicines are kept for past orders and stock records and are not in this list.</p>
    <?php endif; ?>
    <div class="auth-card">
        <div class="table-responsive">
            <table class="table align-middle mb-0">
                <thead>
                    <tr>
                        <th scope="col">Image</th>
                        <th scope="col">Name</th>
                        <th scope="col">Category</th>
                        <th scope="col">Price</th>
                        <th scope="col">Stock</th>
                        <th scope="col">Status</th>
                        <th scope="col">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($visible as $product): ?>
                        <?php $archived = (string) ($product['catalogue_state'] ?? 'current') === 'archived'; ?>
                        <tr>
                            <td><span class="product-frame admin-thumb"><?php render_product_image(isset($product['image_path']) ? (string) $product['image_path'] : null, (string) $product['name']); ?></span></td>
                            <td>
                                <?= e((string) $product['name']) ?>
                                <?php if ((int) $product['requires_prescription'] === 1): ?>
                                    <span class="badge badge-rx">Prescription</span>
                                <?php endif; ?>
                            </td>
                            <td><?= e((string) $product['category_name']) ?></td>
                            <td><?= e(format_product_price($product)) ?><?php $archivedPrice = format_archived_ssp_price($product); if ($archivedPrice !== '' && !product_priced_in_ghs($product)): ?><span class="d-block small">Previous catalogue <?= e($archivedPrice) ?></span><?php endif; ?></td>
                            <td><?= e((string) $product['stock_qty']) ?></td>
                            <td><?= $archived ? 'Archived' : ((int) $product['is_active'] === 1 ? 'Active' : 'Hidden') ?></td>
                            <td>
                                <?php if (!$archived): ?>
                                    <a class="btn btn-outline-success btn-sm" href="<?= e(url('admin/product_form.php?id=' . (int) $product['product_id'])) ?>">Edit</a>
                                    <form class="d-inline" method="post" action="<?= e(url('admin/products.php')) ?>">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="product_id" value="<?= e((string) $product['product_id']) ?>">
                                        <input type="hidden" name="action" value="toggle">
                                        <button class="btn btn-outline-success btn-sm" type="submit"><?= (int) $product['is_active'] === 1 ? 'Deactivate' : 'Activate' ?></button>
                                    </form>
                                    <form class="d-inline" method="post" action="<?= e(url('admin/products.php')) ?>">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="product_id" value="<?= e((string) $product['product_id']) ?>">
                                        <input type="hidden" name="action" value="delete">
                                        <button class="btn btn-outline-danger btn-sm" type="submit">Delete</button>
                                    </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>
<?php endif; ?>
<?php require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
