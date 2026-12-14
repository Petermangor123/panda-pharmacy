<?php

declare(strict_types=1);

function csrf_token(): string
{
    $token = $_SESSION['_csrf'] ?? '';
    if (!is_string($token) || strlen($token) !== 64) {
        $token = bin2hex(random_bytes(32));
        $_SESSION['_csrf'] = $token;
    }

    return $token;
}

function csrf_field(): string
{
    return '<input type="hidden" name="_csrf" value="' . e(csrf_token()) . '">';
}

function csrf_verify(mixed $token): bool
{
    $known = $_SESSION['_csrf'] ?? '';

    return is_string($token) && is_string($known) && $known !== '' && hash_equals($known, $token);
}
