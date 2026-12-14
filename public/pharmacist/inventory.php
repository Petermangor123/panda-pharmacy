<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app-path.php';
require_once rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';

require_role('pharmacist');
$stock = '';
if ((string) ($_GET['level'] ?? '') === 'low' || (string) ($_GET['status'] ?? '') === 'low') {
    $stock = 'low';
} elseif ((string) ($_GET['status'] ?? '') === 'out') {
    $stock = 'out';
} elseif ((string) ($_GET['status'] ?? '') === 'in') {
    $stock = 'in';
}
redirect(url('admin/products.php' . ($stock === '' ? '' : '?stock=' . $stock)));
$catalogue = stock_catalogue();
$level = (string) ($_GET['level'] ?? '');
if ($level !== 'low') {
    $level = '';
}
$status = (string) ($_GET['status'] ?? '');
if (!in_array($status, ['', 'in', 'low', 'out'], true)) {
    $status = '';
}
if ($status === '' && $level === 'low') {
    $status = 'low';
}
$category = trim((string) ($_GET['category'] ?? ''));
if (strlen($category) > 120) {
    $category = substr($category, 0, 120);
}
$search = trim((string) ($_GET['q'] ?? ''));
if (strlen($search) > 100) {
    $search = substr($search, 0, 100);
}
$showAllMovements = (string) ($_GET['movements'] ?? '') === 'all';

$categories = [];
foreach ($catalogue as $product) {
    $categories[(string) $product['category_name']] = true;
}
$categoryNames = array_keys($categories);
sort($categoryNames, SORT_STRING);

$lowStockCount = 0;
$outOfStockCount = 0;
foreach ($catalogue as $product) {
    $quantity = (int) $product['stock_qty'];
    if ($quantity <= 0) {
        $outOfStockCount++;
    }
    if ((int) $product['is_active'] === 1 && $quantity <= (int) $product['reorder_level']) {
        $lowStockCount++;
    }
}
$expirySummary = expiry_summary(expiry_batch_rows());
$missingExpiryCount = (int) $expirySummary['unknown']['batches'];

$products = $catalogue;
if ($status === 'low') {
    $products = array_values(array_filter(
        $products,
        static function (array $product): bool {
            return (int) $product['is_active'] === 1
                && (int) $product['stock_qty'] <= (int) $product['reorder_level'];
        }
    ));
} elseif ($status === 'out') {
    $products = array_values(array_filter(
        $products,
        static function (array $product): bool {
            return (int) $product['stock_qty'] <= 0;
        }
    ));
} elseif ($status === 'in') {
    $products = array_values(array_filter(
        $products,
        static function (array $product): bool {
            return (int) $product['stock_qty'] > (int) $product['reorder_level'];
        }
    ));
}
if ($category !== '') {
    $products = array_values(array_filter(
        $products,
        static function (array $product) use ($category): bool {
            return (string) $product['category_name'] === $category;
        }
    ));
}
if ($search !== '') {
    $needle = mb_strtolower($search);
    $products = array_values(array_filter(
        $products,
        static function (array $product) use ($needle): bool {
            return str_contains(mb_strtolower((string) $product['name'] . ' ' . (string) $product['category_name']), $needle);
        }
    ));
}

$movementRows = recent_stock_movements($showAllMovements ? 100 : 6);
$hasMoreMovements = !$showAllMovements && count($movementRows) > 5;
$movements = array_slice($movementRows, 0, $showAllMovements ? 100 : 5);

function inventory_stock_status(int $quantity, int $reorderLevel): array
{
    if ($quantity <= 0) {
        return ['Out of stock', 'danger'];
    }
    if ($quantity <= $reorderLevel) {
        return ['Low stock', 'wait'];
    }

    return ['In stock', 'ok'];
}

function inventory_activity_label(string $reason): string
{
    return match ($reason) {
        'order' => 'Reserved',
        'return' => 'Stock restored',
        'restock' => 'Stock received',
        'adjustment' => 'Stock adjusted',
        default => ucfirst(str_replace('_', ' ', $reason)),
    };
}

function inventory_movement_date(string $createdAt): string
{
    $parsed = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $createdAt);
    if ($parsed instanceof DateTimeImmutable) {
        return $parsed->format('j M Y');
    }
    $date = substr($createdAt, 0, 10);
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);

    return $parsed instanceof DateTimeImmutable ? $parsed->format('j M Y') : $date;
}

function inventory_filter_url(array $query): string
{
    $kept = [];
    foreach ($query as $key => $value) {
        if ($value !== '' && $value !== null) {
            $kept[$key] = $value;
        }
    }

    return url('pharmacist/inventory.php' . ($kept === [] ? '' : '?' . http_build_query($kept)));
}

$pageTitle = 'Panda Pharmacy | Inventory';
$activeNav = 'pharmacy';
$usePharmacistDesk = true;
$deskSection = 'inventory';
$deskTitle = 'Inventory Management';
$deskCrumbs = [['Pharmacy', url('pharmacist/dashboard.php')], ['Inventory', null]];
require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'header.php';

$summaryCards = [
    ['Total medicines', (string) count($catalogue), 'green', inventory_filter_url([])],
    ['Low stock', (string) $lowStockCount, 'amber', inventory_filter_url(['status' => 'low'])],
    ['Out of stock', (string) $outOfStockCount, 'red', inventory_filter_url(['status' => 'out'])],
    ['Missing expiry dates', (string) $missingExpiryCount, 'slate', url('pharmacist/expiry.php?band=unknown')],
];
?>
<p class="inv-lead">Monitor medicine availability and stock movements. <a href="<?= e(url('admin/products.php')) ?>">Update a medicine</a> to change its details, GH₵ price, or stock quantity.</p>

<section class="pharm-block">
    <h2 class="visually-hidden">Inventory summary</h2>
    <div class="row g-2 g-md-3">
        <?php foreach ($summaryCards as $card): ?>
            <div class="col-6 col-xl-3">
                <a class="pharm-kpi pharm-kpi-<?= e($card[2]) ?>" href="<?= e($card[3]) ?>">
                    <span>
                        <strong><?= e($card[1]) ?></strong>
                        <span><?= e($card[0]) ?></span>
                    </span>
                </a>
            </div>
        <?php endforeach; ?>
    </div>
</section>

<section class="pharm-block">
    <h2>Stock on hand</h2>
    <form class="inv-filters" method="get" action="<?= e(url('pharmacist/inventory.php')) ?>">
        <div class="row g-2 align-items-end">
            <div class="col-12 col-lg-4">
                <label class="form-label" for="inventory-search">Medicine</label>
                <input class="form-control" id="inventory-search" type="search" name="q" value="<?= e($search) ?>" maxlength="100" placeholder="Search by medicine name">
            </div>
            <div class="col-6 col-lg-3">
                <label class="form-label" for="inventory-category">Category</label>
                <select class="form-select" id="inventory-category" name="category">
                    <option value="">All categories</option>
                    <?php foreach ($categoryNames as $categoryName): ?>
                        <option value="<?= e($categoryName) ?>"<?= $category === $categoryName ? ' selected' : '' ?>><?= e($categoryName) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-6 col-lg-3">
                <label class="form-label" for="inventory-status">Stock status</label>
                <select class="form-select" id="inventory-status" name="status">
                    <option value="">All statuses</option>
                    <option value="in"<?= $status === 'in' ? ' selected' : '' ?>>In stock</option>
                    <option value="low"<?= $status === 'low' ? ' selected' : '' ?>>Low stock</option>
                    <option value="out"<?= $status === 'out' ? ' selected' : '' ?>>Out of stock</option>
                </select>
            </div>
            <div class="col-12 col-lg-2">
                <button class="btn btn-success w-100" type="submit">Search</button>
            </div>
        </div>
    </form>
    <div class="pharm-panel">
        <div class="table-responsive">
            <table class="table table-sm align-middle inv-table mb-0">
                <thead>
                    <tr>
                        <th class="inv-name" scope="col">Medicine</th>
                        <th class="inv-cat" scope="col">Category</th>
                        <th class="num" scope="col">Available stock</th>
                        <th class="num" scope="col">Reorder level</th>
                        <th class="inv-status" scope="col">Status</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($products === []): ?>
                        <tr>
                            <td colspan="5">None</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($products as $product): ?>
                            <?php
                            $quantity = (int) $product['stock_qty'];
                            $reorder = (int) $product['reorder_level'];
                            [$statusLabel, $statusTone] = inventory_stock_status($quantity, $reorder);
                            ?>
                            <tr>
                                <td class="inv-name"><a href="<?= e(url('admin/product_form.php?id=' . (int) $product['product_id'])) ?>"><?= e((string) $product['name']) ?></a></td>
                                <td class="inv-cat"><?= e((string) $product['category_name']) ?></td>
                                <td class="num"><?= e((string) $quantity) ?></td>
                                <td class="num"><?= e((string) $reorder) ?></td>
                                <td class="inv-status"><span class="desk-badge desk-badge-<?= e($statusTone) ?>"><?= e($statusLabel) ?></span></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</section>

<section class="pharm-block">
    <div class="inv-section-head">
        <h2>Recent stock movements</h2>
        <?php if ($showAllMovements): ?>
            <a href="<?= e(inventory_filter_url(['q' => $search, 'category' => $category, 'status' => $status])) ?>">Latest five</a>
        <?php elseif ($hasMoreMovements): ?>
            <a href="<?= e(inventory_filter_url(['q' => $search, 'category' => $category, 'status' => $status, 'movements' => 'all'])) ?>">View all</a>
        <?php endif; ?>
    </div>
    <div class="pharm-panel">
        <div class="table-responsive">
            <table class="table table-sm align-middle inv-table mb-0">
                <thead>
                    <tr>
                        <th class="inv-date" scope="col">Date</th>
                        <th class="inv-name" scope="col">Medicine</th>
                        <th class="num" scope="col">Quantity change</th>
                        <th class="inv-activity" scope="col">Activity</th>
                        <th class="inv-ref" scope="col">Order reference</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($movements === []): ?>
                        <tr>
                            <td colspan="5">None</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($movements as $movement): ?>
                            <?php $change = (int) $movement['change_qty']; ?>
                            <tr>
                                <td class="inv-date"><?= e(inventory_movement_date((string) $movement['created_at'])) ?></td>
                                <td class="inv-name"><?= e((string) $movement['name']) ?></td>
                                <td class="num <?= $change > 0 ? 'inv-up' : ($change < 0 ? 'inv-down' : '') ?>"><?= e(($change > 0 ? '+' : '') . (string) $change) ?></td>
                                <td class="inv-activity"><?= e(inventory_activity_label((string) $movement['reason'])) ?></td>
                                <td class="inv-ref"><?= $movement['order_ref'] !== null ? e(format_order_number((string) $movement['order_ref'])) : '—' ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</section>
<?php require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
