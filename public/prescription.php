<?php

declare(strict_types=1);

require_once __DIR__ . '/app-path.php';
require_once rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'bootstrap.php';

$user = require_login();
$prescription = prescription_for_download((int) ($_GET['id'] ?? 0), $user);
if ($prescription === null) {
    http_response_code(404);
    $pageTitle = 'Panda Pharmacy | Prescription not found';
    $activeNav = '';
    require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'header.php';
    echo '<div class="container py-4"><div class="auth-card">';
    echo '<h1 class="h3">Prescription not found</h1>';
    echo '<p>That file is not available on this account.</p>';
    echo '<a class="btn btn-success" href="' . e(url('index.php')) . '">Back to the shop</a>';
    echo '</div></div>';
    require rtrim($pandaAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'footer.php';
    exit;
}

$path = (string) $prescription['absolute_path'];
$downloadName = prescription_download_filename((string) $prescription['original_name'], $path);
$mime = prescription_mime($path);
$inline = ($_GET['view'] ?? '') === '1';
header('Content-Type: ' . $mime);
header('X-Content-Type-Options: nosniff');
header('Content-Length: ' . (string) filesize($path));
header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . str_replace(['"', "\r", "\n"], '', $downloadName) . '"');
readfile($path);
exit;
