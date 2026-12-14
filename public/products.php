<?php

declare(strict_types=1);

require_once __DIR__ . '/app-path.php';
require_once rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';

$searchValue = catalogue_search_value($_GET['q'] ?? '');
$categoryId = catalogue_category_id($_GET['category'] ?? 0);
$sort = catalogue_sort($_GET['sort'] ?? 'name');
$prescription = catalogue_prescription($_GET['prescription'] ?? 'all');
$availability = catalogue_availability($_GET['availability'] ?? 'all');
$perPage = 6;
$page = 1;
$pageText = (string) ($_GET['page'] ?? '1');
if (preg_match('/^\d{1,4}$/', $pageText) === 1) {
    $page = max(1, (int) $pageText);
}
$dbError = null;
$categories = [];
$products = [];
$total = 0;
$selectedCategoryName = '';

try {
    $categories = active_categories();
    foreach ($categories as $category) {
        if ((int) $category['category_id'] === $categoryId) {
            $selectedCategoryName = (string) $category['name'];
            break;
        }
    }
    if ($categoryId > 0 && $selectedCategoryName === '') {
        $categoryId = 0;
    }
    $result = find_public_products($searchValue, $categoryId, $perPage, ($page - 1) * $perPage, $sort, $prescription, $availability);
    if ($page > 1 && $result['items'] === [] && $result['total'] > 0) {
        $page = (int) ceil($result['total'] / $perPage);
        $result = find_public_products($searchValue, $categoryId, $perPage, ($page - 1) * $perPage, $sort, $prescription, $availability);
    }
    $products = $result['items'];
    $total = $result['total'];
} catch (PDOException $exception) {
    error_log('Catalogue query failed. SQLSTATE ' . $exception->getCode() . '. Table prefix is ' . (panda_table_prefix() === '' ? 'empty' : 'set') . '.');
    error_log($exception->getMessage());
    $dbError = 'The product catalogue is temporarily unavailable.';
}

$pageTitle = $searchValue !== '' || $selectedCategoryName !== '' ? 'Panda Pharmacy | Search' : 'Panda Pharmacy | Shop';
$activeNav = 'shop';
require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'header.php';
?>
<div class="container py-4 shop-page">
    <header class="page-intro">
    <p class="page-kicker">Panda Pharmacy · Juba</p>
    <h1 class="h3"><?= e($selectedCategoryName !== '' ? $selectedCategoryName : 'Shop') ?></h1>
    <p class="section-lead">
        <?php if ($selectedCategoryName !== '' && $searchValue !== ''): ?>
            Matches for “<?= e($searchValue) ?>” in <?= e($selectedCategoryName) ?>.
        <?php elseif ($selectedCategoryName !== ''): ?>
            <?= e($selectedCategoryName) ?>.
        <?php elseif ($searchValue !== ''): ?>
            Matches for “<?= e($searchValue) ?>”.
        <?php else: ?>
            Medicines, prices in GH₵, and what is in stock.
        <?php endif; ?>
    </p>
    </header>

    <?php if ($dbError !== null): ?>
        <div class="alert alert-warning" role="alert"><?= e($dbError) ?></div>
    <?php else: ?>
        <form class="shop-filters row g-2 align-items-end mb-3" method="get" action="<?= e(url('products.php')) ?>">
            <?php if ($categoryId > 0): ?>
                <input type="hidden" name="category" value="<?= e((string) $categoryId) ?>">
            <?php endif; ?>
            <?php if ($searchValue !== ''): ?>
                <input type="hidden" name="q" value="<?= e($searchValue) ?>">
            <?php endif; ?>
            <div class="col-sm-4 col-md-3">
                <label class="form-label" for="shop-sort">Sort</label>
                <select class="form-select" id="shop-sort" name="sort">
                    <option value="name"<?= $sort === 'name' ? ' selected' : '' ?>>Name</option>
                    <option value="price_asc"<?= $sort === 'price_asc' ? ' selected' : '' ?>>Price, low to high</option>
                    <option value="price_desc"<?= $sort === 'price_desc' ? ' selected' : '' ?>>Price, high to low</option>
                    <option value="stock"<?= $sort === 'stock' ? ' selected' : '' ?>>Stock, high to low</option>
                </select>
            </div>
            <div class="col-sm-4 col-md-3">
                <label class="form-label" for="shop-prescription">Prescription</label>
                <select class="form-select" id="shop-prescription" name="prescription">
                    <option value="all"<?= $prescription === 'all' ? ' selected' : '' ?>>All medicines</option>
                    <option value="otc"<?= $prescription === 'otc' ? ' selected' : '' ?>>No prescription</option>
                    <option value="required"<?= $prescription === 'required' ? ' selected' : '' ?>>Prescription required</option>
                </select>
            </div>
            <div class="col-sm-4 col-md-3">
                <label class="form-label" for="shop-availability">Availability</label>
                <select class="form-select" id="shop-availability" name="availability">
                    <option value="all"<?= $availability === 'all' ? ' selected' : '' ?>>All stock states</option>
                    <option value="in_stock"<?= $availability === 'in_stock' ? ' selected' : '' ?>>In stock only</option>
                </select>
            </div>
            <div class="col-sm-4 col-md-3">
                <button class="btn btn-success" type="submit">Apply</button>
            </div>
        </form>
        <div class="shop-chips d-flex flex-wrap gap-2 mb-4" id="categories">
            <?php
            $shopQuery = static function (int $nextCategory, int $nextPage = 1) use ($searchValue, $sort, $prescription, $availability): string {
                $params = [];
                if ($nextCategory > 0) {
                    $params['category'] = (string) $nextCategory;
                }
                if ($searchValue !== '') {
                    $params['q'] = $searchValue;
                }
                if ($sort !== 'name') {
                    $params['sort'] = $sort;
                }
                if ($prescription !== 'all') {
                    $params['prescription'] = $prescription;
                }
                if ($availability !== 'all') {
                    $params['availability'] = $availability;
                }
                if ($nextPage > 1) {
                    $params['page'] = (string) $nextPage;
                }
                $query = http_build_query($params);

                return url('products.php') . ($query === '' ? '' : '?' . $query);
            };
            ?>
            <a class="btn btn-sm <?= $categoryId === 0 ? 'btn-success' : 'btn-outline-success' ?>" href="<?= e($shopQuery(0)) ?>">All medicines</a>
            <?php foreach ($categories as $category): ?>
                <?php $isCurrent = (int) $category['category_id'] === $categoryId; ?>
                <a class="btn btn-sm <?= $isCurrent ? 'btn-success' : 'btn-outline-success' ?>" href="<?= e($shopQuery((int) $category['category_id'])) ?>">
                    <?= e((string) $category['name']) ?>
                </a>
            <?php endforeach; ?>
        </div>

        <?php if ($products === []): ?>
            <div class="info-panel">
                <h2 class="h5">No medicines found</h2>
                <p class="mb-0"><a href="<?= e(url('products.php')) ?>">View all medicines</a>.</p>
            </div>
        <?php else: ?>
            <p class="text-secondary"><?= e((string) count($products)) ?> on this page, <?= e((string) $total) ?> in total.</p>
            <div class="row g-3">
                <?php foreach ($products as $product): ?>
                    <?php render_product_card($product); ?>
                <?php endforeach; ?>
            </div>
            <?php $pageCount = (int) ceil($total / $perPage); ?>
            <?php if ($pageCount > 1): ?>
                <nav class="mt-4" aria-label="Catalogue pages">
                    <ul class="pagination">
                        <li class="page-item<?= $page <= 1 ? ' disabled' : '' ?>">
                            <a class="page-link" href="<?= e($shopQuery($categoryId, max(1, $page - 1))) ?>">Previous</a>
                        </li>
                        <?php for ($pageNumber = 1; $pageNumber <= $pageCount; $pageNumber++): ?>
                            <li class="page-item<?= $pageNumber === $page ? ' active' : '' ?>">
                                <a class="page-link" href="<?= e($shopQuery($categoryId, $pageNumber)) ?>"><?= e((string) $pageNumber) ?></a>
                            </li>
                        <?php endfor; ?>
                        <li class="page-item<?= $page >= $pageCount ? ' disabled' : '' ?>">
                            <a class="page-link" href="<?= e($shopQuery($categoryId, min($pageCount, $page + 1))) ?>">Next</a>
                        </li>
                    </ul>
                </nav>
            <?php endif; ?>
        <?php endif; ?>
    <?php endif; ?>
</div>
<?php require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
