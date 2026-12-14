<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$email = strtolower(trim((string) ($argv[1] ?? '')));
$password = getenv('PANDA_STAFF_PASSWORD');
if (!filter_var($email, FILTER_VALIDATE_EMAIL) || !is_string($password) || strlen($password) < 8 || strlen($password) > 72) {
    fwrite(STDERR, "Set PANDA_STAFF_PASSWORD for this command only, then run:\n");
    fwrite(STDERR, "  php app/cli/set_staff_password.php user@example.com\n");
    fwrite(STDERR, "Use 8 to 72 characters. The password is not written into the project.\n");
    exit(1);
}

require dirname(__DIR__) . '/includes/bootstrap.php';

try {
    $statement = db()->prepare(
        'UPDATE ' . panda_table('users') . ' SET password_hash = :password_hash WHERE email = :email'
    );
    $statement->execute([
        'password_hash' => password_hash($password, PASSWORD_DEFAULT),
        'email' => $email,
    ]);
} finally {
    $password = '';
    putenv('PANDA_STAFF_PASSWORD');
}

if ($statement->rowCount() !== 1) {
    fwrite(STDERR, "No account was updated for that email. Status was not changed.\n");
    exit(1);
}

fwrite(STDOUT, "Password updated for {$email}. The account status was not changed.\n");
