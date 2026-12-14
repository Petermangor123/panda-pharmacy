<?php

declare(strict_types=1);

$root = dirname(__DIR__) . '/dist/ashesi-deployment';
$failed = 0;

function check(string $name, bool $ok): void
{
    global $failed;
    echo ($ok ? 'PASS' : 'FAIL') . "\t" . $name . PHP_EOL;
    if (!$ok) {
        $failed++;
    }
}

$forbiddenNames = [
    '.env',
    'config.php',
    'panda_pharmacy.sql',
    'panda_pharmacy_xampp.sql',
    'seed.sql',
];
$hits = [];
$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
foreach ($iterator as $file) {
    if (!$file->isFile()) {
        continue;
    }
    $name = strtolower($file->getFilename());
    $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
    if (in_array($name, $forbiddenNames, true)) {
        $hits[] = $relative;
    }
    if (str_ends_with($name, '.pdf')) {
        $hits[] = $relative;
    }
}

check('package exists', is_dir($root . '/public_html') && is_dir($root . '/private/app/includes') && is_dir($root . '/deployment'));
check('schema is in deployment only', is_file($root . '/deployment/schema.sql') && !is_file($root . '/public_html/schema.sql'));
check('no forbidden secret or dump filenames', $hits === []);
check('no product catalogue images packaged', glob($root . '/public_html/assets/uploads/products/*.{png,jpg,jpeg,gif,webp}', GLOB_BRACE) === [] || glob($root . '/public_html/assets/uploads/products/*.{png,jpg,jpeg,gif,webp}', GLOB_BRACE) === false);
check('bootstrap locator is Ashesi sibling path', str_contains((string) file_get_contents($root . '/public_html/app-path.php'), 'panda-private'));
$index = (string) file_get_contents($root . '/public_html/index.php');
check('public index loads app-path then bootstrap', str_contains($index, "require_once __DIR__ . '/app-path.php';") && str_contains($index, 'bootstrap.php'));
check('sample config has empty password', str_contains((string) file_get_contents($root . '/private/app/config/config.sample.php'), "'pass' => ''"));
$env = (string) file_get_contents($root . '/deployment/env.example');
check('env template stays on Paystack test mode', str_contains($env, 'PAYSTACK_MODE=test') && !str_contains($env, 'PAYSTACK_MODE=live'));
check('env template has no real password', !preg_match('/DB_PASSWORD=.+/', $env) || preg_match('/DB_PASSWORD=\s*$/m', $env) === 1);

$needles = ['sk_live_[a-zA-Z0-9]{10,}', 'pk_live_[a-zA-Z0-9]{10,}', 'sk_test_[a-f0-9]{20,}', '95c06f52a70203e66eb2853d15de74ff'];
$secretHits = [];
foreach ($iterator as $file) {
    if (!$file->isFile()) {
        continue;
    }
    if (!in_array(strtolower($file->getExtension()), ['php', 'md', 'sql', 'example', 'txt', 'htaccess', 'css', 'js'], true) && $file->getFilename() !== 'env.example') {
        continue;
    }
    $body = (string) file_get_contents($file->getPathname());
    foreach ($needles as $needle) {
        if (str_contains($needle, '[') ? preg_match('/' . $needle . '/', $body) === 1 : str_contains($body, $needle)) {
            $secretHits[] = substr($file->getPathname(), strlen($root) + 1) . ':' . $needle;
        }
    }
}
check('no live keys or local pepper in the package', $secretHits === []);
if ($secretHits !== []) {
    echo implode("\n", $secretHits) . PHP_EOL;
}

echo $failed === 0 ? "ALL PASS\n" : "FAILURES {$failed}\n";
exit($failed === 0 ? 0 : 1);
