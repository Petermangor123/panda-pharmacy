<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app-path.php';
require_once rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';

$pharmacist = require_role('pharmacist');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_verify($_POST['_csrf'] ?? null)) {
        flash('danger', 'The form expired. Submit it again.');
        redirect(url('pharmacist/adjustments.php'));
    }
    if ((string) ($_POST['action'] ?? '') !== 'adjustment') {
        flash('danger', 'That action is not available. Stock was not changed.');
        redirect(url('pharmacist/adjustments.php'));
    }
    $result = record_stock_adjustment((int) $pharmacist['user_id'], $_POST, (string) ($_POST['submission_key'] ?? ''));
    $ok = ($result['ok'] ?? false) === true;
    flash($ok ? 'success' : 'danger', $ok ? (string) ($result['message'] ?? 'The adjustment was recorded.') : (string) ($result['error'] ?? 'The adjustment could not be recorded.'));
    redirect(url('pharmacist/adjustments.php'));
}

$batchChoices = inventory_batch_rows();
$adjustments = stock_adjustment_rows(30);

$pageTitle = 'Panda Pharmacy | Stock adjustments';
$activeNav = 'pharmacy';
$usePharmacistDesk = true;
$deskSection = 'adjustments';
$deskTitle = 'Stock adjustments';
$deskCrumbs = [['Pharmacy', url('pharmacist/dashboard.php')], ['Adjustments', null]];
require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'header.php';
?>
<p class="inv-lead">Correct a counted quantity. Each change keeps its reason, explanation, staff member, and time.</p>

<section class="pharm-block">
    <h2>Adjust a batch</h2>
    <div class="pharm-panel adj-form">
        <form method="post" action="<?= e(url('pharmacist/adjustments.php')) ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="adjustment">
            <input type="hidden" name="submission_key" value="<?= e(bin2hex(random_bytes(16))) ?>">
            <div class="row g-2 align-items-end">
                <div class="col-12 col-xl-5">
                    <label class="form-label" for="adjust-batch">Batch</label>
                    <select class="form-select" id="adjust-batch" name="batch_id" required>
                        <option value="">Choose a batch</option>
                        <?php foreach ($batchChoices as $choice): ?>
                            <?php
                            $expiryValue = $choice['expiry_date'] === null ? null : (string) $choice['expiry_date'];
                            $legacy = batch_requires_reconciliation((string) $choice['batch_code'], $expiryValue);
                            $batchLabel = $legacy ? 'Not recorded' : (string) $choice['batch_code'];
                            ?>
                            <option value="<?= e((string) $choice['batch_id']) ?>">
                                <?= e((string) $choice['name']) ?> · <?= e($batchLabel) ?> · <?= e((string) $choice['quantity']) ?> packs
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-6 col-md-3 col-xl-2">
                    <label class="form-label" for="adjust-direction">Change</label>
                    <select class="form-select" id="adjust-direction" name="direction" required>
                        <option value="decrease">Decrease</option>
                        <option value="increase">Increase</option>
                    </select>
                </div>
                <div class="col-6 col-md-3 col-xl-2">
                    <label class="form-label" for="adjust-quantity">Quantity</label>
                    <input class="form-control" id="adjust-quantity" name="quantity" inputmode="numeric" required>
                </div>
                <div class="col-12 col-md-6 col-xl-3">
                    <label class="form-label" for="adjust-reason">Reason</label>
                    <select class="form-select" id="adjust-reason" name="reason" required>
                        <option value="">Choose a reason</option>
                        <?php foreach (stock_adjustment_reasons() as $reasonValue => $reasonLabel): ?>
                            <option value="<?= e($reasonValue) ?>"><?= e($reasonLabel) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-12 col-xl-9">
                    <label class="form-label" for="adjust-note">Explanation</label>
                    <input class="form-control" id="adjust-note" name="explanation" maxlength="255" required placeholder="What was counted, and why the quantity changed">
                </div>
                <div class="col-12 col-xl-3">
                    <button class="btn btn-success w-100" type="submit">Record adjustment</button>
                </div>
            </div>
        </form>
    </div>
</section>

<section class="pharm-block">
    <h2>Adjustment history</h2>
    <div class="pharm-panel">
        <div class="table-responsive">
            <table class="table table-sm align-middle inv-table mb-0">
                <thead>
                    <tr>
                        <th scope="col">Date</th>
                        <th scope="col">Medicine</th>
                        <th scope="col">Batch</th>
                        <th class="num" scope="col">Quantity change</th>
                        <th scope="col">Reason</th>
                        <th scope="col">Recorded by</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($adjustments === []): ?>
                        <tr><td colspan="6">No adjustments have been recorded yet.</td></tr>
                    <?php else: ?>
                        <?php foreach ($adjustments as $adjustment): ?>
                            <?php
                            $change = (int) $adjustment['change_qty'];
                            $batchCode = trim((string) $adjustment['batch_code']);
                            $legacyBatch = $batchCode === '' || strcasecmp($batchCode, 'UNRECORDED') === 0;
                            ?>
                            <tr>
                                <td><?= e(substr((string) $adjustment['created_at'], 0, 16)) ?></td>
                                <td><?= e((string) $adjustment['product_name']) ?></td>
                                <td class="adj-batch">
                                    <?php if ($legacyBatch): ?>
                                        <details>
                                            <summary>Not recorded</summary>
                                            <span>Legacy record — needs reconciliation</span>
                                        </details>
                                    <?php else: ?>
                                        <?= e($batchCode) ?>
                                    <?php endif; ?>
                                </td>
                                <td class="num"><?= e(($change > 0 ? '+' : '') . (string) $change) ?></td>
                                <td><?= e(stock_adjustment_reasons()[(string) $adjustment['reason']] ?? (string) $adjustment['reason']) ?></td>
                                <td><?= $adjustment['full_name'] !== null ? e((string) $adjustment['full_name']) : '—' ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</section>
<?php require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
