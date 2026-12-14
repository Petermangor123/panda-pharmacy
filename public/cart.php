<?php

declare(strict_types=1);

require_once __DIR__ . '/app-path.php';
require_once rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';

$user = current_user();
if ($user !== null && !can_order($user)) {
    render_forbidden('This account cannot place orders. A clinic can order only after an administrator has approved it.');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string) ($_POST['action'] ?? '');
    $productId = (int) ($_POST['product_id'] ?? 0);
    $returnTo = safe_internal_path($_POST['return_to'] ?? null);

    if (!csrf_verify($_POST['_csrf'] ?? null)) {
        flash('danger', 'The form expired. Submit it again.');
        redirect($returnTo ?? url('cart.php'));
    }

    if ($action === 'add') {
        $quantity = parse_quantity((string) ($_POST['quantity'] ?? ''));
        $result = $quantity === null
            ? ['ok' => false, 'error' => 'Enter a whole number quantity.']
            : cart_add($productId, $quantity);
        flash($result['ok'] ? 'success' : 'danger', $result['ok'] ? 'Added to your cart.' : (string) $result['error']);
        redirect(cart_after_url($returnTo ?? url('cart.php'), $result['ok'] === true));
    }

    if ($action === 'update') {
        $quantity = parse_quantity((string) ($_POST['quantity'] ?? ''));
        if ($quantity === 0) {
            cart_remove($productId);
            flash('success', 'Removed from your cart.');
            redirect(cart_after_url($returnTo, true));
        }
        $result = $quantity === null
            ? ['ok' => false, 'error' => 'Enter a whole number quantity.']
            : cart_update($productId, $quantity);
        flash($result['ok'] ? 'success' : 'danger', $result['ok'] ? 'Quantity updated.' : (string) $result['error']);
        redirect(cart_after_url($returnTo, true));
    }

    if ($action === 'remove') {
        cart_remove($productId);
        flash('success', 'Removed from your cart.');
        redirect(cart_after_url($returnTo, true));
    }

    if ($action === 'clear') {
        cart_clear();
        flash('success', 'Your cart is empty.');
        redirect(cart_after_url($returnTo, false));
    }

    flash('danger', 'That cart action is not available.');
    redirect(url('cart.php'));
}

$quote = cart_quote(true);
if ($quote['removed'] !== []) {
    flash('warning', 'Removed from your cart because they are no longer available: ' . implode(', ', $quote['removed']) . '.');
}

$pageTitle = 'Panda Pharmacy | Cart';
$activeNav = 'cart';
$cartPage = true;
require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'header.php';
?>
<div class="container py-4 basket-page">
    <?php render_cart_panel($quote, $user, 'page', null); ?>
</div>
<?php require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
