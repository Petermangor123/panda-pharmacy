<?php

declare(strict_types=1);

function clinic_decision_storage_ready(PDO $pdo): bool
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }

    $status = $pdo->prepare(
        'SELECT COLUMN_TYPE FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table_name AND COLUMN_NAME = :column_name'
    );
    $status->execute(['table_name' => panda_table_name('users'), 'column_name' => 'status']);
    $statusType = (string) $status->fetchColumn();
    $columns = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table_name
           AND COLUMN_NAME IN (\'declined_reason\', \'declined_at\', \'status_token_hash\', \'status_token_expires\')'
    );
    $columns->execute(['table_name' => panda_table_name('clinic_profiles')]);
    $ready = str_contains($statusType, 'rejected') && (int) $columns->fetchColumn() === 4;

    return $ready;
}

function clinic_decline_reason(string $reason): ?string
{
    $reason = clean_text($reason, 500);
    if (mb_strlen($reason) < 10) {
        return null;
    }

    return $reason;
}

function clinic_status_token(): array
{
    $token = bin2hex(random_bytes(32));

    return [
        'token' => $token,
        'hash' => hash('sha256', $token),
        'expires' => (new DateTimeImmutable('+90 days'))->format('Y-m-d H:i:s'),
    ];
}

function clinic_decision_notice(string $decision, string $reason = ''): array
{
    if ($decision === 'approved') {
        return [
            'Clinic registration approved',
            'This facility is approved. You can sign in and use the clinic portal. New prices are in Ghanaian cedis.',
        ];
    }

    $contact = pharmacy_contact();
    $prefix = 'Panda Pharmacy has not approved this facility registration. Reason: ';
    $suffix = ' For clarification, contact Panda Pharmacy at ' . $contact['address'] . ', on ' . $contact['phone'] . '. This does not promise another review or approval.';
    $room = 500 - mb_strlen($prefix) - mb_strlen($suffix);
    if ($room < 1) {
        $suffix = ' For clarification, contact Panda Pharmacy. This does not promise another review or approval.';
        $room = 500 - mb_strlen($prefix) - mb_strlen($suffix);
    }
    if (mb_strlen($reason) > $room) {
        $reason = rtrim(mb_substr($reason, 0, max(1, $room - 1))) . '…';
    }

    return [
        'Clinic registration was not approved',
        $prefix . $reason . $suffix,
    ];
}

function clinic_applications(): array
{
    $reasonColumns = clinic_decision_storage_ready(db())
        ? 'c.declined_reason, c.declined_at,'
        : 'NULL AS declined_reason, NULL AS declined_at,';

    return db()->query(
        'SELECT u.user_id, u.email, u.phone, u.status, u.created_at,
                c.clinic_id, c.facility_name, c.facility_type, c.registration_no,
                c.contact_person, c.address, c.approved_at, ' . $reasonColumns . '
                c.approved_by
         FROM ' . panda_table('clinic_profiles') . ' c
         INNER JOIN ' . panda_table('users') . ' u ON u.user_id = c.user_id
         ORDER BY (c.approved_at IS NULL) DESC, c.clinic_id DESC'
    )->fetchAll();
}

function approve_clinic(int $userId, int $adminId): array
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        if (active_admin_actor($pdo, $adminId) === null) {
            $pdo->rollBack();

            return ['ok' => false, 'error' => 'You cannot approve a facility from this account.'];
        }

        $statement = $pdo->prepare(
            'SELECT u.full_name, u.role, u.status, c.clinic_id, c.approved_at
             FROM ' . panda_table('users') . ' u
             INNER JOIN ' . panda_table('clinic_profiles') . ' c ON c.user_id = u.user_id
             WHERE u.user_id = :user_id
             FOR UPDATE'
        );
        $statement->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $statement->execute();
        $clinic = $statement->fetch();
        if ($clinic === false || $clinic['role'] !== 'clinic') {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'That account is not a clinic.'];
        }
        if ($clinic['approved_at'] !== null) {
            $pdo->commit();
            return ['ok' => true, 'message' => 'This facility is already approved.'];
        }
        if (!in_array($clinic['status'], ['pending', 'rejected', 'suspended'], true)) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'This facility cannot be approved from its current status.'];
        }

        $userUpdate = $pdo->prepare(
            'UPDATE ' . panda_table('users') . ' SET status = :status WHERE user_id = :user_id'
        );
        $userUpdate->bindValue(':status', 'active');
        $userUpdate->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $userUpdate->execute();

        $profileUpdate = $pdo->prepare(
            'UPDATE ' . panda_table('clinic_profiles') . '
             SET approved_at = NOW(), approved_by = :approved_by
             WHERE clinic_id = :clinic_id AND approved_at IS NULL'
        );
        $profileUpdate->bindValue(':approved_by', $adminId, PDO::PARAM_INT);
        $profileUpdate->bindValue(':clinic_id', (int) $clinic['clinic_id'], PDO::PARAM_INT);
        $profileUpdate->execute();
        if ($profileUpdate->rowCount() !== 1) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'The facility could not be approved.'];
        }

        record_management_event($pdo, [
            'action' => 'clinic_approved',
            'actor_user_id' => $adminId,
            'target_user_id' => $userId,
            'target_name' => (string) $clinic['full_name'],
            'previous' => ['status' => (string) $clinic['status']],
            'new' => ['status' => 'active'],
            'note' => 'Facility approved for bulk orders.',
        ]);
        if (clinic_decision_storage_ready($pdo)) {
            $extend = $pdo->prepare(
                'UPDATE ' . panda_table('clinic_profiles') . '
                 SET status_token_expires = DATE_ADD(NOW(), INTERVAL 90 DAY)
                 WHERE clinic_id = :clinic_id AND status_token_hash IS NOT NULL'
            );
            $extend->bindValue(':clinic_id', (int) $clinic['clinic_id'], PDO::PARAM_INT);
            $extend->execute();
        }
        [$noticeTitle, $noticeBody] = clinic_decision_notice('approved');
        clinic_account_notify($pdo, $userId, 'clinic-approved', $noticeTitle, $noticeBody);
        $pdo->commit();
        return ['ok' => true, 'message' => 'The facility is approved and can place bulk orders.'];
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

function decline_clinic(int $userId, int $adminId, string $reason): array
{
    $reason = clinic_decline_reason($reason) ?? '';
    if ($reason === '') {
        return ['ok' => false, 'error' => 'Enter a rejection reason of at least 10 characters.'];
    }

    $pdo = db();
    $pdo->beginTransaction();
    try {
        if (!clinic_decision_storage_ready($pdo)) {
            $pdo->rollBack();

            return ['ok' => false, 'error' => 'Clinic rejection is not installed on this database yet. Nothing was changed.'];
        }
        if (active_admin_actor($pdo, $adminId) === null) {
            $pdo->rollBack();

            return ['ok' => false, 'error' => 'You cannot decline a facility from this account.'];
        }

        $statement = $pdo->prepare(
            'SELECT u.full_name, u.role, u.status, c.clinic_id, c.approved_at
             FROM ' . panda_table('users') . ' u
             INNER JOIN ' . panda_table('clinic_profiles') . ' c ON c.user_id = u.user_id
             WHERE u.user_id = :user_id
             FOR UPDATE'
        );
        $statement->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $statement->execute();
        $clinic = $statement->fetch();
        if ($clinic === false || $clinic['role'] !== 'clinic') {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'That account is not a clinic.'];
        }
        if ($clinic['approved_at'] !== null) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'An approved facility is not declined from this page. Suspend it from Accounts if it should be paused.'];
        }
        if ((string) $clinic['status'] === 'rejected') {
            $pdo->commit();

            return ['ok' => true, 'message' => 'This facility registration is already declined.'];
        }

        $update = $pdo->prepare(
            'UPDATE ' . panda_table('users') . ' SET status = :status WHERE user_id = :user_id AND role = :role'
        );
        $update->bindValue(':status', 'rejected');
        $update->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $update->bindValue(':role', 'clinic');
        $update->execute();
        $profile = $pdo->prepare(
            'UPDATE ' . panda_table('clinic_profiles') . '
             SET declined_reason = :declined_reason, declined_at = NOW(),
                 status_token_expires = IF(status_token_hash IS NULL, status_token_expires, DATE_ADD(NOW(), INTERVAL 90 DAY))
             WHERE clinic_id = :clinic_id'
        );
        $profile->bindValue(':declined_reason', $reason);
        $profile->bindValue(':clinic_id', (int) $clinic['clinic_id'], PDO::PARAM_INT);
        $profile->execute();
        record_management_event($pdo, [
            'action' => 'clinic_declined',
            'actor_user_id' => $adminId,
            'target_user_id' => $userId,
            'target_name' => (string) $clinic['full_name'],
            'previous' => ['status' => (string) $clinic['status']],
            'new' => ['status' => 'rejected'],
            'note' => 'Facility registration declined.',
        ]);
        [$noticeTitle, $noticeBody] = clinic_decision_notice('rejected', $reason);
        clinic_account_notify($pdo, $userId, 'clinic-declined', $noticeTitle, $noticeBody);
        $pdo->commit();

        return ['ok' => true, 'message' => 'The facility was declined. It cannot sign in or place orders.'];
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

function clinic_registration_status(string $token): ?array
{
    $token = strtolower(trim($token));
    if (preg_match('/^[a-f0-9]{64}$/', $token) !== 1 || !clinic_decision_storage_ready(db())) {
        return null;
    }

    $statement = db()->prepare(
        'SELECT c.facility_name, u.status, c.declined_reason, c.approved_at
         FROM ' . panda_table('clinic_profiles') . ' c
         INNER JOIN ' . panda_table('users') . ' u ON u.user_id = c.user_id
         WHERE c.status_token_hash = :token_hash
           AND c.status_token_expires IS NOT NULL
           AND c.status_token_expires > NOW()'
    );
    $statement->bindValue(':token_hash', hash('sha256', $token));
    $statement->execute();
    $row = $statement->fetch();
    if ($row === false) {
        return null;
    }

    $status = (string) $row['status'];
    if ($status === 'active' && $row['approved_at'] !== null) {
        $state = 'approved';
    } elseif ($status === 'rejected') {
        $state = 'rejected';
    } elseif ($status === 'suspended') {
        $state = 'suspended';
    } else {
        $state = 'pending';
    }

    return [
        'facility_name' => (string) $row['facility_name'],
        'state' => $state,
        'declined_reason' => $state === 'rejected' ? (string) ($row['declined_reason'] ?? '') : '',
    ];
}

function clinic_facility_types(): array
{
    return ['Clinic', 'Hospital', 'Health centre', 'Dispensary'];
}

function clinic_profile_form_values(array $user, array $input = []): array
{
    $source = $input === [] ? [
        'facility_name' => $user['facility_name'] ?? '',
        'facility_type' => $user['facility_type'] ?? '',
        'registration_no' => $user['registration_no'] ?? '',
        'contact_person' => $user['contact_person'] ?? '',
        'phone' => $user['phone'] ?? '',
        'email' => $user['email'] ?? '',
        'address' => $user['clinic_address'] ?? '',
        'delivery_address' => '',
        'preferred_address_id' => '',
    ] : $input;

    return [
        'facility_name' => clean_text($source['facility_name'] ?? '', 180),
        'facility_type' => clean_text($source['facility_type'] ?? '', 80),
        'registration_no' => clean_text($source['registration_no'] ?? '', 80),
        'contact_person' => clean_text($source['contact_person'] ?? '', 150),
        'phone' => presented_phone((string) ($source['phone'] ?? '')),
        'email' => strtolower(clean_text($source['email'] ?? '', 190)),
        'address' => clean_text($source['address'] ?? '', 255, false),
        'delivery_address' => clean_text($source['delivery_address'] ?? '', 255, false),
        'preferred_address_id' => clean_text($source['preferred_address_id'] ?? '', 20),
    ];
}

function update_own_clinic_profile(array $user, array $input): array
{
    $userId = (int) ($user['user_id'] ?? 0);
    $values = clinic_profile_form_values($user, $input);
    $errors = [];

    if ($values['facility_name'] === '' || mb_strlen($values['facility_name']) < 2) {
        $errors['facility_name'] = 'Enter the facility name.';
    }
    if (!in_array($values['facility_type'], clinic_facility_types(), true)) {
        $errors['facility_type'] = 'Choose a facility type.';
    }
    if (preg_match('/^[A-Za-z0-9][A-Za-z0-9\/-]{2,79}$/', $values['registration_no']) !== 1) {
        $errors['registration_no'] = 'Enter the facility registration number.';
    }
    if ($values['contact_person'] === '' || mb_strlen($values['contact_person']) < 2 || preg_match("/^[\\p{L}\\s.'-]+$/u", $values['contact_person']) !== 1) {
        $errors['contact_person'] = 'Enter the contact name using letters, spaces, apostrophes, or hyphens.';
    }
    if (trim((string) $values['phone']) === '') {
        $values['phone'] = (string) ($user['phone'] ?? '');
    } else {
        $storedPhone = contact_phone_for_order((string) $values['phone']);
        if ($storedPhone === null) {
            $errors['phone'] = phone_field_message();
        } else {
            $values['phone'] = $storedPhone;
        }
    }
    if (!filter_var($values['email'], FILTER_VALIDATE_EMAIL)) {
        $errors['email'] = 'Enter a valid email address.';
    }
    $address = trim($values['address']);
    if (mb_strlen($address) < 8 || preg_match('/\p{L}/u', $address) !== 1) {
        $errors['address'] = 'Enter a street or area and the town.';
    }
    $delivery = trim($values['delivery_address']);
    if ($delivery !== '' && (mb_strlen($delivery) < 8 || preg_match('/\p{L}/u', $delivery) !== 1)) {
        $errors['delivery_address'] = 'Enter a street or area and the town, or leave this blank to keep the current delivery address.';
    }
    $preferredId = ctype_digit($values['preferred_address_id']) ? (int) $values['preferred_address_id'] : 0;
    if ($values['preferred_address_id'] !== '' && $preferredId < 1) {
        $errors['preferred_address_id'] = 'Choose one of this facility’s saved addresses.';
    }
    if ($errors !== []) {
        return ['ok' => false, 'errors' => $errors, 'values' => $values];
    }

    $pdo = db();
    $pdo->beginTransaction();
    try {
        $locked = $pdo->prepare(
            'SELECT u.role, u.status, c.clinic_id, c.approved_at
             FROM ' . panda_table('users') . ' u
             INNER JOIN ' . panda_table('clinic_profiles') . ' c ON c.user_id = u.user_id
             WHERE u.user_id = :user_id
             FOR UPDATE'
        );
        $locked->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $locked->execute();
        $clinic = $locked->fetch();
        if ($clinic === false || $clinic['role'] !== 'clinic' || $clinic['status'] !== 'active' || $clinic['approved_at'] === null) {
            $pdo->rollBack();
            return ['ok' => false, 'errors' => ['form' => 'This facility cannot update its profile.'], 'values' => $values];
        }

        $emailTaken = $pdo->prepare(
            'SELECT user_id FROM ' . panda_table('users') . ' WHERE email = :email AND user_id <> :user_id LIMIT 1'
        );
        $emailTaken->bindValue(':email', $values['email']);
        $emailTaken->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $emailTaken->execute();
        if ($emailTaken->fetch() !== false) {
            $errors['email'] = 'That email address is already in use.';
        }

        $registrationTaken = $pdo->prepare(
            'SELECT clinic_id FROM ' . panda_table('clinic_profiles') . ' WHERE registration_no = :registration_no AND user_id <> :user_id LIMIT 1'
        );
        $registrationTaken->bindValue(':registration_no', $values['registration_no']);
        $registrationTaken->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $registrationTaken->execute();
        if ($registrationTaken->fetch() !== false) {
            $errors['registration_no'] = 'That registration number is already registered to another facility.';
        }
        if ($errors !== []) {
            $pdo->rollBack();
            return ['ok' => false, 'errors' => $errors, 'values' => $values];
        }

        if ($delivery === '' && $preferredId > 0 && find_own_address($userId, $preferredId) === null) {
            $pdo->rollBack();
            return ['ok' => false, 'errors' => ['preferred_address_id' => 'Choose one of this facility’s saved addresses.'], 'values' => $values];
        }

        $profile = $pdo->prepare(
            'UPDATE ' . panda_table('clinic_profiles') . '
             SET facility_name = :facility_name, facility_type = :facility_type,
                 registration_no = :registration_no, contact_person = :contact_person, address = :address
             WHERE user_id = :user_id'
        );
        $profile->bindValue(':facility_name', $values['facility_name']);
        $profile->bindValue(':facility_type', $values['facility_type']);
        $profile->bindValue(':registration_no', $values['registration_no']);
        $profile->bindValue(':contact_person', $values['contact_person']);
        $profile->bindValue(':address', $address);
        $profile->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $profile->execute();

        $account = $pdo->prepare(
            'UPDATE ' . panda_table('users') . '
             SET full_name = :full_name, email = :email, phone = :phone
             WHERE user_id = :user_id AND role = :role AND status = :status'
        );
        $account->bindValue(':full_name', $values['contact_person']);
        $account->bindValue(':email', $values['email']);
        $account->bindValue(':phone', $values['phone']);
        $account->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $account->bindValue(':role', 'clinic');
        $account->bindValue(':status', 'active');
        $account->execute();

        if ($delivery !== '') {
            $clear = $pdo->prepare('UPDATE ' . panda_table('customer_addresses') . ' SET is_default = 0 WHERE user_id = :user_id');
            $clear->bindValue(':user_id', $userId, PDO::PARAM_INT);
            $clear->execute();
            $insert = $pdo->prepare(
                'INSERT INTO ' . panda_table('customer_addresses') . ' (user_id, label, recipient_name, phone, address_line, is_default)
                 VALUES (:user_id, :label, :recipient_name, :phone, :address_line, 1)'
            );
            $insert->bindValue(':user_id', $userId, PDO::PARAM_INT);
            $insert->bindValue(':label', 'Preferred delivery');
            $insert->bindValue(':recipient_name', $values['contact_person']);
            $insert->bindValue(':phone', $values['phone']);
            $insert->bindValue(':address_line', $delivery);
            $insert->execute();
        } elseif ($preferredId > 0) {
            $clear = $pdo->prepare('UPDATE ' . panda_table('customer_addresses') . ' SET is_default = 0 WHERE user_id = :user_id');
            $clear->bindValue(':user_id', $userId, PDO::PARAM_INT);
            $clear->execute();
            $prefer = $pdo->prepare(
                'UPDATE ' . panda_table('customer_addresses') . ' SET is_default = 1 WHERE address_id = :address_id AND user_id = :user_id'
            );
            $prefer->bindValue(':address_id', $preferredId, PDO::PARAM_INT);
            $prefer->bindValue(':user_id', $userId, PDO::PARAM_INT);
            $prefer->execute();
            if ($prefer->rowCount() !== 1) {
                $pdo->rollBack();
                return ['ok' => false, 'errors' => ['preferred_address_id' => 'Choose one of this facility’s saved addresses.'], 'values' => $values];
            }
        }

        $pdo->commit();
        current_user(true);

        return ['ok' => true];
    } catch (PDOException $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $driverCode = (int) ($exception->errorInfo[1] ?? 0);
        $detail = $exception->getMessage();
        if (($exception->errorInfo[0] ?? '') === '23000' && $driverCode === 1062) {
            if (str_contains($detail, 'email')) {
                $errors['email'] = 'That email address is already in use.';
            } elseif (str_contains($detail, 'registration')) {
                $errors['registration_no'] = 'That registration number is already registered to another facility.';
            } else {
                $errors['form'] = 'Those details are already in use. Check the email and registration number.';
            }

            return ['ok' => false, 'errors' => $errors, 'values' => $values];
        }
        error_log('Clinic profile update failed.');

        return ['ok' => false, 'errors' => ['form' => 'The profile could not be saved. Try again.'], 'values' => $values];
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Clinic profile update failed.');

        return ['ok' => false, 'errors' => ['form' => 'The profile could not be saved. Try again.'], 'values' => $values];
    }
}

function require_approved_clinic(): array
{
    $user = require_role('clinic');
    if (!can_order($user)) {
        render_forbidden('This account cannot place orders. A clinic can order only after an administrator has approved it.');
    }

    return $user;
}

function clinic_dashboard_stats(int $userId): array
{
    $statement = db()->prepare(
        'SELECT
            COUNT(*) AS total_orders,
            SUM(order_status IN (\'pending_prescription\', \'confirmed\', \'processing\', \'ready\', \'out_for_delivery\')) AS pending_orders,
            SUM(order_status = \'awaiting_payment\') AS awaiting_payment,
            SUM(order_status = \'completed\') AS completed_orders
         FROM ' . panda_table('orders') . '
         WHERE user_id = :user_id AND order_type = \'clinic_bulk\''
    );
    $statement->bindValue(':user_id', $userId, PDO::PARAM_INT);
    $statement->execute();
    $row = $statement->fetch() ?: [];

    return [
        'total_orders' => (int) ($row['total_orders'] ?? 0),
        'pending_orders' => (int) ($row['pending_orders'] ?? 0),
        'awaiting_payment' => (int) ($row['awaiting_payment'] ?? 0),
        'completed_orders' => (int) ($row['completed_orders'] ?? 0),
        'verified_payments' => clinic_verified_payment_total($userId, 'GHS'),
        'verified_payments_ssp' => clinic_verified_payment_total($userId, 'SSP'),
    ];
}

function clinic_verified_payment_total(int $userId, string $currency = 'GHS'): string
{
    $pdo = db();
    if (!payment_audit_ready($pdo)) {
        return '0.00';
    }
    if (!in_array($currency, ['GHS', 'SSP'], true)) {
        $currency = 'GHS';
    }

    $statement = $pdo->prepare(
        'SELECT p.amount, p.currency, p.provider, p.provider_reference, p.verified_by, p.confirmed_by, p.gateway_transaction_id
         FROM ' . panda_table('payments') . ' p
         INNER JOIN ' . panda_table('orders') . ' o ON o.order_id = p.order_id
         WHERE o.user_id = :user_id AND o.order_type = \'clinic_bulk\' AND p.status = \'paid\' AND p.currency = :currency'
    );
    $statement->bindValue(':user_id', $userId, PDO::PARAM_INT);
    $statement->bindValue(':currency', $currency);
    $statement->execute();
    $cents = 0;
    foreach ($statement->fetchAll() as $payment) {
        if (!payment_verification_reference_ok($payment)) {
            continue;
        }
        $amount = ssp_cents((string) $payment['amount']);
        if ($amount !== null && $amount > 0) {
            $cents += $amount;
        }
    }

    return cents_to_ssp($cents);
}

function clinic_orders(int $userId, string $scope = 'all'): array
{
    $sql = 'SELECT o.order_id, o.order_ref, o.created_at, o.total, o.currency, o.payment_status, o.order_status, o.fulfilment,
                   (SELECT COUNT(*) FROM ' . panda_table('order_items') . ' oi WHERE oi.order_id = o.order_id) AS item_count
            FROM ' . panda_table('orders') . ' o
            WHERE o.user_id = :user_id AND o.order_type = \'clinic_bulk\'';
    if ($scope === 'open') {
        $sql .= ' AND o.order_status NOT IN (\'completed\', \'cancelled\', \'rejected\')';
    }
    $sql .= ' ORDER BY o.created_at DESC, o.order_id DESC';
    $statement = db()->prepare($sql);
    $statement->bindValue(':user_id', $userId, PDO::PARAM_INT);
    $statement->execute();

    return $statement->fetchAll();
}

function clinic_prescription_rows(int $userId): array
{
    $statement = db()->prepare(
        'SELECT p.prescription_id, p.status, p.original_name, p.submission_kind, p.medicine_text, p.uploaded_at, p.reviewed_at,
                o.order_id, o.order_ref, o.order_status
         FROM ' . panda_table('prescriptions') . ' p
         INNER JOIN ' . panda_table('orders') . ' o ON o.order_id = p.order_id
         WHERE o.user_id = :user_id AND o.order_type = \'clinic_bulk\'
         ORDER BY p.uploaded_at DESC, p.prescription_id DESC'
    );
    $statement->bindValue(':user_id', $userId, PDO::PARAM_INT);
    $statement->execute();

    return $statement->fetchAll();
}

function clinic_payment_rows(int $userId): array
{
    $statement = db()->prepare(
        'SELECT p.payment_id, p.provider, p.amount, p.currency, p.status, p.created_at, o.order_id, o.order_ref, o.currency AS order_currency
         FROM ' . panda_table('payments') . ' p
         INNER JOIN ' . panda_table('orders') . ' o ON o.order_id = p.order_id
         WHERE o.user_id = :user_id AND o.order_type = \'clinic_bulk\'
         ORDER BY p.created_at DESC, p.payment_id DESC'
    );
    $statement->bindValue(':user_id', $userId, PDO::PARAM_INT);
    $statement->execute();

    return $statement->fetchAll();
}

function clinic_recent_orders(int $userId, int $limit = 5): array
{
    $limit = max(1, min(20, $limit));
    $statement = db()->prepare(
        'SELECT order_id, order_ref, fulfilment, note, total, currency, order_status, created_at
         FROM ' . panda_table('orders') . '
         WHERE user_id = :user_id AND order_type = :order_type
         ORDER BY created_at DESC, order_id DESC
         LIMIT ' . $limit
    );
    $statement->bindValue(':user_id', $userId, PDO::PARAM_INT);
    $statement->bindValue(':order_type', 'clinic_bulk');
    $statement->execute();

    return $statement->fetchAll();
}
