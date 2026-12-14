<?php

declare(strict_types=1);

const LOGIN_MAX_FAILURES = 5;
const LOGIN_LOCK_SECONDS = 900;

function current_user(bool $refresh = false): ?array
{
    static $cached = false;
    static $user = null;

    if ($refresh) {
        $cached = false;
        $user = null;
    }

    if ($cached) {
        return $user;
    }

    $cached = true;
    $userId = $_SESSION['user_id'] ?? null;
    if (!is_int($userId) && !(is_string($userId) && ctype_digit($userId))) {
        $user = null;
        return null;
    }

    try {
        $statement = db()->prepare(
            'SELECT u.user_id, u.full_name, u.email, u.phone, u.role, u.status, u.created_at,
                    c.clinic_id, c.facility_name, c.facility_type, c.registration_no,
                    c.contact_person, c.address AS clinic_address, c.approved_at
             FROM ' . panda_table('users') . ' u
             LEFT JOIN ' . panda_table('clinic_profiles') . ' c ON c.user_id = u.user_id
             WHERE u.user_id = :user_id'
        );
        $statement->bindValue(':user_id', (int) $userId, PDO::PARAM_INT);
        $statement->execute();
        $row = $statement->fetch();
    } catch (PDOException $exception) {
        error_log($exception->getMessage());
        $user = null;
        return null;
    }

    if ($row === false || ($row['status'] ?? '') !== 'active') {
        unset($_SESSION['user_id']);
        $user = null;
        return null;
    }

    $user = $row;
    return $user;
}

function role_landing_path(array $user): string
{
    return match ((string) ($user['role'] ?? '')) {
        'admin' => 'admin/index.php',
        'pharmacist' => 'pharmacist/dashboard.php',
        'clinic' => 'clinic/index.php',
        default => 'account.php',
    };
}

function login_next_allowed_for_role(string $role, string $next): bool
{
    $path = strtolower(str_replace('\\', '/', parse_url($next, PHP_URL_PATH) ?? ''));
    if ($path === '') {
        return false;
    }
    $staff = str_contains($path, '/admin/') || str_contains($path, '/pharmacist/');
    if ($role === 'customer' && $staff) {
        return false;
    }
    if ($role === 'clinic' && $staff) {
        return false;
    }
    if ($role === 'pharmacist' && str_contains($path, '/admin/users.php')) {
        return false;
    }

    return true;
}

function can_order(?array $user = null): bool
{
    $user ??= current_user();
    if ($user === null || ($user['status'] ?? '') !== 'active') {
        return false;
    }

    if (($user['role'] ?? '') === 'customer') {
        return true;
    }

    if (($user['role'] ?? '') === 'clinic') {
        return !empty($user['approved_at']);
    }

    return false;
}

function establish_session(int $userId): void
{
    session_regenerate_id(true);
    $_SESSION['user_id'] = $userId;
    unset(
        $_SESSION['login_failures'],
        $_SESSION['login_locked_until'],
        $_SESSION['checkout_guest'],
        $_SESSION['guest_grant'],
        $_SESSION['guest_access_code'],
        $_SESSION['guest_access_codes'],
        $_SESSION['guest_code_dismissed']
    );
    login_clear_ip_failures();
    current_user(true);
}

function destroy_session(): void
{
    $_SESSION = [];

    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires' => time() - 42000,
            'path' => (string) ($params['path'] ?? '/'),
            'domain' => (string) ($params['domain'] ?? ''),
            'secure' => (bool) ($params['secure'] ?? false),
            'httponly' => (bool) ($params['httponly'] ?? true),
            'samesite' => (string) ($params['samesite'] ?? 'Lax'),
        ]);
    }

    session_destroy();
    session_start();
    session_regenerate_id(true);
}

function safe_internal_path(mixed $next): ?string
{
    if (!is_string($next) || $next === '') {
        return null;
    }

    $next = str_replace('\\', '/', $next);
    if (!str_starts_with($next, '/') || str_starts_with($next, '//') || str_contains($next, '..')) {
        return null;
    }
    if (preg_match('/[\r\n]/', $next) === 1) {
        return null;
    }

    $base = base_path();
    if ($base !== '' && $next !== $base && !str_starts_with($next, $base . '/')) {
        return null;
    }

    return $next;
}

function require_login(): array
{
    $user = current_user();
    if ($user === null) {
        $next = (string) ($_SERVER['REQUEST_URI'] ?? '');
        $target = url('login.php');
        if ($next !== '') {
            $target .= '?next=' . rawurlencode($next);
        }
        redirect($target);
    }

    return $user;
}

function require_role(string ...$roles): array
{
    $user = require_login();
    if (!in_array($user['role'], $roles, true)) {
        render_forbidden('You do not have permission to open this page.');
    }

    return $user;
}

function require_can_order(): array
{
    $user = require_login();
    if (!can_order($user)) {
        render_forbidden('This account cannot place orders. A clinic can order only after an administrator has approved it.');
    }

    return $user;
}

function render_forbidden(string $message): never
{
    http_response_code(403);
    $pageTitle = 'Panda Pharmacy | Access denied';
    $activeNav = '';
    require __DIR__ . '/header.php';
    echo '<div class="container py-4"><div class="auth-card">';
    echo '<h1 class="h3">Access denied</h1>';
    echo '<p class="mb-3">' . e($message) . '</p>';
    echo '<a class="btn btn-success" href="' . e(url('index.php')) . '">Back to the shop</a>';
    echo '</div></div>';
    require __DIR__ . '/footer.php';
    exit;
}

function attempt_login(string $email, string $password): array
{
    $email = strtolower(trim($email));
    $lockedFor = login_lock_remaining($email);
    if ($lockedFor > 0) {
        $minutes = max(1, (int) ceil($lockedFor / 60));
        return [
            'ok' => false,
            'error' => 'Too many sign-in attempts. Try again in ' . $minutes . ' minute' . ($minutes === 1 ? '' : 's') . '.',
        ];
    }

    $statement = db()->prepare(
        'SELECT user_id, password_hash, role, status FROM ' . panda_table('users') . ' WHERE email = :email LIMIT 1'
    );
    $statement->execute(['email' => $email]);
    $row = $statement->fetch();

    $hash = is_array($row) ? (string) $row['password_hash'] : '$2y$10$cFaeOkF.zLQiIz6aiUUOM.iXzIC3BOJHMYhLBvg.Mj5s2GqJuupi2';
    $passwordMatches = password_verify($password, $hash);

    if (!is_array($row) || !$passwordMatches) {
        login_record_failure($email);
        return ['ok' => false, 'error' => 'The email or password is not correct.'];
    }

    if ($row['status'] === 'pending') {
        return ['ok' => false, 'error' => 'This account is waiting for approval. You can sign in after an administrator approves it.'];
    }

    if ($row['status'] === 'rejected') {
        return ['ok' => false, 'error' => 'This facility registration was not approved. Open the registration status link from your application, or contact the pharmacy.'];
    }

    if ($row['status'] !== 'active') {
        return ['ok' => false, 'error' => 'This account is suspended. Contact the pharmacy.'];
    }

    login_clear_recorded_failures($email);
    establish_session((int) $row['user_id']);
    $user = current_user();
    if ($user === null) {
        return ['ok' => false, 'error' => 'The email or password is not correct.'];
    }

    return ['ok' => true, 'user' => $user];
}

function login_throttle_path(): string
{
    $directory = trim((string) config('storage.dir', ''));
    if ($directory === '') {
        $directory = panda_app_directory() . '/storage';
    }
    if (!is_dir($directory)) {
        mkdir($directory, 0755, true);
    }

    return $directory . '/login_throttle.json';
}

function login_throttle_key(): string
{
    return hash('sha256', (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown'));
}

function login_account_key(string $email): string
{
    return 'acct:' . hash('sha256', strtolower(trim($email)));
}

function with_login_throttle(callable $callback): void
{
    $path = login_throttle_path();
    $handle = fopen($path, 'c+');
    if ($handle === false) {
        $data = [];
        $callback($data);
        return;
    }

    try {
        flock($handle, LOCK_EX);
        rewind($handle);
        $raw = stream_get_contents($handle);
        $data = json_decode(is_string($raw) ? $raw : '', true);
        if (!is_array($data)) {
            $data = [];
        }

        $now = time();
        foreach ($data as $key => $row) {
            if (!is_array($row)) {
                unset($data[$key]);
                continue;
            }
            $lockedUntil = (int) ($row['locked_until'] ?? 0);
            $updated = (int) ($row['updated'] ?? 0);
            if ($lockedUntil < $now && $updated < $now - 86400) {
                unset($data[$key]);
            }
        }

        $callback($data);

        rewind($handle);
        ftruncate($handle, 0);
        fwrite($handle, json_encode($data) ?: '{}');
        fflush($handle);
    } finally {
        flock($handle, LOCK_UN);
        fclose($handle);
    }
}

function login_lock_remaining(?string $email = null): int
{
    $sessionUntil = (int) ($_SESSION['login_locked_until'] ?? 0);
    $remaining = max(0, $sessionUntil - time());
    $keys = [login_throttle_key()];
    if ($email !== null && trim($email) !== '') {
        $keys[] = login_account_key($email);
    }

    with_login_throttle(static function (array &$data) use ($keys, &$remaining): void {
        foreach ($keys as $key) {
            $row = $data[$key] ?? null;
            if (!is_array($row)) {
                continue;
            }
            $until = (int) ($row['locked_until'] ?? 0);
            $remaining = max($remaining, $until - time());
        }
    });

    return $remaining;
}

function login_record_failure(?string $email = null): void
{
    $sessionUntil = (int) ($_SESSION['login_locked_until'] ?? 0);
    if ($sessionUntil !== 0 && $sessionUntil <= time()) {
        unset($_SESSION['login_locked_until'], $_SESSION['login_failures']);
    }
    $count = (int) ($_SESSION['login_failures'] ?? 0) + 1;
    $_SESSION['login_failures'] = $count;
    if ($count >= LOGIN_MAX_FAILURES) {
        $_SESSION['login_locked_until'] = time() + LOGIN_LOCK_SECONDS;
    } else {
        unset($_SESSION['login_locked_until']);
    }

    $keys = [login_throttle_key()];
    if ($email !== null && trim($email) !== '') {
        $keys[] = login_account_key($email);
    }
    with_login_throttle(static function (array &$data) use ($keys): void {
        foreach ($keys as $key) {
            $row = $data[$key] ?? ['count' => 0, 'locked_until' => 0];
            if (!is_array($row)) {
                $row = ['count' => 0, 'locked_until' => 0];
            }
            $lockedUntil = (int) ($row['locked_until'] ?? 0);
            if ($lockedUntil !== 0 && $lockedUntil <= time()) {
                $row['count'] = 0;
                $row['locked_until'] = 0;
            }
            $row['count'] = (int) ($row['count'] ?? 0) + 1;
            $row['updated'] = time();
            if ($row['count'] >= LOGIN_MAX_FAILURES) {
                $row['locked_until'] = time() + LOGIN_LOCK_SECONDS;
            } else {
                $row['locked_until'] = 0;
            }
            $data[$key] = $row;
        }
    });
}

function login_clear_recorded_failures(string $email): void
{
    $keys = [login_throttle_key(), login_account_key($email)];
    with_login_throttle(static function (array &$data) use ($keys): void {
        foreach ($keys as $key) {
            unset($data[$key]);
        }
    });
}

function clean_text(mixed $value, int $max, bool $singleLine = true): string
{
    if (!is_string($value)) {
        return '';
    }

    $value = str_replace(["\r\n", "\r"], "\n", $value);
    if ($singleLine) {
        $value = str_replace("\n", ' ', $value);
    }
    $value = trim(preg_replace('/[ \t]+/', ' ', $value) ?? '');
    if (mb_strlen($value) > $max) {
        $value = mb_substr($value, 0, $max);
    }

    return $value;
}

function validate_account_input(array $input, bool $clinic): array
{
    $errors = [];
    $clean = [
        'full_name' => clean_text($input['full_name'] ?? '', 150),
        'email' => strtolower(clean_text($input['email'] ?? '', 190)),
        'phone' => presented_phone((string) ($input['phone'] ?? '')),
        'password' => is_string($input['password'] ?? null) ? (string) $input['password'] : '',
        'password_confirm' => is_string($input['password_confirm'] ?? null) ? (string) $input['password_confirm'] : '',
        'facility_name' => clean_text($input['facility_name'] ?? '', 180),
        'facility_type' => clean_text($input['facility_type'] ?? '', 80),
        'registration_no' => clean_text($input['registration_no'] ?? '', 80),
        'address' => clean_text($input['address'] ?? '', 255, false),
    ];

    $nameField = $clinic ? 'contact_person' : 'full_name';
    $name = $clinic ? clean_text($input['contact_person'] ?? '', 150) : $clean['full_name'];
    $clean['full_name'] = $name;
    $clean['contact_person'] = $name;

    if ($name === '' || mb_strlen($name) < 2 || preg_match("/^[\\p{L}\\s.'-]+$/u", $name) !== 1) {
        $errors[$nameField] = 'Enter the name using letters, spaces, apostrophes, or hyphens.';
    }

    if (!filter_var($clean['email'], FILTER_VALIDATE_EMAIL)) {
        $errors['email'] = 'Enter a valid email address.';
    }

    $storedPhone = contact_phone_for_order($clean['phone']);
    if ($storedPhone === null) {
        $errors['phone'] = phone_field_message();
    } else {
        $clean['phone'] = $storedPhone;
    }

    if (strlen($clean['password']) < 8) {
        $errors['password'] = 'Use at least 8 characters.';
    } elseif (strlen($clean['password']) > 72) {
        $errors['password'] = 'Use 72 characters or fewer.';
    }

    if ($clean['password'] !== $clean['password_confirm']) {
        $errors['password_confirm'] = 'The passwords do not match.';
    }

    if ($clinic) {
        $types = ['Clinic', 'Hospital', 'Health centre', 'Dispensary'];
        if ($clean['facility_name'] === '' || mb_strlen($clean['facility_name']) < 2) {
            $errors['facility_name'] = 'Enter the facility name.';
        }
        if (!in_array($clean['facility_type'], $types, true)) {
            $errors['facility_type'] = 'Choose a facility type.';
        }
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9\/-]{2,79}$/', $clean['registration_no']) !== 1) {
            $errors['registration_no'] = 'Enter the facility registration number.';
        }
        if (mb_strlen(trim($clean['address'])) < 5) {
            $errors['address'] = 'Enter the facility address.';
        }
    }

    return [$errors, $clean];
}

function email_taken(string $email): bool
{
    $statement = db()->prepare('SELECT user_id FROM ' . panda_table('users') . ' WHERE email = :email LIMIT 1');
    $statement->execute(['email' => $email]);

    return $statement->fetch() !== false;
}

function registration_number_taken(string $registrationNo): bool
{
    $statement = db()->prepare('SELECT clinic_id FROM ' . panda_table('clinic_profiles') . ' WHERE registration_no = :registration_no LIMIT 1');
    $statement->execute(['registration_no' => $registrationNo]);

    return $statement->fetch() !== false;
}

function login_clear_ip_failures(): void
{
    $key = login_throttle_key();
    with_login_throttle(static function (array &$data) use ($key): void {
        unset($data[$key]);
    });
}

function change_own_password(int $userId, string $current, string $newPassword, string $confirm): array
{
    if ($userId < 1) {
        return ['ok' => false, 'errors' => ['form' => 'Sign in again before changing the password.']];
    }
    if ($newPassword !== $confirm) {
        return ['ok' => false, 'errors' => ['password_confirm' => 'The passwords do not match.']];
    }
    if (strlen($newPassword) < 8) {
        return ['ok' => false, 'errors' => ['password' => 'Use at least 8 characters.']];
    }
    if (strlen($newPassword) > 72) {
        return ['ok' => false, 'errors' => ['password' => 'Use 72 characters or fewer.']];
    }

    $pdo = db();
    $pdo->beginTransaction();
    try {
        $statement = $pdo->prepare('SELECT password_hash FROM ' . panda_table('users') . ' WHERE user_id = :user_id AND status = :status FOR UPDATE');
        $statement->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $statement->bindValue(':status', 'active');
        $statement->execute();
        $hash = $statement->fetchColumn();
        if (!is_string($hash) || !password_verify($current, $hash)) {
            $pdo->rollBack();
            return ['ok' => false, 'errors' => ['current_password' => 'The current password is not correct.']];
        }

        $update = $pdo->prepare('UPDATE ' . panda_table('users') . ' SET password_hash = :password_hash WHERE user_id = :user_id');
        $update->bindValue(':password_hash', password_hash($newPassword, PASSWORD_DEFAULT));
        $update->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $update->execute();
        $pdo->commit();

        return ['ok' => true];
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
}
