<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app-path.php';
require_once rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';

$status = clinic_registration_status((string) ($_GET['t'] ?? ''));
$contact = pharmacy_contact();
$pageTitle = 'Panda Pharmacy | Registration status';
$activeNav = '';
require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'header.php';
?>
<div class="container py-4">
    <div class="auth-card mx-auto" style="max-width: 40rem;">
        <h1 class="h3">Registration status</h1>
        <?php if ($status === null): ?>
            <p class="mb-0">This registration link is not valid or has expired. Contact Panda Pharmacy at <?= e($contact['address']) ?>, on <?= e($contact['phone']) ?>. The pharmacy cannot look up a registration from an email address or facility name on this page.</p>
        <?php else: ?>
            <p><strong>Facility:</strong> <?= e($status['facility_name']) ?></p>
            <?php if ($status['state'] === 'approved'): ?>
                <p>This facility is approved. You can sign in and use the clinic portal.</p>
                <a class="btn btn-success" href="<?= e(url('login.php')) ?>">Sign in</a>
            <?php elseif ($status['state'] === 'rejected'): ?>
                <p>Panda Pharmacy has not approved this facility registration.</p>
                <?php if ($status['declined_reason'] !== ''): ?>
                    <p><strong>Reason:</strong> <?= e($status['declined_reason']) ?></p>
                <?php endif; ?>
                <p class="mb-0">If you need clarification, contact Panda Pharmacy at <?= e($contact['address']) ?>, on <?= e($contact['phone']) ?>. This decision does not promise another review or approval.</p>
            <?php elseif ($status['state'] === 'suspended'): ?>
                <p class="mb-0">This facility was approved and is temporarily suspended. It cannot sign in or place orders. Contact Panda Pharmacy at <?= e($contact['address']) ?>, on <?= e($contact['phone']) ?>.</p>
            <?php else: ?>
                <p class="mb-0">This registration is waiting for review. The facility cannot sign in until an administrator approves it.</p>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</div>
<?php require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
