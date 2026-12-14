<?php

declare(strict_types=1);

function render_cart_panel(array $quote, ?array $user, string $idPrefix, ?string $returnTo): void
{
    $count = 0;
    foreach ($quote['lines'] as $line) {
        $count += (int) $line['quantity'];
    }
    $feeCents = delivery_fee_cents();
    $subtotalCents = (int) ($quote['subtotal_cents'] ?? 0);
    $totalCents = $subtotalCents + ($feeCents ?? 0);
    $checkoutHref = ($user !== null && can_order($user))
        ? url('checkout.php')
        : url('login.php?next=' . rawurlencode(url('checkout.php')));
    ?>
    <div class="cart-panel">
        <div class="cart-panel-head">
            <h2<?= $idPrefix === 'drawer' ? ' id="cart-drawer-title"' : '' ?>>Cart</h2>
            <p><?= e((string) $count) ?> <?= $count === 1 ? 'item' : 'items' ?></p>
        </div>
        <?php if ($quote['lines'] === []): ?>
            <p class="cart-empty">Your cart is empty.</p>
            <a class="btn btn-success" href="<?= e(url('products.php')) ?>">Browse medicines</a>
        <?php else: ?>
            <ul class="cart-lines">
                <?php foreach ($quote['lines'] as $line): ?>
                    <?php $qty = (int) $line['quantity']; ?>
                    <li class="cart-line">
                        <span class="product-frame cart-thumb"><?php render_product_image($line['image_path'], (string) ($line['name'] ?? 'Pharmacy product')); ?></span>
                        <div class="cart-line-copy">
                            <a href="<?= e(url('product.php?id=' . (int) $line['product_id'])) ?>"><?= e((string) $line['name']) ?></a>
                            <p class="cart-unit"><?= e(format_money((string) $line['unit_price'])) ?></p>
                            <?php if (!empty($line['requires_prescription'])): ?>
                                <p class="rx-mark">Prescription</p>
                            <?php endif; ?>
                            <?php if ($line['problem'] !== null): ?>
                                <p class="cart-problem"><?= e((string) $line['problem']) ?></p>
                            <?php endif; ?>
                            <div class="cart-line-actions">
                                <form method="post" action="<?= e(url('cart.php')) ?>">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="update">
                                    <input type="hidden" name="product_id" value="<?= e((string) $line['product_id']) ?>">
                                    <?php if ($returnTo !== null): ?>
                                        <input type="hidden" name="return_to" value="<?= e($returnTo) ?>">
                                    <?php endif; ?>
                                    <button class="qty-step" type="submit" name="quantity" value="<?= e((string) max(0, $qty - 1)) ?>" aria-label="Decrease quantity">−</button>
                                </form>
                                <span class="qty-value" id="<?= e($idPrefix) ?>-qty-<?= e((string) $line['product_id']) ?>"><?= e((string) $qty) ?></span>
                                <form method="post" action="<?= e(url('cart.php')) ?>">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="update">
                                    <input type="hidden" name="product_id" value="<?= e((string) $line['product_id']) ?>">
                                    <?php if ($returnTo !== null): ?>
                                        <input type="hidden" name="return_to" value="<?= e($returnTo) ?>">
                                    <?php endif; ?>
                                    <button class="qty-step" type="submit" name="quantity" value="<?= e((string) ($qty + 1)) ?>" aria-label="Increase quantity">+</button>
                                </form>
                                <form method="post" action="<?= e(url('cart.php')) ?>">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="remove">
                                    <input type="hidden" name="product_id" value="<?= e((string) $line['product_id']) ?>">
                                    <?php if ($returnTo !== null): ?>
                                        <input type="hidden" name="return_to" value="<?= e($returnTo) ?>">
                                    <?php endif; ?>
                                    <button class="cart-remove" type="submit">Remove</button>
                                </form>
                            </div>
                        </div>
                    </li>
                <?php endforeach; ?>
            </ul>
            <form class="cart-clear" method="post" action="<?= e(url('cart.php')) ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="clear">
                <?php if ($returnTo !== null): ?>
                    <input type="hidden" name="return_to" value="<?= e($returnTo) ?>">
                <?php endif; ?>
                <button type="submit">Clear cart</button>
            </form>
            <dl class="cart-totals">
                <div>
                    <dt>Subtotal</dt>
                    <dd><?= e(format_money((string) $quote['subtotal'])) ?></dd>
                </div>
                <div>
                    <dt>Delivery</dt>
                    <dd><?= e($feeCents === null ? 'Not set' : format_money(cents_to_ssp($feeCents))) ?></dd>
                </div>
                <div class="cart-total">
                    <dt>Total</dt>
                    <dd><?= e(format_money(cents_to_ssp($totalCents))) ?></dd>
                </div>
            </dl>
            <?php if (!empty($quote['blocked'])): ?>
                <p class="cart-problem">Adjust the quantities before checkout.</p>
            <?php else: ?>
                <a class="btn btn-success cart-checkout" href="<?= e($checkoutHref) ?>">Checkout</a>
                <?php if ($user === null && guest_checkout_ready()): ?>
                    <a class="cart-guest" href="<?= e(url('checkout.php?guest=1')) ?>">Guest checkout</a>
                <?php endif; ?>
            <?php endif; ?>
        <?php endif; ?>
    </div>
    <?php
}
