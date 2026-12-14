<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app-path.php';
require_once rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';

$reviewer = require_role('pharmacist', 'admin');
$prescriptionId = (int) ($_GET['id'] ?? $_POST['prescription_id'] ?? 0);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_verify($_POST['_csrf'] ?? null)) {
        flash('danger', 'The form expired. Submit it again.');
        redirect(url('pharmacist/review.php?id=' . $prescriptionId));
    }
    if ((string) ($reviewer['role'] ?? '') !== 'pharmacist') {
        $result = ['ok' => false, 'error' => 'Only a pharmacist can approve or reject a prescription.'];
    } else {
        $result = review_prescription(
            $prescriptionId,
            (string) ($_POST['decision'] ?? ''),
            (string) ($_POST['review_note'] ?? ''),
            (int) $reviewer['user_id']
        );
    }
    flash($result['ok'] ? 'success' : 'danger', $result['ok'] ? 'The review was saved.' : (string) $result['error']);
    redirect(url('pharmacist/review.php?id=' . $prescriptionId));
}

$prescription = $prescriptionId > 0 ? find_prescription_review($prescriptionId) : null;
if ($prescription === null) {
    http_response_code(404);
    $pageTitle = 'Panda Pharmacy | Prescription not found';
    $activeNav = 'prescriptions';
    if ($reviewer['role'] === 'pharmacist') {
        $usePharmacistDesk = true;
        $deskSection = 'prescriptions';
        $deskTitle = 'Prescription not found';
        $deskCrumbs = [['Pharmacy', url('pharmacist/dashboard.php')], ['Prescription Review', url('pharmacist/index.php')], ['Not found', null]];
    }
    require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'header.php';
    echo '<div class="' . ($reviewer['role'] === 'admin' ? 'container py-4' : '') . '">';
    if ($reviewer['role'] === 'admin') {
        admin_nav('prescriptions');
    }
    echo '<div class="' . ($reviewer['role'] === 'pharmacist' ? 'desk-panel' : 'auth-card') . '"><h1 class="h3">Prescription not found</h1>';
    echo '<a class="btn btn-success" href="' . e(url('pharmacist/index.php')) . '">All prescriptions</a></div></div>';
    require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'footer.php';
    exit;
}

$lines = order_line_rows((int) $prescription['order_id']);
$pageTitle = 'Panda Pharmacy | Review prescription';
$activeNav = 'prescriptions';
$isPharmacistDesk = $reviewer['role'] === 'pharmacist';
if ($isPharmacistDesk) {
    $usePharmacistDesk = true;
    $deskSection = 'prescriptions';
    $deskTitle = 'Prescription Review';
    $deskCrumbs = [
        ['Pharmacy', url('pharmacist/dashboard.php')],
        ['Prescription Review', url('pharmacist/index.php')],
        [format_order_number((string) $prescription['order_ref']), null],
    ];
}
require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'header.php';
?>
<div class="<?= $isPharmacistDesk ? '' : 'container py-4' ?>">
    <?php if (!$isPharmacistDesk) {
        admin_nav('prescriptions');
    } ?>
    <p class="mb-2"><a href="<?= e(url('pharmacist/index.php')) ?>">All prescriptions</a></p>
    <h1 class="<?= $isPharmacistDesk ? 'h4' : 'h3' ?>"><?= e(format_order_number((string) $prescription['order_ref'])) ?></h1>
    <div class="row g-4">
        <div class="col-lg-7">
            <div class="<?= $isPharmacistDesk ? 'desk-panel' : 'auth-card' ?>">
                <p class="mb-1"><strong>Account:</strong> <?= e(order_account_label($prescription)) ?></p>
                <p class="mb-1"><strong>Phone:</strong> <?= e((string) $prescription['contact_phone']) ?></p>
                <p class="mb-1"><strong>Order status:</strong> <?= e(order_status_label((string) $prescription['order_status'], $prescription)) ?></p>
                <p class="mb-1"><strong>Payment:</strong> <?= e(payment_status_label((string) $prescription['payment_status'])) ?></p>
                <p class="mb-1"><strong>Receive by:</strong> <?= e(fulfilment_label((string) $prescription['fulfilment'])) ?></p>
                <p class="mb-1"><strong>Prescription:</strong> <?= e(prescription_status_label((string) $prescription['status'])) ?> · <?= e(prescription_submission_label($prescription)) ?></p>
                <p class="mb-1"><strong>Submitted:</strong> <?= e((string) $prescription['uploaded_at']) ?></p>
                <?php $checkoutNote = prescription_checkout_note($prescription); ?>
                <?php if ($checkoutNote !== ''): ?>
                    <p class="mb-2">These details were entered by the customer. They are not a substitute for a valid prescription and must be verified before payment or dispensing.</p>
                    <h2 class="h6">Prescription Details</h2>
                    <div class="border rounded p-3 mb-3" style="white-space:pre-wrap"><?= e($checkoutNote) ?></div>
                <?php elseif ((string) ($prescription['submission_kind'] ?? '') === 'written'): ?>
                    <p class="mb-2">These details were entered by the customer. They are not a substitute for a valid prescription and must be verified before payment or dispensing.</p>
                    <ul class="mb-2">
                        <li>Doctor: <?= e((string) $prescription['doctor_name']) ?></li>
                        <li>Hospital or clinic: <?= e((string) $prescription['facility_name']) ?></li>
                        <li>Date: <?= e((string) $prescription['prescribed_on']) ?></li>
                        <li>Medicine: <?= e((string) $prescription['medicine_text']) ?></li>
                        <li>Strength and dosage: <?= e((string) $prescription['strength_dosage']) ?></li>
                        <li>Frequency and duration: <?= e((string) $prescription['frequency_duration']) ?></li>
                        <?php if (trim((string) ($prescription['instructions'] ?? '')) !== ''): ?>
                            <li>Additional instructions: <?= e((string) $prescription['instructions']) ?></li>
                        <?php endif; ?>
                    </ul>
                <?php endif; ?>
                <?php if ($prescription['reviewed_at'] !== null): ?>
                    <p class="mb-1"><strong>Reviewed:</strong> <?= e((string) $prescription['reviewed_at']) ?></p>
                <?php endif; ?>
                <p class="mb-3"><strong>Total:</strong> <?= e(format_order_money($prescription)) ?></p>
                <ul class="mb-3">
                    <?php foreach ($lines as $line): ?>
                        <li class="d-flex align-items-center gap-2 mb-2">
                            <span class="product-frame line-thumb"><?php render_product_image(isset($line['image_path']) ? (string) $line['image_path'] : null, (string) $line['name']); ?></span>
                            <span>
                            <?= e((string) $line['name']) ?> &times; <?= e((string) $line['quantity']) ?>
                            <?php if ((int) $line['requires_prescription'] === 1): ?>
                                <span class="badge badge-rx">Prescription required</span>
                            <?php endif; ?>
                            </span>
                        </li>
                    <?php endforeach; ?>
                </ul>
                <?php if (prescription_has_file($prescription)): ?>
                    <a class="btn btn-outline-success" href="<?= e(url('prescription.php?id=' . (int) $prescription['prescription_id'] . '&view=1')) ?>">View document</a>
                    <a class="btn btn-outline-success" href="<?= e(url('prescription.php?id=' . (int) $prescription['prescription_id'])) ?>">Download</a>
                <?php elseif ($checkoutNote === ''): ?>
                    <p class="mb-0">No document was attached.</p>
                <?php endif; ?>
            </div>
        </div>
        <div class="col-lg-5">
            <div class="<?= $isPharmacistDesk ? 'desk-panel' : 'auth-card' ?>">
                <h2 class="h5">Review</h2>
                <?php if ((string) $prescription['status'] === 'info_requested'): ?>
                    <?php if ((string) ($prescription['review_note'] ?? '') !== ''): ?>
                        <p><strong>Requested information:</strong> <?= e((string) $prescription['review_note']) ?></p>
                    <?php endif; ?>
                    <p class="mb-0">More information was requested. The customer can update the submission. Payment stays closed and reserved stock stays with the order. A new decision can be made after they send the update.</p>
                <?php elseif ($prescription['status'] !== 'pending'): ?>
                    <?php if ((string) ($prescription['review_note'] ?? '') !== ''): ?>
                        <p><strong>Note:</strong> <?= e((string) $prescription['review_note']) ?></p>
                    <?php endif; ?>
                    <p class="mb-0">This prescription has already been reviewed. A second decision is not accepted, and payment is not taken from this page.</p>
                <?php elseif ((string) $prescription['order_status'] !== 'pending_prescription'): ?>
                    <p class="mb-0">This order is not waiting for a prescription review, so it cannot be approved or rejected from here.</p>
                <?php elseif ((string) $reviewer['role'] !== 'pharmacist'): ?>
                    <p class="mb-0">This prescription is shown for business oversight. Approval and rejection are clinical decisions, and only a pharmacist can make them. Stock and payment are not changed from this page.</p>
                <?php else: ?>
                    <p>Approval moves this order to awaiting payment. It does not take payment, and reserved stock stays with the order. Rejection closes the order, returns reserved stock, and requires a reason. Requesting more information leaves the order unpaid and keeps the reserved stock in place.</p>
                    <form method="post" action="<?= e(url('pharmacist/review.php?id=' . (int) $prescription['prescription_id'])) ?>">
                        <?= csrf_field() ?>
                        <input type="hidden" name="prescription_id" value="<?= e((string) $prescription['prescription_id']) ?>">
                        <div class="mb-3">
                            <label class="form-label" for="review-note">Note</label>
                            <textarea class="form-control" id="review-note" name="review_note" rows="3" maxlength="1000"></textarea>
                            <div class="form-text">Required when rejecting or requesting more information.</div>
                        </div>
                        <div class="d-flex flex-wrap gap-2">
                            <button class="btn btn-success" name="decision" value="approve" type="submit">Approve prescription</button>
                            <button class="btn btn-outline-danger" name="decision" value="reject" type="submit">Reject prescription</button>
                            <button class="btn btn-outline-success" name="decision" value="request_info" type="submit">Request additional information</button>
                        </div>
                    </form>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>
<?php require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
