<?php

declare(strict_types=1);

$roots = [
    dirname(__DIR__) . DIRECTORY_SEPARATOR . 'public',
    dirname(__DIR__) . DIRECTORY_SEPARATOR . 'dist' . DIRECTORY_SEPARATOR . 'ashesi-deployment' . DIRECTORY_SEPARATOR . 'public_html',
];

$oldA = "require_once dirname(__DIR__) . '/app/includes/bootstrap.php';";
$oldB = "require_once dirname(__DIR__, 2) . '/app/includes/bootstrap.php';";
$new = "require_once __DIR__ . '/app-path.php';\nrequire_once rtrim(str_replace(['/', '\\\\'], DIRECTORY_SEPARATOR, \$pandaAppRoot), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';";
$newNested = "require_once dirname(__DIR__) . '/app-path.php';\nrequire_once rtrim(str_replace(['/', '\\\\'], DIRECTORY_SEPARATOR, \$pandaAppRoot), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';";

$changed = 0;
foreach ($roots as $root) {
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($iterator as $file) {
        if (!$file->isFile() || strtolower($file->getExtension()) !== 'php') {
            continue;
        }
        $path = $file->getPathname();
        if (basename($path) === 'app-path.php') {
            continue;
        }
        $contents = (string) file_get_contents($path);
        $relative = str_replace('\\', '/', substr($path, strlen($root) + 1));
        $replacement = str_contains($relative, '/') ? $newNested : $new;
        $updated = str_replace([$oldA, $oldB], $replacement, $contents, $count);
        if ($count > 0) {
            file_put_contents($path, $updated);
            $changed += $count;
            echo "UPDATED\t{$relative}\n";
        }
    }
}
echo "CHANGED\t{$changed}\n";
