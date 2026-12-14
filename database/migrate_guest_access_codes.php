<?php

declare(strict_types=1);

$database = getenv('PANDA_DB_NAME') ?: '';
if (!in_array($database, ['panda_pharmacy', 'panda_pharmacy_ghs_test'], true)) {
    fwrite(STDERR, "Set PANDA_DB_NAME to panda_pharmacy or panda_pharmacy_ghs_test.\n");
    exit(1);
}

require dirname(__DIR__) . '/app/includes/bootstrap.php';

if ((string) config('db.name') !== $database) {
    fwrite(STDERR, "Unexpected database.\n");
    exit(1);
}

$pdo = db();
if (!guest_column_exists($pdo, 'guest_lookup_attempts', 'subject_hash')) {
    $pdo->exec(
        'ALTER TABLE guest_lookup_attempts
         ADD COLUMN subject_hash CHAR(64) NULL AFTER ip_hash'
    );
}

$index = $pdo->prepare(
    'SELECT COUNT(*) FROM information_schema.STATISTICS
     WHERE TABLE_SCHEMA = DATABASE()
       AND TABLE_NAME = :table_name
       AND INDEX_NAME = :index_name'
);
$index->execute([
    'table_name' => 'guest_lookup_attempts',
    'index_name' => 'idx_guest_lookup_subject',
]);
if ((int) $index->fetchColumn() === 0) {
    $pdo->exec(
        'ALTER TABLE guest_lookup_attempts
         ADD KEY idx_guest_lookup_subject (subject_hash, attempted_at)'
    );
}

echo "guest lookup protection is ready on {$database}\n";
