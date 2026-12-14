<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app-path.php';
require_once rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';

$user = require_approved_clinic();
$rows = clinic_payment_rows((int) $user['user_id']);
$verified = clinic_verified_payment_total((int) $user['user_id'], 'GHS');
$verifiedSsp = clinic_verified_payment_total((int) $user['user_id'], 'SSP');

$pageTitle = 'Panda Pharmacy | Payments';
$activeNav = 'clinic';
$useClinicDesk = true;
$deskSection = 'payments';
$deskTitle = 'Payments';
$deskCrumbs = [['Clinic', url('clinic/index.php')], ['Payments', null]];
require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'header.php';
?>
<section class="desk-panel">
    <h2>Payments</h2>
    <p>Verified GH₵ payments for this facility: <strong><?= e(format_money($verified, 'GHS')) ?></strong>. Historical SSP payments: <strong><?= e(format_money($verifiedSsp, 'SSP')) ?></strong>. The two amounts are not added together. An unverified or simulated payment is listed below but is not included. Invoices are not available from this page.</p>
    <?php if ($rows === []): ?>
        <p class="mb-0">No payments have been recorded for this facility.</p>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table align-middle desk-table">
                <thead>
                    <tr>
                        <th scope="col">Order</th>
                        <th scope="col">Date</th>
                        <th scope="col">Method</th>
                        <th scope="col">Amount</th>
                        <th scope="col">Status</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($rows as $row): ?>
                        <tr>
                            <td><a href="<?= e(url('clinic/order.php?id=' . (int) $row['order_id'])) ?>"><?= e(format_order_number((string) $row['order_ref'])) ?></a></td>
                            <td><?= e((string) $row['created_at']) ?></td>
                            <td><?= e(payment_provider_label((string) $row['provider'])) ?></td>
                            <td><?= e(format_money((string) $row['amount'], row_currency($row))) ?></td>
                            <td><span class="desk-badge desk-badge-<?= e(pharmacist_payment_tone((string) $row['status'])) ?>"><?= e(payment_status_label((string) $row['status'])) ?></span></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>
<?php require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
