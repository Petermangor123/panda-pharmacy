<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app-path.php';
require_once rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';

$admin = require_role('admin');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_verify($_POST['_csrf'] ?? null)) {
        flash('danger', 'The form expired. Submit it again.');
        redirect(url('admin/stock.php'));
    }

    $action = (string) ($_POST['action'] ?? 'receipt');
    if ($action === 'adjustment') {
        $result = record_stock_adjustment((int) $admin['user_id'], $_POST, (string) ($_POST['submission_key'] ?? ''));
    } else {
        $result = record_stock_receipt((int) $admin['user_id'], $_POST, (string) ($_POST['submission_key'] ?? ''));
    }
    $ok = ($result['ok'] ?? false) === true;
    flash($ok ? 'success' : 'danger', $ok ? (string) ($result['message'] ?? 'Saved.') : (string) ($result['error'] ?? 'The stock change could not be saved.'));
    redirect(url('admin/stock.php'));
}

$showAllMovements = (string) ($_GET['movements'] ?? '') === 'all';
$products = stock_catalogue();
$batches = product_batches_by_product();
$suppliers = active_supplier_choices();
$receipts = stock_receipt_rows(30);
$adjustments = stock_adjustment_rows(30);
$batchChoices = inventory_batch_rows();
$movementRows = recent_stock_movements($showAllMovements ? 100 : 6);
$hasMoreMovements = !$showAllMovements && count($movementRows) > 5;
$movements = array_slice($movementRows, 0, $showAllMovements ? 100 : 5);

function admin_stock_batch_label(?string $batchCode): string
{
    $batchCode = trim((string) $batchCode);
    if ($batchCode === '' || strcasecmp($batchCode, 'UNRECORDED') === 0) {
        return 'Not recorded';
    }

    return $batchCode;
}

function admin_stock_activity(string $reason): string
{
    return match ($reason) {
        'order' => 'Order reserved',
        'return' => 'Stock restored',
        'restock' => 'Stock received',
        'adjustment' => 'Stock adjusted',
        default => ucfirst(str_replace('_', ' ', $reason)),
    };
}

function admin_stock_date(string $createdAt): string
{
    $parsed = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $createdAt);
    if ($parsed instanceof DateTimeImmutable) {
        return $parsed->format('j M Y');
    }
    $date = substr($createdAt, 0, 10);
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);

    return $parsed instanceof DateTimeImmutable ? $parsed->format('j M Y') : $date;
}

$pageTitle = 'Panda Pharmacy | Stock';
$activeNav = 'admin';
$adminTitle = 'Stock Management';
require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'header.php';
?>
<p class="ad-lead ad-stock-lead">Record a delivery against an active supplier. Each delivery keeps its own receipt, even when the batch number was used before. <a href="<?= e(url('admin/suppliers.php')) ?>">Manage suppliers</a>.</p>
<?php if ($suppliers === []): ?>
    <div class="alert alert-warning">Add an active supplier before recording a delivery.</div>
<?php endif; ?>

<section class="ad-exp-block">
    <h2>Medicines</h2>
    <div class="ad-exp-panel">
        <div class="table-responsive">
            <table class="table table-sm align-middle ad-exp-table ad-stock-table mb-0">
                <thead>
                    <tr>
                        <th class="ad-exp-name" scope="col">Medicine</th>
                        <th scope="col">Category</th>
                        <th class="num" scope="col">On hand</th>
                        <th class="num" scope="col">Reorder level</th>
                        <th scope="col">Catalogue status</th>
                        <th scope="col">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($products === []): ?>
                        <tr>
                            <td colspan="6">No medicines are recorded.</td>
                        </tr>
                    <?php endif; ?>
                    <?php foreach ($products as $product): ?>
                        <?php
                        $productId = (int) $product['product_id'];
                        $active = (int) $product['is_active'] === 1;
                        $productBatches = $batches[$productId] ?? [];
                        $panelId = 'stock-add-' . $productId;
                        ?>
                        <tr>
                            <td class="ad-exp-name"><?= e((string) $product['name']) ?></td>
                            <td><?= e((string) $product['category_name']) ?></td>
                            <td class="num"><?= e((string) $product['stock_qty']) ?></td>
                            <td class="num"><?= e((string) $product['reorder_level']) ?></td>
                            <td>
                                <span class="ad-exp-badge <?= $active ? 'ad-exp-badge-green' : 'ad-exp-badge-muted' ?>"><?= $active ? 'Active' : 'Inactive' ?></span>
                            </td>
                            <td>
                                <button class="btn btn-outline-success btn-sm" type="button" data-bs-toggle="collapse" data-bs-target="#<?= e($panelId) ?>" aria-expanded="false" aria-controls="<?= e($panelId) ?>">Receive delivery</button>
                            </td>
                        </tr>
                        <tr class="collapse ad-stock-panel" id="<?= e($panelId) ?>">
                            <td colspan="6">
                                <?php if ($productBatches !== []): ?>
                                    <div class="ad-stock-batches">
                                        <table class="table table-sm ad-exp-table mb-0">
                                            <thead>
                                                <tr>
                                                    <th scope="col">Batch number</th>
                                                    <th scope="col">Expiry date</th>
                                                    <th class="num" scope="col">Available packs</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                <?php foreach ($productBatches as $batch): ?>
                                                    <?php
                                                    $expiry = $batch['expiry_date'] === null ? null : (string) $batch['expiry_date'];
                                                    $expired = $expiry !== null && $expiry !== '' && $expiry < date('Y-m-d');
                                                    ?>
                                                    <tr>
                                                        <td><?= e(admin_stock_batch_label(isset($batch['batch_code']) ? (string) $batch['batch_code'] : null)) ?></td>
                                                        <td>
                                                            <?= e(expiry_date_label($expiry)) ?>
                                                            <?php if ($expired): ?><span class="ad-exp-badge ad-exp-badge-red">Expired</span><?php endif; ?>
                                                        </td>
                                                        <td class="num"><?= e((string) $batch['quantity']) ?></td>
                                                    </tr>
                                                <?php endforeach; ?>
                                            </tbody>
                                        </table>
                                    </div>
                                <?php endif; ?>
                                <form class="ad-stock-form" method="post" action="<?= e(url('admin/stock.php')) ?>">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="receipt">
                                    <input type="hidden" name="submission_key" value="<?= e(bin2hex(random_bytes(16))) ?>">
                                    <input type="hidden" name="product_id" value="<?= e((string) $productId) ?>">
                                    <div>
                                        <label class="form-label" for="supplier-<?= e((string) $productId) ?>">Supplier</label>
                                        <select class="form-select" id="supplier-<?= e((string) $productId) ?>" name="supplier_id" required<?= $suppliers === [] ? ' disabled' : '' ?>>
                                            <option value="">Choose a supplier</option>
                                            <?php foreach ($suppliers as $supplier): ?>
                                                <option value="<?= e((string) $supplier['supplier_id']) ?>"><?= e((string) $supplier['supplier_name']) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div>
                                        <label class="form-label" for="batch-<?= e((string) $productId) ?>">Batch number</label>
                                        <input class="form-control" id="batch-<?= e((string) $productId) ?>" name="batch_code" maxlength="40" required>
                                    </div>
                                    <div>
                                        <label class="form-label" for="received-<?= e((string) $productId) ?>">Date received</label>
                                        <input class="form-control" id="received-<?= e((string) $productId) ?>" name="received_on" type="date" value="<?= e(date('Y-m-d')) ?>" max="<?= e(date('Y-m-d')) ?>" required>
                                    </div>
                                    <div>
                                        <label class="form-label" for="expiry-<?= e((string) $productId) ?>">Expiry date</label>
                                        <input class="form-control" id="expiry-<?= e((string) $productId) ?>" name="expiry_date" type="date" required>
                                    </div>
                                    <div>
                                        <label class="form-label" for="restock-<?= e((string) $productId) ?>">Quantity received (packs)</label>
                                        <input class="form-control" id="restock-<?= e((string) $productId) ?>" name="quantity" inputmode="numeric" required>
                                    </div>
                                    <div>
                                        <button class="btn btn-success w-100" type="submit"<?= $suppliers === [] ? ' disabled' : '' ?>>Record delivery</button>
                                    </div>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</section>

<section class="ad-exp-block">
    <h2>Delivery history</h2>
    <div class="ad-exp-panel">
        <div class="table-responsive">
            <table class="table table-sm align-middle ad-exp-table mb-0">
                <thead>
                    <tr>
                        <th scope="col">Product</th>
                        <th scope="col">Supplier</th>
                        <th scope="col">Batch</th>
                        <th class="num" scope="col">Quantity</th>
                        <th scope="col">Date received</th>
                        <th scope="col">Expiry</th>
                        <th scope="col">Recorded by</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($receipts === []): ?>
                        <tr><td colspan="7">No deliveries have been recorded yet.</td></tr>
                    <?php else: ?>
                        <?php foreach ($receipts as $receipt): ?>
                            <tr>
                                <td><?= e((string) $receipt['product_name']) ?></td>
                                <td><?= e((string) $receipt['supplier_name']) ?></td>
                                <td><?= e(admin_stock_batch_label((string) $receipt['batch_code'])) ?></td>
                                <td class="num"><?= e((string) $receipt['quantity']) ?></td>
                                <td><?= e(expiry_date_label((string) $receipt['received_on'])) ?></td>
                                <td><?= e(expiry_date_label($receipt['expiry_date'] === null ? null : (string) $receipt['expiry_date'])) ?></td>
                                <td><?= $receipt['full_name'] !== null ? e((string) $receipt['full_name']) : '—' ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</section>

<section class="ad-exp-block">
    <h2>Adjust a batch</h2>
    <div class="ad-exp-panel">
        <form method="post" action="<?= e(url('admin/stock.php')) ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="adjustment">
            <input type="hidden" name="submission_key" value="<?= e(bin2hex(random_bytes(16))) ?>">
            <div class="row g-2 align-items-end">
                <div class="col-md-4">
                    <label class="form-label" for="adjust-batch">Batch</label>
                    <select class="form-select" id="adjust-batch" name="batch_id" required>
                        <option value="">Choose a batch</option>
                        <?php foreach ($batchChoices as $choice): ?>
                            <option value="<?= e((string) $choice['batch_id']) ?>">
                                <?= e((string) $choice['name']) ?> · <?= e(admin_stock_batch_label((string) $choice['batch_code'])) ?> · <?= e((string) $choice['quantity']) ?> packs
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label" for="adjust-direction">Change</label>
                    <select class="form-select" id="adjust-direction" name="direction" required>
                        <option value="decrease">Decrease</option>
                        <option value="increase">Increase</option>
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label" for="adjust-quantity">Packs</label>
                    <input class="form-control" id="adjust-quantity" name="quantity" inputmode="numeric" required>
                </div>
                <div class="col-md-4">
                    <label class="form-label" for="adjust-reason">Reason</label>
                    <select class="form-select" id="adjust-reason" name="reason" required>
                        <?php foreach (stock_adjustment_reasons() as $reasonValue => $reasonLabel): ?>
                            <option value="<?= e($reasonValue) ?>"><?= e($reasonLabel) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-8">
                    <label class="form-label" for="adjust-note">Explanation</label>
                    <input class="form-control" id="adjust-note" name="explanation" maxlength="255" required>
                </div>
                <div class="col-md-4">
                    <button class="btn btn-success w-100" type="submit">Record adjustment</button>
                </div>
            </div>
        </form>
    </div>
    <?php if ($adjustments !== []): ?>
        <div class="ad-exp-panel mt-3">
            <div class="table-responsive">
                <table class="table table-sm align-middle ad-exp-table mb-0">
                    <thead>
                        <tr>
                            <th scope="col">When</th>
                            <th scope="col">Product</th>
                            <th scope="col">Batch</th>
                            <th class="num" scope="col">Change</th>
                            <th scope="col">Reason</th>
                            <th scope="col">Recorded by</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($adjustments as $adjustment): ?>
                            <?php $change = (int) $adjustment['change_qty']; ?>
                            <tr>
                                <td><?= e(admin_stock_date((string) $adjustment['created_at'])) ?></td>
                                <td><?= e((string) $adjustment['product_name']) ?></td>
                                <td><?= e(admin_stock_batch_label((string) $adjustment['batch_code'])) ?></td>
                                <td class="num"><?= e(($change > 0 ? '+' : '') . (string) $change) ?></td>
                                <td><?= e(stock_adjustment_reasons()[(string) $adjustment['reason']] ?? (string) $adjustment['reason']) ?> — <?= e((string) $adjustment['explanation']) ?></td>
                                <td><?= $adjustment['full_name'] !== null ? e((string) $adjustment['full_name']) : '—' ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    <?php endif; ?>
</section>

<section class="ad-exp-block">
    <div class="ad-stock-head">
        <h2>Recent stock movements</h2>
        <?php if ($showAllMovements): ?>
            <a href="<?= e(url('admin/stock.php')) ?>">Latest five</a>
        <?php elseif ($hasMoreMovements): ?>
            <a href="<?= e(url('admin/stock.php?movements=all')) ?>">View all</a>
        <?php endif; ?>
    </div>
    <div class="ad-exp-panel">
        <div class="table-responsive">
            <table class="table table-sm align-middle ad-exp-table mb-0">
                <thead>
                    <tr>
                        <th class="ad-exp-date" scope="col">Date</th>
                        <th class="ad-exp-name" scope="col">Medicine</th>
                        <th class="num" scope="col">Quantity change</th>
                        <th scope="col">Activity</th>
                        <th scope="col">Order reference</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($movements === []): ?>
                        <tr>
                            <td colspan="5">No stock movements are recorded.</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($movements as $movement): ?>
                            <?php $change = (int) $movement['change_qty']; ?>
                            <tr>
                                <td class="ad-exp-date"><?= e(admin_stock_date((string) $movement['created_at'])) ?></td>
                                <td class="ad-exp-name"><?= e((string) $movement['name']) ?></td>
                                <td class="num<?= $change > 0 ? ' ad-stock-up' : ($change < 0 ? ' ad-stock-down' : '') ?>"><?= e(($change > 0 ? '+' : '') . (string) $change) ?></td>
                                <td><?= e(admin_stock_activity((string) $movement['reason'])) ?></td>
                                <td><?= $movement['order_ref'] !== null && (string) $movement['order_ref'] !== '' ? e(format_order_number((string) $movement['order_ref'])) : '—' ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</section>
<?php require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
