<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app-path.php';
require_once rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';

$orderId = (int) ($_POST['order_id'] ?? 0);
$account = current_user();
$guest = $account === null && guest_granted_order_id() === $orderId;
if (!$guest && $account === null) {
    redirect(url('login.php'));
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !csrf_verify($_POST['_csrf'] ?? null)) {
    flash('danger', 'The form expired. Submit it again. No payment was started.');
    redirect($guest ? url('track.php') : url('order.php?id=' . $orderId));
}

$actor = $guest
    ? ['user_id' => 0, 'role' => 'guest']
    : $account;
$started = paystack_begin_checkout($orderId, $actor);
if (($started['ok'] ?? false) === true && paystack_authorization_url_ok((string) ($started['authorization_url'] ?? ''))) {
    redirect((string) $started['authorization_url']);
}

flash('danger', (string) ($started['error'] ?? 'Mobile Money could not be started. The order remains unpaid.'));
redirect($guest ? url('track.php') : url('order.php?id=' . $orderId));
