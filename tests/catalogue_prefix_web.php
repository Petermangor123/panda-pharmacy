<?php

declare(strict_types=1);

if ((getenv('PANDA_DB_NAME') ?: '') !== 'panda_pharmacy_pp_empty_test' || (getenv('DB_TABLE_PREFIX') ?: '') !== 'pp_') {
    fwrite(STDERR, "Refusing to run. Set PANDA_DB_NAME=panda_pharmacy_pp_empty_test and DB_TABLE_PREFIX=pp_.\n");
    exit(1);
}

$failed = 0;

function check(string $name, bool $ok): void
{
    global $failed;
    echo ($ok ? 'PASS' : 'FAIL') . "\t" . $name . PHP_EOL;
    if (!$ok) {
        $failed++;
    }
}

$root = dirname(__DIR__);
$badRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'panda-bad-locator-' . getmypid();
if (!is_dir($badRoot) && !mkdir($badRoot, 0700, true) && !is_dir($badRoot)) {
    fwrite(STDERR, "Could not create a temporary locator directory.\n");
    exit(1);
}
file_put_contents(
    $badRoot . DIRECTORY_SEPARATOR . 'app-path.php',
    "<?php\n\$pandaAppRoot = " . var_export($badRoot . DIRECTORY_SEPARATOR . 'missing-app', true) . ";\n"
    . "\$pandaPublicRoot = " . var_export($badRoot, true) . ";\n"
    . "\$pandaEnvFile = " . var_export($badRoot . DIRECTORY_SEPARATOR . 'missing.env', true) . ";\n"
);
$probe = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'panda-locator-probe-' . getmypid() . '.php';
file_put_contents($probe, "<?php\ndeclare(strict_types=1);\nrequire " . var_export($root . '/public/app-path.php', true) . ";\nrequire " . var_export($root . '/app/includes/bootstrap.php', true) . ";\necho PANDA_APP_ROOT;\n");
$probeProcess = proc_open(
    [PHP_BINARY, $probe],
    [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
    $probePipes,
    $badRoot
);
$probeOut = is_resource($probeProcess) ? stream_get_contents($probePipes[1]) : '';
$probeErr = is_resource($probeProcess) ? stream_get_contents($probePipes[2]) : '';
$probeCode = is_resource($probeProcess) ? proc_close($probeProcess) : 1;
@unlink($probe);
@unlink($badRoot . DIRECTORY_SEPARATOR . 'app-path.php');
@rmdir($badRoot);
check(
    'the page locator wins over a different app-path.php in the working directory',
    $probeCode === 0 && str_replace('\\', '/', trim($probeOut)) === str_replace('\\', '/', $root . '/app')
);
if ($probeCode !== 0) {
    fwrite(STDERR, $probeErr);
}

require $root . '/app/includes/bootstrap.php';
if ((string) config('db.name') !== 'panda_pharmacy_pp_empty_test' || panda_table_prefix() !== 'pp_') {
    fwrite(STDERR, "Refusing to run against the wrong database or prefix.\n");
    exit(1);
}

$categories = active_categories();
$featured = home_shelf_products(4);
$shop = find_public_products('', 0, 6, 0);
check('an empty category table returns no rows', $categories === []);
check('an empty product shelf returns no rows', $featured === []);
check('an empty shop returns no products', $shop['items'] === [] && $shop['total'] === 0);

$home = (string) file_get_contents($root . '/public/index.php');
$categoryPage = (string) file_get_contents($root . '/public/categories.php');
$shopPage = (string) file_get_contents($root . '/public/products.php');
check('the homepage has an empty featured and category state', str_contains($home, 'No medicines are available to feature yet.') && str_contains($home, 'No categories are available yet.'));
check('the category page has an empty state', str_contains($categoryPage, 'No categories yet'));
check('the shop page has an empty state', str_contains($shopPage, 'No medicines found'));

$db = db();
$db->exec('DELETE FROM ' . panda_table('users') . " WHERE email IN ('catalogue-customer@example.test', 'catalogue-admin@example.test')");
$insert = $db->prepare(
    'INSERT INTO ' . panda_table('users') . ' (full_name, email, phone, password_hash, role, status)
     VALUES (:full_name, :email, NULL, :password_hash, :role, :status)'
);
$customerPassword = 'CatalogueCustomer1';
$adminPassword = 'CatalogueAdmin1';
$insert->execute([
    'full_name' => 'Catalogue Customer',
    'email' => 'catalogue-customer@example.test',
    'password_hash' => password_hash($customerPassword, PASSWORD_DEFAULT),
    'role' => 'customer',
    'status' => 'active',
]);
$insert->execute([
    'full_name' => 'Catalogue Admin',
    'email' => 'catalogue-admin@example.test',
    'password_hash' => password_hash($adminPassword, PASSWORD_DEFAULT),
    'role' => 'admin',
    'status' => 'active',
]);

$customerLogin = attempt_login('catalogue-customer@example.test', $customerPassword);
$customer = current_user(true);
check('a customer can sign in against pp_users', ($customerLogin['ok'] ?? false) === true && is_array($customer) && $customer['role'] === 'customer');
$customerAccount = require_login();
check('a signed-in customer can open an account page gate', (int) $customerAccount['user_id'] === (int) $customer['user_id']);

$adminLogin = attempt_login('catalogue-admin@example.test', $adminPassword);
$admin = current_user(true);
check('an administrator can sign in against pp_users', ($adminLogin['ok'] ?? false) === true && is_array($admin) && $admin['role'] === 'admin' && $admin['status'] === 'active');
$adminGate = require_role('admin');
check('the administrator passes the admin dashboard role gate', (int) $adminGate['user_id'] === (int) $admin['user_id'] && $adminGate['role'] === 'admin');

$db->exec('DELETE FROM ' . panda_table('users') . " WHERE email IN ('catalogue-customer@example.test', 'catalogue-admin@example.test')");
$customerPassword = '';
$adminPassword = '';

$unprefixed = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'panda-unprefixed-probe-' . getmypid() . '.php';
file_put_contents($unprefixed, "<?php\ndeclare(strict_types=1);\nputenv('DB_TABLE_PREFIX');\nrequire " . var_export($root . '/app/includes/bootstrap.php', true) . ";\ntry {\n    active_categories();\n    echo \"NO_EXCEPTION\";\n} catch (PDOException \$exception) {\n    echo \$exception->getCode();\n}\n");
$env = getenv();
if (!is_array($env)) {
    $env = [];
}
unset($env['DB_TABLE_PREFIX']);
$env['PANDA_DB_NAME'] = 'panda_pharmacy_pp_empty_test';
$unprefixedProcess = proc_open(
    [PHP_BINARY, $unprefixed],
    [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
    $unprefixedPipes,
    null,
    $env
);
$unprefixedOut = is_resource($unprefixedProcess) ? stream_get_contents($unprefixedPipes[1]) : '';
if (is_resource($unprefixedProcess)) {
    proc_close($unprefixedProcess);
}
@unlink($unprefixed);
check('queries without the prefix do not find the pp_ tables', trim($unprefixedOut) === '42S02');

if ($failed > 0) {
    echo "DONE\t$failed failed checks\n";
    exit(1);
}

echo "ALL PASS\n";
