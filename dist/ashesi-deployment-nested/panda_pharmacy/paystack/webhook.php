<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/app-path.php';
require_once rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';

$payload = file_get_contents('php://input');
$payload = is_string($payload) ? $payload : '';
$secret = trim((string) config('paystack.secret_key', ''));
$signature = trim((string) ($_SERVER['HTTP_X_PAYSTACK_SIGNATURE'] ?? ''));

if (!paystack_secret_accepted()) {
    http_response_code(503);
    header('Content-Type: application/json; charset=UTF-8');
    echo '{"received":false}';
    exit;
}

if (!paystack_signature_valid($payload, $signature, $secret)) {
    http_response_code(401);
    header('Content-Type: application/json; charset=UTF-8');
    echo '{"received":false}';
    exit;
}

$decoded = json_decode($payload, true);
$data = is_array($decoded) ? ($decoded['data'] ?? $decoded) : null;
if (!is_array($data)) {
    http_response_code(400);
    header('Content-Type: application/json; charset=UTF-8');
    echo '{"received":false}';
    exit;
}

$reference = trim((string) ($data['reference'] ?? ''));
$safeReference = preg_match('/\A[A-Za-z0-9.=-]{1,100}\z/', $reference) === 1 ? $reference : 'invalid';
$result = paystack_apply_event($data);
error_log('Paystack webhook ' . $result['action'] . ' reference=' . $safeReference);

http_response_code(($result['action'] ?? '') === 'error' ? 500 : 200);
header('Content-Type: application/json; charset=UTF-8');
echo '{"received":true,"applied":' . (($result['applied'] ?? false) === true ? 'true' : 'false') . '}';
