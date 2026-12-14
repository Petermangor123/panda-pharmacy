<?php

declare(strict_types=1);

require_once __DIR__ . '/support/isolated_database.php';

if ((string) getenv('PANDA_DB_NAME') !== panda_isolated_database('panda_pharmacy_clinic_rejection_test')) {
    fwrite(STDERR, "Refusing to run: set PANDA_DB_NAME=" . panda_isolated_database('panda_pharmacy_clinic_rejection_test') . "\n");
    exit(1);
}

require_once dirname(__DIR__) . '/app/includes/bootstrap.php';
require_once __DIR__ . '/support/fixture_cleanup.php';
panda_install_fixture_cleanup(panda_isolated_database('panda_pharmacy_clinic_rejection_test'), [
    'emails' => [
        'clinic-admin@example.test',
        'clinic-pharmacist@example.test',
        'clinic-customer@example.test',
        'pending-clinic@example.test',
        'declined-clinic@example.test',
        'other-clinic@example.test',
    ],
]);

$failed = 0;

function check(string $name, bool $ok): void
{
    global $failed;
    echo ($ok ? 'PASS' : 'FAIL') . ' ' . $name . PHP_EOL;
    if (!$ok) {
        $failed++;
    }
}

function clinic_state(int $userId): array
{
    $statement = db()->prepare(
        'SELECT u.status, c.approved_at, c.declined_reason
         FROM ' . panda_table('users') . ' u
         INNER JOIN ' . panda_table('clinic_profiles') . ' c ON c.user_id = u.user_id
         WHERE u.user_id = :user_id'
    );
    $statement->execute(['user_id' => $userId]);
    $row = $statement->fetch();

    return is_array($row) ? $row : [];
}

function notice_count(int $userId, string $key): int
{
    $statement = db()->prepare(
        'SELECT COUNT(*) FROM ' . panda_table('customer_notifications') . ' WHERE user_id = :user_id AND event_key = :event_key'
    );
    $statement->execute(['user_id' => $userId, 'event_key' => $key]);

    return (int) $statement->fetchColumn();
}

function audit_count(int $userId, string $action): int
{
    $statement = db()->prepare(
        'SELECT COUNT(*) FROM ' . panda_table('management_audit_events') . ' WHERE target_user_id = :user_id AND action = :action'
    );
    $statement->execute(['user_id' => $userId, 'action' => $action]);

    return (int) $statement->fetchColumn();
}

db()->exec(
    "INSERT INTO " . panda_table('users') . " (full_name, email, password_hash, role, status) VALUES
     ('Clinic Admin', 'clinic-admin@example.test', 'hash', 'admin', 'active'),
     ('Clinic Pharmacist', 'clinic-pharmacist@example.test', 'hash', 'pharmacist', 'active'),
     ('Clinic Customer', 'clinic-customer@example.test', 'hash', 'customer', 'active')"
);
$adminId = (int) db()->query("SELECT user_id FROM " . panda_table('users') . " WHERE email = 'clinic-admin@example.test'")->fetchColumn();
$pharmacistId = (int) db()->query("SELECT user_id FROM " . panda_table('users') . " WHERE email = 'clinic-pharmacist@example.test'")->fetchColumn();
$customerId = (int) db()->query("SELECT user_id FROM " . panda_table('users') . " WHERE email = 'clinic-customer@example.test'")->fetchColumn();

$order = db()->prepare(
    'INSERT INTO ' . panda_table('orders') . ' (
        user_id, order_ref, order_type, fulfilment, contact_phone,
        subtotal, delivery_fee, total, payment_method, payment_status, order_status
     ) VALUES (
        :user_id, \'CL-KEEP\', \'customer\', \'collection\', \'0910000000\',
        \'10.00\', \'0.00\', \'10.00\', \'cash_on_collection\', \'paid\', \'completed\'
     )'
);
$order->execute(['user_id' => $customerId]);
$keptOrderId = (int) db()->lastInsertId();
db()->prepare(
    'INSERT INTO ' . panda_table('payments') . ' (order_id, provider, provider_reference, amount, currency, status, verified_by, confirmed_by)
     VALUES (:order_id, \'cash\', \'RCPT-CL-KEEP\', \'10.00\', \'SSP\', \'paid\', \'staff_receipt\', :actor)'
)->execute(['order_id' => $keptOrderId, 'actor' => $adminId]);
$ordersBefore = (int) db()->query('SELECT COUNT(*) FROM ' . panda_table('orders') . '')->fetchColumn();
$paymentsBefore = (int) db()->query('SELECT COUNT(*) FROM ' . panda_table('payments') . '')->fetchColumn();

$register = static function (string $email, string $name, string $registration) use ($adminId): array {
    unset($adminId);

    return register_clinic_account([
        'contact_person' => $name,
        'email' => $email,
        'phone' => '0913333333',
        'facility_name' => $name . ' Facility',
        'facility_type' => 'Clinic',
        'registration_no' => $registration,
        'address' => 'Hai Cinema, Juba',
    ], 'ClinicPass#1');
};

$pending = $register('pending-clinic@example.test', 'Pending Clinic', 'REJ-PENDING');
$pendingId = (int) ($pending['user_id'] ?? 0);
$pendingRow = clinic_state($pendingId);
$pendingLogin = attempt_login('pending-clinic@example.test', 'ClinicPass#1');
check(
    'a new clinic registration is pending and cannot sign in',
    ($pending['ok'] ?? false) === true
        && (string) ($pendingRow['status'] ?? '') === 'pending'
        && $pendingRow['approved_at'] === null
        && ($pendingLogin['ok'] ?? true) === false
        && is_string($pending['status_token'] ?? null)
        && strlen((string) $pending['status_token']) === 64
);

$approved = approve_clinic($pendingId, $adminId);
$approvedAgain = approve_clinic($pendingId, $adminId);
$approvedLogin = attempt_login('pending-clinic@example.test', 'ClinicPass#1');
$approvedUser = ($approvedLogin['ok'] ?? false) === true ? current_user() : null;
check(
    'an administrator can approve a pending clinic and it can use the clinic portal',
    ($approved['ok'] ?? false) === true
        && ($approvedAgain['ok'] ?? false) === true
        && (string) clinic_state($pendingId)['status'] === 'active'
        && clinic_state($pendingId)['approved_at'] !== null
        && ($approvedLogin['ok'] ?? false) === true
        && is_array($approvedUser)
        && (string) $approvedUser['role'] === 'clinic'
        && can_order($approvedUser) === true
        && notice_count($pendingId, 'clinic-approved') === 1
        && audit_count($pendingId, 'clinic_approved') === 1
);
destroy_session();

$declinedClinic = $register('declined-clinic@example.test', 'Declined Clinic', 'REJ-DECLINED');
$declinedId = (int) ($declinedClinic['user_id'] ?? 0);
$other = $register('other-clinic@example.test', 'Other Clinic', 'REJ-OTHER');
$otherId = (int) ($other['user_id'] ?? 0);
$empty = decline_clinic($declinedId, $adminId, '   ');
$short = decline_clinic($declinedId, $adminId, 'Too short');
check(
    'a clinic cannot be declined without a meaningful reason',
    ($empty['ok'] ?? true) === false
        && ($short['ok'] ?? true) === false
        && (string) clinic_state($declinedId)['status'] === 'pending'
        && audit_count($declinedId, 'clinic_declined') === 0
        && notice_count($declinedId, 'clinic-declined') === 0
);

$reason = 'The registration number could not be confirmed. <script>alert(1)</script>';
$declined = decline_clinic($declinedId, $adminId, $reason);
$declinedAgain = decline_clinic($declinedId, $adminId, 'A different reason that must not replace the first.');
$declinedRow = clinic_state($declinedId);
$declinedLogin = attempt_login('declined-clinic@example.test', 'ClinicPass#1');
$ownStatus = clinic_registration_status((string) $declinedClinic['status_token']);
$otherStatus = clinic_registration_status((string) $other['status_token']);
$missingStatus = clinic_registration_status('1234');
check(
    'a declined clinic stores one reason, cannot sign in, and can see only its own decision',
    ($declined['ok'] ?? false) === true
        && ($declinedAgain['ok'] ?? false) === true
        && (string) ($declinedRow['status'] ?? '') === 'rejected'
        && (string) ($declinedRow['declined_reason'] ?? '') === clean_text($reason, 500)
        && ($declinedLogin['ok'] ?? true) === false
        && is_array($ownStatus)
        && $ownStatus['state'] === 'rejected'
        && $ownStatus['declined_reason'] === clean_text($reason, 500)
        && is_array($otherStatus)
        && $otherStatus['facility_name'] !== $ownStatus['facility_name']
        && $otherStatus['declined_reason'] === ''
        && $missingStatus === null
        && notice_count($declinedId, 'clinic-declined') === 1
        && audit_count($declinedId, 'clinic_declined') === 1
        && e($ownStatus['declined_reason']) === htmlspecialchars($ownStatus['declined_reason'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
        && !str_contains(e($ownStatus['declined_reason']), '<script>')
);

$suspendTarget = $otherId;
$suspendApprove = approve_clinic($suspendTarget, $adminId);
$suspend = set_account_status($suspendTarget, 'suspended', $adminId);
$suspendRow = clinic_state($suspendTarget);
$suspendStatus = clinic_registration_status((string) $other['status_token']);
$rejectedStill = clinic_state($declinedId);
check(
    'a suspended approved clinic stays distinct from a rejected registration',
    ($suspendApprove['ok'] ?? false) === true
        && ($suspend['ok'] ?? false) === true
        && (string) ($suspendRow['status'] ?? '') === 'suspended'
        && $suspendRow['approved_at'] !== null
        && ($suspendRow['declined_reason'] ?? null) === null
        && is_array($suspendStatus)
        && $suspendStatus['state'] === 'suspended'
        && (string) ($rejectedStill['status'] ?? '') === 'rejected'
        && $rejectedStill['approved_at'] === null
);

$reactivateRejected = set_account_status($declinedId, 'active', $adminId);
$pharmacistDecline = decline_clinic($otherId, $pharmacistId, 'A pharmacist must not decline this facility.');
$customerApprove = approve_clinic($declinedId, $customerId);
check(
    'pharmacists, customers, and account reactivation cannot change a clinic decision',
    ($reactivateRejected['ok'] ?? true) === false
        && (string) clinic_state($declinedId)['status'] === 'rejected'
        && ($pharmacistDecline['ok'] ?? true) === false
        && (string) clinic_state($otherId)['status'] === 'suspended'
        && ($customerApprove['ok'] ?? true) === false
        && audit_count($declinedId, 'clinic_declined') === 1
        && audit_count($otherId, 'clinic_declined') === 0
);

$clinicsPage = (string) file_get_contents(dirname(__DIR__) . '/public/admin/clinics.php');
$statusPage = (string) file_get_contents(dirname(__DIR__) . '/public/clinic/status.php');
check(
    'the administrator form uses CSRF and the status page escapes clinic text',
    str_contains($clinicsPage, 'csrf_verify')
        && str_contains($clinicsPage, 'csrf_field()')
        && str_contains($statusPage, "e(\$status['declined_reason'])")
        && str_contains($statusPage, "e(\$status['facility_name'])")
        && str_contains((string) file_get_contents(dirname(__DIR__) . '/public/clinic/index.php'), 'require_approved_clinic()')
);

check(
    'existing orders and payments are unchanged',
    (int) db()->query('SELECT COUNT(*) FROM ' . panda_table('orders') . '')->fetchColumn() === $ordersBefore
        && (int) db()->query('SELECT COUNT(*) FROM ' . panda_table('payments') . '')->fetchColumn() === $paymentsBefore
        && (string) db()->query('SELECT order_status FROM ' . panda_table('orders') . ' WHERE order_id = ' . $keptOrderId)->fetchColumn() === 'completed'
);

$cancelCompleted = apply_order_status($keptOrderId, 'cancelled', $adminId, 'must not');
check(
    'completed-order protection still refuses cancellation',
    ($cancelCompleted['ok'] ?? true) === false
        && (string) db()->query('SELECT order_status FROM ' . panda_table('orders') . ' WHERE order_id = ' . $keptOrderId)->fetchColumn() === 'completed'
);

if ($failed > 0) {
    fwrite(STDERR, $failed . " check(s) failed\n");
    exit(1);
}

echo "ALL PASS\n";
