<?php

declare(strict_types=1);

function management_audit_actions(): array
{
    return [
        'product_created' => 'Product created',
        'product_edited' => 'Product edited',
        'product_price_changed' => 'Price changed',
        'product_activated' => 'Product activated',
        'product_deactivated' => 'Product deactivated',
        'product_deleted' => 'Product deleted',
        'account_created' => 'Account created',
        'account_suspended' => 'Account suspended',
        'account_reactivated' => 'Account reactivated',
        'clinic_approved' => 'Clinic approved',
        'clinic_declined' => 'Clinic declined',
        'supplier_created' => 'Supplier created',
        'supplier_edited' => 'Supplier edited',
        'supplier_activated' => 'Supplier activated',
        'supplier_deactivated' => 'Supplier deactivated',
        'supplier_deleted' => 'Supplier deleted',
        'stock_received' => 'Stock received',
        'stock_adjusted' => 'Stock adjusted',
    ];
}

function management_action_label(string $action): string
{
    return management_audit_actions()[$action] ?? $action;
}

function management_audit_ready(PDO $pdo): bool
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }

    $statement = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table_name'
    );
    $statement->bindValue(':table_name', panda_table_name('management_audit_events'));
    $statement->execute();
    $ready = (int) $statement->fetchColumn() === 1;

    return $ready;
}

function management_audit_values(?array $values): ?string
{
    if ($values === null || $values === []) {
        return null;
    }

    $clean = [];
    foreach ($values as $key => $value) {
        $name = strtolower((string) $key);
        if (
            str_contains($name, 'password')
            || str_contains($name, 'token')
            || str_contains($name, 'secret')
            || in_array($name, ['email', 'phone', 'csrf', '_csrf', 'session'], true)
        ) {
            continue;
        }
        if (!is_scalar($value) && $value !== null) {
            continue;
        }
        $clean[$name] = $value === null ? null : (string) $value;
    }
    if ($clean === []) {
        return null;
    }

    return json_encode($clean, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
}

function active_admin_actor(PDO $pdo, int $actorId): ?array
{
    if ($actorId < 1) {
        return null;
    }
    $actor = $pdo->prepare(
        'SELECT user_id, full_name, role, status FROM ' . panda_table('users') . ' WHERE user_id = :user_id FOR UPDATE'
    );
    $actor->bindValue(':user_id', $actorId, PDO::PARAM_INT);
    $actor->execute();
    $actorRow = $actor->fetch();
    if ($actorRow === false || (string) $actorRow['status'] !== 'active' || (string) $actorRow['role'] !== 'admin') {
        return null;
    }

    return $actorRow;
}

function active_operations_actor(PDO $pdo, int $actorId): ?array
{
    return management_event_actor($pdo, $actorId, ['admin', 'pharmacist']);
}

function management_event_actor(PDO $pdo, int $actorId, array $roles): ?array
{
    if ($actorId < 1 || $roles === []) {
        return null;
    }
    $actor = $pdo->prepare(
        'SELECT user_id, full_name, role, status FROM ' . panda_table('users') . ' WHERE user_id = :user_id FOR UPDATE'
    );
    $actor->bindValue(':user_id', $actorId, PDO::PARAM_INT);
    $actor->execute();
    $actorRow = $actor->fetch();
    if ($actorRow === false || (string) $actorRow['status'] !== 'active' || !in_array((string) $actorRow['role'], $roles, true)) {
        return null;
    }

    return $actorRow;
}

function record_management_event(PDO $pdo, array $event): void
{
    if (!management_audit_ready($pdo)) {
        return;
    }
    if (!$pdo->inTransaction()) {
        throw new RuntimeException('An audit event must be saved in the same transaction as the change.');
    }

    $action = (string) ($event['action'] ?? '');
    if (!array_key_exists($action, management_audit_actions())) {
        throw new RuntimeException('That activity cannot be recorded.');
    }

    $area = match (true) {
        str_starts_with($action, 'product_') => 'product',
        str_starts_with($action, 'supplier_') => 'supplier',
        str_starts_with($action, 'stock_') => 'stock',
        default => 'account',
    };
    $actorId = (int) ($event['actor_user_id'] ?? 0);
    $actorName = '';
    if ($actorId > 0) {
        $allowedRoles = match (true) {
            str_starts_with($action, 'stock_'),
            str_starts_with($action, 'product_'),
            str_starts_with($action, 'supplier_'),
            $action === 'account_suspended',
            $action === 'account_reactivated' => ['admin', 'pharmacist'],
            default => ['admin'],
        };
        $actorRow = management_event_actor($pdo, $actorId, $allowedRoles);
        if ($actorRow === null) {
            throw new RuntimeException('Only an authorised member of staff can be recorded for this change.');
        }
        $actorName = (string) $actorRow['full_name'];
    } elseif ($action !== 'account_created') {
        throw new RuntimeException('This change has no administrator to record.');
    }

    $insert = $pdo->prepare(
        'INSERT INTO ' . panda_table('management_audit_events') . ' (
            area, action, actor_user_id, actor_name, product_id, product_name,
            target_user_id, target_name, previous_values, new_values, note
         ) VALUES (
            :area, :action, :actor_user_id, :actor_name, :product_id, :product_name,
            :target_user_id, :target_name, :previous_values, :new_values, :note
         )'
    );
    $insert->bindValue(':area', $area);
    $insert->bindValue(':action', $action);
    if ($actorId > 0) {
        $insert->bindValue(':actor_user_id', $actorId, PDO::PARAM_INT);
    } else {
        $insert->bindValue(':actor_user_id', null, PDO::PARAM_NULL);
    }
    $insert->bindValue(':actor_name', $actorName);
    $productId = (int) ($event['product_id'] ?? 0);
    if ($productId > 0) {
        $insert->bindValue(':product_id', $productId, PDO::PARAM_INT);
    } else {
        $insert->bindValue(':product_id', null, PDO::PARAM_NULL);
    }
    $productName = trim((string) ($event['product_name'] ?? ''));
    $insert->bindValue(':product_name', $productName === '' ? null : $productName);
    $targetId = (int) ($event['target_user_id'] ?? 0);
    if ($targetId > 0) {
        $insert->bindValue(':target_user_id', $targetId, PDO::PARAM_INT);
    } else {
        $insert->bindValue(':target_user_id', null, PDO::PARAM_NULL);
    }
    $targetName = trim((string) ($event['target_name'] ?? ''));
    $insert->bindValue(':target_name', $targetName === '' ? null : $targetName);
    $previous = management_audit_values(isset($event['previous']) && is_array($event['previous']) ? $event['previous'] : null);
    $newValues = management_audit_values(isset($event['new']) && is_array($event['new']) ? $event['new'] : null);
    $insert->bindValue(':previous_values', $previous);
    $insert->bindValue(':new_values', $newValues);
    $note = trim((string) ($event['note'] ?? ''));
    $insert->bindValue(':note', $note === '' ? null : clean_text($note, 255));
    $insert->execute();
}

function audit_money(string $amount): string
{
    $cents = ssp_cents($amount);

    return $cents === null ? $amount : number_format($cents / 100, 2, '.', '');
}

function record_product_save_events(PDO $pdo, int $actorId, int $productId, ?array $before, array $after): void
{
    $name = (string) ($after['name'] ?? ($before['name'] ?? ''));
    if ($before === null) {
        record_management_event($pdo, [
            'action' => 'product_created',
            'actor_user_id' => $actorId,
            'product_id' => $productId,
            'product_name' => $name,
            'new' => [
                'name' => $name,
                'category_id' => (string) ($after['category_id'] ?? ''),
                'price' => audit_money((string) ($after['price'] ?? '0')),
                'reorder_level' => (string) ($after['reorder_level'] ?? ''),
                'requires_prescription' => (string) ($after['requires_prescription'] ?? '0'),
                'is_active' => (string) ($after['is_active'] ?? '0'),
                'stock_qty' => (string) ($after['stock_qty'] ?? '0'),
            ],
        ]);

        return;
    }

    $beforePrice = audit_money((string) $before['price']);
    $afterPrice = audit_money((string) $after['price']);
    if ($beforePrice !== $afterPrice) {
        record_management_event($pdo, [
            'action' => 'product_price_changed',
            'actor_user_id' => $actorId,
            'product_id' => $productId,
            'product_name' => $name,
            'previous' => ['price' => $beforePrice],
            'new' => ['price' => $afterPrice],
        ]);
    }

    $beforeActive = (int) $before['is_active'] === 1 ? '1' : '0';
    $afterActive = (int) $after['is_active'] === 1 ? '1' : '0';
    if ($beforeActive !== $afterActive) {
        record_management_event($pdo, [
            'action' => $afterActive === '1' ? 'product_activated' : 'product_deactivated',
            'actor_user_id' => $actorId,
            'product_id' => $productId,
            'product_name' => $name,
            'previous' => ['is_active' => $beforeActive],
            'new' => ['is_active' => $afterActive],
        ]);
    }

    $detailsPrevious = [];
    $detailsNew = [];
    $pairs = [
        'name' => [(string) $before['name'], (string) $after['name']],
        'category_id' => [(string) $before['category_id'], (string) $after['category_id']],
        'description' => [(string) $before['description'], (string) $after['description']],
        'reorder_level' => [(string) $before['reorder_level'], (string) $after['reorder_level']],
        'requires_prescription' => [(string) ((int) $before['requires_prescription']), (string) ((int) $after['requires_prescription'])],
    ];
    foreach ($pairs as $key => $pair) {
        if ($pair[0] !== $pair[1]) {
            $detailsPrevious[$key] = $pair[0];
            $detailsNew[$key] = $pair[1];
        }
    }
    $beforeImage = (string) ($before['image_path'] ?? '');
    $afterImage = (string) ($after['image_path'] ?? '');
    if ($beforeImage !== $afterImage) {
        $detailsPrevious['image'] = $beforeImage === '' ? 'none' : 'replaced';
        $detailsNew['image'] = $afterImage === '' ? 'none' : 'replaced';
    }
    if ($detailsPrevious !== []) {
        record_management_event($pdo, [
            'action' => 'product_edited',
            'actor_user_id' => $actorId,
            'product_id' => $productId,
            'product_name' => $name,
            'previous' => $detailsPrevious,
            'new' => $detailsNew,
        ]);
    }
}

function save_catalog_product(int $actorId, ?int $productId, array $fields): array
{
    $pdo = db();
    $ownsTransaction = !$pdo->inTransaction();
    if ($ownsTransaction) {
        $pdo->beginTransaction();
    }
    try {
        $imagePath = $fields['image_path'] ?? null;
        $replacedImage = null;
        if ($imagePath !== null && $imagePath !== '' && product_image_conflicts((string) $imagePath, (string) ($fields['name'] ?? ''))) {
            throw new RuntimeException('This photograph does not match this medicine and was not saved. Choose a photo of this product.');
        }
        if ($productId === null || $productId < 1) {
            $insert = $pdo->prepare(
                'INSERT INTO ' . panda_table('products') . '
                    (category_id, name, description, price, price_currency, stock_qty, reorder_level, requires_prescription, image_path, is_active)
                 VALUES
                    (:category_id, :name, :description, :price, :price_currency, 0, :reorder_level, :requires_prescription, :image_path, :is_active)'
            );
            $insert->bindValue(':category_id', (int) $fields['category_id'], PDO::PARAM_INT);
            $insert->bindValue(':name', (string) $fields['name']);
            $insert->bindValue(':description', (string) $fields['description']);
            $insert->bindValue(':price', (string) $fields['price']);
            $insert->bindValue(':price_currency', 'GHS');
            $insert->bindValue(':reorder_level', (int) $fields['reorder_level'], PDO::PARAM_INT);
            $insert->bindValue(':requires_prescription', (int) $fields['requires_prescription'], PDO::PARAM_INT);
            if ($imagePath !== null && $imagePath !== '') {
                $insert->bindValue(':image_path', (string) $imagePath);
            } else {
                $insert->bindValue(':image_path', null, PDO::PARAM_NULL);
            }
            $insert->bindValue(':is_active', (int) $fields['is_active'], PDO::PARAM_INT);
            $insert->execute();
            $productId = (int) $pdo->lastInsertId();
            $stock = (int) ($fields['stock_qty'] ?? 0);
            if ($stock > 0) {
                $openingOptions = [];
                $receivedOn = trim((string) ($fields['received_on'] ?? ''));
                if ($receivedOn !== '') {
                    $openingOptions['received_on'] = $receivedOn;
                }
                $received = receive_product_batch(
                    $pdo,
                    $productId,
                    (string) ($fields['batch_code'] ?? ''),
                    (string) ($fields['expiry_date'] ?? ''),
                    $stock,
                    $actorId,
                    $openingOptions
                );
                if ($received['ok'] !== true) {
                    throw new RuntimeException((string) ($received['error'] ?? 'The opening stock could not be recorded.'));
                }
            }
            record_product_save_events($pdo, $actorId, $productId, null, [
                'name' => (string) $fields['name'],
                'category_id' => (int) $fields['category_id'],
                'description' => (string) $fields['description'],
                'price' => (string) $fields['price'],
                'reorder_level' => (int) $fields['reorder_level'],
                'requires_prescription' => (int) $fields['requires_prescription'],
                'is_active' => (int) $fields['is_active'],
                'image_path' => $imagePath,
                'stock_qty' => $stock,
            ]);
        } else {
            $locked = $pdo->prepare('SELECT * FROM ' . panda_table('products') . ' WHERE product_id = :product_id FOR UPDATE');
            $locked->bindValue(':product_id', $productId, PDO::PARAM_INT);
            $locked->execute();
            $before = $locked->fetch();
            if ($before === false) {
                throw new RuntimeException('That product was not found.');
            }
            if ((string) ($before['catalogue_state'] ?? 'current') === 'archived') {
                throw new RuntimeException('This medicine is archived with its order history.');
            }
            $keptImage = $before['image_path'];
            if ($imagePath !== null && $imagePath !== '') {
                if (!empty($before['image_path'])) {
                    $replacedImage = (string) $before['image_path'];
                }
                $keptImage = $imagePath;
            }
            $update = $pdo->prepare(
                'UPDATE ' . panda_table('products') . '
                 SET category_id = :category_id, name = :name, description = :description, price = :price,
                     archived_ssp_price = CASE
                         WHEN price_currency = \'SSP\' AND archived_ssp_price IS NULL THEN price
                         ELSE archived_ssp_price
                     END,
                     price_currency = \'GHS\',
                     reorder_level = :reorder_level, requires_prescription = :requires_prescription,
                     image_path = :image_path, is_active = :is_active
                 WHERE product_id = :product_id'
            );
            $update->bindValue(':category_id', (int) $fields['category_id'], PDO::PARAM_INT);
            $update->bindValue(':name', (string) $fields['name']);
            $update->bindValue(':description', (string) $fields['description']);
            $update->bindValue(':price', (string) $fields['price']);
            $update->bindValue(':reorder_level', (int) $fields['reorder_level'], PDO::PARAM_INT);
            $update->bindValue(':requires_prescription', (int) $fields['requires_prescription'], PDO::PARAM_INT);
            if ($keptImage === null || $keptImage === '') {
                $update->bindValue(':image_path', null, PDO::PARAM_NULL);
            } else {
                $update->bindValue(':image_path', (string) $keptImage);
            }
            $update->bindValue(':is_active', (int) $fields['is_active'], PDO::PARAM_INT);
            $update->bindValue(':product_id', $productId, PDO::PARAM_INT);
            $update->execute();
            if (array_key_exists('stock_qty', $fields)) {
                $applied = apply_catalog_stock_target(
                    $pdo,
                    $productId,
                    $actorId,
                    (int) $fields['stock_qty'],
                    (string) ($fields['batch_code'] ?? ''),
                    (string) ($fields['expiry_date'] ?? ''),
                    (string) ($fields['received_on'] ?? '')
                );
                if (($applied['ok'] ?? false) !== true) {
                    throw new RuntimeException((string) ($applied['error'] ?? 'The stock quantity could not be updated.'));
                }
            }
            record_product_save_events($pdo, $actorId, $productId, $before, [
                'name' => (string) $fields['name'],
                'category_id' => (int) $fields['category_id'],
                'description' => (string) $fields['description'],
                'price' => (string) $fields['price'],
                'reorder_level' => (int) $fields['reorder_level'],
                'requires_prescription' => (int) $fields['requires_prescription'],
                'is_active' => (int) $fields['is_active'],
                'image_path' => $keptImage,
            ]);
        }

        if ($ownsTransaction) {
            $pdo->commit();
        }

        return ['ok' => true, 'product_id' => $productId, 'replaced_image' => $replacedImage];
    } catch (Throwable $exception) {
        if ($ownsTransaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if (!$ownsTransaction) {
            throw $exception;
        }
        error_log($exception->getMessage());
        $message = 'The product could not be saved.';
        if ($exception instanceof RuntimeException) {
            $detail = trim($exception->getMessage());
            if ($detail !== '' && !str_contains($detail, 'SQLSTATE')) {
                $message = $detail;
            }
        }

        return ['ok' => false, 'error' => $message];
    }
}

function toggle_catalog_product(int $actorId, int $productId): array
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $statement = $pdo->prepare(
            'SELECT product_id, name, is_active, catalogue_state FROM ' . panda_table('products') . ' WHERE product_id = :product_id FOR UPDATE'
        );
        $statement->bindValue(':product_id', $productId, PDO::PARAM_INT);
        $statement->execute();
        $product = $statement->fetch();
        if ($product === false) {
            $pdo->rollBack();

            return ['ok' => false, 'error' => 'That product was not found.'];
        }
        if ((string) ($product['catalogue_state'] ?? 'current') === 'archived') {
            $pdo->rollBack();

            return ['ok' => false, 'error' => 'This medicine is archived with its order history.'];
        }

        $nowActive = (int) $product['is_active'] === 1 ? 0 : 1;
        $update = $pdo->prepare('UPDATE ' . panda_table('products') . ' SET is_active = :is_active WHERE product_id = :product_id');
        $update->bindValue(':is_active', $nowActive, PDO::PARAM_INT);
        $update->bindValue(':product_id', $productId, PDO::PARAM_INT);
        $update->execute();
        record_management_event($pdo, [
            'action' => $nowActive === 1 ? 'product_activated' : 'product_deactivated',
            'actor_user_id' => $actorId,
            'product_id' => $productId,
            'product_name' => (string) $product['name'],
            'previous' => ['is_active' => (string) $product['is_active']],
            'new' => ['is_active' => (string) $nowActive],
        ]);
        $pdo->commit();

        return [
            'ok' => true,
            'message' => $nowActive === 1 ? 'The product is active.' : 'The product is hidden from the shop.',
        ];
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log($exception->getMessage());

        return ['ok' => false, 'error' => 'The product could not be updated.'];
    }
}

function delete_catalog_product(int $actorId, int $productId): array
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        if (active_operations_actor($pdo, $actorId) === null) {
            $pdo->rollBack();

            return ['ok' => false, 'error' => 'You cannot change medicines from this account.'];
        }
        $statement = $pdo->prepare(
            'SELECT product_id, name, price, is_active, image_path FROM ' . panda_table('products') . ' WHERE product_id = :product_id FOR UPDATE'
        );
        $statement->bindValue(':product_id', $productId, PDO::PARAM_INT);
        $statement->execute();
        $product = $statement->fetch();
        if ($product === false) {
            $pdo->rollBack();

            return ['ok' => false, 'error' => 'That product was not found.'];
        }

        $history = [
            'order_items' => 'This medicine is on an order, so it cannot be deleted. Deactivate it instead.',
            'product_batches' => 'This medicine has stock batches, so it cannot be deleted. Deactivate it instead.',
            'stock_receipts' => 'This medicine has delivery records, so it cannot be deleted. Deactivate it instead.',
            'stock_adjustments' => 'This medicine has stock adjustments, so it cannot be deleted. Deactivate it instead.',
            'stock_movements' => 'This medicine has stock history, so it cannot be deleted. Deactivate it instead.',
            'product_reviews' => 'This medicine has a customer review, so it cannot be deleted. Deactivate it instead.',
        ];
        foreach ($history as $table => $message) {
            $count = $pdo->prepare('SELECT COUNT(*) FROM ' . panda_table($table) . ' WHERE product_id = :product_id');
            $count->bindValue(':product_id', $productId, PDO::PARAM_INT);
            $count->execute();
            if ((int) $count->fetchColumn() > 0) {
                $pdo->rollBack();

                return ['ok' => false, 'error' => $message];
            }
        }

        record_management_event($pdo, [
            'action' => 'product_deleted',
            'actor_user_id' => $actorId,
            'product_id' => $productId,
            'product_name' => (string) $product['name'],
            'previous' => [
                'name' => (string) $product['name'],
                'price' => audit_money((string) $product['price']),
                'is_active' => (string) $product['is_active'],
            ],
        ]);
        $delete = $pdo->prepare('DELETE FROM ' . panda_table('products') . ' WHERE product_id = :product_id');
        $delete->bindValue(':product_id', $productId, PDO::PARAM_INT);
        $delete->execute();
        $pdo->commit();

        return [
            'ok' => true,
            'message' => 'The product was deleted.',
            'image_path' => isset($product['image_path']) ? (string) $product['image_path'] : null,
        ];
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log($exception->getMessage());

        return ['ok' => false, 'error' => 'The product could not be deleted. Deactivate it instead.'];
    }
}

function save_catalog_category(int $actorId, int $categoryId, array $input): array
{
    $name = clean_text($input['name'] ?? '', 120);
    $description = clean_text($input['description'] ?? '', 255);
    $active = !empty($input['is_active']);
    $values = [
        'name' => $name,
        'description' => $description,
        'is_active' => $active,
    ];

    $pdo = db();
    $pdo->beginTransaction();
    try {
        if (active_operations_actor($pdo, $actorId) === null) {
            $pdo->rollBack();

            return ['ok' => false, 'error' => 'You cannot change categories from this account.', 'values' => $values];
        }
        if (mb_strlen($name) < 2) {
            $pdo->rollBack();

            return ['ok' => false, 'errors' => ['name' => 'Enter the category name.'], 'values' => $values];
        }

        $duplicate = $pdo->prepare(
            'SELECT category_id FROM ' . panda_table('categories') . ' WHERE name = :name AND category_id <> :category_id FOR UPDATE'
        );
        $duplicate->bindValue(':name', $name);
        $duplicate->bindValue(':category_id', $categoryId, PDO::PARAM_INT);
        $duplicate->execute();
        if ($duplicate->fetch() !== false) {
            $pdo->rollBack();

            return ['ok' => false, 'errors' => ['name' => 'A category with this name already exists.'], 'values' => $values];
        }

        if ($categoryId > 0) {
            $existing = $pdo->prepare('SELECT category_id FROM ' . panda_table('categories') . ' WHERE category_id = :category_id FOR UPDATE');
            $existing->bindValue(':category_id', $categoryId, PDO::PARAM_INT);
            $existing->execute();
            if ($existing->fetch() === false) {
                $pdo->rollBack();

                return ['ok' => false, 'error' => 'That category was not found.', 'values' => $values];
            }
            $update = $pdo->prepare(
                'UPDATE ' . panda_table('categories') . ' SET name = :name, description = :description, is_active = :is_active WHERE category_id = :category_id'
            );
            $update->bindValue(':category_id', $categoryId, PDO::PARAM_INT);
        } else {
            $update = $pdo->prepare(
                'INSERT INTO ' . panda_table('categories') . ' (name, description, is_active) VALUES (:name, :description, :is_active)'
            );
        }
        $update->bindValue(':name', $name);
        $update->bindValue(':description', $description !== '' ? $description : null);
        $update->bindValue(':is_active', $active ? 1 : 0, PDO::PARAM_INT);
        $update->execute();
        $savedId = $categoryId > 0 ? $categoryId : (int) $pdo->lastInsertId();
        $pdo->commit();

        return [
            'ok' => true,
            'category_id' => $savedId,
            'message' => $categoryId > 0 ? 'The category was updated.' : 'The category was added.',
        ];
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log($exception->getMessage());

        return ['ok' => false, 'error' => 'The category could not be saved.', 'values' => $values];
    }
}

function toggle_catalog_category(int $actorId, int $categoryId): array
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        if (active_operations_actor($pdo, $actorId) === null) {
            $pdo->rollBack();

            return ['ok' => false, 'error' => 'You cannot change categories from this account.'];
        }
        $statement = $pdo->prepare(
            'SELECT category_id, is_active FROM ' . panda_table('categories') . ' WHERE category_id = :category_id FOR UPDATE'
        );
        $statement->bindValue(':category_id', $categoryId, PDO::PARAM_INT);
        $statement->execute();
        $category = $statement->fetch();
        if ($category === false) {
            $pdo->rollBack();

            return ['ok' => false, 'error' => 'That category was not found.'];
        }
        $update = $pdo->prepare(
            'UPDATE ' . panda_table('categories') . ' SET is_active = IF(is_active = 1, 0, 1) WHERE category_id = :category_id'
        );
        $update->bindValue(':category_id', $categoryId, PDO::PARAM_INT);
        $update->execute();
        $pdo->commit();

        return [
            'ok' => true,
            'message' => (int) $category['is_active'] === 1 ? 'The category is inactive.' : 'The category is active.',
        ];
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log($exception->getMessage());

        return ['ok' => false, 'error' => 'The category could not be updated.'];
    }
}

function delete_catalog_category(int $actorId, int $categoryId): array
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        if (active_operations_actor($pdo, $actorId) === null) {
            $pdo->rollBack();

            return ['ok' => false, 'error' => 'You cannot change categories from this account.'];
        }
        $statement = $pdo->prepare('SELECT category_id FROM ' . panda_table('categories') . ' WHERE category_id = :category_id FOR UPDATE');
        $statement->bindValue(':category_id', $categoryId, PDO::PARAM_INT);
        $statement->execute();
        if ($statement->fetch() === false) {
            $pdo->rollBack();

            return ['ok' => false, 'error' => 'That category was not found.'];
        }
        $count = $pdo->prepare('SELECT COUNT(*) FROM ' . panda_table('products') . ' WHERE category_id = :category_id');
        $count->bindValue(':category_id', $categoryId, PDO::PARAM_INT);
        $count->execute();
        if ((int) $count->fetchColumn() > 0) {
            $pdo->rollBack();

            return ['ok' => false, 'error' => 'This category still has medicines, so it cannot be deleted. Deactivate the category instead.'];
        }
        $delete = $pdo->prepare('DELETE FROM ' . panda_table('categories') . ' WHERE category_id = :category_id');
        $delete->bindValue(':category_id', $categoryId, PDO::PARAM_INT);
        $delete->execute();
        $pdo->commit();

        return ['ok' => true, 'message' => 'The category was deleted.'];
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log($exception->getMessage());

        return ['ok' => false, 'error' => 'The category could not be deleted.'];
    }
}

function register_customer_account(string $fullName, string $email, string $phone, string $password): array
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $statement = $pdo->prepare(
            'INSERT INTO ' . panda_table('users') . ' (full_name, email, phone, password_hash, role, status)
             VALUES (:full_name, :email, :phone, :password_hash, :role, :status)'
        );
        $statement->execute([
            'full_name' => $fullName,
            'email' => $email,
            'phone' => $phone,
            'password_hash' => password_hash($password, PASSWORD_DEFAULT),
            'role' => 'customer',
            'status' => 'active',
        ]);
        $userId = (int) $pdo->lastInsertId();
        record_management_event($pdo, [
            'action' => 'account_created',
            'actor_user_id' => null,
            'target_user_id' => $userId,
            'target_name' => $fullName,
            'new' => ['role' => 'customer', 'status' => 'active'],
            'note' => 'Created through the customer registration form.',
        ]);
        $pdo->commit();

        return ['ok' => true, 'user_id' => $userId];
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($exception instanceof PDOException && (string) $exception->getCode() === '23000') {
            return ['ok' => false, 'error' => 'An account with this email already exists.'];
        }
        throw $exception;
    }
}

function register_clinic_account(array $clean, string $password): array
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $userStatement = $pdo->prepare(
            'INSERT INTO ' . panda_table('users') . ' (full_name, email, phone, password_hash, role, status)
             VALUES (:full_name, :email, :phone, :password_hash, :role, :status)'
        );
        $userStatement->execute([
            'full_name' => $clean['contact_person'],
            'email' => $clean['email'],
            'phone' => $clean['phone'],
            'password_hash' => password_hash($password, PASSWORD_DEFAULT),
            'role' => 'clinic',
            'status' => 'pending',
        ]);
        $userId = (int) $pdo->lastInsertId();
        $profile = $pdo->prepare(
            'INSERT INTO ' . panda_table('clinic_profiles') . '
                (user_id, facility_name, facility_type, registration_no, contact_person, address)
             VALUES
                (:user_id, :facility_name, :facility_type, :registration_no, :contact_person, :address)'
        );
        $profile->execute([
            'user_id' => $userId,
            'facility_name' => $clean['facility_name'],
            'facility_type' => $clean['facility_type'],
            'registration_no' => $clean['registration_no'],
            'contact_person' => $clean['contact_person'],
            'address' => $clean['address'],
        ]);
        $statusToken = null;
        if (clinic_decision_storage_ready($pdo)) {
            $issued = clinic_status_token();
            $statusToken = $issued['token'];
            $tokenUpdate = $pdo->prepare(
                'UPDATE ' . panda_table('clinic_profiles') . '
                 SET status_token_hash = :token_hash, status_token_expires = :token_expires
                 WHERE user_id = :user_id'
            );
            $tokenUpdate->execute([
                'token_hash' => $issued['hash'],
                'token_expires' => $issued['expires'],
                'user_id' => $userId,
            ]);
        }
        record_management_event($pdo, [
            'action' => 'account_created',
            'actor_user_id' => null,
            'target_user_id' => $userId,
            'target_name' => (string) $clean['contact_person'],
            'new' => [
                'role' => 'clinic',
                'status' => 'pending',
                'facility_name' => (string) $clean['facility_name'],
            ],
            'note' => 'Created through the clinic registration form.',
        ]);
        $pdo->commit();

        return ['ok' => true, 'user_id' => $userId, 'status_token' => $statusToken];
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($exception instanceof PDOException && (string) $exception->getCode() === '23000') {
            return ['ok' => false, 'error' => 'An account with this email or registration number already exists.'];
        }
        throw $exception;
    }
}

function management_activity_page(array $query): array
{
    $actions = management_audit_actions();
    $area = (string) ($query['area'] ?? '');
    if (!in_array($area, ['', 'product', 'account', 'supplier', 'stock'], true)) {
        $area = '';
    }
    $action = (string) ($query['action'] ?? '');
    if (!array_key_exists($action, $actions)) {
        $action = '';
    }
    $search = clean_text((string) ($query['q'] ?? ''), 80);
    $from = (string) ($query['from'] ?? '');
    $to = (string) ($query['to'] ?? '');
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) !== 1) {
        $from = '';
    }
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $to) !== 1) {
        $to = '';
    }
    $page = max(1, (int) ($query['page'] ?? 1));
    $perPage = 25;
    $filters = compact('area', 'action', 'search', 'from', 'to');

    if (!management_audit_ready(db())) {
        return [
            'ready' => false,
            'rows' => [],
            'total' => 0,
            'page' => 1,
            'pages' => 1,
            'filters' => $filters,
        ];
    }

    $where = [];
    $params = [];
    if ($area !== '') {
        $where[] = 'area = :area';
        $params['area'] = $area;
    }
    if ($action !== '') {
        $where[] = 'action = :action';
        $params['action'] = $action;
    }
    if ($search !== '') {
        $where[] = '(product_name LIKE :search_product OR target_name LIKE :search_target OR actor_name LIKE :search_actor
            OR product_id = :search_product_id OR target_user_id = :search_target_id OR actor_user_id = :search_actor_id)';
        $like = '%' . addcslashes($search, '%_\\') . '%';
        $searchId = ctype_digit($search) ? (int) $search : 0;
        $params['search_product'] = $like;
        $params['search_target'] = $like;
        $params['search_actor'] = $like;
        $params['search_product_id'] = $searchId;
        $params['search_target_id'] = $searchId;
        $params['search_actor_id'] = $searchId;
    }
    if ($from !== '') {
        $where[] = 'created_at >= :range_from';
        $params['range_from'] = $from . ' 00:00:00';
    }
    if ($to !== '') {
        $where[] = 'created_at < DATE_ADD(:range_to, INTERVAL 1 DAY)';
        $params['range_to'] = $to . ' 00:00:00';
    }
    $sqlWhere = $where === [] ? '' : ' WHERE ' . implode(' AND ', $where);

    $count = db()->prepare('SELECT COUNT(*) FROM ' . panda_table('management_audit_events') . '' . $sqlWhere);
    foreach ($params as $key => $value) {
        $count->bindValue(':' . $key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $count->execute();
    $total = (int) $count->fetchColumn();
    $pages = max(1, (int) ceil($total / $perPage));
    if ($page > $pages) {
        $page = $pages;
    }
    $offset = ($page - 1) * $perPage;

    $rows = db()->prepare(
        'SELECT event_id, area, action, actor_user_id, actor_name, product_id, product_name,
                target_user_id, target_name, previous_values, new_values, note, created_at
         FROM ' . panda_table('management_audit_events') . '' . $sqlWhere . '
         ORDER BY created_at DESC, event_id DESC
         LIMIT ' . (int) $perPage . ' OFFSET ' . (int) $offset
    );
    foreach ($params as $key => $value) {
        $rows->bindValue(':' . $key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $rows->execute();

    return [
        'ready' => true,
        'rows' => $rows->fetchAll(),
        'total' => $total,
        'page' => $page,
        'pages' => $pages,
        'filters' => $filters,
    ];
}

function management_audit_pairs(?string $json): string
{
    if ($json === null || trim($json) === '') {
        return '—';
    }
    try {
        $decoded = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
    } catch (Throwable) {
        return '—';
    }
    if (!is_array($decoded) || $decoded === []) {
        return '—';
    }

    $lines = [];
    foreach ($decoded as $key => $value) {
        $label = ucfirst(str_replace('_', ' ', (string) $key));
        $shown = $value === null ? 'none' : (string) $value;
        if ((string) $key === 'is_active') {
            $shown = $shown === '1' ? 'active' : 'hidden';
        }
        $lines[] = $label . ': ' . $shown;
    }

    return implode("\n", $lines);
}
