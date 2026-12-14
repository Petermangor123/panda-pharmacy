<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app-path.php';
require_once rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';

$reference = trim((string) ($_GET['reference'] ?? $_GET['trxref'] ?? ''));
$referenceValid = preg_match('/\A[A-Za-z0-9.=-]{8,100}\z/', $reference) === 1;
$safeReference = $referenceValid ? $reference : '';
$result = ['applied' => false, 'action' => 'reject_unpaid', 'payment_status' => 'cancelled'];
if ($safeReference !== '') {
    $result = paystack_verify_reference($safeReference);
}
$view = paystack_return_view($result);
$order = $safeReference !== '' ? paystack_order_for_reference($safeReference) : null;
$account = current_user();
$ownsOrder = $order !== null
    && $account !== null
    && (int) ($account['user_id'] ?? 0) === (int) ($order['user_id'] ?? 0);
$returnHref = $ownsOrder
    ? url('order.php?id=' . (int) $order['order_id'])
    : url('track.php');
$returnLabel = $ownsOrder ? 'View your order' : 'Track an order';

$pageTitle = 'Panda Pharmacy | Payment';
$activeNav = '';
require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'header.php';
?>
<div class="container py-4">
    <div class="auth-card mx-auto" style="max-width: 36rem;">
        <h1 class="h3"><?= e($view['title']) ?></h1>
        <div class="alert alert-<?= e($view['tone']) ?>" role="status"><?= e($view['message']) ?></div>
        <a class="btn btn-success" href="<?= e($returnHref) ?>"><?= e($returnLabel) ?></a>
        <?php if ($ownsOrder): ?>
            <a class="btn btn-outline-success" href="<?= e(url('track.php')) ?>">Track an order</a>
        <?php else: ?>
            <a class="btn btn-outline-success" href="<?= e(url('orders.php')) ?>">Your orders</a>
        <?php endif; ?>
    </div>
</div>
<?php require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
