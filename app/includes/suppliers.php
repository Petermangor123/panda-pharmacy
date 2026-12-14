<?php

declare(strict_types=1);

function supplier_name_value(string $name): ?string
{
    $name = clean_text($name, 180);
    if (mb_strlen($name) < 2 || mb_strlen($name) > 180) {
        return null;
    }
    if (preg_match('/^[\p{L}\p{N}][\p{L}\p{N}\s.&\'’\/,-]{1,179}$/u', $name) !== 1) {
        return null;
    }

    return $name;
}

function supplier_optional_text(mixed $value, int $max): string
{
    return clean_text($value, $max);
}

function supplier_form_values(array $input): array
{
    $email = strtolower(supplier_optional_text($input['email'] ?? '', 190));

    return [
        'supplier_name' => supplier_optional_text($input['supplier_name'] ?? '', 180),
        'contact_person' => supplier_optional_text($input['contact_person'] ?? '', 150),
        'phone' => supplier_optional_text($input['phone'] ?? '', 30),
        'email' => $email,
        'address' => supplier_optional_text($input['address'] ?? '', 255),
        'notes' => supplier_optional_text($input['notes'] ?? '', 500),
        'is_active' => isset($input['is_active']),
    ];
}

function supplier_form_errors(array $values): array
{
    $errors = [];
    if (supplier_name_value($values['supplier_name']) === null) {
        $errors['supplier_name'] = 'Enter the supplier name using letters or numbers.';
    }
    if ($values['contact_person'] !== '' && mb_strlen($values['contact_person']) < 2) {
        $errors['contact_person'] = 'Enter the contact name, or leave it blank.';
    }
    if ($values['phone'] !== '' && preg_match('/^\+?[0-9][0-9\s()-]{6,28}$/', $values['phone']) !== 1) {
        $errors['phone'] = 'Enter a phone number, or leave it blank.';
    }
    if ($values['email'] !== '' && !filter_var($values['email'], FILTER_VALIDATE_EMAIL)) {
        $errors['email'] = 'Enter a valid email address, or leave it blank.';
    }
    if ($values['address'] !== '' && mb_strlen($values['address']) < 5) {
        $errors['address'] = 'Enter the address, or leave it blank.';
    }

    return $errors;
}

function supplier_rows(string $search = '', string $status = ''): array
{
    $sql = 'SELECT s.supplier_id, s.supplier_name, s.contact_person, s.phone, s.email, s.address, s.notes,
                   s.is_active, s.created_at, s.updated_at, COUNT(r.receipt_id) AS receipt_count
            FROM ' . panda_table('suppliers') . ' s
            LEFT JOIN ' . panda_table('stock_receipts') . ' r ON r.supplier_id = s.supplier_id';
    $where = [];
    $params = [];
    if ($status === 'active' || $status === 'inactive') {
        $where[] = 's.is_active = :is_active';
        $params['is_active'] = $status === 'active' ? 1 : 0;
    }
    if ($search !== '') {
        $where[] = '(s.supplier_name LIKE :search OR s.contact_person LIKE :search OR s.phone LIKE :search OR s.email LIKE :search)';
        $params['search'] = '%' . $search . '%';
    }
    if ($where !== []) {
        $sql .= ' WHERE ' . implode(' AND ', $where);
    }
    $sql .= ' GROUP BY s.supplier_id, s.supplier_name, s.contact_person, s.phone, s.email, s.address, s.notes,
                       s.is_active, s.created_at, s.updated_at
              ORDER BY s.supplier_name ASC, s.supplier_id ASC';
    $statement = db()->prepare($sql);
    foreach ($params as $key => $value) {
        $statement->bindValue(':' . $key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $statement->execute();

    return $statement->fetchAll();
}

function active_supplier_choices(): array
{
    return db()->query(
        'SELECT supplier_id, supplier_name FROM ' . panda_table('suppliers') . ' WHERE is_active = 1 ORDER BY supplier_name ASC, supplier_id ASC'
    )->fetchAll();
}

function find_supplier(int $supplierId): ?array
{
    if ($supplierId < 1) {
        return null;
    }
    $statement = db()->prepare('SELECT * FROM ' . panda_table('suppliers') . ' WHERE supplier_id = :supplier_id');
    $statement->bindValue(':supplier_id', $supplierId, PDO::PARAM_INT);
    $statement->execute();
    $row = $statement->fetch();

    return $row === false ? null : $row;
}

function save_supplier(int $actorId, int $supplierId, array $input): array
{
    $values = supplier_form_values($input);
    $errors = supplier_form_errors($values);
    if ($errors !== []) {
        return ['ok' => false, 'errors' => $errors, 'values' => $values];
    }
    $name = supplier_name_value($values['supplier_name']);
    if ($name === null) {
        return ['ok' => false, 'errors' => ['supplier_name' => 'Enter the supplier name using letters or numbers.'], 'values' => $values];
    }

    $pdo = db();
    $pdo->beginTransaction();
    try {
        if (active_operations_actor($pdo, $actorId) === null) {
            $pdo->rollBack();

            return ['ok' => false, 'error' => 'You cannot change supplier records from this account.', 'values' => $values];
        }

        $before = null;
        if ($supplierId > 0) {
            $locked = $pdo->prepare('SELECT * FROM ' . panda_table('suppliers') . ' WHERE supplier_id = :supplier_id FOR UPDATE');
            $locked->bindValue(':supplier_id', $supplierId, PDO::PARAM_INT);
            $locked->execute();
            $before = $locked->fetch();
            if ($before === false) {
                $pdo->rollBack();

                return ['ok' => false, 'error' => 'That supplier was not found.', 'values' => $values];
            }
        }

        $duplicate = $pdo->prepare(
            'SELECT supplier_id FROM ' . panda_table('suppliers') . ' WHERE supplier_name = :supplier_name AND supplier_id <> :supplier_id LIMIT 1'
        );
        $duplicate->bindValue(':supplier_name', $name);
        $duplicate->bindValue(':supplier_id', max(0, $supplierId), PDO::PARAM_INT);
        $duplicate->execute();
        if ($duplicate->fetch() !== false) {
            $pdo->rollBack();

            return ['ok' => false, 'errors' => ['supplier_name' => 'A supplier with this name already exists.'], 'values' => $values];
        }

        $nullable = static function (PDOStatement $statement, string $key, string $value): void {
            if ($value === '') {
                $statement->bindValue($key, null, PDO::PARAM_NULL);
            } else {
                $statement->bindValue($key, $value);
            }
        };

        if ($before === null) {
            $statement = $pdo->prepare(
                'INSERT INTO ' . panda_table('suppliers') . ' (supplier_name, contact_person, phone, email, address, notes, is_active)
                 VALUES (:supplier_name, :contact_person, :phone, :email, :address, :notes, :is_active)'
            );
        } else {
            $statement = $pdo->prepare(
                'UPDATE ' . panda_table('suppliers') . '
                 SET supplier_name = :supplier_name, contact_person = :contact_person, phone = :phone,
                     email = :email, address = :address, notes = :notes, is_active = :is_active
                 WHERE supplier_id = :supplier_id'
            );
            $statement->bindValue(':supplier_id', $supplierId, PDO::PARAM_INT);
        }
        $statement->bindValue(':supplier_name', $name);
        $nullable($statement, ':contact_person', $values['contact_person']);
        $nullable($statement, ':phone', $values['phone']);
        $nullable($statement, ':email', $values['email']);
        $nullable($statement, ':address', $values['address']);
        $nullable($statement, ':notes', $values['notes']);
        $statement->bindValue(':is_active', $values['is_active'] ? 1 : 0, PDO::PARAM_INT);
        $statement->execute();
        if ($before === null) {
            $supplierId = (int) $pdo->lastInsertId();
        }

        $snapshot = [
            'supplier_name' => $name,
            'contact_person' => $values['contact_person'],
            'phone' => $values['phone'],
            'email' => $values['email'],
            'is_active' => $values['is_active'] ? '1' : '0',
        ];
        if ($before === null) {
            record_management_event($pdo, [
                'action' => 'supplier_created',
                'actor_user_id' => $actorId,
                'product_name' => $name,
                'new' => $snapshot,
            ]);
        } else {
            $previousActive = (int) $before['is_active'] === 1 ? '1' : '0';
            if ($previousActive !== $snapshot['is_active'] && count(array_diff_assoc($snapshot, [
                'supplier_name' => (string) $before['supplier_name'],
                'contact_person' => (string) ($before['contact_person'] ?? ''),
                'phone' => (string) ($before['phone'] ?? ''),
                'email' => (string) ($before['email'] ?? ''),
                'is_active' => $previousActive,
            ])) === 1) {
                record_management_event($pdo, [
                    'action' => $snapshot['is_active'] === '1' ? 'supplier_activated' : 'supplier_deactivated',
                    'actor_user_id' => $actorId,
                    'product_name' => $name,
                    'previous' => ['is_active' => $previousActive],
                    'new' => ['is_active' => $snapshot['is_active']],
                ]);
            } else {
                record_management_event($pdo, [
                    'action' => 'supplier_edited',
                    'actor_user_id' => $actorId,
                    'product_name' => $name,
                    'previous' => [
                        'supplier_name' => (string) $before['supplier_name'],
                        'is_active' => $previousActive,
                    ],
                    'new' => $snapshot,
                ]);
            }
        }
        $pdo->commit();

        return ['ok' => true, 'supplier_id' => $supplierId, 'message' => $before === null ? 'The supplier was added.' : 'The supplier was updated.'];
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($exception instanceof PDOException && (string) $exception->getCode() === '23000') {
            return ['ok' => false, 'errors' => ['supplier_name' => 'A supplier with this name already exists.'], 'values' => $values];
        }
        error_log($exception->getMessage());

        return ['ok' => false, 'error' => 'The supplier could not be saved.', 'values' => $values];
    }
}

function set_supplier_active(int $actorId, int $supplierId, bool $active): array
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        if (active_operations_actor($pdo, $actorId) === null) {
            $pdo->rollBack();

            return ['ok' => false, 'error' => 'You cannot change supplier records from this account.'];
        }
        $statement = $pdo->prepare('SELECT supplier_id, supplier_name, is_active FROM ' . panda_table('suppliers') . ' WHERE supplier_id = :supplier_id FOR UPDATE');
        $statement->bindValue(':supplier_id', $supplierId, PDO::PARAM_INT);
        $statement->execute();
        $supplier = $statement->fetch();
        if ($supplier === false) {
            $pdo->rollBack();

            return ['ok' => false, 'error' => 'That supplier was not found.'];
        }
        $now = $active ? 1 : 0;
        if ((int) $supplier['is_active'] === $now) {
            $pdo->commit();

            return ['ok' => true, 'message' => $active ? 'The supplier is already active.' : 'The supplier is already inactive.'];
        }
        $update = $pdo->prepare('UPDATE ' . panda_table('suppliers') . ' SET is_active = :is_active WHERE supplier_id = :supplier_id');
        $update->bindValue(':is_active', $now, PDO::PARAM_INT);
        $update->bindValue(':supplier_id', $supplierId, PDO::PARAM_INT);
        $update->execute();
        record_management_event($pdo, [
            'action' => $now === 1 ? 'supplier_activated' : 'supplier_deactivated',
            'actor_user_id' => $actorId,
            'product_name' => (string) $supplier['supplier_name'],
            'previous' => ['is_active' => (string) $supplier['is_active']],
            'new' => ['is_active' => (string) $now],
        ]);
        $pdo->commit();

        return ['ok' => true, 'message' => $now === 1 ? 'The supplier is active.' : 'The supplier is inactive. It cannot be selected for a new delivery.'];
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log($exception->getMessage());

        return ['ok' => false, 'error' => 'The supplier could not be updated.'];
    }
}

function delete_supplier(int $actorId, int $supplierId): array
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        if (active_operations_actor($pdo, $actorId) === null) {
            $pdo->rollBack();

            return ['ok' => false, 'error' => 'You cannot change supplier records from this account.'];
        }
        $statement = $pdo->prepare('SELECT supplier_id, supplier_name FROM ' . panda_table('suppliers') . ' WHERE supplier_id = :supplier_id FOR UPDATE');
        $statement->bindValue(':supplier_id', $supplierId, PDO::PARAM_INT);
        $statement->execute();
        $supplier = $statement->fetch();
        if ($supplier === false) {
            $pdo->rollBack();

            return ['ok' => false, 'error' => 'That supplier was not found.'];
        }
        $receipts = $pdo->prepare('SELECT COUNT(*) FROM ' . panda_table('stock_receipts') . ' WHERE supplier_id = :supplier_id');
        $receipts->bindValue(':supplier_id', $supplierId, PDO::PARAM_INT);
        $receipts->execute();
        if ((int) $receipts->fetchColumn() > 0) {
            $pdo->rollBack();

            return ['ok' => false, 'error' => 'This supplier has delivery records, so it cannot be deleted. Deactivate it instead.'];
        }
        record_management_event($pdo, [
            'action' => 'supplier_deleted',
            'actor_user_id' => $actorId,
            'product_name' => (string) $supplier['supplier_name'],
            'previous' => ['supplier_name' => (string) $supplier['supplier_name']],
        ]);
        $delete = $pdo->prepare('DELETE FROM ' . panda_table('suppliers') . ' WHERE supplier_id = :supplier_id');
        $delete->bindValue(':supplier_id', $supplierId, PDO::PARAM_INT);
        $delete->execute();
        $pdo->commit();

        return ['ok' => true, 'message' => 'The supplier was deleted.'];
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log($exception->getMessage());

        return ['ok' => false, 'error' => 'The supplier could not be deleted. Deactivate it instead.'];
    }
}
