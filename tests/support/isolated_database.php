<?php

declare(strict_types=1);

/**
 * Existing isolated databases keep their names when DB_TABLE_PREFIX is empty.
 * A pp_ run uses a separate database so the unprefixed test data is left in place.
 */
function panda_isolated_database(string $base): string
{
    if (!str_starts_with($base, 'panda_pharmacy_') || !str_ends_with($base, '_test')) {
        throw new RuntimeException('Refusing an unprotected test database name.');
    }
    $prefix = getenv('DB_TABLE_PREFIX');
    if (!is_string($prefix) || $prefix === '') {
        return $base;
    }
    if ($prefix !== 'pp_') {
        throw new RuntimeException('Refusing an unsupported table prefix for tests.');
    }

    return 'panda_pharmacy_pp_' . substr($base, strlen('panda_pharmacy_'));
}
