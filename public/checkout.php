<?php

declare(strict_types=1);

require_once __DIR__ . '/app-path.php';
require_once rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';

if (isset($_GET['guest']) && current_user() === null && guest_checkout_ready()) {
    $_SESSION['checkout_guest'] = 1;
    redirect(url('checkout.php'));
}

$account = current_user();
$guestCheckout = $account === null && !empty($_SESSION['checkout_guest']) && guest_checkout_ready();
if ($account !== null) {
    unset($_SESSION['checkout_guest']);
    $user = require_can_order();
} elseif ($guestCheckout) {
    $user = [
        'user_id' => 0,
        'role' => 'guest',
        'full_name' => '',
        'phone' => '',
    ];
} else {
    redirect(url('cart.php'));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_verify($_POST['_csrf'] ?? null)) {
    $postedToken = (string) ($_POST['checkout_token'] ?? '');
    $replay = $_SESSION['checkout_replay'] ?? null;
    if (
        $postedToken !== ''
        && is_array($replay)
        && is_string($replay['token'] ?? null)
        && hash_equals($replay['token'], $postedToken)
    ) {
        $replayOrderId = (int) ($replay['order_id'] ?? 0);
        if ($replayOrderId > 0) {
            paystack_redirect_unpaid_checkout($replayOrderId, $user, $guestCheckout);
        }
        if ($guestCheckout && $replayOrderId > 0) {
            guest_grant($replayOrderId);
            flash('success', guest_saved_code($replayOrderId) !== ''
                ? 'This checkout was already placed. Your saved order is open, and the access code is still on this page.'
                : 'This checkout was already placed. This browser does not have the access code. The order number cannot recover it.');
            redirect(url('track.php'));
        }
        if (!$guestCheckout && $replayOrderId > 0) {
            flash('success', 'This checkout was already placed. Your saved order is open.');
            redirect(url('order.php?id=' . $replayOrderId));
        }
    }
}

$quote = cart_quote(true);
if ($quote['removed'] !== []) {
    flash('warning', 'Removed from your basket because they are no longer available: ' . implode(', ', $quote['removed']) . '.');
    redirect(url('cart.php'));
}
if ($quote['lines'] === [] || $quote['blocked']) {
    flash('danger', $quote['lines'] === [] ? 'Your basket is empty.' : 'Fix the quantities in your basket before checkout.');
    redirect(url('cart.php'));
}

$feeCents = delivery_fee_cents();
$totals = checkout_totals('delivery', (int) $quote['subtotal_cents']);
$collectionTotals = checkout_totals('collection', (int) $quote['subtotal_cents']);

$values = checkout_input([
    'fulfilment' => 'collection',
    'contact_phone' => (string) ($user['phone'] ?? ''),
    'delivery_address' => (string) ($user['clinic_address'] ?? ''),
    'note' => '',
    'payment_method' => paystack_checkout_enabled() ? 'paystack' : 'cash_on_delivery',
]);
$values['full_name'] = '';
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_verify($_POST['_csrf'] ?? null)) {
        $errors['form'] = 'The form expired. Submit it again.';
        $values = checkout_input($_POST);
    } else {
        $claim = checkout_claim($_POST['checkout_token'] ?? null);
        if ($claim['status'] === 'replay') {
            $replayOrderId = (int) $claim['order_id'];
            paystack_redirect_unpaid_checkout($replayOrderId, $user, $guestCheckout);
            if ($guestCheckout) {
                guest_grant($replayOrderId);
                flash('success', guest_saved_code($replayOrderId) !== ''
                    ? 'This checkout was already placed. Your saved order is open, and the access code is still on this page.'
                    : 'This checkout was already placed. This browser does not have the access code. The order number cannot recover it.');
                redirect(url('track.php'));
            }
            flash('success', 'This checkout was already placed. Your saved order is open.');
            redirect(url('order.php?id=' . $replayOrderId));
        }
        if ($claim['status'] !== 'fresh') {
            $errors['form'] = $guestCheckout
                ? 'This checkout was already submitted. Use Track order and your access code before placing another one.'
                : 'This checkout was already submitted. Open your orders before placing another one.';
            $values = checkout_input($_POST);
        } else {
            if ($guestCheckout) {
                $user['full_name'] = (string) ($_POST['full_name'] ?? '');
                $user['email'] = (string) ($_POST['guest_email'] ?? '');
                $applied = ['ok' => true, 'input' => $_POST];
            } else {
            $applied = apply_saved_address((int) $user['user_id'], $_POST);
            }
            if ($applied['ok'] !== true) {
                $errors['form'] = (string) $applied['error'];
                $values = checkout_input($_POST);
            } else {
                $saveRequested = (string) ($applied['input']['fulfilment'] ?? '') === 'delivery'
                    && isset($applied['input']['save_address'])
                    && (int) ($applied['input']['address_id'] ?? 0) < 1;
                $addressToSave = [
                    'label' => clean_text($applied['input']['address_label'] ?? 'Delivery', 80) ?: 'Delivery',
                    'recipient_name' => (string) ($user['full_name'] ?? ''),
                    'phone' => (string) ($applied['input']['contact_phone'] ?? ''),
                    'address_line' => (string) ($applied['input']['delivery_address'] ?? ''),
                ];
                if ($saveRequested && validate_address(address_input($addressToSave)) !== []) {
                    $errors['delivery_address'] = 'Enter a delivery address before saving it.';
                    $values = checkout_input($applied['input']);
                } else {
                $result = place_order($user, $applied['input'], (string) $claim['token']);
                if ($result['ok'] === true) {
                    $savedOrderId = (int) $result['order_id'];
                    $replayed = !empty($result['replay']);
                    if ($saveRequested && !$guestCheckout && !$replayed) {
                        save_address((int) $user['user_id'], $addressToSave, true);
                    }
                    checkout_remember((string) $claim['token'], $savedOrderId);
                    if ($guestCheckout && !$replayed) {
                        guest_remember_code($savedOrderId, (string) ($result['guest_access_code'] ?? ''));
                    }
                    unset($result['guest_access_code']);
                    paystack_redirect_unpaid_checkout($savedOrderId, $user, $guestCheckout);
                    if ($guestCheckout) {
                        guest_grant($savedOrderId);
                        if (!$replayed) {
                            guest_remember_code($savedOrderId, (string) ($result['guest_access_code'] ?? ''));
                        }
                        unset($result['guest_access_code']);
                        $codeStillHeld = guest_saved_code($savedOrderId) !== '';
                        flash('success', $replayed
                            ? ($codeStillHeld
                                ? 'This checkout was already placed. Your saved order is open, and the access code is still on this page.'
                                : 'This checkout was already placed. This browser does not have the access code. The order number cannot recover it.')
                            : 'Your order has been placed.');
                        redirect(url('track.php'));
                    }
                    flash('success', $replayed
                        ? 'This checkout was already placed. Your saved order is open.'
                        : 'Your order has been saved and the stock is reserved. No payment has been taken.');
                    redirect(url('order.php?id=' . $savedOrderId));
                }
                $errors = $result['errors'];
                $values = $result['values'];
                }
            }
        }
    }
}

if ($guestCheckout && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $values['full_name'] = clean_text($_POST['full_name'] ?? '', 150);
    $values['guest_email'] = strtolower(clean_text($_POST['guest_email'] ?? '', 190));
}

$checkoutToken = checkout_issue_token();
$savedAddresses = $guestCheckout ? [] : addresses_for_user((int) $user['user_id']);

$pageTitle = 'Panda Pharmacy | Checkout';
$activeNav = 'cart';
require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'header.php';
?>
<div class="container py-4 checkout-page">
    <h1 class="h3"><?= $guestCheckout ? 'Guest checkout' : ($user['role'] === 'clinic' ? 'Bulk order checkout' : 'Checkout') ?></h1>
    <?php if ($guestCheckout): ?>
        <p>No account required. Save your order reference and access code to track your order.</p>
    <?php elseif ($user['role'] === 'clinic'): ?>
        <p>This order is for <?= e((string) $user['facility_name']) ?>.</p>
    <?php endif; ?>
    <div class="row g-4">
        <div class="col-lg-7">
            <form method="post" class="auth-card" action="<?= e(url('checkout.php')) ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="checkout_token" value="<?= e($checkoutToken) ?>">
                <?php if (isset($errors['form'])): ?>
                    <div class="alert alert-danger" role="alert"><?= e($errors['form']) ?></div>
                <?php endif; ?>
                <?php if ($guestCheckout): ?>
                    <div class="mb-3">
                        <label class="form-label" for="guest-name">Full name</label>
                        <input class="form-control<?= e(invalid_class($errors, 'full_name')) ?>" id="guest-name" name="full_name" value="<?= e((string) ($values['full_name'] ?? '')) ?>" maxlength="150" autocomplete="name" required>
                        <?= field_message($errors, 'full_name') ?>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="guest-email">Email</label>
                        <input class="form-control<?= e(invalid_class($errors, 'guest_email')) ?>" id="guest-email" name="guest_email" type="email" value="<?= e((string) ($values['guest_email'] ?? '')) ?>" maxlength="190" autocomplete="email">
                        <div class="form-text">Required for card or Mobile Money.</div>
                        <?= field_message($errors, 'guest_email') ?>
                    </div>
                <?php endif; ?>
                <fieldset class="mb-3">
                    <legend class="h5">How to receive the order</legend>
                    <div class="form-check">
                        <input class="form-check-input" type="radio" name="fulfilment" id="fulfilment-collection" value="collection"<?= $values['fulfilment'] === 'collection' ? ' checked' : '' ?>>
                        <label class="form-check-label" for="fulfilment-collection">Collection from <?= e(pharmacy_contact()['address']) ?>. No delivery fee.</label>
                    </div>
                    <div class="form-check">
                        <input class="form-check-input" type="radio" name="fulfilment" id="fulfilment-delivery" value="delivery"<?= $values['fulfilment'] === 'delivery' ? ' checked' : '' ?>>
                        <label class="form-check-label" for="fulfilment-delivery">Delivery<?= $feeCents === null ? ' (GH₵ delivery fee has not been set)' : ' (' . e(format_money(cents_to_ssp($feeCents), 'GHS')) . ')' ?></label>
                    </div>
                    <?= field_message($errors, 'fulfilment') ?>
                </fieldset>
                <?php if ($savedAddresses !== []): ?>
                    <div class="mb-3">
                        <label class="form-label" for="saved-address">Saved delivery address</label>
                        <select class="form-select" id="saved-address" name="address_id">
                            <option value="0">Enter a new address</option>
                            <?php foreach ($savedAddresses as $address): ?>
                                <option value="<?= e((string) $address['address_id']) ?>"><?= e((string) $address['label']) ?> — <?= e((string) $address['address_line']) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <div class="form-text">A saved address is used for delivery.</div>
                    </div>
                <?php endif; ?>
                <div class="mb-3">
                    <label class="form-label" for="delivery-address">Delivery address</label>
                    <textarea class="form-control<?= e(invalid_class($errors, 'delivery_address')) ?>" id="delivery-address" name="delivery_address" rows="3" maxlength="255"><?= e($values['delivery_address']) ?></textarea>
                    <div class="form-text">Required for delivery. Collection has no delivery fee.</div>
                    <?= field_message($errors, 'delivery_address') ?>
                    <?php if (!$guestCheckout): ?>
                    <div class="form-check mt-2">
                        <input class="form-check-input" type="checkbox" id="save-address" name="save_address" value="1">
                        <label class="form-check-label" for="save-address">Save this delivery address</label>
                    </div>
                    <input type="hidden" name="address_label" value="Delivery">
                    <?php endif; ?>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="contact-phone"><?= e(phone_field_label()) ?></label>
                    <input class="form-control<?= e(invalid_class($errors, 'contact_phone')) ?>" id="contact-phone" name="contact_phone" type="tel" value="<?= e($values['contact_phone']) ?>" maxlength="30" inputmode="tel" autocomplete="tel" data-international-phone>
                    <?= field_message($errors, 'contact_phone') ?>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="order-note">Order notes (optional)</label>
                    <textarea class="form-control<?= e(invalid_class($errors, 'note')) ?>" id="order-note" name="note" rows="2" maxlength="500"><?= e($values['note']) ?></textarea>
                    <?= field_message($errors, 'note') ?>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="prescription-details">Prescription Details<?= $quote['needs_prescription'] ? '' : ' (optional)' ?></label>
                    <textarea class="form-control<?= e(invalid_class($errors, 'prescription_details')) ?>" id="prescription-details" name="prescription_details" rows="8" maxlength="4000" placeholder="Enter your prescription details here, including medicine names, strengths, dosage and instructions..."><?= e((string) ($values['prescription_details'] ?? '')) ?></textarea>
                    <div class="form-text"><?= $quote['needs_prescription']
                        ? 'A pharmacist must approve these details before payment. If this is left blank, payment stays closed until the details are sent and approved.'
                        : 'Optional. This order does not require a prescription.' ?></div>
                    <?= field_message($errors, 'prescription_details') ?>
                </div>
                <fieldset class="mb-3">
                    <legend class="h5">Payment</legend>
                    <?php if (!paystack_checkout_enabled()): ?>
                        <?php render_paystack_checkout_notice(); ?>
                    <?php endif; ?>
                    <div class="form-check">
                        <input class="form-check-input" type="radio" name="payment_method" id="pay-cash_on_delivery" value="cash_on_delivery"<?= $values['payment_method'] === 'cash_on_delivery' ? ' checked' : '' ?>>
                        <label class="form-check-label" for="pay-cash_on_delivery">Cash on delivery</label>
                    </div>
                    <p class="checkout-pay-note" id="cash-delivery-note" hidden>Cash on delivery is only available when the order is delivered.</p>
                    <?php if (paystack_checkout_enabled()): ?>
                        <div class="form-check">
                            <input class="form-check-input" type="radio" name="payment_method" id="pay-paystack" value="paystack"<?= $values['payment_method'] === 'paystack' ? ' checked' : '' ?>>
                            <label class="form-check-label" for="pay-paystack">Card or Mobile Money</label>
                            <p class="checkout-pay-note checkout-momo-note">Pay by card, or with MTN, AirtelTigo or Telecel. You choose on the next page.</p>
                        </div>
                    <?php endif; ?>
                    <?= field_message($errors, 'payment_method') ?>
                </fieldset>
                <button class="btn btn-success checkout-place" type="submit"><?= $values['payment_method'] === 'paystack' ? 'Place order &amp; Pay with card or Mobile Money' : 'Place order' ?></button>
                <a class="btn btn-outline-success" href="<?= e(url('cart.php')) ?>">Back to the basket</a>
            </form>
        </div>
        <div class="col-lg-5">
            <div class="auth-card">
                <h2 class="h5">Order summary</h2>
                <ul class="list-unstyled">
                    <?php foreach ($quote['lines'] as $line): ?>
                        <li class="mb-2 d-flex align-items-center gap-2">
                            <span class="product-frame line-thumb"><?php render_product_image($line['image_path'], (string) ($line['name'] ?? 'Pharmacy product')); ?></span>
                            <div class="flex-grow-1">
                            <?= e($line['name']) ?> &times; <?= e((string) $line['quantity']) ?>
                            <span class="float-end"><?= e(format_money($line['line_total'])) ?></span>
                            <?php if ($line['requires_prescription']): ?>
                                <div class="small">Prescription required.</div>
                            <?php endif; ?>
                            </div>
                        </li>
                    <?php endforeach; ?>
                </ul>
                <?php
                $collectionLabel = format_money($collectionTotals['ok'] ? $collectionTotals['total'] : $quote['subtotal']);
                $deliveryLabel = format_money($totals['ok'] ? $totals['total'] : $quote['subtotal']);
                $deliveryFeeLabel = format_money($totals['ok'] ? $totals['delivery_fee'] : '0.00');
                $showingDelivery = $values['fulfilment'] === 'delivery';
                ?>
                <p class="mb-1">Subtotal <span class="float-end"><?= e(format_money($quote['subtotal'])) ?></span></p>
                <p class="mb-1">Delivery <span class="float-end" id="summary-fee" data-collection="<?= e(format_money('0.00')) ?>" data-delivery="<?= e($deliveryFeeLabel) ?>"><?= e($showingDelivery ? $deliveryFeeLabel : format_money('0.00')) ?></span></p>
                <p class="mb-0 checkout-total"><strong>Total</strong> <strong class="float-end" id="summary-total" data-collection="<?= e($collectionLabel) ?>" data-delivery="<?= e($deliveryLabel) ?>"><?= e($showingDelivery ? $deliveryLabel : $collectionLabel) ?></strong></p>
            </div>
        </div>
    </div>
</div>
<script src="<?= e(asset('js/phone.js')) ?>?v=<?= e((string) filemtime(panda_public_asset_path('assets/js/phone.js'))) ?>"></script>
<script src="<?= e(asset('js/checkout.js')) ?>?v=<?= e((string) filemtime(panda_public_asset_path('assets/js/checkout.js'))) ?>"></script>
<?php require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
