<?php

declare(strict_types=1);

function addresses_for_user(int $userId): array
{
    $statement = db()->prepare(
        'SELECT address_id, user_id, label, recipient_name, phone, address_line, is_default, created_at
         FROM ' . panda_table('customer_addresses') . '
         WHERE user_id = :user_id
         ORDER BY is_default DESC, address_id DESC'
    );
    $statement->bindValue(':user_id', $userId, PDO::PARAM_INT);
    $statement->execute();

    return $statement->fetchAll();
}

function find_own_address(int $userId, int $addressId): ?array
{
    $statement = db()->prepare(
        'SELECT address_id, user_id, label, recipient_name, phone, address_line, is_default
         FROM ' . panda_table('customer_addresses') . '
         WHERE address_id = :address_id AND user_id = :user_id'
    );
    $statement->bindValue(':address_id', $addressId, PDO::PARAM_INT);
    $statement->bindValue(':user_id', $userId, PDO::PARAM_INT);
    $statement->execute();
    $row = $statement->fetch();

    return $row === false ? null : $row;
}

function address_input(array $input): array
{
    return [
        'label' => clean_text($input['label'] ?? '', 80),
        'recipient_name' => clean_text($input['recipient_name'] ?? '', 150),
        'phone' => presented_phone((string) ($input['phone'] ?? '')),
        'address_line' => clean_text($input['address_line'] ?? '', 255, false),
        'is_default' => isset($input['is_default']),
    ];
}

function validate_address(array $values): array
{
    $errors = [];
    if ($values['label'] === '' || mb_strlen($values['label']) < 2) {
        $errors['label'] = 'Enter a short label, such as Home or Clinic.';
    }
    if ($values['recipient_name'] === '' || mb_strlen($values['recipient_name']) < 2) {
        $errors['recipient_name'] = 'Enter the recipient name.';
    }
    $storedPhone = contact_phone_for_order((string) $values['phone']);
    if ($storedPhone === null) {
        $errors['phone'] = phone_field_message();
    } else {
        $values['phone'] = $storedPhone;
    }
    if (mb_strlen(trim($values['address_line'])) < 5) {
        $errors['address_line'] = 'Enter the delivery address.';
    }

    return $errors;
}

function save_address(int $userId, array $input, bool $forceDefault = false): array
{
    $values = address_input($input);
    $errors = validate_address($values);
    if ($errors !== []) {
        return ['ok' => false, 'errors' => $errors, 'values' => $values];
    }
    $values['phone'] = (string) contact_phone_for_order((string) $values['phone']);

    $pdo = db();
    $pdo->beginTransaction();
    try {
        $count = $pdo->prepare('SELECT COUNT(*) FROM ' . panda_table('customer_addresses') . ' WHERE user_id = :user_id');
        $count->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $count->execute();
        $makeDefault = $forceDefault || $values['is_default'] || (int) $count->fetchColumn() === 0;
        if ($makeDefault) {
            $clear = $pdo->prepare('UPDATE ' . panda_table('customer_addresses') . ' SET is_default = 0 WHERE user_id = :user_id');
            $clear->bindValue(':user_id', $userId, PDO::PARAM_INT);
            $clear->execute();
        }

        $insert = $pdo->prepare(
            'INSERT INTO ' . panda_table('customer_addresses') . ' (user_id, label, recipient_name, phone, address_line, is_default)
             VALUES (:user_id, :label, :recipient_name, :phone, :address_line, :is_default)'
        );
        $insert->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $insert->bindValue(':label', $values['label']);
        $insert->bindValue(':recipient_name', $values['recipient_name']);
        $insert->bindValue(':phone', $values['phone']);
        $insert->bindValue(':address_line', $values['address_line']);
        $insert->bindValue(':is_default', $makeDefault ? 1 : 0, PDO::PARAM_INT);
        $insert->execute();
        $addressId = (int) $pdo->lastInsertId();
        $pdo->commit();

        return ['ok' => true, 'address_id' => $addressId];
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

function set_default_address(int $userId, int $addressId): array
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $address = find_own_address($userId, $addressId);
        if ($address === null) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'That address is not on this account.'];
        }
        $clear = $pdo->prepare('UPDATE ' . panda_table('customer_addresses') . ' SET is_default = 0 WHERE user_id = :user_id');
        $clear->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $clear->execute();
        $set = $pdo->prepare(
            'UPDATE ' . panda_table('customer_addresses') . ' SET is_default = 1 WHERE address_id = :address_id AND user_id = :user_id'
        );
        $set->bindValue(':address_id', $addressId, PDO::PARAM_INT);
        $set->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $set->execute();
        $pdo->commit();

        return ['ok' => true];
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

function delete_address(int $userId, int $addressId): array
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $address = find_own_address($userId, $addressId);
        if ($address === null) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'That address is not on this account.'];
        }
        $delete = $pdo->prepare('DELETE FROM ' . panda_table('customer_addresses') . ' WHERE address_id = :address_id AND user_id = :user_id');
        $delete->bindValue(':address_id', $addressId, PDO::PARAM_INT);
        $delete->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $delete->execute();
        if ((int) $address['is_default'] === 1) {
            $next = $pdo->prepare(
                'SELECT address_id FROM ' . panda_table('customer_addresses') . ' WHERE user_id = :user_id ORDER BY address_id DESC LIMIT 1'
            );
            $next->bindValue(':user_id', $userId, PDO::PARAM_INT);
            $next->execute();
            $nextId = $next->fetchColumn();
            if ($nextId !== false) {
                $promote = $pdo->prepare(
                    'UPDATE ' . panda_table('customer_addresses') . ' SET is_default = 1 WHERE address_id = :address_id AND user_id = :user_id'
                );
                $promote->bindValue(':address_id', (int) $nextId, PDO::PARAM_INT);
                $promote->bindValue(':user_id', $userId, PDO::PARAM_INT);
                $promote->execute();
            }
        }
        $pdo->commit();

        return ['ok' => true];
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

function apply_saved_address(int $userId, array $input): array
{
    $addressId = (int) ($input['address_id'] ?? 0);
    if ($addressId < 1 || (string) ($input['fulfilment'] ?? '') !== 'delivery') {
        return ['ok' => true, 'input' => $input];
    }

    $address = find_own_address($userId, $addressId);
    if ($address === null) {
        return ['ok' => false, 'error' => 'Choose one of your saved addresses, or enter a new one.'];
    }

    $input['delivery_address'] = (string) $address['address_line'];
    if (clean_text($input['contact_phone'] ?? '', 30) === '') {
        $input['contact_phone'] = (string) $address['phone'];
    }

    return ['ok' => true, 'input' => $input];
}
