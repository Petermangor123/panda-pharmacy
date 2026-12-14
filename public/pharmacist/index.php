<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app-path.php';
require_once rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';

$reviewer = require_role('pharmacist', 'admin');
$filter = (string) ($_GET['status'] ?? 'all');
if (!in_array($filter, ['all', 'pending', 'approved', 'rejected', 'info_requested'], true)) {
    $filter = 'all';
}
$queue = pharmacist_queue($filter === 'all' ? null : $filter);
$counts = prescription_status_counts();
$pageTitle = 'Panda Pharmacy | Prescriptions';
$activeNav = 'prescriptions';
$isPharmacistDesk = ($reviewer['role'] ?? '') === 'pharmacist';
if ($isPharmacistDesk) {
    $usePharmacistDesk = true;
    $deskSection = 'prescriptions';
    $deskTitle = 'Prescription Review';
    $deskCrumbs = [['Pharmacy', url('pharmacist/dashboard.php')], ['Prescription Review', null]];
}
require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'header.php';
?>
<div class="<?= $isPharmacistDesk ? '' : 'container py-4' ?>">
    <?php if (!$isPharmacistDesk) {
        admin_nav('prescriptions');
        echo '<h1 class="h3">Prescriptions</h1>';
    } ?>
    <p>Waiting <?= e((string) $counts['pending']) ?> · More information <?= e((string) $counts['info_requested']) ?> · Approved <?= e((string) $counts['approved']) ?> · Rejected <?= e((string) $counts['rejected']) ?></p>
    <?php if (!$isPharmacistDesk): ?>
        <p>Only a pharmacist can approve or reject a prescription.</p>
    <?php endif; ?>
    <p class="mb-3">
        <?php foreach (['all' => 'All', 'pending' => 'Waiting', 'info_requested' => 'More information', 'approved' => 'Approved', 'rejected' => 'Rejected'] as $value => $label): ?>
            <a class="btn btn-sm <?= $filter === $value ? 'btn-success' : 'btn-outline-success' ?>" href="<?= e(url('pharmacist/index.php' . ($value === 'all' ? '' : '?status=' . $value))) ?>"><?= e($label) ?></a>
        <?php endforeach; ?>
    </p>
    <?php if ($queue === []): ?>
        <div class="<?= $isPharmacistDesk ? 'desk-panel' : 'auth-card' ?>">
            <p class="mb-0">No prescriptions have been submitted.</p>
        </div>
    <?php else: ?>
        <div class="table-responsive <?= $isPharmacistDesk ? 'desk-panel' : 'auth-card' ?>">
            <table class="table align-middle mb-0">
                <thead>
                    <tr>
                        <th scope="col">Order</th>
                        <th scope="col">Account</th>
                        <th scope="col">Order status</th>
                        <th scope="col">Submission</th>
                        <th scope="col">Uploaded</th>
                        <th scope="col">Review</th>
                        <th scope="col"><span class="visually-hidden">Open</span></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($queue as $item): ?>
                        <tr>
                            <td>
                                <?= e(format_order_number((string) $item['order_ref'])) ?>
                                <span class="d-block small"><?= e(fulfilment_label((string) $item['fulfilment'])) ?></span>
                            </td>
                            <td>
                                <?= e((string) $item['full_name']) ?>
                                <span class="d-block small"><?= trim((string) ($item['email'] ?? '')) === '' ? 'Guest checkout' : e((string) $item['email']) ?><?= trim((string) ($item['contact_phone'] ?? '')) !== '' ? ' · ' . e((string) $item['contact_phone']) : '' ?></span>
                            </td>
                            <td><?= e(order_status_label((string) $item['order_status'], $item)) ?></td>
                            <td><?= e(prescription_submission_label($item)) ?></td>
                            <td><?= e((string) $item['uploaded_at']) ?></td>
                            <td><?= e(prescription_status_label((string) $item['status'])) ?></td>
                            <td><a href="<?= e(url('pharmacist/review.php?id=' . (int) $item['prescription_id'])) ?>">Open</a></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>
<?php require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
