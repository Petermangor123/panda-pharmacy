<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app-path.php';
require_once rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';

$admin = require_role('admin');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_verify($_POST['_csrf'] ?? null)) {
        flash('danger', 'The form expired. Submit it again.');
        redirect(url('admin/clinics.php'));
    }

    $userId = (int) ($_POST['user_id'] ?? 0);
    $action = (string) ($_POST['action'] ?? '');
    if ($action === 'approve') {
        $result = approve_clinic($userId, (int) $admin['user_id']);
    } elseif ($action === 'decline') {
        $result = decline_clinic($userId, (int) $admin['user_id'], (string) ($_POST['reason'] ?? ''));
    } else {
        $result = ['ok' => false, 'error' => 'Choose approve or decline.'];
    }

    flash($result['ok'] ? 'success' : 'danger', $result['ok'] ? $result['message'] : $result['error']);
    redirect(url('admin/clinics.php'));
}

$clinics = clinic_applications();
$pageTitle = 'Panda Pharmacy | Clinics';
$activeNav = 'admin';
require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'header.php';
?>
<div class="container py-4">
    <?php admin_nav('clinics'); ?>
    <h1 class="h3">Clinics</h1>
    <p>Approve a facility before it can place bulk orders. Declining a registration needs a reason. Suspending an approved facility is done on Accounts.</p>
    <?php if (!clinic_decision_storage_ready(db())): ?>
        <div class="alert alert-warning">Rejection reasons are not installed on this database yet. Decline stays closed until <code>database/migrate_clinic_rejection.sql</code> is applied. Approval still works. Nothing already stored is changed by this notice.</div>
    <?php endif; ?>
    <?php if ($clinics === []): ?>
        <div class="auth-card">
            <p class="mb-0">No clinic registrations are on file.</p>
        </div>
    <?php else: ?>
        <div class="table-responsive auth-card">
            <table class="table align-top mb-0 clinic-register">
                <thead>
                    <tr>
                        <th scope="col">Facility name</th>
                        <th scope="col">Registration number</th>
                        <th scope="col">Contact person</th>
                        <th scope="col">Email</th>
                        <th scope="col">Phone</th>
                        <th scope="col">Registration status</th>
                        <th scope="col">Approval date</th>
                        <th scope="col">Available actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($clinics as $clinic): ?>
                        <?php
                        $accountStatus = (string) $clinic['status'];
                        $approvedAt = $clinic['approved_at'] !== null ? (string) $clinic['approved_at'] : '';
                        $previouslyApproved = $approvedAt !== '';
                        if ($previouslyApproved && $accountStatus === 'active') {
                            $statusLabel = 'Approved';
                            $statusTone = 'ok';
                            $statusNote = 'Can sign in and place bulk orders.';
                        } elseif ($previouslyApproved && $accountStatus === 'suspended') {
                            $statusLabel = 'Suspended';
                            $statusTone = 'muted';
                            $statusNote = 'Previously approved. Sign-in and bulk orders are paused.';
                        } elseif ($accountStatus === 'rejected') {
                            $statusLabel = 'Rejected';
                            $statusTone = 'danger';
                            $statusNote = 'Registration was declined. This is not a suspension.';
                        } elseif ($accountStatus === 'pending') {
                            $statusLabel = 'Pending';
                            $statusTone = 'wait';
                            $statusNote = 'Waiting for an administrator decision.';
                        } else {
                            $statusLabel = account_status_label($accountStatus);
                            $statusTone = 'muted';
                            $statusNote = $previouslyApproved ? '' : 'Not approved for bulk orders.';
                        }
                        $phone = trim((string) ($clinic['phone'] ?? ''));
                        ?>
                        <tr>
                            <td>
                                <strong><?= e((string) $clinic['facility_name']) ?></strong>
                                <div class="small text-secondary"><?= e((string) $clinic['facility_type']) ?></div>
                            </td>
                            <td><?= e((string) $clinic['registration_no']) ?></td>
                            <td><?= e((string) $clinic['contact_person']) ?></td>
                            <td><?= e((string) $clinic['email']) ?></td>
                            <td><?= $phone === '' ? '—' : e($phone) ?></td>
                            <td>
                                <span class="ad-badge ad-badge-<?= e($statusTone) ?> clinic-state"><?= e($statusLabel) ?></span>
                                <?php if ($statusNote !== ''): ?>
                                    <div class="small clinic-note"><?= e($statusNote) ?></div>
                                <?php endif; ?>
                                <?php if ($accountStatus === 'rejected' && trim((string) ($clinic['declined_reason'] ?? '')) !== ''): ?>
                                    <div class="small clinic-note">Reason: <?= e((string) $clinic['declined_reason']) ?></div>
                                <?php endif; ?>
                            </td>
                            <td><?= $previouslyApproved ? e($approvedAt) : 'Not approved' ?></td>
                            <td>
                                <?php if ($previouslyApproved): ?>
                                    <p class="small clinic-note mb-2"><?= $accountStatus === 'suspended' ? 'Reactivate this approved facility from Accounts. Do not decline it here.' : 'Pause an approved facility from Accounts. Decline is only for a registration that has not been approved.' ?></p>
                                    <a class="btn btn-outline-success btn-sm" href="<?= e(url('admin/users.php')) ?>">Open Accounts</a>
                                <?php else: ?>
                                    <div class="clinic-actions">
                                        <form method="post" action="<?= e(url('admin/clinics.php')) ?>">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="user_id" value="<?= e((string) $clinic['user_id']) ?>">
                                            <button class="btn btn-success btn-sm" type="submit" name="action" value="approve">Approve</button>
                                        </form>
                                        <?php if ($accountStatus !== 'rejected' && clinic_decision_storage_ready(db())): ?>
                                            <form method="post" action="<?= e(url('admin/clinics.php')) ?>" class="d-flex flex-column gap-2">
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="user_id" value="<?= e((string) $clinic['user_id']) ?>">
                                                <label class="form-label small mb-0" for="decline-reason-<?= e((string) $clinic['user_id']) ?>">Rejection reason</label>
                                                <textarea class="form-control form-control-sm" id="decline-reason-<?= e((string) $clinic['user_id']) ?>" name="reason" rows="2" maxlength="500" required></textarea>
                                                <button class="btn btn-outline-danger btn-sm" type="submit" name="action" value="decline">Decline</button>
                                            </form>
                                        <?php endif; ?>
                                    </div>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>
<?php require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
