<?php

declare(strict_types=1);

require_once __DIR__ . '/app-path.php';
require_once rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';

$productId = catalogue_category_id($_GET['id'] ?? $_POST['product_id'] ?? 0);
if ($_SERVER['REQUEST_METHOD'] === 'POST' && (string) ($_POST['action'] ?? '') === 'review') {
    $reviewer = require_can_order();
    if (!csrf_verify($_POST['_csrf'] ?? null)) {
        flash('danger', 'The form expired. Submit it again.');
    } else {
        $result = submit_product_review(
            (int) $reviewer['user_id'],
            $productId,
            (int) ($_POST['rating'] ?? 0),
            (string) ($_POST['body'] ?? '')
        );
        flash($result['ok'] ? 'success' : 'danger', $result['ok'] ? 'Your review was added.' : (string) $result['error']);
    }
    redirect(url('product.php?id=' . $productId));
}

$product = $productId > 0 ? find_public_product($productId) : null;

if ($product === null) {
    http_response_code(404);
    $pageTitle = 'Panda Pharmacy | Medicine not available';
    $activeNav = 'shop';
    require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'header.php';
    echo '<div class="container py-4"><div class="auth-card">';
    echo '<h1 class="h3">This medicine is not available</h1>';
    echo '<p>It may be hidden or no longer stocked under this link.</p>';
    echo '<a class="btn btn-success" href="' . e(url('products.php')) . '">Back to the shop</a>';
    echo '</div></div>';
    require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'footer.php';
    exit;
}

$stock = (int) $product['stock_qty'];
$reorder = (int) $product['reorder_level'];
$pageTitle = 'Panda Pharmacy | ' . $product['name'];
$activeNav = 'shop';
$searchValue = '';
$currentUser = current_user();
require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'header.php';
?>
<div class="container py-4 medicine-page">
    <p class="mb-3"><a href="<?= e(url('products.php?category=' . (int) $product['category_id'])) ?>"><?= e((string) $product['category_name']) ?></a></p>
    <div class="row g-4 product-layout">
        <div class="col-md-5">
            <div class="product-frame detail-visual">
                <?php render_product_image(isset($product['image_path']) ? (string) $product['image_path'] : null, (string) $product['name'], true); ?>
            </div>
            <?php if (product_image_conflicts(isset($product['image_path']) ? (string) $product['image_path'] : null, (string) $product['name'])): ?>
                <p class="photo-pending mt-2 mb-0">This photograph is not shown because it does not match this medicine.</p>
            <?php endif; ?>
        </div>
        <div class="col-md-7">
            <h1 class="h3"><?= e((string) $product['name']) ?></h1>
            <p class="price"><?= e(format_product_price($product)) ?></p>
            <div class="d-flex flex-wrap gap-2 mb-3">
                <?php if ($stock < 1): ?>
                    <span class="badge badge-out">Unavailable</span>
                <?php elseif ($stock <= $reorder): ?>
                    <span class="badge badge-stock badge-low">Low stock: <?= e((string) $stock) ?> left</span>
                <?php else: ?>
                    <span class="badge badge-stock">In stock: <?= e((string) $stock) ?></span>
                <?php endif; ?>
                <?php if ((int) $product['requires_prescription'] === 1): ?>
                    <span class="badge badge-rx">Prescription required</span>
                <?php endif; ?>
            </div>
            <p><?= nl2br(e((string) $product['description'])) ?></p>
            <?php
            $rating = product_rating_summary((int) $product['product_id']);
            $reviews = product_review_rows((int) $product['product_id']);
            $canReview = $currentUser !== null && can_order($currentUser);
            ?>
            <section class="product-reviews">
                <h2 class="h5">Reviews</h2>
                <p><?= $rating['count'] === 0 ? 'No reviews yet. A review can be added only after a completed, paid order that includes this medicine.' : e((string) $rating['average']) . ' out of 5 from ' . e((string) $rating['count']) . ' completed purchase' . ($rating['count'] === 1 ? '' : 's') . '.' ?></p>
                <?php foreach ($reviews as $review): ?>
                    <article class="mb-3">
                        <p class="mb-1"><strong><?= e((string) $review['full_name']) ?></strong> · <?= e((string) $review['rating']) ?> out of 5</p>
                        <p class="mb-1"><?= e((string) $review['body']) ?></p>
                        <p class="small text-secondary mb-0"><?= e((string) $review['created_at']) ?></p>
                    </article>
                <?php endforeach; ?>
                <?php if ($canReview): ?>
                    <form method="post" action="<?= e(url('product.php?id=' . (int) $product['product_id'])) ?>" class="mt-3">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="review">
                        <input type="hidden" name="product_id" value="<?= e((string) $product['product_id']) ?>">
                        <fieldset class="mb-3">
                            <legend class="form-label">Your rating</legend>
                            <?php for ($star = 5; $star >= 1; $star--): ?>
                                <div class="form-check">
                                    <input class="form-check-input" type="radio" name="rating" id="rating-<?= e((string) $star) ?>" value="<?= e((string) $star) ?>"<?= $star === 5 ? ' required' : '' ?>>
                                    <label class="form-check-label" for="rating-<?= e((string) $star) ?>"><?= e((string) $star) ?> out of 5</label>
                                </div>
                            <?php endfor; ?>
                        </fieldset>
                        <div class="mb-3">
                            <label class="form-label" for="review-body">Your review</label>
                            <textarea class="form-control" id="review-body" name="body" rows="3" maxlength="1000" required></textarea>
                            <div class="form-text">At least 10 characters. Reviews are limited to completed purchases.</div>
                        </div>
                        <button class="btn btn-success" type="submit">Submit review</button>
                    </form>
                <?php else: ?>
                    <p class="mb-0"><a href="<?= e(url('login.php?next=' . rawurlencode(url('product.php?id=' . (int) $product['product_id'])))) ?>">Sign in</a> after a completed purchase to write a review.</p>
                <?php endif; ?>
            </section>
            <?php if ((int) $product['requires_prescription'] === 1): ?>
                <p class="rx-note">Prescription required. A pharmacist approves it before payment.</p>
            <?php endif; ?>
            <?php if ($stock > 0 && product_priced_in_ghs($product) && ($currentUser === null || can_order($currentUser))): ?>
                <form class="product-buy d-flex flex-wrap align-items-end gap-2" method="post" action="<?= e(url('cart.php')) ?>">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="add">
                    <input type="hidden" name="product_id" value="<?= e((string) $product['product_id']) ?>">
                    <input type="hidden" name="return_to" value="<?= e(url('product.php?id=' . (int) $product['product_id'])) ?>">
                    <div>
                        <label class="form-label" for="add-quantity">Quantity</label>
                        <input class="form-control qty-input" id="add-quantity" name="quantity" inputmode="numeric" value="1" required>
                    </div>
                    <button class="btn btn-success" type="submit">Add to cart</button>
                </form>
            <?php elseif ($stock > 0 && !product_priced_in_ghs($product)): ?>
                <p class="mt-3 mb-0">A Ghana cedi price has not been set for this medicine yet.</p>
            <?php elseif ($stock > 0): ?>
                <p class="mt-3 mb-0">This account cannot place orders.</p>
            <?php endif; ?>
            <p class="mt-3 mb-0"><a class="btn btn-outline-success" href="<?= e(url('products.php')) ?>">Back to the shop</a></p>
        </div>
    </div>
</div>
<?php require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
