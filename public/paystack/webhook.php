<?php

declare(strict_types=1);

/**
 * Optional during test checkout. The customer return verifies the reference
 * with Paystack. This endpoint settles a payment only when Paystack can reach
 * it and the signature matches; it is not required to mark a returned payment.
 */

require_once dirname(__DIR__) . '/app-path.php';
require_once rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';

$payload = file_get_contents('php://input');
$payload = is_string($payload) ? $payload : '';
$secret = trim((string) config('paystack.secret_key', ''));
$signature = trim((string) ($_SERVER['HTTP_X_PAYSTACK_SIGNATURE'] ?? ''));

header('Content-Type: application/json; charset=UTF-8');

if (!paystack_secret_accepted()) {
    http_response_code(503);
    echo '{"received":false}';
    exit;
}

if (!paystack_signature_valid($payload, $signature, $secret)) {
    http_response_code(401);
    echo '{"received":false}';
    exit;
}

$decoded = json_decode($payload, true);
$data = is_array($decoded) ? ($decoded['data'] ?? null) : null;
if (!is_array($data)) {
    http_response_code(400);
    echo '{"received":false}';
    exit;
}

$reference = trim((string) ($data['reference'] ?? ''));
$safeReference = preg_match('/\A[A-Za-z0-9.=-]{8,100}\z/', $reference) === 1 ? $reference : '';
if ($safeReference === '') {
    http_response_code(200);
    echo '{"received":true,"applied":false}';
    exit;
}

$result = paystack_verify_reference($safeReference);
$action = (string) ($result['action'] ?? '');
error_log('Paystack webhook ' . $action . ' reference=' . $safeReference);

if (paystack_webhook_should_retry($action)) {
    http_response_code(500);
    echo '{"received":false,"applied":false}';
    exit;
}

http_response_code(200);
echo '{"received":true,"applied":' . (($result['applied'] ?? false) === true ? 'true' : 'false') . '}';
