<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app-path.php';
require_once rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';

$staff = require_role('admin', 'pharmacist');

$editId = catalogue_category_id($_GET['id'] ?? 0);
$editing = null;
if ($editId > 0 && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    $statement = db()->prepare('SELECT * FROM ' . panda_table('categories') . ' WHERE category_id = :category_id');
    $statement->bindValue(':category_id', $editId, PDO::PARAM_INT);
    $statement->execute();
    $editing = $statement->fetch() ?: null;
    if ($editing === null) {
        flash('danger', 'That category was not found.');
        redirect(url('admin/categories.php'));
    }
}

$errors = [];
$values = [
    'name' => $editing['name'] ?? '',
    'description' => $editing['description'] ?? '',
    'is_active' => $editing === null ? true : (int) $editing['is_active'] === 1,
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_verify($_POST['_csrf'] ?? null)) {
        flash('danger', 'The form expired. Submit it again.');
        redirect(url('admin/categories.php'));
    }

    $action = (string) ($_POST['action'] ?? 'save');
    $categoryId = catalogue_category_id($_POST['category_id'] ?? 0);

    if ($action === 'toggle' || $action === 'delete') {
        $result = $action === 'toggle'
            ? toggle_catalog_category((int) $staff['user_id'], $categoryId)
            : delete_catalog_category((int) $staff['user_id'], $categoryId);
        flash($result['ok'] ? 'success' : 'danger', $result['ok'] ? (string) $result['message'] : (string) $result['error']);
        redirect(url('admin/categories.php'));
    }

    $editId = $categoryId;
    $saved = save_catalog_category((int) $staff['user_id'], $editId, [
        'name' => $_POST['name'] ?? '',
        'description' => $_POST['description'] ?? '',
        'is_active' => isset($_POST['is_active']),
    ]);
    if (($saved['ok'] ?? false) === true) {
        flash('success', (string) $saved['message']);
        redirect(url('admin/categories.php'));
    }
    if (isset($saved['error'])) {
        flash('danger', (string) $saved['error']);
        redirect(url('admin/categories.php'));
    }
    $errors = is_array($saved['errors'] ?? null) ? $saved['errors'] : [];
    $values = is_array($saved['values'] ?? null) ? $saved['values'] : $values;

    if ($editId > 0) {
        $statement = db()->prepare('SELECT * FROM ' . panda_table('categories') . ' WHERE category_id = :category_id');
        $statement->bindValue(':category_id', $editId, PDO::PARAM_INT);
        $statement->execute();
        $editing = $statement->fetch() ?: null;
    }
}

$categories = db()->query(
    'SELECT c.category_id, c.name, c.description, c.is_active, COUNT(p.product_id) AS product_count
     FROM ' . panda_table('categories') . ' c
     LEFT JOIN ' . panda_table('products') . ' p ON p.category_id = c.category_id
     GROUP BY c.category_id, c.name, c.description, c.is_active
     ORDER BY c.name ASC'
)->fetchAll();

$totalCategories = count($categories);
$activeCategories = 0;
$inactiveCategories = 0;
$productsAssigned = 0;
foreach ($categories as $category) {
    if ((int) $category['is_active'] === 1) {
        $activeCategories++;
    } else {
        $inactiveCategories++;
    }
    $productsAssigned += (int) $category['product_count'];
}

$search = clean_text($_GET['q'] ?? '', 100);
$status = (string) ($_GET['status'] ?? '');
if (!in_array($status, ['', 'active', 'inactive'], true)) {
    $status = '';
}
$visibleCategories = $categories;
if ($status === 'active' || $status === 'inactive') {
    $wantActive = $status === 'active';
    $visibleCategories = array_values(array_filter(
        $visibleCategories,
        static function (array $category) use ($wantActive): bool {
            return ((int) $category['is_active'] === 1) === $wantActive;
        }
    ));
}
if ($search !== '') {
    $needle = mb_strtolower($search);
    $visibleCategories = array_values(array_filter(
        $visibleCategories,
        static function (array $category) use ($needle): bool {
            $haystack = mb_strtolower((string) $category['name'] . ' ' . (string) $category['description']);

            return str_contains($haystack, $needle);
        }
    ));
}

$pageTitle = 'Panda Pharmacy | Categories';
$activeNav = 'admin';
$adminTitle = 'Category Management';
require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'header.php';
?>
<p class="ad-lead ad-stock-lead">Organize medicines into categories displayed in the public shop.</p>

<section class="ad-exp-block">
    <h2 class="visually-hidden">Category summary</h2>
    <div class="ad-exp-grid ad-cat-grid">
        <div class="ad-exp-card ad-exp-card-green">
            <span>Total categories</span>
            <strong><?= e((string) $totalCategories) ?></strong>
        </div>
        <div class="ad-exp-card ad-exp-card-green">
            <span>Active categories</span>
            <strong><?= e((string) $activeCategories) ?></strong>
        </div>
        <div class="ad-exp-card ad-exp-card-slate">
            <span>Inactive categories</span>
            <strong><?= e((string) $inactiveCategories) ?></strong>
        </div>
        <div class="ad-exp-card ad-exp-card-green">
            <span>Products assigned</span>
            <strong><?= e((string) $productsAssigned) ?></strong>
        </div>
    </div>
</section>

<section class="ad-exp-block">
    <div class="row g-3">
        <div class="col-lg-4">
            <div class="ad-exp-panel ad-cat-form">
                <h2><?= $editing === null ? 'New category' : 'Edit category' ?></h2>
                <form method="post" action="<?= e(url('admin/categories.php')) ?>" novalidate>
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="save">
                    <input type="hidden" name="category_id" value="<?= e((string) ($editing['category_id'] ?? 0)) ?>">
                    <div class="mb-3">
                        <label class="form-label" for="name">Category name</label>
                        <input class="form-control<?= e(invalid_class($errors, 'name')) ?>" id="name" name="name" value="<?= e((string) $values['name']) ?>" maxlength="120" required>
                        <?= field_message($errors, 'name') ?>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="description">Description</label>
                        <textarea class="form-control" id="description" name="description" rows="3" maxlength="255"><?= e((string) $values['description']) ?></textarea>
                    </div>
                    <div class="form-check ad-exp-check">
                        <input class="form-check-input" id="is_active" name="is_active" type="checkbox" value="1"<?= $values['is_active'] ? ' checked' : '' ?>>
                        <label class="form-check-label" for="is_active">Active on Public Shop</label>
                    </div>
                    <div class="d-flex flex-wrap gap-2">
                        <button class="btn btn-success" type="submit">Save Category</button>
                        <?php if ($editing !== null): ?>
                            <a class="btn btn-outline-success" href="<?= e(url('admin/categories.php')) ?>">Cancel</a>
                        <?php endif; ?>
                    </div>
                </form>
            </div>
        </div>
        <div class="col-lg-8">
            <h2>Categories</h2>
            <form class="ad-exp-filters" method="get" action="<?= e(url('admin/categories.php')) ?>">
                <?php if ($editing !== null): ?>
                    <input type="hidden" name="id" value="<?= e((string) $editing['category_id']) ?>">
                <?php endif; ?>
                <div class="row g-2 align-items-end">
                    <div class="col-12 col-md-6">
                        <label class="form-label" for="category-search">Category</label>
                        <input class="form-control" id="category-search" type="search" name="q" value="<?= e($search) ?>" maxlength="100" placeholder="Name or description">
                    </div>
                    <div class="col-12 col-md-3">
                        <label class="form-label" for="category-status">Status</label>
                        <select class="form-select" id="category-status" name="status">
                            <option value="">All statuses</option>
                            <option value="active"<?= $status === 'active' ? ' selected' : '' ?>>Active</option>
                            <option value="inactive"<?= $status === 'inactive' ? ' selected' : '' ?>>Inactive</option>
                        </select>
                    </div>
                    <div class="col-12 col-md-3">
                        <button class="btn btn-success w-100" type="submit">Search</button>
                    </div>
                </div>
            </form>
            <div class="ad-exp-panel">
                <div class="table-responsive">
                    <table class="table table-sm align-middle ad-exp-table mb-0">
                        <thead>
                            <tr>
                                <th class="ad-exp-name" scope="col">Category name</th>
                                <th scope="col">Description</th>
                                <th class="num" scope="col">Products</th>
                                <th scope="col">Status</th>
                                <th scope="col">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if ($visibleCategories === []): ?>
                                <tr>
                                    <td colspan="5">No categories match this filter.</td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($visibleCategories as $category): ?>
                                    <?php $active = (int) $category['is_active'] === 1; ?>
                                    <tr>
                                        <td class="ad-exp-name"><?= e((string) $category['name']) ?></td>
                                        <td class="ad-cat-description"><?= trim((string) $category['description']) !== '' ? e((string) $category['description']) : '—' ?></td>
                                        <td class="num"><?= e((string) $category['product_count']) ?></td>
                                        <td><span class="ad-exp-badge <?= $active ? 'ad-exp-badge-green' : 'ad-exp-badge-muted' ?>"><?= $active ? 'Active' : 'Inactive' ?></span></td>
                                        <td class="ad-cat-actions">
                                            <a class="btn btn-outline-success btn-sm" href="<?= e(url('admin/categories.php?id=' . (int) $category['category_id'])) ?>">Edit</a>
                                            <form method="post" action="<?= e(url('admin/categories.php')) ?>">
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="category_id" value="<?= e((string) $category['category_id']) ?>">
                                                <input type="hidden" name="action" value="toggle">
                                                <button class="btn btn-outline-success btn-sm" type="submit"><?= $active ? 'Deactivate' : 'Activate' ?></button>
                                            </form>
                                            <form method="post" action="<?= e(url('admin/categories.php')) ?>">
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="category_id" value="<?= e((string) $category['category_id']) ?>">
                                                <input type="hidden" name="action" value="delete">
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
