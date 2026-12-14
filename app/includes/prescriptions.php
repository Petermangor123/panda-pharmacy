<?php

declare(strict_types=1);

function prescriptions_directory(): string
{
    $fallback = panda_app_directory() . DIRECTORY_SEPARATOR . 'private_uploads' . DIRECTORY_SEPARATOR . 'prescriptions';

    return panda_private_directory((string) config('uploads.prescriptions_dir', ''), $fallback);
}

function prescription_status_label(string $status): string
{
    return match ($status) {
        'pending' => 'Waiting for pharmacist review',
        'approved' => 'Approved',
        'rejected' => 'Rejected',
        'info_requested' => 'More information requested',
        default => ucfirst(str_replace('_', ' ', $status)),
    };
}

function prescription_submission_label(array $row): string
{
    if ((string) ($row['submission_kind'] ?? 'document') === 'written') {
        $medicine = trim((string) ($row['medicine_text'] ?? ''));

        return $medicine !== '' ? 'Written details · ' . $medicine : 'Written prescription details';
    }

    $name = trim((string) ($row['original_name'] ?? ''));

    return $name !== '' ? $name : 'Prescription document';
}

function prescription_has_file(array $row): bool
{
    return trim((string) ($row['file_path'] ?? '')) !== '';
}

function prescription_checkout_note(array $row): string
{
    if ((string) ($row['submission_kind'] ?? '') !== 'written') {
        return '';
    }
    if (trim((string) ($row['doctor_name'] ?? '')) !== '' || trim((string) ($row['medicine_text'] ?? '')) !== '') {
        return '';
    }

    return trim((string) ($row['instructions'] ?? ''));
}

function order_has_prescription_submission(PDO $pdo, int $orderId): bool
{
    $statement = $pdo->prepare(
        'SELECT COUNT(*)
         FROM ' . panda_table('prescriptions') . '
         WHERE order_id = :order_id
           AND (
                (instructions IS NOT NULL AND TRIM(instructions) <> \'\')
                OR (medicine_text IS NOT NULL AND TRIM(medicine_text) <> \'\')
                OR (file_path IS NOT NULL AND TRIM(file_path) <> \'\')
           )'
    );
    $statement->bindValue(':order_id', $orderId, PDO::PARAM_INT);
    $statement->execute();

    return (int) $statement->fetchColumn() > 0;
}

function order_prescription_rows(int $orderId): array
{
    $statement = db()->prepare(
        'SELECT prescription_id, order_id, uploaded_by, reviewed_by, file_path, original_name,
                submission_kind, doctor_name, facility_name, prescribed_on, medicine_text,
                strength_dosage, frequency_duration, instructions,
                status, review_note, uploaded_at, reviewed_at
         FROM ' . panda_table('prescriptions') . '
         WHERE order_id = :order_id
         ORDER BY uploaded_at DESC, prescription_id DESC'
    );
    $statement->bindValue(':order_id', $orderId, PDO::PARAM_INT);
    $statement->execute();

    return $statement->fetchAll();
}

function prescription_blocks_confirmation(PDO $pdo, int $orderId): ?string
{
    $required = $pdo->prepare(
        'SELECT COUNT(*)
         FROM ' . panda_table('order_items') . ' oi
         INNER JOIN ' . panda_table('products') . ' p ON p.product_id = oi.product_id
         WHERE oi.order_id = :order_id AND p.requires_prescription = 1'
    );
    $required->bindValue(':order_id', $orderId, PDO::PARAM_INT);
    $required->execute();
    if ((int) $required->fetchColumn() < 1) {
        return null;
    }

    $rows = $pdo->prepare(
        'SELECT status FROM ' . panda_table('prescriptions') . ' WHERE order_id = :order_id'
    );
    $rows->bindValue(':order_id', $orderId, PDO::PARAM_INT);
    $rows->execute();
    $approved = false;
    $pending = false;
    foreach ($rows as $row) {
        if ($row['status'] === 'approved') {
            $approved = true;
        }
        if (in_array($row['status'], ['pending', 'info_requested'], true)) {
            $pending = true;
        }
    }

    if ($pending || !$approved) {
        return 'An approved prescription is required before this order can be confirmed. Stock was not changed.';
    }

    return null;
}

function attach_prescription(int $orderId, int $userId, array $file, bool $asGuest = false): array
{
    return submit_customer_prescription($orderId, $userId, 'document', [], $file, $asGuest);
}

function submit_customer_prescription(int $orderId, int $userId, string $mode, array $input, array $file, bool $asGuest = false): array
{
    if (!in_array($mode, ['document', 'written'], true)) {
        return ['ok' => false, 'error' => 'Choose how to send the prescription.'];
    }
    if ($asGuest && guest_granted_order_id() !== $orderId) {
        return ['ok' => false, 'error' => 'Open the order with its access code before sending a prescription.'];
    }

    $details = [
        'doctor_name' => clean_text($input['doctor_name'] ?? '', 150),
        'facility_name' => clean_text($input['facility_name'] ?? '', 180),
        'prescribed_on' => clean_text($input['prescribed_on'] ?? '', 10),
        'medicine_text' => clean_text($input['medicine_name'] ?? '', 255),
        'strength_dosage' => clean_text($input['strength_dosage'] ?? '', 180),
        'frequency_duration' => clean_text($input['frequency_duration'] ?? '', 180),
        'instructions' => clean_text($input['instructions'] ?? '', 1000, false),
    ];
    if ($mode === 'written') {
        $problems = written_prescription_errors($details);
        if ($problems !== []) {
            return ['ok' => false, 'error' => $problems[0]];
        }
    }

    $errorCode = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
    $stored = null;
    if ($mode === 'document' || $errorCode !== UPLOAD_ERR_NO_FILE) {
        $uploaded = store_prescription_upload($file);
        if ($uploaded['ok'] !== true) {
            return $uploaded;
        }
        $stored = $uploaded;
    }

    $pdo = db();
    $pdo->beginTransaction();
    $replaced = null;
    try {
        $saved = save_customer_prescription($pdo, $orderId, $userId, $asGuest, $mode, $details, $stored);
        if ($saved['ok'] !== true) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($stored !== null) {
                delete_prescription_file((string) $stored['filename']);
            }

            return $saved;
        }
        $pdo->commit();
        $replaced = $saved['replaced'] ?? null;
        if (is_string($replaced) && $replaced !== '' && ($stored === null || $replaced !== (string) $stored['filename'])) {
            delete_prescription_file($replaced);
        }

        return ['ok' => true, 'message' => (string) $saved['message']];
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($stored !== null) {
            delete_prescription_file((string) $stored['filename']);
        }
        throw $exception;
    }
}

// AI offered suggestions for these field checks.
function written_prescription_errors(array $details): array
{
    $errors = [];
    if (mb_strlen($details['doctor_name']) < 2 || preg_match("/^[\\p{L}\\s.'-]+$/u", $details['doctor_name']) !== 1) {
        $errors[] = 'Enter the doctor\'s name using letters.';
    }
    if (mb_strlen($details['facility_name']) < 2) {
        $errors[] = 'Enter the hospital or clinic name.';
    }
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $details['prescribed_on']);
    $dateErrors = DateTimeImmutable::getLastErrors();
    $invalidDate = !$date instanceof DateTimeImmutable
        || (is_array($dateErrors) && (($dateErrors['warning_count'] ?? 0) > 0 || ($dateErrors['error_count'] ?? 0) > 0));
    if ($invalidDate) {
        $errors[] = 'Enter the prescription date.';
    } else {
        $today = new DateTimeImmutable('today');
        if ($date > $today) {
            $errors[] = 'The prescription date cannot be in the future.';
        } elseif ($date < $today->modify('-2 years')) {
            $errors[] = 'Enter a prescription date from the last two years.';
        }
    }
    if (mb_strlen($details['medicine_text']) < 2) {
        $errors[] = 'Enter the prescribed medicine.';
    }
    if (mb_strlen($details['strength_dosage']) < 2) {
        $errors[] = 'Enter the strength and dosage.';
    }
    if (mb_strlen($details['frequency_duration']) < 2) {
        $errors[] = 'Enter how often and for how long the medicine is to be taken.';
    }

    return $errors;
}

function save_customer_prescription(PDO $pdo, int $orderId, int $userId, bool $asGuest, string $mode, array $details, ?array $stored): array
{
    $order = $pdo->prepare(
        'SELECT user_id, order_status FROM ' . panda_table('orders') . ' WHERE order_id = :order_id FOR UPDATE'
    );
    $order->bindValue(':order_id', $orderId, PDO::PARAM_INT);
    $order->execute();
    $row = $order->fetch();
    $ownsOrder = $asGuest
        ? ($row !== false && $row['user_id'] === null)
        : ($row !== false && (int) $row['user_id'] === $userId);
    if (!$ownsOrder) {
        return ['ok' => false, 'error' => 'That order is not on this account.'];
    }
    $needsPrescription = $pdo->prepare(
        'SELECT COUNT(*)
         FROM ' . panda_table('order_items') . ' oi
         INNER JOIN ' . panda_table('products') . ' p ON p.product_id = oi.product_id
         WHERE oi.order_id = :order_id AND p.requires_prescription = 1'
    );
    $needsPrescription->bindValue(':order_id', $orderId, PDO::PARAM_INT);
    $needsPrescription->execute();
    if ((int) $needsPrescription->fetchColumn() < 1) {
        return ['ok' => false, 'error' => 'This order does not contain a medicine that needs a prescription.'];
    }
    if ($row['order_status'] !== 'pending_prescription') {
        return ['ok' => false, 'error' => 'A prescription can be changed only while the order is waiting for review.'];
    }

    $approved = $pdo->prepare(
        "SELECT prescription_id FROM " . panda_table('prescriptions') . " WHERE order_id = :order_id AND status = 'approved' LIMIT 1"
    );
    $approved->bindValue(':order_id', $orderId, PDO::PARAM_INT);
    $approved->execute();
    if ($approved->fetch() !== false) {
        return ['ok' => false, 'error' => 'This order already has an approved prescription.'];
    }

    $pending = $pdo->prepare(
        "SELECT prescription_id, file_path, original_name, status
         FROM " . panda_table('prescriptions') . "
         WHERE order_id = :order_id AND status IN ('pending', 'info_requested')
         LIMIT 1 FOR UPDATE"
    );
    $pending->bindValue(':order_id', $orderId, PDO::PARAM_INT);
    $pending->execute();
    $existing = $pending->fetch();
    $filePath = $stored !== null ? (string) $stored['filename'] : null;
    $originalName = $stored !== null ? (string) $stored['original_name'] : null;
    if ($mode === 'written' && $stored === null && $existing !== false && trim((string) ($existing['file_path'] ?? '')) !== '') {
        $filePath = (string) $existing['file_path'];
        $originalName = (string) ($existing['original_name'] ?? '');
    }
    $wasInfo = $existing !== false && (string) $existing['status'] === 'info_requested';
    $replaced = null;
    if ($existing !== false && $stored !== null && trim((string) ($existing['file_path'] ?? '')) !== '' && (string) $existing['file_path'] !== (string) $stored['filename']) {
        $replaced = (string) $existing['file_path'];
    }

    if ($existing !== false) {
        $update = $pdo->prepare(
            'UPDATE ' . panda_table('prescriptions') . '
             SET file_path = :file_path, original_name = :original_name, submission_kind = :submission_kind,
                 doctor_name = :doctor_name, facility_name = :facility_name, prescribed_on = :prescribed_on,
                 medicine_text = :medicine_text, strength_dosage = :strength_dosage,
                 frequency_duration = :frequency_duration, instructions = :instructions,
                 status = \'pending\', review_note = NULL, reviewed_by = NULL, reviewed_at = NULL,
                 uploaded_at = CURRENT_TIMESTAMP
             WHERE prescription_id = :prescription_id'
        );
        bind_prescription_payload($update, $mode, $details, $filePath, $originalName);
        $update->bindValue(':prescription_id', (int) $existing['prescription_id'], PDO::PARAM_INT);
        $update->execute();
    } else {
        $insert = $pdo->prepare(
            'INSERT INTO ' . panda_table('prescriptions') . ' (
                order_id, uploaded_by, file_path, original_name, submission_kind,
                doctor_name, facility_name, prescribed_on, medicine_text, strength_dosage,
                frequency_duration, instructions, status
             ) VALUES (
                :order_id, :uploaded_by, :file_path, :original_name, :submission_kind,
                :doctor_name, :facility_name, :prescribed_on, :medicine_text, :strength_dosage,
                :frequency_duration, :instructions, \'pending\'
             )'
        );
        $insert->bindValue(':order_id', $orderId, PDO::PARAM_INT);
        if ($asGuest) {
            $insert->bindValue(':uploaded_by', null, PDO::PARAM_NULL);
        } else {
            $insert->bindValue(':uploaded_by', $userId, PDO::PARAM_INT);
        }
        bind_prescription_payload($insert, $mode, $details, $filePath, $originalName);
        $insert->execute();
    }

    if ($wasInfo) {
        $history = $pdo->prepare(
            'INSERT INTO ' . panda_table('order_status_history') . ' (order_id, changed_by, old_status, new_status, note)
             VALUES (:order_id, :changed_by, \'pending_prescription\', \'pending_prescription\', :note)'
        );
        $history->bindValue(':order_id', $orderId, PDO::PARAM_INT);
        if ($asGuest) {
            $history->bindValue(':changed_by', null, PDO::PARAM_NULL);
        } else {
            $history->bindValue(':changed_by', $userId, PDO::PARAM_INT);
        }
        $history->bindValue(':note', 'Prescription details were updated after a request for more information. Waiting for pharmacist review.');
        $history->execute();
    }

    if ($mode === 'written') {
        $message = 'The prescription details were sent. A pharmacist must verify them before this order can be paid. Written details are not a substitute for a valid prescription.';
    } else {
        $message = 'The prescription was uploaded and is waiting for review. Payment stays closed until a pharmacist approves it.';
    }
    if ($wasInfo) {
        $message = 'The prescription was updated and is waiting for pharmacist review again. Payment stays closed.';
    }

    return ['ok' => true, 'message' => $message, 'replaced' => $replaced];
}

function bind_prescription_payload(PDOStatement $statement, string $mode, array $details, ?string $filePath, ?string $originalName): void
{
    if ($filePath === null || $filePath === '') {
        $statement->bindValue(':file_path', null, PDO::PARAM_NULL);
        $statement->bindValue(':original_name', null, PDO::PARAM_NULL);
    } else {
        $statement->bindValue(':file_path', $filePath);
        if ($originalName === null || $originalName === '') {
            $statement->bindValue(':original_name', null, PDO::PARAM_NULL);
        } else {
            $statement->bindValue(':original_name', $originalName);
        }
    }
    $statement->bindValue(':submission_kind', $mode);
    if ($mode !== 'written') {
        $statement->bindValue(':doctor_name', null, PDO::PARAM_NULL);
        $statement->bindValue(':facility_name', null, PDO::PARAM_NULL);
        $statement->bindValue(':prescribed_on', null, PDO::PARAM_NULL);
        $statement->bindValue(':medicine_text', null, PDO::PARAM_NULL);
        $statement->bindValue(':strength_dosage', null, PDO::PARAM_NULL);
        $statement->bindValue(':frequency_duration', null, PDO::PARAM_NULL);
        $statement->bindValue(':instructions', null, PDO::PARAM_NULL);

        return;
    }
    $statement->bindValue(':doctor_name', $details['doctor_name']);
    $statement->bindValue(':facility_name', $details['facility_name']);
    $statement->bindValue(':prescribed_on', $details['prescribed_on']);
    $statement->bindValue(':medicine_text', $details['medicine_text']);
    $statement->bindValue(':strength_dosage', $details['strength_dosage']);
    $statement->bindValue(':frequency_duration', $details['frequency_duration']);
    if ($details['instructions'] === '') {
        $statement->bindValue(':instructions', null, PDO::PARAM_NULL);
    } else {
        $statement->bindValue(':instructions', $details['instructions']);
    }
}

function review_prescription(int $prescriptionId, string $decision, string $note, int $reviewerId): array
{
    if (!in_array($decision, ['approve', 'reject', 'request_info'], true)) {
        return ['ok' => false, 'error' => 'Choose approve, reject, or request additional information.'];
    }

    $note = clean_text($note, 1000, false);
    if ($decision === 'reject' && mb_strlen($note) < 5) {
        return ['ok' => false, 'error' => 'Enter a rejection reason of at least 5 characters.'];
    }
    if ($decision === 'request_info' && mb_strlen($note) < 5) {
        return ['ok' => false, 'error' => 'Enter what additional information is needed, using at least 5 characters.'];
    }

    $pdo = db();
    $pdo->beginTransaction();
    try {
        $statement = $pdo->prepare(
            'SELECT p.prescription_id, p.order_id, p.status, o.order_status, o.user_id, o.order_ref, o.fulfilment
             FROM ' . panda_table('prescriptions') . ' p
             INNER JOIN ' . panda_table('orders') . ' o ON o.order_id = p.order_id
             WHERE p.prescription_id = :prescription_id
             FOR UPDATE'
        );
        $statement->bindValue(':prescription_id', $prescriptionId, PDO::PARAM_INT);
        $statement->execute();
        $row = $statement->fetch();
        if ($row === false) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'That prescription was not found.'];
        }
        $reviewer = $pdo->prepare('SELECT role, status FROM ' . panda_table('users') . ' WHERE user_id = :user_id');
        $reviewer->bindValue(':user_id', $reviewerId, PDO::PARAM_INT);
        $reviewer->execute();
        $reviewerRow = $reviewer->fetch();
        if ($reviewerRow === false || (string) $reviewerRow['status'] !== 'active' || (string) $reviewerRow['role'] !== 'pharmacist') {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'Only a pharmacist can approve or reject a prescription.'];
        }
        if ($row['status'] !== 'pending') {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'This prescription has already been reviewed.'];
        }
        if ((string) $row['order_status'] !== 'pending_prescription') {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'This order is not waiting for a prescription review.'];
        }

        if ($decision === 'request_info') {
            $update = $pdo->prepare(
                'UPDATE ' . panda_table('prescriptions') . '
                 SET status = \'info_requested\', review_note = :review_note, reviewed_by = :reviewed_by, reviewed_at = NOW()
                 WHERE prescription_id = :prescription_id'
            );
            $update->bindValue(':review_note', $note);
            $update->bindValue(':reviewed_by', $reviewerId, PDO::PARAM_INT);
            $update->bindValue(':prescription_id', $prescriptionId, PDO::PARAM_INT);
            $update->execute();

            $historyNote = clean_text('More information was requested. Payment stays closed and reserved stock stays with this order. ' . $note, 255);
            $history = $pdo->prepare(
                'INSERT INTO ' . panda_table('order_status_history') . ' (order_id, changed_by, old_status, new_status, note)
                 VALUES (:order_id, :changed_by, \'pending_prescription\', \'pending_prescription\', :note)'
            );
            $history->bindValue(':order_id', (int) $row['order_id'], PDO::PARAM_INT);
            $history->bindValue(':changed_by', $reviewerId, PDO::PARAM_INT);
            $history->bindValue(':note', $historyNote);
            $history->execute();

            customer_notify(
                $pdo,
                (int) $row['user_id'],
                (int) $row['order_id'],
                'prescription:' . $prescriptionId . ':info:' . time(),
                'More information needed',
                'A pharmacist needs more information before the prescription for order ' . format_order_number((string) $row['order_ref']) . ' can be verified. ' . $note . ' Payment stays closed and reserved stock stays with this order. Written details are not a substitute for a valid prescription.'
            );
            $pdo->commit();

            return ['ok' => true, 'order_id' => (int) $row['order_id']];
        }

        $orderStatus = (string) $row['order_status'];
        $newOrderStatus = null;
        $historyNote = '';
        if ($decision === 'approve') {
            $status = 'approved';
            if ($orderStatus === 'pending_prescription') {
                $newOrderStatus = 'awaiting_payment';
                $historyNote = 'Prescription approved. Payment can proceed. Reserved stock stays on this order.';
            }
        } else {
            $status = 'rejected';
            if ($orderStatus === 'pending_prescription') {
                $restored = restore_order_stock($pdo, (int) $row['order_id'], $reviewerId);
                if ($restored['ok'] !== true) {
                    $pdo->rollBack();
                    return $restored;
                }
                $newOrderStatus = 'rejected';
                $historyNote = ($restored['restored'] ?? false) === true
                    ? 'Prescription rejected. Reserved stock was returned.'
                    : 'Prescription rejected. No stock had been reserved.';
                if ($note !== '') {
                    $historyNote .= ' Reason: ' . $note;
                }
            }
        }

        $update = $pdo->prepare(
            'UPDATE ' . panda_table('prescriptions') . '
             SET status = :status, review_note = :review_note, reviewed_by = :reviewed_by, reviewed_at = NOW()
             WHERE prescription_id = :prescription_id'
        );
        $update->bindValue(':status', $status);
        if ($note === '') {
            $update->bindValue(':review_note', null, PDO::PARAM_NULL);
        } else {
            $update->bindValue(':review_note', $note);
        }
        $update->bindValue(':reviewed_by', $reviewerId, PDO::PARAM_INT);
        $update->bindValue(':prescription_id', $prescriptionId, PDO::PARAM_INT);
        $update->execute();

        if ($newOrderStatus !== null) {
            $orderUpdate = $pdo->prepare('UPDATE ' . panda_table('orders') . ' SET order_status = :order_status WHERE order_id = :order_id');
            $orderUpdate->bindValue(':order_status', $newOrderStatus);
            $orderUpdate->bindValue(':order_id', (int) $row['order_id'], PDO::PARAM_INT);
            $orderUpdate->execute();

            $history = $pdo->prepare(
                'INSERT INTO ' . panda_table('order_status_history') . ' (order_id, changed_by, old_status, new_status, note)
                 VALUES (:order_id, :changed_by, :old_status, :new_status, :note)'
            );
            $history->bindValue(':order_id', (int) $row['order_id'], PDO::PARAM_INT);
            $history->bindValue(':changed_by', $reviewerId, PDO::PARAM_INT);
            $history->bindValue(':old_status', $orderStatus);
            $history->bindValue(':new_status', $newOrderStatus);
            $history->bindValue(':note', clean_text($historyNote, 255));
            $history->execute();
            [$statusTitle, $statusBody] = customer_status_message($newOrderStatus, (string) $row['order_ref'], (string) $row['fulfilment']);
            customer_notify(
                $pdo,
                (int) $row['user_id'],
                (int) $row['order_id'],
                'status:' . (int) $row['order_id'] . ':prescription:' . $prescriptionId,
                $statusTitle,
                $statusBody
            );
        }

        $decisionTitle = $decision === 'approve' ? 'Prescription approved' : 'Prescription rejected';
        $decisionBody = $decision === 'approve'
            ? 'The prescription for order ' . format_order_number((string) $row['order_ref']) . ' was approved. Payment can proceed. Reserved stock stays on the order. This notice stays in your account.'
            : 'The prescription for order ' . format_order_number((string) $row['order_ref']) . ' was rejected. ' . ($note !== '' ? $note . ' ' : '') . 'Reserved stock was returned when it had been held. This notice stays in your account.';
        customer_notify(
            $pdo,
            (int) $row['user_id'],
            (int) $row['order_id'],
            'prescription:' . $prescriptionId . ':' . $decision,
            $decisionTitle,
            $decisionBody
        );

        $pdo->commit();

        return ['ok' => true, 'order_id' => (int) $row['order_id']];
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

function prescription_for_download(int $prescriptionId, array $user): ?array
{
    $statement = db()->prepare(
        'SELECT p.prescription_id, p.file_path, p.original_name, p.uploaded_by, o.user_id
         FROM ' . panda_table('prescriptions') . ' p
         INNER JOIN ' . panda_table('orders') . ' o ON o.order_id = p.order_id
         WHERE p.prescription_id = :prescription_id'
    );
    $statement->bindValue(':prescription_id', $prescriptionId, PDO::PARAM_INT);
    $statement->execute();
    $row = $statement->fetch();
    if ($row === false) {
        return null;
    }

    $role = (string) ($user['role'] ?? '');
    $isStaff = $role === 'pharmacist' || $role === 'admin';
    $isOwner = (int) $row['user_id'] === (int) $user['user_id'];
    if (!$isStaff && !$isOwner) {
        return null;
    }

    $path = prescription_file_path((string) $row['file_path']);
    if ($path === null) {
        return null;
    }
    $row['absolute_path'] = $path;

    return $row;
}

function pharmacist_queue(?string $status = null): array
{
    $sql = 'SELECT p.prescription_id, p.status, p.uploaded_at, p.original_name, p.submission_kind, p.medicine_text, p.reviewed_at,
                   o.order_id, o.order_ref, o.order_status, o.fulfilment, o.contact_phone, ' . order_customer_name_sql() . ' AS full_name, u.email
            FROM ' . panda_table('prescriptions') . ' p
            INNER JOIN ' . panda_table('orders') . ' o ON o.order_id = p.order_id
            ' . order_customer_join();
    if (in_array($status, ['pending', 'approved', 'rejected', 'info_requested'], true)) {
        $sql .= ' WHERE p.status = :status';
    }
    $sql .= ' ORDER BY (p.status = \'pending\') DESC, (p.status = \'info_requested\') DESC, p.uploaded_at DESC, p.prescription_id DESC';
    $statement = db()->prepare($sql);
    if (in_array($status, ['pending', 'approved', 'rejected', 'info_requested'], true)) {
        $statement->bindValue(':status', $status);
    }
    $statement->execute();

    return $statement->fetchAll();
}

function prescription_status_counts(): array
{
    $counts = ['pending' => 0, 'approved' => 0, 'rejected' => 0, 'info_requested' => 0];
    foreach (db()->query('SELECT status, COUNT(*) AS total FROM ' . panda_table('prescriptions') . ' GROUP BY status') as $row) {
        $status = (string) $row['status'];
        if (isset($counts[$status])) {
            $counts[$status] = (int) $row['total'];
        }
    }

    return $counts;
}

function order_prescription_summary(int $orderId): ?array
{
    $statement = db()->prepare(
        'SELECT prescription_id, status, submission_kind, doctor_name, facility_name, prescribed_on,
                medicine_text, strength_dosage, frequency_duration, instructions, original_name, file_path,
                uploaded_at, reviewed_at, review_note
         FROM ' . panda_table('prescriptions') . '
         WHERE order_id = :order_id
         ORDER BY prescription_id DESC
         LIMIT 1'
    );
    $statement->bindValue(':order_id', $orderId, PDO::PARAM_INT);
    $statement->execute();
    $row = $statement->fetch();

    return $row === false ? null : $row;
}

function find_prescription_review(int $prescriptionId): ?array
{
    $statement = db()->prepare(
        'SELECT p.prescription_id, p.order_id, p.status, p.original_name, p.file_path, p.submission_kind,
                p.doctor_name, p.facility_name, p.prescribed_on, p.medicine_text, p.strength_dosage,
                p.frequency_duration, p.instructions, p.review_note, p.uploaded_at, p.reviewed_at,
                o.order_ref, o.order_status, o.fulfilment, o.payment_status, o.total, o.currency, o.contact_phone, o.user_id,
                ' . order_customer_name_sql() . ' AS full_name, u.email
         FROM ' . panda_table('prescriptions') . ' p
         INNER JOIN ' . panda_table('orders') . ' o ON o.order_id = p.order_id
         ' . order_customer_join() . '
         WHERE p.prescription_id = :prescription_id'
    );
    $statement->bindValue(':prescription_id', $prescriptionId, PDO::PARAM_INT);
    $statement->execute();
    $row = $statement->fetch();

    return $row === false ? null : $row;
}

/**
 * @return array<string, list<string>>
 */
function prescription_allowed_types(): array
{
    return [
        'pdf' => ['application/pdf', 'application/x-pdf'],
        'jpg' => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'png' => ['image/png'],
        'gif' => ['image/gif'],
        'webp' => ['image/webp'],
    ];
}

function prescription_blocked_extension(string $extension): bool
{
    return in_array($extension, [
        'php', 'phtml', 'php3', 'php4', 'php5', 'phar', 'exe', 'dll', 'bat', 'cmd', 'com',
        'js', 'mjs', 'sh', 'bash', 'ps1', 'zip', 'rar', '7z', 'gz', 'tar', 'html', 'htm', 'svg', 'xml',
    ], true);
}

function prescription_format_error(string $extension): string
{
    if (prescription_blocked_extension($extension)) {
        return 'This file type is not allowed. Upload a PDF, JPG, PNG, GIF, or WebP prescription.';
    }

    return 'This file format is not supported. Upload a PDF, JPG, PNG, GIF, or WebP file.';
}

/**
 * Check extension, MIME type, and file contents. This does not store the file.
 *
 * @return array{ok: bool, error?: string, extension?: string, mime?: string}
 */
function prescription_upload_assessment(string $path, string $originalName, int $size): array
{
    if ($size < 1 || $size > upload_max_bytes()) {
        return ['ok' => false, 'error' => 'Use a file of 3 MB or smaller.'];
    }
    $extension = strtolower(pathinfo(prescription_original_name($originalName), PATHINFO_EXTENSION));
    if (prescription_blocked_extension($extension) || !isset(prescription_allowed_types()[$extension])) {
        return ['ok' => false, 'error' => prescription_format_error($extension)];
    }
    if (!is_file($path)) {
        return ['ok' => false, 'error' => 'The file could not be uploaded.'];
    }
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file($path);
    $allowed = prescription_allowed_types()[$extension];
    if (!is_string($mime) || !in_array($mime, $allowed, true)) {
        return ['ok' => false, 'error' => prescription_format_error($extension)];
    }
    if ($extension === 'pdf') {
        $header = (string) file_get_contents($path, false, null, 0, 5);
        if (!str_starts_with($header, '%PDF-')) {
            return ['ok' => false, 'error' => 'The file is not a valid PDF.'];
        }

        return ['ok' => true, 'extension' => 'pdf', 'mime' => 'application/pdf'];
    }
    $imageInfo = @getimagesize($path);
    $imageMime = is_array($imageInfo) ? (string) ($imageInfo['mime'] ?? '') : '';
    if ($imageInfo === false || !in_array($imageMime, $allowed, true)) {
        return ['ok' => false, 'error' => 'The file is not a valid image.'];
    }

    return [
        'ok' => true,
        'extension' => $extension === 'jpeg' ? 'jpg' : $extension,
        'mime' => $imageMime,
    ];
}

function store_prescription_upload(array $file): array
{
    $errorCode = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($errorCode === UPLOAD_ERR_NO_FILE) {
        return ['ok' => false, 'error' => 'Choose a PDF or image of the prescription.'];
    }
    if ($errorCode === UPLOAD_ERR_INI_SIZE || $errorCode === UPLOAD_ERR_FORM_SIZE) {
        return ['ok' => false, 'error' => 'The file is larger than 3 MB.'];
    }
    if ($errorCode !== UPLOAD_ERR_OK) {
        return ['ok' => false, 'error' => 'The file could not be uploaded.'];
    }

    $tmp = (string) ($file['tmp_name'] ?? '');
    $size = (int) ($file['size'] ?? 0);
    if ($tmp === '' || !is_uploaded_file($tmp)) {
        return ['ok' => false, 'error' => 'The file could not be uploaded.'];
    }
    $original = prescription_original_name((string) ($file['name'] ?? 'prescription'));
    $assessment = prescription_upload_assessment($tmp, $original, $size);
    if ($assessment['ok'] !== true) {
        return $assessment;
    }

    if (($assessment['extension'] ?? '') === 'pdf') {
        $filename = bin2hex(random_bytes(16)) . '.pdf';
        if (!copy_prescription_file($tmp, $filename)) {
            return ['ok' => false, 'error' => 'The prescription could not be saved.'];
        }

        return ['ok' => true, 'filename' => $filename, 'original_name' => $original];
    }

    $image = store_private_prescription_image($tmp, (string) $assessment['mime']);
    if ($image['ok'] !== true) {
        return $image;
    }

    return ['ok' => true, 'filename' => $image['filename'], 'original_name' => $original];
}

function store_private_prescription_image(string $tmp, string $mime): array
{
    $allowed = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/gif' => 'gif',
        'image/webp' => 'webp',
    ];
    if (!isset($allowed[$mime])) {
        return ['ok' => false, 'error' => 'Use a PDF, JPG, PNG, GIF, or WebP file.'];
    }

    $imageInfo = @getimagesize($tmp);
    if ($imageInfo === false || ($imageInfo['mime'] ?? '') !== $mime) {
        return ['ok' => false, 'error' => 'The file is not a valid image.'];
    }
    if (!function_exists('imagecreatetruecolor')) {
        return ['ok' => false, 'error' => 'Image processing is unavailable. Enable the PHP GD extension and restart Apache.'];
    }

    $source = match ($mime) {
        'image/jpeg' => @imagecreatefromjpeg($tmp),
        'image/png' => @imagecreatefrompng($tmp),
        'image/gif' => @imagecreatefromgif($tmp),
        'image/webp' => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($tmp) : false,
        default => false,
    };
    if ($source === false) {
        return ['ok' => false, 'error' => 'The file is not a valid image.'];
    }

    $width = imagesx($source);
    $height = imagesy($source);
    if ($width < 1 || $height < 1 || $width > 8000 || $height > 8000) {
        imagedestroy($source);
        return ['ok' => false, 'error' => 'The image dimensions are not supported.'];
    }

    $canvas = imagecreatetruecolor($width, $height);
    if ($canvas === false) {
        imagedestroy($source);
        return ['ok' => false, 'error' => 'The image could not be processed.'];
    }
    if ($mime === 'image/png' || $mime === 'image/gif' || $mime === 'image/webp') {
        imagealphablending($canvas, false);
        imagesavealpha($canvas, true);
        $transparent = imagecolorallocatealpha($canvas, 0, 0, 0, 127);
        imagefilledrectangle($canvas, 0, 0, $width, $height, $transparent);
    }
    imagecopy($canvas, $source, 0, 0, 0, 0, $width, $height);
    imagedestroy($source);

    $filename = bin2hex(random_bytes(16)) . '.' . $allowed[$mime];
    $destination = prescriptions_directory() . DIRECTORY_SEPARATOR . $filename;
    if (!is_dir(prescriptions_directory()) && !mkdir(prescriptions_directory(), 0755, true)) {
        imagedestroy($canvas);
        return ['ok' => false, 'error' => 'The prescription folder is not available.'];
    }
    $saved = match ($mime) {
        'image/jpeg' => imagejpeg($canvas, $destination, 85),
        'image/png' => imagepng($canvas, $destination, 6),
        'image/gif' => imagegif($canvas, $destination),
        'image/webp' => function_exists('imagewebp') ? imagewebp($canvas, $destination, 85) : false,
        default => false,
    };
    imagedestroy($canvas);
    if ($saved !== true) {
        if (is_file($destination)) {
            unlink($destination);
        }
        return ['ok' => false, 'error' => 'The prescription could not be saved.'];
    }

    return ['ok' => true, 'filename' => $filename];
}

function copy_prescription_file(string $tmp, string $filename): bool
{
    $directory = prescriptions_directory();
    if (!is_dir($directory) && !mkdir($directory, 0755, true)) {
        return false;
    }
    $destination = $directory . DIRECTORY_SEPARATOR . $filename;

    return move_uploaded_file($tmp, $destination);
}

function prescription_original_name(string $name): string
{
    $name = basename(str_replace('\\', '/', $name));
    $name = preg_replace('/[^A-Za-z0-9._ -]/', '', $name) ?? '';
    $name = trim($name);
    if ($name === '') {
        $name = 'prescription';
    }

    return mb_substr($name, 0, 180);
}

function prescription_file_path(string $stored): ?string
{
    $name = basename(str_replace('\\', '/', $stored));
    if ($name === '' || $name === '.' || $name === '..' || !preg_match('/^[a-f0-9]{32}\.(pdf|jpg|png|gif|webp)$/', $name)) {
        return null;
    }

    $directory = realpath(prescriptions_directory());
    $fullPath = prescriptions_directory() . DIRECTORY_SEPARATOR . $name;
    $realFile = realpath($fullPath);
    if ($directory === false || $realFile === false || !is_file($realFile)) {
        return null;
    }
    if (!str_starts_with($realFile, $directory . DIRECTORY_SEPARATOR)) {
        return null;
    }

    return $realFile;
}

function delete_prescription_file(string $stored): void
{
    $path = prescription_file_path($stored);
    if ($path !== null && is_file($path)) {
        unlink($path);
    }
}

function prescription_mime(string $path): string
{
    $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
    $expected = match ($extension) {
        'pdf' => 'application/pdf',
        'jpg' => 'image/jpeg',
        'png' => 'image/png',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        default => 'application/octet-stream',
    };
    if ($expected === 'application/octet-stream' || !is_file($path)) {
        return $expected;
    }
    $detected = (new finfo(FILEINFO_MIME_TYPE))->file($path);
    if ($extension === 'pdf' && ($detected === 'application/pdf' || $detected === 'application/x-pdf')) {
        return 'application/pdf';
    }
    if ($detected === $expected) {
        return $expected;
    }

    return $expected;
}

function prescription_download_filename(string $original, string $path): string
{
    $name = prescription_original_name($original);
    $stored = strtolower(pathinfo($path, PATHINFO_EXTENSION));
    $current = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    if ($stored === '' || $current === $stored || ($stored === 'jpg' && $current === 'jpeg')) {
        return $name;
    }

    return $name . '.' . $stored;
}

function prescription_download_href(array $prescription, bool $guest, bool $view): string
{
    $id = (int) $prescription['prescription_id'];
    if ($guest) {
        return url('track.php?prescription=' . $id . ($view ? '&view=1' : ''));
    }

    return url('prescription.php?id=' . $id . ($view ? '&view=1' : ''));
}

function render_customer_prescription_panel(array $order, array $prescriptions, bool $needsPrescription, string $actionUrl, bool $guest): void
{
    if (!$needsPrescription && $prescriptions === []) {
        return;
    }
    $editable = null;
    foreach ($prescriptions as $row) {
        if (in_array((string) $row['status'], ['pending', 'info_requested'], true)) {
            $editable = $row;
            break;
        }
    }
    $canEdit = (string) $order['order_status'] === 'pending_prescription' && $editable === null
        ? $needsPrescription
        : ($editable !== null && (string) $order['order_status'] === 'pending_prescription');
    $mode = (string) ($editable['submission_kind'] ?? 'written');
    if (!in_array($mode, ['written', 'document'], true)) {
        $mode = 'written';
    }
    ?>
    <h2 class="h6">Prescription</h2>
    <p class="mb-2">A pharmacist must approve this prescription before the medicine can be paid for. Written details are not a substitute for a valid prescription.</p>
    <?php if ($prescriptions === []): ?>
        <p>Send the prescription before this order can be paid.</p>
    <?php else: ?>
        <?php foreach ($prescriptions as $prescription): ?>
            <p class="mb-1"><strong><?= e(prescription_status_label((string) $prescription['status'])) ?></strong> · <?= e(prescription_submission_label($prescription)) ?></p>
            <p class="mb-1 small">Sent <?= e((string) $prescription['uploaded_at']) ?><?php if ($prescription['reviewed_at'] !== null): ?> · Reviewed <?= e((string) $prescription['reviewed_at']) ?><?php endif; ?></p>
            <?php $checkoutNote = prescription_checkout_note($prescription); ?>
            <?php if ($checkoutNote !== ''): ?>
                <div class="border rounded p-3 mb-2" style="white-space:pre-wrap"><?= e($checkoutNote) ?></div>
            <?php elseif ((string) ($prescription['submission_kind'] ?? '') === 'written'): ?>
                <ul class="small mb-2">
                    <li>Doctor: <?= e((string) $prescription['doctor_name']) ?></li>
                    <li>Hospital or clinic: <?= e((string) $prescription['facility_name']) ?></li>
                    <li>Date: <?= e((string) $prescription['prescribed_on']) ?></li>
                    <li>Medicine: <?= e((string) $prescription['medicine_text']) ?></li>
                    <li>Strength and dosage: <?= e((string) $prescription['strength_dosage']) ?></li>
                    <li>Frequency and duration: <?= e((string) $prescription['frequency_duration']) ?></li>
                    <?php if (trim((string) ($prescription['instructions'] ?? '')) !== ''): ?>
                        <li>Instructions: <?= e((string) $prescription['instructions']) ?></li>
                    <?php endif; ?>
                </ul>
            <?php endif; ?>
            <?php if ((string) ($prescription['review_note'] ?? '') !== ''): ?>
                <p class="mb-1"><strong><?= $prescription['status'] === 'rejected' ? 'Rejection reason' : 'Pharmacist note' ?>:</strong> <?= e((string) $prescription['review_note']) ?></p>
            <?php endif; ?>
            <?php if (prescription_has_file($prescription)): ?>
                <p class="mb-2">
                    <a href="<?= e(prescription_download_href($prescription, $guest, true)) ?>">View document</a>
                    · <a href="<?= e(prescription_download_href($prescription, $guest, false)) ?>">Download</a>
                </p>
            <?php endif; ?>
        <?php endforeach; ?>
        <?php if ((string) $order['order_status'] === 'pending_prescription' && $editable !== null && (string) $editable['status'] === 'info_requested'): ?>
            <p>The pharmacist needs more information. Update the details below.</p>
        <?php elseif ((string) $order['order_status'] === 'pending_prescription' && $editable !== null): ?>
            <p>Waiting for the pharmacist. You can update the prescription until it is reviewed.</p>
        <?php elseif ((string) $order['order_status'] === 'awaiting_payment'): ?>
            <p>The prescription was approved. This order is ready for payment.</p>
        <?php elseif ((string) $order['order_status'] === 'rejected'): ?>
            <p>The prescription was rejected and this order is closed. Any reserved stock has been returned.</p>
        <?php endif; ?>
    <?php endif; ?>
    <?php if ($canEdit): ?>
        <form class="rx-form" method="post" enctype="multipart/form-data" action="<?= e($actionUrl) ?>" data-rx-form>
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="prescription">
            <input type="hidden" name="order_id" value="<?= e((string) $order['order_id']) ?>">
            <div class="rx-options">
                <label for="rx-written"><input id="rx-written" type="radio" name="submission" value="written"<?= $mode === 'written' ? ' checked' : '' ?>> Write prescription details</label>
                <label for="rx-document"><input id="rx-document" type="radio" name="submission" value="document"<?= $mode === 'document' ? ' checked' : '' ?>> Upload prescription document</label>
            </div>
            <div data-rx-panel="written"<?= $mode === 'written' ? '' : ' hidden' ?>>
                <p class="small">Enter the details from the prescriber. You can also attach a photo or PDF.</p>
                <div class="mb-3">
                    <label class="form-label" for="doctor-name">Doctor's name</label>
                    <input class="form-control" id="doctor-name" name="doctor_name" maxlength="150" value="<?= e((string) ($editable['doctor_name'] ?? '')) ?>">
                </div>
                <div class="mb-3">
                    <label class="form-label" for="facility-name">Hospital or clinic name</label>
                    <input class="form-control" id="facility-name" name="facility_name" maxlength="180" value="<?= e((string) ($editable['facility_name'] ?? '')) ?>">
                </div>
                <div class="mb-3">
                    <label class="form-label" for="prescribed-on">Prescription date</label>
                    <input class="form-control" id="prescribed-on" name="prescribed_on" type="date" value="<?= e((string) ($editable['prescribed_on'] ?? '')) ?>">
                </div>
                <div class="mb-3">
                    <label class="form-label" for="medicine-name">Prescribed medicine</label>
                    <input class="form-control" id="medicine-name" name="medicine_name" maxlength="255" value="<?= e((string) ($editable['medicine_text'] ?? '')) ?>">
                </div>
                <div class="mb-3">
                    <label class="form-label" for="strength-dosage">Strength and dosage</label>
                    <input class="form-control" id="strength-dosage" name="strength_dosage" maxlength="180" value="<?= e((string) ($editable['strength_dosage'] ?? '')) ?>">
                </div>
                <div class="mb-3">
                    <label class="form-label" for="frequency-duration">Frequency and duration</label>
                    <input class="form-control" id="frequency-duration" name="frequency_duration" maxlength="180" value="<?= e((string) ($editable['frequency_duration'] ?? '')) ?>">
                </div>
                <div class="mb-3">
                    <label class="form-label" for="rx-instructions">Additional instructions</label>
                    <textarea class="form-control" id="rx-instructions" name="instructions" rows="3" maxlength="1000"><?= e((string) ($editable['instructions'] ?? '')) ?></textarea>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="written-file">Optional prescription image or PDF</label>
                    <input class="form-control" id="written-file" name="prescription" type="file" accept=".pdf,.jpg,.jpeg,.png,.gif,.webp,application/pdf,image/jpeg,image/png,image/gif,image/webp"<?= $mode === 'written' ? '' : ' disabled' ?>>
                    <div class="form-text">PDF or image, up to 3 MB.<?php if ($editable !== null && prescription_has_file($editable)): ?> Leave this empty to keep the current document.<?php endif; ?></div>
                </div>
            </div>
            <div data-rx-panel="document"<?= $mode === 'document' ? '' : ' hidden' ?>>
                <p class="small">Upload a PDF or a clear photo. Only you and the pharmacy can open it.</p>
                <div class="mb-3">
                    <label class="form-label" for="prescription-file">Prescription document</label>
                    <input class="form-control" id="prescription-file" name="prescription" type="file" accept=".pdf,.jpg,.jpeg,.png,.gif,.webp,application/pdf,image/jpeg,image/png,image/gif,image/webp"<?= $mode === 'document' ? '' : ' disabled' ?>>
                    <div class="form-text">PDF or image, up to 3 MB.</div>
                </div>
            </div>
            <button class="btn btn-success" type="submit"><?= $editable === null ? 'Send prescription' : 'Update prescription' ?></button>
        </form>
        <script>
        (function () {
            var form = document.querySelector('[data-rx-form]');
            if (!form) return;
            var sync = function () {
                var selected = form.querySelector('input[name="submission"]:checked');
                var mode = selected ? selected.value : 'written';
                form.querySelectorAll('[data-rx-panel]').forEach(function (panel) {
                    var file = panel.querySelector('input[type="file"]');
                    var active = panel.getAttribute('data-rx-panel') === mode;
                    panel.hidden = !active;
                    if (file) file.disabled = !active;
                });
            };
            form.querySelectorAll('input[name="submission"]').forEach(function (radio) {
                radio.addEventListener('change', sync);
            });
            sync();
        }());
        </script>
    <?php endif;
}
