<?php

declare(strict_types=1);

if (!isset($footerPhone, $footerAddress, $footerHours)) {
    $pharmacyContact = pharmacy_contact();
    $footerPhone = $pharmacyContact['phone'];
    $footerAddress = $pharmacyContact['address'];
    $footerHours = $pharmacyContact['hours'];
}
?>
</main>
<?php if (empty($usePharmacistDesk) && empty($useAdminDesk) && empty($useClinicDesk)): ?>
<footer class="site-footer">
    <div class="container">
        <div class="row gy-4">
            <div class="col-md-4">
                <div class="d-flex align-items-center gap-2 mb-2">
                    <img src="<?= e(asset('img/logo.svg')) ?>" width="36" height="36" alt="">
                    <strong>Panda Pharmacy</strong>
                </div>
                <p class="mb-0">Pharmacy in Juba, South Sudan. Current medicines are priced in Ghanaian cedis.</p>
            </div>
            <div class="col-6 col-md-2">
                <h2 class="h6">Explore</h2>
                <ul class="list-unstyled footer-links">
                    <li><a href="<?= e(url('index.php')) ?>">Home</a></li>
                    <li><a href="<?= e(url('products.php')) ?>">Shop</a></li>
                    <li><a href="<?= e(url('categories.php')) ?>">Categories</a></li>
                    <li><a href="<?= e(url('about.php')) ?>">About Us</a></li>
                    <li><a href="<?= e(url('contact.php')) ?>">Contact Us</a></li>
                </ul>
            </div>
            <div class="col-6 col-md-3">
                <h2 class="h6">Shopping</h2>
                <ul class="list-unstyled footer-links">
                    <li><a href="<?= e(url('products.php')) ?>">All medicines</a></li>
                    <li><a href="<?= e(url('cart.php')) ?>">Basket</a></li>
                    <?php if (guest_checkout_ready()): ?>
                        <li><a href="<?= e(url('track.php')) ?>">Track an order</a></li>
                    <?php endif; ?>
                    <li><a href="<?= e(url('login.php')) ?>">Log in</a></li>
                    <li><a href="<?= e(url('register.php')) ?>">Register</a></li>
                </ul>
            </div>
            <div class="col-md-3">
                <h2 class="h6">Contact</h2>
                <p class="mb-1"><?= e($footerAddress) ?></p>
                <p class="mb-1"><a href="tel:<?= e(preg_replace('/\s+/', '', $footerPhone) ?? '') ?>"><?= e($footerPhone) ?></a></p>
                <p class="mb-0"><?= e($footerHours) ?></p>
            </div>
        </div>
        <div class="footer-base">
            <p class="mb-1">&copy; <?= e(date('Y')) ?> Panda Pharmacy, Juba.</p>
            <p class="mb-0">Product information does not replace advice from a qualified pharmacist or clinician.</p>
        </div>
    </div>
</footer>
<?php
    $showCartDrawer = empty($cartPage) && (current_user() === null || can_order(current_user()));
    if ($showCartDrawer) {
        $drawerQuote = cart_quote(false);
        $drawerReturn = request_return_path();
        echo '<div class="cart-drawer" id="cart-drawer" hidden>';
        echo '<button class="cart-backdrop" type="button" data-cart-close aria-label="Close cart"></button>';
        echo '<aside class="cart-sheet" role="dialog" aria-modal="true" aria-labelledby="cart-drawer-title">';
        echo '<button class="cart-close" type="button" data-cart-close aria-label="Close cart">Close</button>';
        render_cart_panel($drawerQuote, current_user(), 'drawer', $drawerReturn);
        echo '</aside></div>';
    }
?>
<?php endif; ?>
<script src="<?= e(asset('vendor/bootstrap/bootstrap.bundle.min.js')) ?>"></script>
<?php if (empty($usePharmacistDesk) && empty($useAdminDesk) && empty($useClinicDesk)): ?>
<script src="<?= e(asset('js/storefront.js')) ?>?v=<?= e((string) filemtime(panda_public_asset_path('assets/js/storefront.js'))) ?>"></script>
<?php endif; ?>
<?php if (!empty($GLOBALS['includeCancelConfirm'])): ?>
<script src="<?= e(asset('js/order-cancel.js')) ?>?v=<?= e((string) filemtime(panda_public_asset_path('assets/js/order-cancel.js'))) ?>"></script>
<?php endif; ?>
<?php if (!empty($usePharmacistDesk) || !empty($useClinicDesk)): ?>
<script src="<?= e(asset('js/pharmacist-desk.js')) ?>?v=<?= e((string) filemtime(panda_public_asset_path('assets/js/pharmacist-desk.js'))) ?>"></script>
<?php endif; ?>
<?php if (!empty($useAdminDesk)): ?>
<script src="<?= e(asset('js/admin-desk.js')) ?>?v=<?= e((string) filemtime(panda_public_asset_path('assets/js/admin-desk.js'))) ?>"></script>
<?php endif; ?>
</body>
</html>
