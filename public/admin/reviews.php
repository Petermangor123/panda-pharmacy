<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app-path.php';
require_once rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';

$admin = require_role('admin');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_verify($_POST['_csrf'] ?? null)) {
        flash('danger', 'The form expired. Submit it again.');
        redirect(url('admin/reviews.php'));
    }
    $result = set_review_visibility(
        (int) ($_POST['review_id'] ?? 0),
        (int) $admin['user_id'],
        (string) ($_POST['visibility'] ?? '') === 'hide'
    );
    flash($result['ok'] ? 'success' : 'danger', $result['ok'] ? 'The review visibility was updated.' : (string) $result['error']);
    redirect(url('admin/reviews.php'));
}

$reviews = admin_review_rows();
$pageTitle = 'Panda Pharmacy | Reviews';
$activeNav = 'admin';
require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'header.php';
?>
<h2 class="h4">Reviews</h2>
<p>A review is stored only for a completed, paid purchase. Hiding a review removes it from the shop average. It does not change the order.</p>
<?php if ($reviews === []): ?>
    <p>No reviews have been submitted.</p>
<?php else: ?>
    <div class="table-responsive auth-card">
        <table class="table align-middle mb-0">
            <thead>
                <tr>
                    <th scope="col">When</th>
                    <th scope="col">Medicine</th>
                    <th scope="col">Customer</th>
                    <th scope="col">Order</th>
                    <th scope="col">Rating</th>
                    <th scope="col">Review</th>
                    <th scope="col">State</th>
                    <th scope="col"><span class="visually-hidden">Moderate</span></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($reviews as $review): ?>
                    <tr>
                        <td><?= e((string) $review['created_at']) ?></td>
                        <td><?= e((string) $review['product_name']) ?></td>
                        <td><?= e((string) $review['full_name']) ?></td>
                        <td><?= e(format_order_number((string) $review['order_ref'])) ?></td>
                        <td><?= e((string) $review['rating']) ?> / 5</td>
                        <td><?= e((string) $review['body']) ?></td>
                        <td><?= (int) $review['is_hidden'] === 1 ? 'Hidden' : 'Visible' ?></td>
                        <td>
                            <form method="post" action="<?= e(url('admin/reviews.php')) ?>">
                                <?= csrf_field() ?>
                                <input type="hidden" name="review_id" value="<?= e((string) $review['review_id']) ?>">
                                <input type="hidden" name="visibility" value="<?= (int) $review['is_hidden'] === 1 ? 'show' : 'hide' ?>">
                                <button class="btn btn-sm btn-outline-success" type="submit"><?= (int) $review['is_hidden'] === 1 ? 'Show' : 'Hide' ?></button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>
<?php require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
