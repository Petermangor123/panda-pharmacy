<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app-path.php';
require_once rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';

$user = require_approved_clinic();
$rows = clinic_prescription_rows((int) $user['user_id']);

$pageTitle = 'Panda Pharmacy | Prescriptions';
$activeNav = 'clinic';
$useClinicDesk = true;
$deskSection = 'prescriptions';
$deskTitle = 'Prescriptions';
$deskCrumbs = [['Clinic', url('clinic/index.php')], ['Prescriptions', null]];
require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'header.php';
?>
<section class="desk-panel">
    <h2>Prescriptions for this facility</h2>
    <p>A pharmacist still reviews each file. Approval does not take payment.</p>
    <?php if ($rows === []): ?>
        <p class="mb-0">No prescriptions have been uploaded for this facility.</p>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table align-middle desk-table">
                <thead>
                    <tr>
                        <th scope="col">Order</th>
                        <th scope="col">File</th>
                        <th scope="col">Uploaded</th>
                        <th scope="col">Review</th>
                        <th scope="col">View</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($rows as $row): ?>
                        <tr>
                            <td><?= e(format_order_number((string) $row['order_ref'])) ?></td>
                            <td><?= e(prescription_submission_label($row)) ?></td>
                            <td><?= e((string) $row['uploaded_at']) ?></td>
                            <td><?= e(prescription_status_label((string) $row['status'])) ?></td>
                            <td><a href="<?= e(url('clinic/order.php?id=' . (int) $row['order_id'])) ?>">View order</a></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>
<?php require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
