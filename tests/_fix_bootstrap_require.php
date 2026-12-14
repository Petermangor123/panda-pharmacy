<?php

declare(strict_types=1);

$roots = [
    dirname(__DIR__) . DIRECTORY_SEPARATOR . 'public',
    dirname(__DIR__) . DIRECTORY_SEPARATOR . 'dist' . DIRECTORY_SEPARATOR . 'ashesi-deployment' . DIRECTORY_SEPARATOR . 'public_html',
];

$broken = "require_once rtrim(str_replace(['/', '\\\\'], DIRECTORY_SEPARATOR, \$pandaAppRoot), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';";
$fixed = "require_once rtrim(\$pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';";

$changed = 0;
foreach ($roots as $root) {
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        if (!$file->isFile() || strtolower($file->getExtension()) !== 'php') {
            continue;
        }
        $contents = (string) file_get_contents($file->getPathname());
        if (!str_contains($contents, "str_replace(['/', '\\\\']")) {
            continue;
        }
        $updated = str_replace($broken, $fixed, $contents);
        if ($updated === $contents) {
            $updated = preg_replace(
                '/require_once rtrim\(str_replace\(\[\'\/\', \'\\\\\\\\\'\], DIRECTORY_SEPARATOR, \$pandaAppRoot\), DIRECTORY_SEPARATOR\) \. DIRECTORY_SEPARATOR \. \'includes\' \. DIRECTORY_SEPARATOR \. \'bootstrap\.php\';/',
                $fixed,
                $contents
            ) ?? $contents;
        }
        if ($updated !== $contents) {
            file_put_contents($file->getPathname(), $updated);
            $changed++;
            echo "FIXED\t" . substr($file->getPathname(), strlen($root) + 1) . "\n";
        }
    }
}
echo "FIXED_COUNT\t{$changed}\n";
