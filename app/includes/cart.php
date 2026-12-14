<?php

declare(strict_types=1);

function cart_items(): array
{
    $stored = $_SESSION['cart'] ?? [];
    if (!is_array($stored)) {
        $_SESSION['cart'] = [];
        return [];
    }

    $items = [];
    foreach ($stored as $productId => $quantity) {
        $id = (int) $productId;
        $qty = (int) $quantity;
        if ($id > 0 && $qty > 0) {
            $items[$id] = $qty;
        }
    }

    if ($items !== $stored) {
        $_SESSION['cart'] = $items;
    }

    return $items;
}

function cart_count(): int
{
    return array_sum(cart_items());
}

function cart_save(array $items): void
{
    $_SESSION['cart'] = $items;
}

function cart_product_row(int $productId): ?array
{
    $statement = db()->prepare(
        'SELECT p.product_id, p.name, p.price, p.price_currency, p.archived_ssp_price, ' . sellable_stock_expression('p') . ' AS stock_qty, p.requires_prescription, p.image_path, p.is_active,
                c.name AS category_name, c.is_active AS category_active
         FROM ' . panda_table('products') . ' p
         INNER JOIN ' . panda_table('categories') . ' c ON c.category_id = p.category_id
         WHERE p.product_id = :product_id'
    );
    $statement->bindValue(':product_id', $productId, PDO::PARAM_INT);
    $statement->execute();
    $row = $statement->fetch();

    return $row === false ? null : $row;
}

function cart_product_sellable(array $row): bool
{
    return (int) $row['is_active'] === 1 && (int) $row['category_active'] === 1;
}

function cart_add(int $productId, int $quantity): array
{
    if ($productId < 1 || $quantity < 1) {
        return ['ok' => false, 'error' => 'Choose a quantity of at least 1.'];
    }

    $product = cart_product_row($productId);
    if ($product === null || !cart_product_sellable($product)) {
        return ['ok' => false, 'error' => 'That medicine is not available.'];
    }
    if (!product_priced_in_ghs($product)) {
        return ['ok' => false, 'error' => 'This medicine does not have a selling price in GH₵ yet.'];
    }

    $stock = (int) $product['stock_qty'];
    if ($stock < 1) {
        return ['ok' => false, 'error' => 'That medicine is unavailable.'];
    }

    $items = cart_items();
    $next = ($items[$productId] ?? 0) + $quantity;
    if ($next > $stock) {
        return ['ok' => false, 'error' => 'Only ' . $stock . ' are in stock.'];
    }
    if ($next > 1000000) {
        return ['ok' => false, 'error' => 'That quantity is too large.'];
    }

    $items[$productId] = $next;
    cart_save($items);

    return ['ok' => true];
}

function cart_update(int $productId, int $quantity): array
{
    $items = cart_items();
    if (!isset($items[$productId])) {
        return ['ok' => false, 'error' => 'That medicine is not in your basket.'];
    }
    if ($quantity < 1) {
        return ['ok' => false, 'error' => 'Enter a quantity of at least 1, or remove the medicine.'];
    }

    $product = cart_product_row($productId);
    if ($product === null || !cart_product_sellable($product)) {
        unset($items[$productId]);
        cart_save($items);
        return ['ok' => false, 'error' => 'That medicine is no longer available and was removed.'];
    }

    $stock = (int) $product['stock_qty'];
    if ($quantity > $stock) {
        return ['ok' => false, 'error' => 'Only ' . $stock . ' are in stock.'];
    }

    $items[$productId] = $quantity;
    cart_save($items);

    return ['ok' => true];
}

function cart_remove(int $productId): void
{
    $items = cart_items();
    unset($items[$productId]);
    cart_save($items);
}

function cart_clear(): void
{
    cart_save([]);
}

function request_return_path(): string
{
    $safe = safe_internal_path((string) ($_SERVER['REQUEST_URI'] ?? ''));

    return $safe ?? url('products.php');
}

function cart_after_url(?string $returnTo, bool $openDrawer): string
{
    if ($returnTo === null || $returnTo === '') {
        return url('cart.php');
    }
    if (!$openDrawer || preg_match('#/cart\.php(?:\?|$)#', $returnTo) === 1) {
        return $returnTo;
    }
    if (str_contains($returnTo, 'open_cart=')) {
        return $returnTo;
    }

    return $returnTo . (str_contains($returnTo, '?') ? '&' : '?') . 'open_cart=1';
}

function cart_quote(bool $dropUnavailable = false): array
{
    $items = cart_items();
    $lines = [];
    $removed = [];
    $blocked = false;
    $subtotal = 0;
    $needsPrescription = false;

    foreach ($items as $productId => $quantity) {
        $product = cart_product_row((int) $productId);
        if ($product === null || !cart_product_sellable($product)) {
            $removed[] = is_array($product) ? (string) $product['name'] : 'A medicine';
            unset($items[$productId]);
            continue;
        }

        $stock = (int) $product['stock_qty'];
        $priced = product_priced_in_ghs($product);
        $unitCents = $priced ? ssp_cents((string) $product['price']) : null;
        $lineCents = $unitCents === null ? null : ssp_multiply_cents($unitCents, (int) $quantity);
        $problem = null;
        if ($stock < 1) {
            $problem = 'Unavailable';
        } elseif ((int) $quantity > $stock) {
            $problem = 'Only ' . $stock . ' are in stock.';
        } elseif (!$priced) {
            $problem = 'GH₵ price not set';
        } elseif ($unitCents === null || $unitCents < 1 || $lineCents === null) {
            $problem = 'This price cannot be used.';
        }

        if ($problem !== null) {
            $blocked = true;
        } elseif ((int) $product['requires_prescription'] === 1) {
            $needsPrescription = true;
        }

        if ($problem !== 'This price cannot be used.' && $lineCents !== null) {
            $subtotal += $lineCents;
        }

        $lines[] = [
            'product_id' => (int) $product['product_id'],
            'name' => (string) $product['name'],
            'quantity' => (int) $quantity,
            'stock_qty' => $stock,
            'unit_price' => $unitCents === null ? '0.00' : cents_to_ssp($unitCents),
            'line_total' => $lineCents === null ? '0.00' : cents_to_ssp($lineCents),
            'requires_prescription' => (int) $product['requires_prescription'] === 1,
            'image_path' => isset($product['image_path']) ? (string) $product['image_path'] : '',
            'problem' => $problem,
        ];
    }

    if ($dropUnavailable) {
        cart_save($items);
    }

    if ($subtotal > 999999999999) {
        $blocked = true;
    }

    return [
        'lines' => $lines,
        'removed' => $removed,
        'blocked' => $blocked || $lines === [],
        'subtotal' => cents_to_ssp(min($subtotal, 999999999999)),
        'subtotal_cents' => $subtotal,
        'needs_prescription' => $needsPrescription,
    ];
}

function delivery_fee_cents(): ?int
{
    if (strtoupper(trim((string) setting('delivery_fee_currency', ''))) !== 'GHS') {
        return null;
    }

    return ssp_cents(setting('delivery_fee', ''));
}

function checkout_totals(string $fulfilment, int $subtotalCents): array
{
    $fee = 0;
    if ($fulfilment === 'delivery') {
        $fee = delivery_fee_cents();
        if ($fee === null) {
            return ['ok' => false, 'error' => 'The delivery fee is not configured.'];
        }
    }

    if ($subtotalCents > 999999999999 - $fee) {
        return ['ok' => false, 'error' => 'The order total is too large.'];
    }

    $total = $subtotalCents + $fee;

    return [
        'ok' => true,
        'delivery_fee' => cents_to_ssp($fee),
        'total' => cents_to_ssp($total),
        'delivery_fee_cents' => $fee,
        'total_cents' => $total,
    ];
}

function checkout_input(array $input): array
{
    $fulfilment = (string) ($input['fulfilment'] ?? '');
    if (!in_array($fulfilment, ['collection', 'delivery'], true)) {
        $fulfilment = '';
    }

    $method = (string) ($input['payment_method'] ?? '');
    $allowedMethods = ['cash_on_delivery'];
    if (paystack_checkout_enabled()) {
        $allowedMethods[] = 'paystack';
    }
    if (!in_array($method, $allowedMethods, true)) {
        $method = '';
    }
    $details = prescription_details_text($input['prescription_details'] ?? '');

    return [
        'fulfilment' => $fulfilment,
        'delivery_address' => clean_text($input['delivery_address'] ?? '', 255, false),
        'contact_phone' => presented_phone((string) ($input['contact_phone'] ?? '')),
        'note' => clean_text($input['note'] ?? '', 500, false),
        'payment_method' => $method,
        'prescription_details' => $details['text'],
        'prescription_details_too_long' => $details['too_long'],
    ];
}

/**
 * @return array{text: string, too_long: bool}
 */
function prescription_details_text(mixed $value): array
{
    if (!is_string($value)) {
        return ['text' => '', 'too_long' => false];
    }
    $value = str_replace(["\0", "\r\n", "\r"], ["", "\n", "\n"], $value);
    $value = trim(preg_replace('/[ \t]+/', ' ', $value) ?? '');
    $tooLong = mb_strlen($value) > 4000;
    if ($tooLong) {
        $value = mb_substr($value, 0, 4000);
    }

    return ['text' => $value, 'too_long' => $tooLong];
}

function validate_checkout(array $values, array $quote, ?array $user = null): array
{
    $errors = [];
    if ($quote['lines'] === []) {
        $errors['form'] = 'Your basket is empty.';
    } elseif ($quote['blocked']) {
        $errors['form'] = 'Fix the quantities in your basket before checkout.';
    }

    if (!in_array($values['fulfilment'], ['collection', 'delivery'], true)) {
        $errors['fulfilment'] = 'Choose collection or delivery.';
    }

    if (contact_phone_for_order((string) ($values['contact_phone'] ?? '')) === null) {
        $errors['contact_phone'] = phone_field_message();
    }

    if (($user['role'] ?? '') === 'guest') {
        if (guest_person_name($user['full_name'] ?? '') === null) {
            $errors['full_name'] = 'Enter the name for this order.';
        }
        if (($values['payment_method'] ?? '') === 'paystack' && guest_email_value($user['email'] ?? '') === null) {
            $errors['guest_email'] = 'Enter your email address before Mobile Money checkout. A guest order has no account email, and payment is not started without one.';
        }
    }

    if ($values['fulfilment'] === 'delivery' && mb_strlen(trim($values['delivery_address'])) < 5) {
        $errors['delivery_address'] = 'Enter the delivery address.';
    }

    $methods = [];
    if ($values['fulfilment'] === 'delivery') {
        $methods[] = 'cash_on_delivery';
    }
    if (paystack_checkout_enabled()) {
        $methods[] = 'paystack';
    }
    if ($values['fulfilment'] !== '' && !in_array($values['payment_method'], $methods, true)) {
        if ($values['fulfilment'] === 'collection' && $values['payment_method'] === 'cash_on_delivery') {
            $errors['payment_method'] = paystack_checkout_enabled()
                ? 'Cash on delivery is only available when the order is delivered. Choose delivery, or pay with Mobile Money for collection.'
                : 'Cash on delivery is only available when the order is delivered.';
        } else {
            $errors['payment_method'] = 'Choose Cash on delivery or Mobile Money.';
        }
    }

    if ($values['fulfilment'] === 'delivery' && delivery_fee_cents() === null) {
        $errors['form'] = 'The GH₵ delivery fee has not been entered. Delivery cannot be priced until an administrator saves it.';
    }

    if (!empty($values['prescription_details_too_long'])) {
        $errors['prescription_details'] = 'Prescription details must be 4,000 characters or fewer.';
    } elseif ((string) ($values['prescription_details'] ?? '') !== '' && mb_strlen((string) $values['prescription_details']) < 10) {
        $errors['prescription_details'] = 'Enter the medicine names, strengths, dosage and instructions, or leave this blank.';
    }

    return $errors;
}

function allocate_order_number(PDO $pdo): string
{
    $statement = $pdo->prepare(
        'SELECT next_number FROM ' . panda_table('order_counters') . ' WHERE counter_name = :counter_name FOR UPDATE'
    );
    $statement->bindValue(':counter_name', 'order');
    $statement->execute();
    $next = $statement->fetchColumn();
    if ($next === false) {
        throw new RuntimeException('Order numbering is not configured.');
    }

    $number = (int) $next;
    if ($number < 10) {
        throw new RuntimeException('Order numbering is not configured.');
    }

    $update = $pdo->prepare(
        'UPDATE ' . panda_table('order_counters') . ' SET next_number = next_number + 1 WHERE counter_name = :counter_name'
    );
    $update->bindValue(':counter_name', 'order');
    $update->execute();

    if ($number < 10000) {
        return str_pad((string) $number, 4, '0', STR_PAD_LEFT);
    }

    return (string) $number;
}

function checkout_requests_ready(?PDO $pdo = null): bool
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }

    try {
        $pdo ??= db();
        $ready = guest_table_exists($pdo, 'checkout_requests');
    } catch (Throwable) {
        $ready = false;
    }

    return $ready;
}

function checkout_key_hash(string $key): ?string
{
    if (preg_match('/\A[a-f0-9]{64}\z/', $key) !== 1) {
        return null;
    }

    return hash('sha256', $key);
}

/**
 * @return array{order_id: int, user_id: int|null}|null
 */
function checkout_request_order(PDO $pdo, string $keyHash, bool $lock = false): ?array
{
    $statement = $pdo->prepare(
        'SELECT cr.order_id, o.user_id
         FROM ' . panda_table('checkout_requests') . ' cr
         INNER JOIN ' . panda_table('orders') . ' o ON o.order_id = cr.order_id
         WHERE cr.key_hash = :key_hash'
        . ($lock ? ' FOR UPDATE' : '')
    );
    $statement->bindValue(':key_hash', $keyHash);
    $statement->execute();
    $row = $statement->fetch();
    if ($row === false) {
        return null;
    }

    return [
        'order_id' => (int) $row['order_id'],
        'user_id' => $row['user_id'] === null ? null : (int) $row['user_id'],
    ];
}

/**
 * @param array{order_id: int, user_id: int|null} $existing
 * @param array<string, string> $values
 * @return array{ok: bool, order_id?: int, replay?: bool, errors?: array<string, string>, values?: array<string, string>}
 */
function checkout_replay_decision(array $user, array $existing, array $values): array
{
    $isGuest = ($user['role'] ?? '') === 'guest';
    $ownsReplay = $isGuest
        ? $existing['user_id'] === null
        : $existing['user_id'] !== null && (int) $existing['user_id'] === (int) ($user['user_id'] ?? 0);
    if (!$ownsReplay) {
        return ['ok' => false, 'errors' => ['form' => 'This checkout was already submitted.'], 'values' => $values];
    }

    return ['ok' => true, 'order_id' => $existing['order_id'], 'replay' => true];
}

function checkout_duplicate_key(Throwable $exception): bool
{
    if (!$exception instanceof PDOException) {
        return false;
    }

    $info = $exception->errorInfo ?? null;
    $state = is_array($info) ? (string) ($info[0] ?? '') : '';
    $code = is_array($info) ? (int) ($info[1] ?? 0) : 0;

    return $state === '23000' || $code === 1062;
}

function checkout_deadlock(Throwable $exception): bool
{
    if (!$exception instanceof PDOException) {
        return false;
    }

    $info = $exception->errorInfo ?? null;
    $state = is_array($info) ? (string) ($info[0] ?? '') : '';
    $code = is_array($info) ? (int) ($info[1] ?? 0) : 0;

    return $state === '40001' || $code === 1213;
}

function place_order(array $user, array $input, string $idempotencyKey = '', ?array $prescriptionFile = null): array
{
    $values = checkout_input($input);
    $pdo = db();
    $keyHash = null;
    $heldFile = null;
    if (checkout_requests_ready($pdo)) {
        $keyHash = checkout_key_hash($idempotencyKey);
        if ($keyHash === null) {
            return ['ok' => false, 'errors' => ['form' => 'This checkout could not be confirmed. Submit the form again.'], 'values' => $values];
        }
    }

    for ($attempt = 1; $attempt <= 3; $attempt++) {
    if ($keyHash !== null) {
        $existing = checkout_request_order($pdo, $keyHash);
        if ($existing !== null) {
            return checkout_replay_decision($user, $existing, $values);
        }
    }

    $quote = cart_quote(false);
    $errors = validate_checkout($values, $quote, $user);
    if ($errors !== []) {
        return ['ok' => false, 'errors' => $errors, 'values' => $values];
    }

    $items = cart_items();
    $productIds = array_keys($items);
    sort($productIds);

    $pdo->beginTransaction();
    try {
        if ($keyHash !== null) {
            $existing = checkout_request_order($pdo, $keyHash, true);
            if ($existing !== null) {
                $pdo->rollBack();

                return checkout_replay_decision($user, $existing, $values);
            }
        }

        $locked = [];
        $lock = $pdo->prepare(
            'SELECT p.product_id, p.name, p.price, p.price_currency, p.archived_ssp_price, p.stock_qty, p.requires_prescription, p.is_active,
                    c.is_active AS category_active
             FROM ' . panda_table('products') . ' p
             INNER JOIN ' . panda_table('categories') . ' c ON c.category_id = p.category_id
             WHERE p.product_id = :product_id
             FOR UPDATE'
        );
        foreach ($productIds as $productId) {
            $lock->bindValue(':product_id', $productId, PDO::PARAM_INT);
            $lock->execute();
            $row = $lock->fetch();
            if ($row === false) {
                $pdo->rollBack();
                return ['ok' => false, 'errors' => ['form' => 'A medicine in your basket is no longer available. Review the basket and try again.'], 'values' => $values];
            }
            if (product_has_batches($pdo, (int) $productId)) {
                $row['stock_qty'] = sync_sellable_stock($pdo, (int) $productId);
            }
            $locked[$productId] = $row;
        }

        $subtotal = 0;
        $needsPrescription = false;
        $lines = [];
        foreach ($items as $productId => $quantity) {
            $row = $locked[$productId];
            if (!cart_product_sellable($row) || !product_priced_in_ghs($row) || (int) $quantity > (int) $row['stock_qty'] || (int) $row['stock_qty'] < 1) {
                $pdo->rollBack();
                return ['ok' => false, 'errors' => ['form' => 'Stock or the GH₵ price changed. Review the basket and try again.'], 'values' => $values];
            }
            $unitCents = ssp_cents((string) $row['price']);
            $lineCents = $unitCents === null ? null : ssp_multiply_cents($unitCents, (int) $quantity);
            if ($unitCents === null || $unitCents < 1 || $lineCents === null) {
                $pdo->rollBack();
                return ['ok' => false, 'errors' => ['form' => 'A price on this order cannot be used.'], 'values' => $values];
            }
            $subtotal += $lineCents;
            if ((int) $row['requires_prescription'] === 1) {
                $needsPrescription = true;
            }
            $lines[] = [
                'product_id' => $productId,
                'quantity' => (int) $quantity,
                'unit_price' => cents_to_ssp($unitCents),
                'line_total' => cents_to_ssp($lineCents),
            ];
        }

        $totals = checkout_totals($values['fulfilment'], $subtotal);
        if ($totals['ok'] !== true) {
            $pdo->rollBack();
            return ['ok' => false, 'errors' => ['form' => (string) $totals['error']], 'values' => $values];
        }

        $status = $needsPrescription ? 'pending_prescription' : 'awaiting_payment';
        $isGuest = ($user['role'] ?? '') === 'guest';
        $orderType = ($user['role'] ?? '') === 'clinic' ? 'clinic_bulk' : 'customer';
        $address = $values['fulfilment'] === 'delivery' ? $values['delivery_address'] : null;
        $note = trim($values['note']);
        $note = $note !== '' ? $note : null;
        $guestName = $isGuest ? guest_person_name($user['full_name'] ?? '') : null;
        $storedPhone = contact_phone_for_order((string) $values['contact_phone']);
        $guestEmail = $isGuest ? guest_email_value($user['email'] ?? '') : null;
        if ($storedPhone === null) {
            $pdo->rollBack();
            return ['ok' => false, 'errors' => ['contact_phone' => phone_field_message()], 'values' => $values];
        }
        $values['contact_phone'] = $storedPhone;
        if ($isGuest && (!guest_checkout_ready($pdo) || $guestName === null)) {
            $pdo->rollBack();
            return ['ok' => false, 'errors' => ['form' => 'Guest checkout is not available for this order.'], 'values' => $values];
        }
        if ($isGuest && $values['payment_method'] === 'paystack' && $guestEmail === null) {
            $pdo->rollBack();
            return ['ok' => false, 'errors' => ['guest_email' => 'Enter your email address before Mobile Money checkout. A guest order has no account email, and payment is not started without one.'], 'values' => $values];
        }

        $insert = $pdo->prepare(
            $isGuest
                ? 'INSERT INTO ' . panda_table('orders') . ' (
                    user_id, guest_name, guest_email, order_ref, order_type, fulfilment, delivery_address, contact_phone, note,
                    subtotal, delivery_fee, total, currency, payment_method, payment_status, order_status
                 ) VALUES (
                    NULL, :guest_name, :guest_email, :order_ref, :order_type, :fulfilment, :delivery_address, :contact_phone, :note,
                    :subtotal, :delivery_fee, :total, :currency, :payment_method, :payment_status, :order_status
                 )'
                : 'INSERT INTO ' . panda_table('orders') . ' (
                    user_id, order_ref, order_type, fulfilment, delivery_address, contact_phone, note,
                    subtotal, delivery_fee, total, currency, payment_method, payment_status, order_status
                 ) VALUES (
                    :user_id, :order_ref, :order_type, :fulfilment, :delivery_address, :contact_phone, :note,
                    :subtotal, :delivery_fee, :total, :currency, :payment_method, :payment_status, :order_status
                 )'
        );

        try {
            $reference = allocate_order_number($pdo);
        } catch (RuntimeException $exception) {
            $pdo->rollBack();
            return ['ok' => false, 'errors' => ['form' => $exception->getMessage()], 'values' => $values];
        }

        if ($isGuest) {
            $insert->bindValue(':guest_name', $guestName);
            if ($guestEmail === null) {
                $insert->bindValue(':guest_email', null, PDO::PARAM_NULL);
            } else {
                $insert->bindValue(':guest_email', $guestEmail);
            }
        } else {
            $insert->bindValue(':user_id', (int) $user['user_id'], PDO::PARAM_INT);
        }
        $insert->bindValue(':order_ref', $reference);
        $insert->bindValue(':order_type', $orderType);
        $insert->bindValue(':fulfilment', $values['fulfilment']);
        if ($address === null) {
            $insert->bindValue(':delivery_address', null, PDO::PARAM_NULL);
        } else {
            $insert->bindValue(':delivery_address', $address);
        }
        $insert->bindValue(':contact_phone', $values['contact_phone']);
        if ($note === null) {
            $insert->bindValue(':note', null, PDO::PARAM_NULL);
        } else {
            $insert->bindValue(':note', $note);
        }
        $insert->bindValue(':subtotal', cents_to_ssp($subtotal));
        $insert->bindValue(':delivery_fee', $totals['delivery_fee']);
        $insert->bindValue(':total', $totals['total']);
        $insert->bindValue(':currency', 'GHS');
        $insert->bindValue(':payment_method', $values['payment_method']);
        $insert->bindValue(':payment_status', 'unpaid');
        $insert->bindValue(':order_status', $status);
        $insert->execute();
        $orderId = (int) $pdo->lastInsertId();

        if ($orderId < 1) {
            $pdo->rollBack();
            return ['ok' => false, 'errors' => ['form' => 'The order could not be saved. Try again.'], 'values' => $values];
        }

        $itemInsert = $pdo->prepare(
            'INSERT INTO ' . panda_table('order_items') . ' (order_id, product_id, quantity, unit_price, line_total)
             VALUES (:order_id, :product_id, :quantity, :unit_price, :line_total)'
        );
        foreach ($lines as $line) {
            $itemInsert->bindValue(':order_id', $orderId, PDO::PARAM_INT);
            $itemInsert->bindValue(':product_id', $line['product_id'], PDO::PARAM_INT);
            $itemInsert->bindValue(':quantity', $line['quantity'], PDO::PARAM_INT);
            $itemInsert->bindValue(':unit_price', $line['unit_price']);
            $itemInsert->bindValue(':line_total', $line['line_total']);
            $itemInsert->execute();
        }

        $prescriptionText = trim((string) ($values['prescription_details'] ?? ''));
        if ($prescriptionText !== '') {
            $prescriptionInsert = $pdo->prepare(
                'INSERT INTO ' . panda_table('prescriptions') . ' (
                    order_id, uploaded_by, file_path, original_name, submission_kind, instructions, status
                 ) VALUES (
                    :order_id, :uploaded_by, NULL, NULL, \'written\', :instructions, \'pending\'
                 )'
            );
            $prescriptionInsert->bindValue(':order_id', $orderId, PDO::PARAM_INT);
            if ($isGuest) {
                $prescriptionInsert->bindValue(':uploaded_by', null, PDO::PARAM_NULL);
            } else {
                $prescriptionInsert->bindValue(':uploaded_by', (int) $user['user_id'], PDO::PARAM_INT);
            }
            $prescriptionInsert->bindValue(':instructions', $prescriptionText);
            $prescriptionInsert->execute();
        }

        $reserved = deduct_order_stock($pdo, $orderId, $isGuest ? 0 : (int) $user['user_id']);
        if ($reserved['ok'] !== true) {
            $pdo->rollBack();
            if ($heldFile !== null) {
                delete_prescription_file((string) $heldFile['filename']);
                $heldFile = null;
            }

            return ['ok' => false, 'errors' => ['form' => (string) $reserved['error']], 'values' => $values];
        }

        $history = $pdo->prepare(
            'INSERT INTO ' . panda_table('order_status_history') . ' (order_id, changed_by, old_status, new_status, note)
             VALUES (:order_id, :changed_by, NULL, :new_status, :note)'
        );
        $history->bindValue(':order_id', $orderId, PDO::PARAM_INT);
        if ($isGuest) {
            $history->bindValue(':changed_by', null, PDO::PARAM_NULL);
        } else {
            $history->bindValue(':changed_by', (int) $user['user_id'], PDO::PARAM_INT);
        }
        $history->bindValue(':new_status', $status);
        $history->bindValue(':note', 'Order placed. Stock is reserved. Payment has not been taken.');
        $history->execute();
        if (!$isGuest) {
            customer_notify(
                $pdo,
                (int) $user['user_id'],
                $orderId,
                'order:' . $orderId . ':placed',
                'Order placed',
                'Order ' . format_order_number($reference) . ' has been saved. Stock is reserved. No payment has been taken. This notice stays in your account and is not sent by email or SMS.'
            );
        }

        $accessCode = $isGuest ? guest_access_issue($pdo, $orderId) : '';

        if ($keyHash !== null) {
            $request = $pdo->prepare(
                'INSERT INTO ' . panda_table('checkout_requests') . ' (key_hash, order_id) VALUES (:key_hash, :order_id)'
            );
            $request->bindValue(':key_hash', $keyHash);
            $request->bindValue(':order_id', $orderId, PDO::PARAM_INT);
            try {
                $request->execute();
            } catch (PDOException $exception) {
                if (!checkout_duplicate_key($exception)) {
                    throw $exception;
                }
                $pdo->rollBack();
                if ($heldFile !== null) {
                    delete_prescription_file((string) $heldFile['filename']);
                    $heldFile = null;
                }
                $existing = checkout_request_order($pdo, $keyHash);
                if ($existing === null) {
                    return ['ok' => false, 'errors' => ['form' => 'This checkout was already submitted. Submit the form again.'], 'values' => $values];
                }

                return checkout_replay_decision($user, $existing, $values);
            }
        }

        $pdo->commit();
        $heldFile = null;
        cart_save([]);

        $saved = ['ok' => true, 'order_id' => $orderId, 'order_status' => $status];
        if ($isGuest) {
            $saved['guest_access_code'] = $accessCode;
        }

        return $saved;
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($attempt < 3 && checkout_deadlock($exception)) {
            continue;
        }
        if ($heldFile !== null) {
            delete_prescription_file((string) $heldFile['filename']);
            $heldFile = null;
        }
        throw $exception;
    }
    }

    if ($heldFile !== null) {
        delete_prescription_file((string) $heldFile['filename']);
    }

    return ['ok' => false, 'errors' => ['form' => 'This checkout could not be confirmed. Submit the form again.'], 'values' => $values];
}

function checkout_issue_token(): string
{
    $token = $_SESSION['checkout_token'] ?? '';
    if (!is_string($token) || strlen($token) !== 64) {
        $token = bin2hex(random_bytes(32));
        $_SESSION['checkout_token'] = $token;
    }

    return $token;
}

/**
 * Accept a checkout post once. A repeat of the same token returns the order
 * already saved for it. Any other token is rejected.
 *
 * @return array{status: string, token?: string, order_id?: int}
 */
function checkout_claim(mixed $posted): array
{
    $posted = is_string($posted) ? $posted : '';
    $replay = $_SESSION['checkout_replay'] ?? null;
    if (
        $posted !== ''
        && is_array($replay)
        && is_string($replay['token'] ?? null)
        && hash_equals($replay['token'], $posted)
    ) {
        $orderId = (int) ($replay['order_id'] ?? 0);
        $user = current_user();
        $userId = (int) ($user['user_id'] ?? 0);
        if ($orderId > 0 && $userId > 0 && find_own_order($orderId, $userId) !== null) {
            return ['status' => 'replay', 'order_id' => $orderId, 'token' => $posted];
        }
        if ($orderId > 0 && $user === null && guest_granted_order_id() === $orderId) {
            return ['status' => 'replay', 'order_id' => $orderId, 'token' => $posted];
        }
    }

    $known = $_SESSION['checkout_token'] ?? '';
    if (is_string($known) && $known !== '' && $posted !== '' && hash_equals($known, $posted)) {
        unset($_SESSION['checkout_token']);

        return ['status' => 'fresh', 'token' => $posted];
    }

    if ($posted !== '' && checkout_key_hash($posted) !== null && checkout_requests_ready()) {
        return ['status' => 'fresh', 'token' => $posted];
    }

    return ['status' => 'rejected'];
}

function checkout_remember(string $token, int $orderId): void
{
    $_SESSION['checkout_replay'] = [
        'token' => $token,
        'order_id' => $orderId,
    ];
}

function reorder_into_cart(int $orderId, int $userId): array
{
    $order = find_own_order($orderId, $userId);
    if ($order === null) {
        return ['ok' => false, 'error' => 'That order is not on this account.'];
    }

    $statement = db()->prepare(
        'SELECT oi.product_id, oi.quantity, oi.unit_price, p.name, p.price, p.price_currency, p.archived_ssp_price, p.requires_prescription,
                p.is_active, c.is_active AS category_active, ' . sellable_stock_expression('p') . ' AS stock_qty
         FROM ' . panda_table('order_items') . ' oi
         INNER JOIN ' . panda_table('products') . ' p ON p.product_id = oi.product_id
         INNER JOIN ' . panda_table('categories') . ' c ON c.category_id = p.category_id
         WHERE oi.order_id = :order_id
         ORDER BY oi.item_id'
    );
    $statement->bindValue(':order_id', $orderId, PDO::PARAM_INT);
    $statement->execute();
    $lines = $statement->fetchAll();
    if ($lines === []) {
        return ['ok' => false, 'error' => 'That order has no medicines to reorder.'];
    }

    $added = [];
    $notes = [];
    foreach ($lines as $line) {
        $name = (string) $line['name'];
        $productId = (int) $line['product_id'];
        $available = (int) $line['is_active'] === 1 && (int) $line['category_active'] === 1;
        $stock = (int) $line['stock_qty'];
        if (!$available) {
            $notes[] = $name . ' is not available and was not added.';
            continue;
        }
        if ($stock < 1) {
            $notes[] = $name . ' is out of stock, including any packs that are past their expiry date, and was not added.';
            continue;
        }

        $inCart = (int) (cart_items()[$productId] ?? 0);
        $wanted = min((int) $line['quantity'], $stock - $inCart);
        if ($wanted < 1) {
            $notes[] = $name . ' is already in your basket up to the ' . $stock . ' available.';
            continue;
        }

        $result = cart_add($productId, $wanted);
        if ($result['ok'] !== true) {
            $notes[] = $name . ' was not added. ' . (string) $result['error'];
            continue;
        }

        $added[] = $name;
        $orderCurrency = row_currency($order);
        if ($orderCurrency !== 'GHS' || !product_priced_in_ghs($line)) {
            $notes[] = $name . ' was priced in ' . $orderCurrency . ' on the earlier order. The current GH₵ selling price is entered separately and is not a conversion of that amount.';
        } else {
            $paid = number_format((float) $line['unit_price'], 2, '.', '');
            $current = number_format((float) $line['price'], 2, '.', '');
            if ($paid !== $current) {
                $notes[] = $name . ' is now ' . format_money($current, 'GHS') . '. The earlier order used ' . format_money($paid, 'GHS') . '.';
            }
        }
        if ((int) $line['requires_prescription'] === 1) {
            $notes[] = $name . ' still needs a prescription. It was added to the basket, and payment stays closed until a pharmacist approves a new prescription.';
        }
    }

    if ($added === [] && $notes === []) {
        return ['ok' => false, 'error' => 'Nothing from that order could be added.'];
    }

    $message = $added === []
        ? 'Nothing was added to your basket.'
        : 'Added to your basket: ' . implode(', ', $added) . '. Review the basket before checkout. Nothing has been charged.';
    if ($notes !== []) {
        $message .= ' ' . implode(' ', $notes);
    }

    return ['ok' => true, 'message' => $message, 'added' => count($added)];
}

function find_own_order(int $orderId, int $userId): ?array
{
    $statement = db()->prepare(
        'SELECT order_id, user_id, order_ref, order_type, fulfilment, delivery_address, contact_phone, note,
                subtotal, delivery_fee, total, currency, payment_method, payment_status, order_status, created_at
         FROM ' . panda_table('orders') . '
         WHERE order_id = :order_id AND user_id = :user_id'
    );
    $statement->bindValue(':order_id', $orderId, PDO::PARAM_INT);
    $statement->bindValue(':user_id', $userId, PDO::PARAM_INT);
    $statement->execute();
    $order = $statement->fetch();

    return $order === false ? null : $order;
}

function order_line_rows(int $orderId): array
{
    $statement = db()->prepare(
        'SELECT oi.quantity, oi.unit_price, oi.line_total, p.name, p.requires_prescription, p.image_path
         FROM ' . panda_table('order_items') . ' oi
         INNER JOIN ' . panda_table('products') . ' p ON p.product_id = oi.product_id
         WHERE oi.order_id = :order_id
         ORDER BY oi.item_id'
    );
    $statement->bindValue(':order_id', $orderId, PDO::PARAM_INT);
    $statement->execute();

    return $statement->fetchAll();
}

function order_item_previews(array $orderIds): array
{
    $ids = [];
    foreach ($orderIds as $orderId) {
        $orderId = (int) $orderId;
        if ($orderId > 0) {
            $ids[$orderId] = $orderId;
        }
    }
    $ids = array_values($ids);
    if ($ids === []) {
        return [];
    }

    $placeholders = implode(', ', array_fill(0, count($ids), '?'));
    $statement = db()->prepare(
        'SELECT oi.order_id, p.name, p.image_path
         FROM ' . panda_table('order_items') . ' oi
         INNER JOIN ' . panda_table('products') . ' p ON p.product_id = oi.product_id
         WHERE oi.order_id IN (' . $placeholders . ')
         ORDER BY oi.order_id, oi.item_id'
    );
    foreach ($ids as $index => $orderId) {
        $statement->bindValue($index + 1, $orderId, PDO::PARAM_INT);
    }
    $statement->execute();

    $previews = [];
    foreach ($statement->fetchAll() as $row) {
        $previews[(int) $row['order_id']][] = $row;
    }

    return $previews;
}

function own_orders(int $userId): array
{
    $orders = panda_table('orders');
    $statement = db()->prepare(
        'SELECT order_id, order_ref, order_type, fulfilment, note, total, currency, payment_status, order_status, created_at,
                (SELECT p.status FROM ' . panda_table('prescriptions') . ' p WHERE p.order_id = ' . $orders . '.order_id ORDER BY p.prescription_id DESC LIMIT 1) AS prescription_status
         FROM ' . $orders . '
         WHERE user_id = :user_id
         ORDER BY created_at DESC, order_id DESC'
    );
    $statement->bindValue(':user_id', $userId, PDO::PARAM_INT);
    $statement->execute();

    return $statement->fetchAll();
}
