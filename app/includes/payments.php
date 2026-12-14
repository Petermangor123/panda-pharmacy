<?php

declare(strict_types=1);

const PAYMENT_SIMULATION_BANNER = 'PAYMENT SIMULATION — NO REAL MONEY';

/**
 * Unpaid digital orders reserve stock at checkout. Automatic expiry is off.
 * Enabling it later must restore stock once, under the order row lock, and
 * must reject a gateway result that arrives after the order is closed.
 *
 * Duration, if enabled: 24 hours from orders.created_at.
 * Late confirmation: refuse when the order is cancelled, rejected, or the hold has expired.
 * Concurrency: SELECT the order FOR UPDATE, then restore stock through the existing cancel path.
 */
function unpaid_digital_reservation_policy(): array
{
    return [
        'enabled' => false,
        'hold_hours' => 24,
        'applies_to' => ['mobile_money', 'card'],
        'late_confirmation' => 'reject',
    ];
}

interface PaymentGateway
{
    public function provider(): string;

    /**
     * @param array<string, mixed> $input
     * @return array{ok: bool, status?: string, detail?: string, last4?: string, error?: string}
     */
    public function attempt(array $input): array;
}

final class SimulatedMtnMomoGateway implements PaymentGateway
{
    public function provider(): string
    {
        return 'mtn_momo';
    }

    public function attempt(array $input): array
    {
        $phone = international_phone_normalize(clean_text($input['phone'] ?? '', 40));
        if ($phone === null) {
            return ['ok' => false, 'error' => phone_field_error()];
        }

        $digits = substr($phone, 1);

        return [
            'ok' => true,
            'status' => 'pending',
            'detail' => 'Payment attempt recorded. No gateway has verified these funds. ' . PAYMENT_SIMULATION_BANNER,
            'last4' => substr($digits, -4),
        ];
    }
}

final class SimulatedCardGateway implements PaymentGateway
{
    public function provider(): string
    {
        return 'card_gateway';
    }

    public function attempt(array $input): array
    {
        $card = clean_text($input['card_last4'] ?? '', 19);
        if (preg_match('/\d{5,}/', $card) === 1) {
            return ['ok' => false, 'error' => 'Enter only the last four digits. The full card number is not stored.'];
        }
        if (preg_match('/^\d{4}$/', $card) !== 1) {
            return ['ok' => false, 'error' => 'Enter the last four digits of the card.'];
        }

        return [
            'ok' => true,
            'status' => 'pending',
            'detail' => 'Payment attempt recorded. No gateway has verified these funds. ' . PAYMENT_SIMULATION_BANNER,
            'last4' => $card,
        ];
    }
}

function payment_gateway_for_method(string $method): ?PaymentGateway
{
    return match ($method) {
        'mobile_money' => new SimulatedMtnMomoGateway(),
        'card' => new SimulatedCardGateway(),
        default => null,
    };
}

function payment_simulation_notice(): void
{
    echo '<div class="alert alert-warning" role="status">This is not a live card or mobile-money charge. The pharmacy confirms payment only after the amount is received.</div>';
}

function order_payments(int $orderId): array
{
    $statement = db()->prepare(
        'SELECT p.payment_id, p.provider, p.provider_reference, p.amount, p.currency,
                p.phone_or_card_last4, p.status, p.confirmed_by, p.created_at, p.updated_at,
                u.full_name AS confirmed_name
         FROM ' . panda_table('payments') . ' p
         LEFT JOIN ' . panda_table('users') . ' u ON u.user_id = p.confirmed_by
         WHERE p.order_id = :order_id
         ORDER BY p.payment_id'
    );
    $statement->bindValue(':order_id', $orderId, PDO::PARAM_INT);
    $statement->execute();

    return $statement->fetchAll();
}

function payment_provider_label(string $provider): string
{
    return match ($provider) {
        'mtn_momo' => 'Simulated MTN MoMo',
        'card_gateway' => 'Simulated card',
        'cash' => 'Cash',
        'paystack' => 'Paystack',
        default => 'Simulated payment',
    };
}

/**
 * One customer-facing payment status. Cancelled attempts, duplicate tries,
 * and gateway references stay in the database for staff.
 *
 * @param array<string, mixed> $order
 * @param list<array<string, mixed>> $payments
 * @return array{message: string, tone: string, continue: bool, check: bool}
 */
function customer_payment_summary(array $order, array $payments): array
{
    $method = (string) ($order['payment_method'] ?? '');
    $orderStatus = (string) ($order['order_status'] ?? '');
    $orderPayment = (string) ($order['payment_status'] ?? '');
    $paid = $orderPayment === 'paid';
    $pending = false;
    $latest = null;

    foreach ($payments as $payment) {
        $status = (string) ($payment['status'] ?? '');
        if ($status === 'paid') {
            $paid = true;
        }
        if ((string) ($payment['provider'] ?? '') !== 'paystack') {
            continue;
        }
        if ($status === 'pending') {
            $pending = true;
        }
        if ($latest === null || (int) ($payment['payment_id'] ?? 0) >= (int) ($latest['payment_id'] ?? 0)) {
            $latest = $payment;
        }
    }

    $canContinue = $method === 'paystack'
        && $orderStatus === 'awaiting_payment'
        && row_currency($order) === 'GHS'
        && !$paid;

    if ($paid) {
        return [
            'message' => 'Payment successful.',
            'tone' => 'success',
            'continue' => false,
            'check' => false,
        ];
    }

    if ($method === 'paystack') {
        if ($pending) {
            return [
                'message' => 'Waiting for Mobile Money approval.',
                'tone' => 'warning',
                'continue' => $canContinue,
                'check' => $canContinue,
            ];
        }
        $latestStatus = (string) ($latest['status'] ?? '');
        if ($latestStatus === 'failed' || ($latest === null && $orderPayment === 'failed')) {
            return [
                'message' => 'Payment failed. You can try again.',
                'tone' => 'danger',
                'continue' => $canContinue,
                'check' => false,
            ];
        }

        return [
            'message' => 'Mobile Money payment not completed.',
            'tone' => 'warning',
            'continue' => $canContinue,
            'check' => false,
        ];
    }

    $tone = match ($orderPayment) {
        'paid' => 'success',
        'failed' => 'danger',
        'pending' => 'warning',
        default => 'muted',
    };

    return [
        'message' => payment_status_label($orderPayment),
        'tone' => $tone,
        'continue' => false,
        'check' => false,
    ];
}

function payment_audit_ready(PDO $pdo): bool
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }

    $events = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table_name'
    );
    $events->bindValue(':table_name', panda_table_name('payment_events'));
    $events->execute();
    $columns = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table_name AND COLUMN_NAME = :column_name'
    );
    $columns->bindValue(':table_name', panda_table_name('payments'));
    $columns->bindValue(':column_name', 'verified_by');
    $columns->execute();
    $ready = (int) $events->fetchColumn() === 1 && (int) $columns->fetchColumn() === 1;

    return $ready;
}

function record_payment_event(PDO $pdo, int $paymentId, int $orderId, ?int $actorId, ?string $oldStatus, string $newStatus, string $note): void
{
    if (!payment_audit_ready($pdo) || $paymentId < 1) {
        return;
    }

    $statement = $pdo->prepare(
        'INSERT INTO ' . panda_table('payment_events') . ' (payment_id, order_id, actor_id, old_status, new_status, note)
         VALUES (:payment_id, :order_id, :actor_id, :old_status, :new_status, :note)'
    );
    $statement->bindValue(':payment_id', $paymentId, PDO::PARAM_INT);
    $statement->bindValue(':order_id', $orderId, PDO::PARAM_INT);
    if ($actorId === null || $actorId < 1) {
        $statement->bindValue(':actor_id', null, PDO::PARAM_NULL);
    } else {
        $statement->bindValue(':actor_id', $actorId, PDO::PARAM_INT);
    }
    if ($oldStatus === null || $oldStatus === '') {
        $statement->bindValue(':old_status', null, PDO::PARAM_NULL);
    } else {
        $statement->bindValue(':old_status', $oldStatus);
    }
    $statement->bindValue(':new_status', $newStatus);
    $statement->bindValue(':note', clean_text($note, 255));
    $statement->execute();
}

function payment_verification_reference_ok(array $payment): bool
{
    $verifiedBy = (string) ($payment['verified_by'] ?? '');
    if ($verifiedBy === 'staff_receipt') {
        $reference = trim((string) ($payment['provider_reference'] ?? ''));

        return $reference !== ''
            && !str_starts_with($reference, 'SIM-')
            && (string) ($payment['provider'] ?? '') === 'cash'
            && (int) ($payment['confirmed_by'] ?? 0) > 0;
    }
    if ($verifiedBy === 'gateway') {
        $transactionId = trim((string) ($payment['gateway_transaction_id'] ?? ''));

        return $transactionId !== ''
            && !str_starts_with($transactionId, 'SIM-')
            && (string) ($payment['provider'] ?? '') !== 'cash';
    }

    return false;
}

function fulfilment_eligible_order_ids(PDO $pdo): ?array
{
    if (!payment_audit_ready($pdo)) {
        return null;
    }

    $rows = $pdo->query(
        'SELECT o.order_id, o.total, o.currency AS order_currency, p.provider, p.provider_reference, p.gateway_transaction_id,
                p.amount, p.currency, p.confirmed_by, p.verified_by
         FROM ' . panda_table('payments') . ' p
         INNER JOIN ' . panda_table('orders') . ' o ON o.order_id = p.order_id
         INNER JOIN (
            SELECT order_id
            FROM ' . panda_table('payments') . '
            WHERE status = \'paid\'
            GROUP BY order_id
            HAVING COUNT(*) = 1
         ) only_one ON only_one.order_id = p.order_id
         WHERE p.status = \'paid\''
    )->fetchAll();

    $ids = [];
    foreach ($rows as $row) {
        $paidCents = ssp_cents((string) $row['amount']);
        $orderCents = ssp_cents((string) $row['total']);
        $orderCurrency = row_currency(['currency' => (string) ($row['order_currency'] ?? '')]);
        if ((string) $row['currency'] === $orderCurrency
            && in_array($orderCurrency, ['SSP', 'GHS'], true)
            && $paidCents !== null
            && $orderCents !== null
            && $paidCents === $orderCents
            && payment_verification_reference_ok($row)
        ) {
            $ids[(int) $row['order_id']] = true;
        }
    }

    return $ids;
}

function confirmed_order_groups(array $orders): array
{
    $eligibleIds = fulfilment_eligible_order_ids(db());
    $groups = [
        'verification_ready' => $eligibleIds !== null,
        'all' => [],
        'awaiting' => [],
        'eligible' => [],
        'paid_unverified' => [],
    ];
    foreach ($orders as $order) {
        if ((string) $order['order_status'] !== 'confirmed') {
            continue;
        }
        $groups['all'][] = $order;
        $id = (int) $order['order_id'];
        if ($eligibleIds !== null && isset($eligibleIds[$id])) {
            $groups['eligible'][] = $order;
        } elseif ((string) $order['payment_status'] === 'paid') {
            $groups['paid_unverified'][] = $order;
        } else {
            $groups['awaiting'][] = $order;
        }
    }

    return $groups;
}

function paid_payment_matches_order(PDO $pdo, array $order, bool $lock = true): bool
{
    if (!payment_audit_ready($pdo)) {
        return false;
    }

    $statement = $pdo->prepare(
        'SELECT order_id, provider, provider_reference, gateway_transaction_id, amount, currency,
                status, confirmed_by, verified_by
         FROM ' . panda_table('payments') . '
         WHERE order_id = :order_id AND status = :status'
        . ($lock ? ' FOR UPDATE' : '')
    );
    $statement->bindValue(':order_id', (int) $order['order_id'], PDO::PARAM_INT);
    $statement->bindValue(':status', 'paid');
    $statement->execute();
    $rows = $statement->fetchAll();
    if (count($rows) !== 1) {
        return false;
    }

    $payment = $rows[0];
    if ((int) $payment['order_id'] !== (int) $order['order_id']) {
        return false;
    }
    $paidCents = ssp_cents((string) $payment['amount']);
    $orderCents = ssp_cents((string) $order['total']);
    $orderCurrency = row_currency($order);

    return (string) $payment['currency'] === $orderCurrency
        && in_array($orderCurrency, ['SSP', 'GHS'], true)
        && $paidCents !== null
        && $orderCents !== null
        && $paidCents === $orderCents
        && payment_verification_reference_ok($payment);
}

function close_pending_payments_for_closed_order(PDO $pdo, array $order, int $actorId): void
{
    $orderId = (int) $order['order_id'];
    $statement = $pdo->prepare(
        'SELECT payment_id, status
         FROM ' . panda_table('payments') . '
         WHERE order_id = :order_id AND status = :status
         FOR UPDATE'
    );
    $statement->bindValue(':order_id', $orderId, PDO::PARAM_INT);
    $statement->bindValue(':status', 'pending');
    $statement->execute();
    $pending = $statement->fetchAll();
    if ($pending === []) {
        return;
    }

    $update = $pdo->prepare(
        'UPDATE ' . panda_table('payments') . ' SET status = :status WHERE payment_id = :payment_id AND status = :pending'
    );
    foreach ($pending as $payment) {
        $update->bindValue(':status', 'cancelled');
        $update->bindValue(':payment_id', (int) $payment['payment_id'], PDO::PARAM_INT);
        $update->bindValue(':pending', 'pending');
        $update->execute();
        record_payment_event(
            $pdo,
            (int) $payment['payment_id'],
            $orderId,
            $actorId,
            'pending',
            'cancelled',
            'Pending payment closed because the order was closed.'
        );
    }
    if ((string) ($order['payment_status'] ?? '') !== 'paid') {
        set_order_payment_status($pdo, $orderId, 'cancelled');
    }
}

function open_pending_payment(PDO $pdo, int $orderId, string $provider): ?array
{
    $statement = $pdo->prepare(
        'SELECT payment_id, provider_reference, status, raw_response
         FROM ' . panda_table('payments') . '
         WHERE order_id = :order_id AND provider = :provider AND status = :status
         ORDER BY payment_id DESC
         LIMIT 1
         FOR UPDATE'
    );
    $statement->bindValue(':order_id', $orderId, PDO::PARAM_INT);
    $statement->bindValue(':provider', $provider);
    $statement->bindValue(':status', 'pending');
    $statement->execute();
    $row = $statement->fetch();

    return $row === false ? null : $row;
}

function verify_gateway_payment(int $orderId, array $input): array
{
    $statement = db()->prepare(
        'SELECT order_id, total, currency, payment_status, order_status FROM ' . panda_table('orders') . ' WHERE order_id = :order_id'
    );
    $statement->bindValue(':order_id', $orderId, PDO::PARAM_INT);
    $statement->execute();
    $order = $statement->fetch();
    if ($order === false) {
        return ['ok' => false, 'error' => 'That order was not found. Nothing was recorded.'];
    }
    if (in_array((string) $order['order_status'], ['cancelled', 'rejected'], true)) {
        return ['ok' => false, 'error' => 'A closed order cannot be reopened by a payment callback. Nothing was recorded.'];
    }
    $currency = strtoupper(trim((string) ($input['currency'] ?? '')));
    if ($currency !== row_currency($order)) {
        return ['ok' => false, 'error' => 'The payment currency does not match this order. Nothing was recorded.'];
    }
    if (!payment_amount_matches($order, $input)) {
        return ['ok' => false, 'error' => 'The payment amount does not match this order. Nothing was recorded.'];
    }

    return ['ok' => false, 'error' => 'This verifier does not record payment. Only a verified Paystack transaction or a staff cash receipt can mark an order paid.'];
}

function simulate_order_payment(int $orderId, int $userId, array $input, bool $asGuest = false): array
{
    if ($asGuest && guest_granted_order_id() !== $orderId) {
        return ['ok' => false, 'error' => 'Open the order with its access code before recording a payment.'];
    }
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $order = locked_customer_order($pdo, $orderId, $userId, $asGuest);
        if ($order === null) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'That order is not on this account.'];
        }
        if (in_array((string) $order['order_status'], ['cancelled', 'rejected'], true)) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'This order is closed. A payment attempt cannot reopen it.'];
        }

        $gateway = payment_gateway_for_method((string) $order['payment_method']);
        if ($gateway === null) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'This order uses cash. There is no online charge.'];
        }

        $paid = paid_payment_row($pdo, $orderId);
        if ($paid !== null) {
            $pdo->commit();
            return [
                'ok' => true,
                'message' => 'This order is already paid. Reference ' . $paid['provider_reference'] . '. The submission did not change it.',
                'reference' => (string) $paid['provider_reference'],
            ];
        }

        $eligible = payment_order_eligible($pdo, $order);
        if ($eligible !== null) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => $eligible];
        }

        if (!payment_amount_matches($order, $input)) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'The payment amount does not match this order. Nothing was charged.'];
        }

        $attempt = $gateway->attempt($input);
        if ($attempt['ok'] !== true) {
            $pdo->rollBack();
            return $attempt;
        }
        if ((string) ($attempt['status'] ?? '') !== 'pending') {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'A customer submission cannot record a payment as paid.'];
        }

        $existing = open_pending_payment($pdo, $orderId, $gateway->provider());
        if ($existing !== null) {
            $pdo->commit();
            return [
                'ok' => true,
                'message' => 'A payment attempt is already pending. Reference ' . $existing['provider_reference'] . '. It is not paid.',
                'reference' => (string) $existing['provider_reference'],
            ];
        }

        $reference = new_payment_reference($pdo, $gateway->provider(), (string) $order['order_ref']);
        $paymentId = insert_payment(
            $pdo,
            $order,
            $gateway->provider(),
            $reference,
            'pending',
            (string) $attempt['detail'],
            (string) ($attempt['last4'] ?? ''),
            null,
            null,
            $userId
        );
        customer_notify_payment(
            $pdo,
            (int) $order['user_id'],
            $orderId,
            $paymentId,
            'pending',
            (string) $order['order_ref'],
            $reference
        );
        set_order_payment_status($pdo, $orderId, 'pending');
        if ($pdo->inTransaction()) {
            $pdo->commit();
        }

        return [
            'ok' => true,
            'message' => 'The payment attempt is pending. Reference ' . $reference . '. It is not paid, and the order was not confirmed.',
            'reference' => $reference,
        ];
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

function arrange_cash_payment(int $orderId, int $userId, bool $asGuest = false): array
{
    if ($asGuest && guest_granted_order_id() !== $orderId) {
        return ['ok' => false, 'error' => 'Open the order with its access code before recording a payment.'];
    }
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $order = locked_customer_order($pdo, $orderId, $userId, $asGuest);
        if ($order === null) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'That order is not on this account.'];
        }
        if (!in_array((string) $order['payment_method'], ['cash_on_collection', 'cash_on_delivery'], true)) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'This order is not a cash order.'];
        }

        $eligible = payment_order_eligible($pdo, $order);
        if ($eligible !== null) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => $eligible];
        }

        $existing = cash_payment_row($pdo, $orderId);
        if ($existing !== null) {
            $pdo->commit();
            return [
                'ok' => true,
                'message' => 'Cash is already recorded. Reference ' . $existing['provider_reference'] . '.',
                'reference' => (string) $existing['provider_reference'],
            ];
        }

        $reference = 'CASH-' . (string) $order['order_ref'];
        insert_payment(
            $pdo,
            $order,
            'cash',
            $reference,
            'pending',
            'Cash to be collected. ' . PAYMENT_SIMULATION_BANNER,
            '',
            null,
            null,
            $userId
        );
        set_order_payment_status($pdo, $orderId, 'pending');
        $pdo->commit();

        return [
            'ok' => true,
            'message' => 'Cash is recorded for ' . payment_method_label((string) $order['payment_method']) . '. Reference ' . $reference . '. Stock is already reserved and is not taken again when the pharmacy confirms the order.',
            'reference' => $reference,
        ];
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

function locked_customer_order(PDO $pdo, int $orderId, int $userId, bool $asGuest = false): ?array
{
    if ($asGuest) {
        $statement = $pdo->prepare(
            'SELECT order_id, user_id, order_ref, payment_method, payment_status, order_status, total, currency
             FROM ' . panda_table('orders') . '
             WHERE order_id = :order_id AND user_id IS NULL
             FOR UPDATE'
        );
        $statement->bindValue(':order_id', $orderId, PDO::PARAM_INT);
    } else {
    $statement = $pdo->prepare(
        'SELECT order_id, user_id, order_ref, payment_method, payment_status, order_status, total, currency
         FROM ' . panda_table('orders') . '
         WHERE order_id = :order_id AND user_id = :user_id
         FOR UPDATE'
    );
    $statement->bindValue(':order_id', $orderId, PDO::PARAM_INT);
    $statement->bindValue(':user_id', $userId, PDO::PARAM_INT);
    }
    $statement->execute();
    $order = $statement->fetch();

    return $order === false ? null : $order;
}

function payment_order_eligible(PDO $pdo, array $order): ?string
{
    if ((string) $order['order_status'] === 'pending_prescription') {
        if (!order_has_prescription_submission($pdo, (int) $order['order_id'])) {
            return 'Enter the prescription details before this order can be paid. A pharmacist must approve them, and payment was not taken.';
        }

        return 'A pharmacist must approve the prescription before this order can be paid. Stock was not changed.';
    }
    if ((string) $order['order_status'] !== 'awaiting_payment') {
        return 'This order is not waiting for payment.';
    }

    $blocked = prescription_blocks_confirmation($pdo, (int) $order['order_id']);
    if ($blocked !== null) {
        return $blocked;
    }

    return null;
}

function payment_amount_matches(array $order, array $input): bool
{
    $posted = trim((string) ($input['amount'] ?? ''));
    if ($posted === '') {
        return false;
    }

    $postedCents = ssp_cents($posted);
    $orderCents = ssp_cents((string) $order['total']);

    return $postedCents !== null && $orderCents !== null && $postedCents === $orderCents;
}

function paid_payment_row(PDO $pdo, int $orderId): ?array
{
    $statement = $pdo->prepare(
        'SELECT payment_id, provider_reference, status
         FROM ' . panda_table('payments') . '
         WHERE order_id = :order_id AND status = :status
         LIMIT 1
         FOR UPDATE'
    );
    $statement->bindValue(':order_id', $orderId, PDO::PARAM_INT);
    $statement->bindValue(':status', 'paid');
    $statement->execute();
    $row = $statement->fetch();

    return $row === false ? null : $row;
}

function matching_terminal_payment(PDO $pdo, int $orderId, string $provider, string $status): ?array
{
    if (!in_array($status, ['failed', 'cancelled'], true)) {
        return null;
    }

    $statement = $pdo->prepare(
        'SELECT payment_id, provider_reference
         FROM ' . panda_table('payments') . '
         WHERE order_id = :order_id AND provider = :provider AND status = :status
         ORDER BY payment_id DESC
         LIMIT 1
         FOR UPDATE'
    );
    $statement->bindValue(':order_id', $orderId, PDO::PARAM_INT);
    $statement->bindValue(':provider', $provider);
    $statement->bindValue(':status', $status);
    $statement->execute();
    $row = $statement->fetch();

    return $row === false ? null : $row;
}

function cash_payment_row(PDO $pdo, int $orderId): ?array
{
    $statement = $pdo->prepare(
        'SELECT payment_id, provider_reference, status
         FROM ' . panda_table('payments') . '
         WHERE order_id = :order_id AND provider = :provider
         LIMIT 1
         FOR UPDATE'
    );
    $statement->bindValue(':order_id', $orderId, PDO::PARAM_INT);
    $statement->bindValue(':provider', 'cash');
    $statement->execute();
    $row = $statement->fetch();

    return $row === false ? null : $row;
}

function new_payment_reference(PDO $pdo, string $provider, string $orderRef): string
{
    $prefix = $provider === 'card_gateway' ? 'SIM-CARD-' : 'SIM-MOMO-';
    $check = $pdo->prepare(
        'SELECT payment_id FROM ' . panda_table('payments') . ' WHERE provider = :provider AND provider_reference = :provider_reference LIMIT 1'
    );
    for ($attempt = 0; $attempt < 5; $attempt++) {
        $reference = $prefix . $orderRef . '-' . strtoupper(bin2hex(random_bytes(3)));
        $check->bindValue(':provider', $provider);
        $check->bindValue(':provider_reference', $reference);
        $check->execute();
        if ($check->fetch() === false) {
            return $reference;
        }
    }

    throw new RuntimeException('A payment reference could not be reserved.');
}

function insert_payment(
    PDO $pdo,
    array $order,
    string $provider,
    string $reference,
    string $status,
    string $detail,
    string $last4,
    ?string $verifiedBy = null,
    ?string $gatewayTransactionId = null,
    ?int $actorId = null
): int {
    if ($verifiedBy === 'gateway' && !($provider === 'paystack' && $status === 'paid')) {
        throw new RuntimeException('Gateway verification is not configured.');
    }
    if ($status === 'paid' && $verifiedBy !== 'staff_receipt' && !($verifiedBy === 'gateway' && $provider === 'paystack')) {
        throw new RuntimeException('A payment cannot be stored as paid without a staff receipt or a verified Paystack transaction.');
    }

    $confirmedBy = $status === 'paid' ? $actorId : null;
    if (payment_audit_ready($pdo)) {
        $statement = $pdo->prepare(
            'INSERT INTO ' . panda_table('payments') . '
                (order_id, provider, provider_reference, gateway_transaction_id, amount, currency,
                 phone_or_card_last4, status, confirmed_by, verified_by, raw_response)
             VALUES
                (:order_id, :provider, :provider_reference, :gateway_transaction_id, :amount, :currency,
                 :phone_or_card_last4, :status, :confirmed_by, :verified_by, :raw_response)'
        );
        if ($gatewayTransactionId === null || $gatewayTransactionId === '') {
            $statement->bindValue(':gateway_transaction_id', null, PDO::PARAM_NULL);
        } else {
            $statement->bindValue(':gateway_transaction_id', $gatewayTransactionId);
        }
        if ($verifiedBy === null || $verifiedBy === '') {
            $statement->bindValue(':verified_by', null, PDO::PARAM_NULL);
        } else {
            $statement->bindValue(':verified_by', $verifiedBy);
        }
    } else {
        $statement = $pdo->prepare(
            'INSERT INTO ' . panda_table('payments') . '
                (order_id, provider, provider_reference, amount, currency, phone_or_card_last4, status, confirmed_by, raw_response)
             VALUES
                (:order_id, :provider, :provider_reference, :amount, :currency, :phone_or_card_last4, :status, :confirmed_by, :raw_response)'
        );
    }
    $statement->bindValue(':order_id', (int) $order['order_id'], PDO::PARAM_INT);
    $statement->bindValue(':provider', $provider);
    $statement->bindValue(':provider_reference', $reference);
    $currency = row_currency($order);
    if ($provider === 'paystack' && $currency !== 'GHS') {
        throw new RuntimeException('Paystack payments are recorded in GHS only.');
    }
    $statement->bindValue(':amount', (string) $order['total']);
    $statement->bindValue(':currency', $currency);
    if ($last4 === '') {
        $statement->bindValue(':phone_or_card_last4', null, PDO::PARAM_NULL);
    } else {
        $statement->bindValue(':phone_or_card_last4', $last4);
    }
    $statement->bindValue(':status', $status);
    if ($confirmedBy === null || $confirmedBy < 1) {
        $statement->bindValue(':confirmed_by', null, PDO::PARAM_NULL);
    } else {
        $statement->bindValue(':confirmed_by', $confirmedBy, PDO::PARAM_INT);
    }
    $statement->bindValue(':raw_response', $detail);
    $statement->execute();
    $paymentId = (int) $pdo->lastInsertId();
    $note = $status === 'paid'
        ? 'Cash receipt recorded by pharmacy staff.'
        : 'Payment attempt recorded. Funds were not verified.';
    record_payment_event($pdo, $paymentId, (int) $order['order_id'], $actorId, null, $status, $note);

    return $paymentId;
}

function cash_receipt_allowed(array $order): bool
{
    if (!in_array((string) ($order['payment_method'] ?? ''), ['cash_on_collection', 'cash_on_delivery'], true)) {
        return false;
    }
    if (!in_array((string) ($order['payment_status'] ?? ''), ['unpaid', 'pending'], true)) {
        return false;
    }
    if (in_array((string) ($order['order_status'] ?? ''), ['pending_prescription', 'cancelled', 'rejected', 'completed'], true)) {
        return false;
    }

    return true;
}

function render_cash_receipt_form(string $actionUrl, int $orderId, string $currency = ''): void
{
    $code = strtoupper(trim($currency));
    if (!in_array($code, ['GHS', 'SSP'], true)) {
        $code = app_currency_code();
    }
    $label = $code === 'GHS' ? 'Amount received (GH₵)' : 'Amount received (SSP)';
    echo '<form method="post" action="' . e($actionUrl) . '">';
    echo csrf_field();
    echo '<input type="hidden" name="action" value="confirm_cash">';
    echo '<input type="hidden" name="order_id" value="' . e((string) $orderId) . '">';
    echo '<div class="mb-3"><label class="form-label" for="cash-amount">' . e($label) . '</label>';
    echo '<input class="form-control" id="cash-amount" name="amount" inputmode="decimal" required></div>';
    echo '<div class="mb-3"><label class="form-label" for="cash-reference">Receipt reference</label>';
    echo '<input class="form-control" id="cash-reference" name="reference" maxlength="100"></div>';
    echo '<div class="mb-3"><label class="form-label" for="cash-note">Internal note</label>';
    echo '<input class="form-control" id="cash-note" name="note" maxlength="255"></div>';
    echo '<button class="btn btn-success" type="submit">Record cash receipt</button>';
    echo '</form>';
}

function payment_confirmation_caption(array $payment): string
{
    if ((string) ($payment['confirmed_name'] ?? '') !== '') {
        return 'Confirmed by ' . (string) $payment['confirmed_name'];
    }
    if ((string) ($payment['provider'] ?? '') === 'cash') {
        return 'No staff receipt is stored on this payment';
    }

    return 'Recorded by the payment simulation';
}

function confirm_cash_receipt(int $orderId, int $actorId, array $input): array
{
    $pdo = db();
    $ownsTransaction = !$pdo->inTransaction();
    if ($ownsTransaction) {
        $pdo->beginTransaction();
    }
    try {
        $actor = $pdo->prepare(
            'SELECT user_id, role, status FROM ' . panda_table('users') . ' WHERE user_id = :user_id FOR UPDATE'
        );
        $actor->bindValue(':user_id', $actorId, PDO::PARAM_INT);
        $actor->execute();
        $staff = $actor->fetch();
        if ($staff === false || (string) $staff['status'] !== 'active' || !in_array((string) $staff['role'], ['pharmacist', 'admin'], true)) {
            if ($ownsTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return ['ok' => false, 'error' => 'You cannot record a cash receipt.'];
        }
        if (!payment_audit_ready($pdo)) {
            if ($ownsTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return ['ok' => false, 'error' => 'A cash receipt cannot be stored until the payment audit columns are installed. Nothing was recorded.'];
        }

        $orderStatement = $pdo->prepare(
            'SELECT o.order_id, o.user_id, o.order_ref, o.payment_method, o.payment_status, o.order_status, o.total, o.currency, ' . order_customer_name_sql() . ' AS full_name
             FROM ' . panda_table('orders') . ' o
             ' . order_customer_join() . '
             WHERE o.order_id = :order_id
             FOR UPDATE'
        );
        $orderStatement->bindValue(':order_id', $orderId, PDO::PARAM_INT);
        $orderStatement->execute();
        $order = $orderStatement->fetch();
        if ($order === false) {
            if ($ownsTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return ['ok' => false, 'error' => 'That order was not found.'];
        }
        if (!in_array((string) $order['payment_method'], ['cash_on_collection', 'cash_on_delivery'], true)) {
            if ($ownsTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return ['ok' => false, 'error' => 'Simulated mobile-money and card payments cannot be marked paid from the pharmacy desk.'];
        }
        if (in_array((string) $order['order_status'], ['cancelled', 'rejected'], true)) {
            if ($ownsTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return ['ok' => false, 'error' => 'A cancelled order cannot be paid.'];
        }
        if (!cash_receipt_allowed($order)) {
            if ($ownsTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return ['ok' => false, 'error' => 'This order is not eligible for a cash receipt.'];
        }
        if (!in_array((string) $order['payment_status'], ['unpaid', 'pending'], true)) {
            if ($ownsTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return ['ok' => false, 'error' => 'This payment cannot be marked paid from the current status.'];
        }
        if (paid_payment_row($pdo, $orderId) !== null || (string) $order['payment_status'] === 'paid') {
            if ($ownsTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return ['ok' => false, 'error' => 'This order is already paid. A second receipt was not recorded.'];
        }
        if (!payment_amount_matches($order, $input)) {
            if ($ownsTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return ['ok' => false, 'error' => 'The amount received must match the amount due. Nothing was recorded.'];
        }

        $reference = clean_text((string) ($input['reference'] ?? ''), 100);
        $note = clean_text((string) ($input['note'] ?? ''), 255);
        $detail = 'Cash received by pharmacy staff.';
        if ($note !== '') {
            $detail .= ' ' . $note;
        }
        $existing = cash_payment_row($pdo, $orderId);
        if ($reference === '') {
            $reference = $existing !== null ? (string) $existing['provider_reference'] : 'CASH-' . (string) $order['order_ref'];
        }
        $clash = $pdo->prepare(
            'SELECT payment_id FROM ' . panda_table('payments') . '
             WHERE provider = :provider AND provider_reference = :provider_reference AND order_id <> :order_id
             LIMIT 1'
        );
        $clash->bindValue(':provider', 'cash');
        $clash->bindValue(':provider_reference', $reference);
        $clash->bindValue(':order_id', $orderId, PDO::PARAM_INT);
        $clash->execute();
        if ($clash->fetch() !== false) {
            if ($ownsTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return ['ok' => false, 'error' => 'That receipt reference is already used. Nothing was recorded.'];
        }

        $previousStatus = $existing === null ? null : (string) $existing['status'];
        if ($existing === null) {
            $paymentId = insert_payment(
                $pdo,
                $order,
                'cash',
                $reference,
                'paid',
                $detail,
                '',
                'staff_receipt',
                null,
                $actorId
            );
        } else {
            if (payment_audit_ready($pdo)) {
                $update = $pdo->prepare(
                    'UPDATE ' . panda_table('payments') . '
                     SET status = :status, provider_reference = :provider_reference, amount = :amount,
                         confirmed_by = :confirmed_by, raw_response = :raw_response, verified_by = :verified_by
                     WHERE payment_id = :payment_id AND status <> :paid'
                );
                $update->bindValue(':verified_by', 'staff_receipt');
            } else {
                $update = $pdo->prepare(
                    'UPDATE ' . panda_table('payments') . '
                     SET status = :status, provider_reference = :provider_reference, amount = :amount,
                         confirmed_by = :confirmed_by, raw_response = :raw_response
                     WHERE payment_id = :payment_id AND status <> :paid'
                );
            }
            $update->bindValue(':status', 'paid');
            $update->bindValue(':provider_reference', $reference);
            $update->bindValue(':amount', (string) $order['total']);
            $update->bindValue(':confirmed_by', $actorId, PDO::PARAM_INT);
            $update->bindValue(':raw_response', $detail);
            $update->bindValue(':payment_id', (int) $existing['payment_id'], PDO::PARAM_INT);
            $update->bindValue(':paid', 'paid');
            $update->execute();
            if ($update->rowCount() !== 1) {
                if ($ownsTransaction && $pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                return ['ok' => false, 'error' => 'This order is already paid. A second receipt was not recorded.'];
            }
            $paymentId = (int) $existing['payment_id'];
            record_payment_event($pdo, $paymentId, $orderId, $actorId, $previousStatus, 'paid', 'Cash receipt recorded by pharmacy staff.');
        }

        set_order_payment_status($pdo, $orderId, 'paid');
        $notice = $pdo->prepare(
            'INSERT INTO ' . panda_table('admin_notifications') . ' (payment_id, order_id) VALUES (:payment_id, :order_id)'
        );
        $notice->bindValue(':payment_id', $paymentId, PDO::PARAM_INT);
        $notice->bindValue(':order_id', $orderId, PDO::PARAM_INT);
        $notice->execute();
        customer_notify_payment(
            $pdo,
            (int) $order['user_id'],
            $orderId,
            $paymentId,
            'paid',
            (string) $order['order_ref'],
            $reference
        );

        if ($ownsTransaction) {
            $pdo->commit();
        }

        return ['ok' => true, 'message' => 'Cash receipt recorded. Reference ' . $reference . '. The order status was not changed, and reserved stock was left as it is.'];
    } catch (Throwable $exception) {
        if ($pdo->inTransaction() && $ownsTransaction) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}

function set_order_payment_status(PDO $pdo, int $orderId, string $status): void
{
    $statement = $pdo->prepare(
        'UPDATE ' . panda_table('orders') . ' SET payment_status = :payment_status WHERE order_id = :order_id'
    );
    $statement->bindValue(':payment_status', $status);
    $statement->bindValue(':order_id', $orderId, PDO::PARAM_INT);
    $statement->execute();
}
