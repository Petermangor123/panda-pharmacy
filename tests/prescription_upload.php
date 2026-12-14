<?php

declare(strict_types=1);

require_once __DIR__ . '/support/isolated_database.php';

if ((getenv('PANDA_DB_NAME') ?: '') !== panda_isolated_database('panda_pharmacy_ghs_test')) {
    fwrite(STDERR, "Refusing to run. Set PANDA_DB_NAME=" . panda_isolated_database('panda_pharmacy_ghs_test') . " so the live database is not used.\n");
    exit(1);
}

require dirname(__DIR__) . '/app/includes/bootstrap.php';

$failed = 0;

function check(string $name, bool $ok): void
{
    global $failed;
    echo ($ok ? 'PASS' : 'FAIL') . "\t" . $name . PHP_EOL;
    if (!$ok) {
        $failed++;
    }
}

$directory = prescriptions_directory();
$public = str_replace('\\', '/', panda_public_directory());
$storedDir = str_replace('\\', '/', $directory);
check('prescriptions are stored outside the public directory', $storedDir !== '' && !str_starts_with(strtolower($storedDir), strtolower($public)));

$temp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'panda-rx-' . bin2hex(random_bytes(4));
mkdir($temp);

$pdf = $temp . DIRECTORY_SEPARATOR . 'script.pdf';
file_put_contents($pdf, "%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n2 0 obj<</Type/Pages/Count 0>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n");
$pdfResult = prescription_upload_assessment($pdf, 'clinic-note.pdf', (int) filesize($pdf));
check('a PDF passes extension and MIME checks', ($pdfResult['ok'] ?? false) === true && ($pdfResult['mime'] ?? '') === 'application/pdf');

$jpeg = $temp . DIRECTORY_SEPARATOR . 'photo.jpg';
$png = $temp . DIRECTORY_SEPARATOR . 'scan.png';
$jpegOk = false;
$pngOk = false;
if (function_exists('imagejpeg') && function_exists('imagepng')) {
    $canvas = imagecreatetruecolor(20, 20);
    imagejpeg($canvas, $jpeg, 85);
    imagepng($canvas, $png);
    imagedestroy($canvas);
    $jpegResult = prescription_upload_assessment($jpeg, 'photo.jpeg', (int) filesize($jpeg));
    $pngResult = prescription_upload_assessment($png, 'scan.png', (int) filesize($png));
    $jpegOk = ($jpegResult['ok'] ?? false) === true && ($jpegResult['extension'] ?? '') === 'jpg';
    $pngOk = ($pngResult['ok'] ?? false) === true && ($pngResult['extension'] ?? '') === 'png';
}
check('a JPEG passes and is stored as jpg', $jpegOk);
check('a PNG passes', $pngOk);
$webpOk = false;
if (function_exists('imagewebp')) {
    $webp = $temp . DIRECTORY_SEPARATOR . 'slip.webp';
    $canvas = imagecreatetruecolor(20, 20);
    imagewebp($canvas, $webp, 85);
    imagedestroy($canvas);
    $webpResult = prescription_upload_assessment($webp, 'slip.webp', (int) filesize($webp));
    $webpOk = ($webpResult['ok'] ?? false) === true && ($webpResult['extension'] ?? '') === 'webp';
}
check('a WebP passes when GD can read it', $webpOk);

$script = $temp . DIRECTORY_SEPARATOR . 'payload.php';
file_put_contents($script, "<?php echo 'no';\n");
$scriptResult = prescription_upload_assessment($script, 'payload.php', (int) filesize($script));
check('a PHP script is rejected', ($scriptResult['ok'] ?? true) === false && str_contains((string) ($scriptResult['error'] ?? ''), 'not allowed'));

$archive = $temp . DIRECTORY_SEPARATOR . 'papers.zip';
file_put_contents($archive, "PK\x03\x04not-a-prescription");
$archiveResult = prescription_upload_assessment($archive, 'papers.zip', (int) filesize($archive));
check('a zip archive is rejected', ($archiveResult['ok'] ?? true) === false && str_contains((string) ($archiveResult['error'] ?? ''), 'not allowed'));

$mismatch = prescription_upload_assessment($jpeg, 'notes.pdf', (int) filesize($jpeg));
check('a JPEG renamed as PDF is rejected', $jpegOk && ($mismatch['ok'] ?? true) === false);

$huge = $temp . DIRECTORY_SEPARATOR . 'large.pdf';
file_put_contents($huge, "%PDF-" . str_repeat('A', upload_max_bytes()));
$hugeResult = prescription_upload_assessment($huge, 'large.pdf', (int) filesize($huge));
check('a file larger than 3 MB is rejected', ($hugeResult['ok'] ?? true) === false && str_contains((string) ($hugeResult['error'] ?? ''), '3 MB'));

$storedName = bin2hex(random_bytes(16)) . '.pdf';
$storedPath = $directory . DIRECTORY_SEPARATOR . $storedName;
$saved = false;
if (!is_dir($directory)) {
    mkdir($directory, 0755, true);
}
if (copy($pdf, $storedPath)) {
    chmod($storedPath, 0644);
    $saved = true;
}
$resolved = $saved ? prescription_file_path($storedName) : null;
check('a stored PDF resolves only inside the private directory', $resolved !== null && str_starts_with(str_replace('\\', '/', $resolved), $storedDir));
check('a stored PDF is served as application/pdf', $resolved !== null && prescription_mime($resolved) === 'application/pdf');
check('the download name keeps the PDF type', $resolved !== null && prescription_download_filename('clinic-note', $resolved) === 'clinic-note.pdf');
if ($resolved !== null && is_file($resolved)) {
    unlink($resolved);
}

$blocked = payment_order_eligible(db(), ['order_id' => 0, 'order_status' => 'pending_prescription']);
check('payment stays closed until a prescription is approved', is_string($blocked) && str_contains($blocked, 'pharmacist must approve'));

$checkout = (string) file_get_contents(dirname(__DIR__) . '/public/checkout.php');
$cart = (string) file_get_contents(dirname(__DIR__) . '/app/includes/cart.php');
$review = (string) file_get_contents(dirname(__DIR__) . '/public/pharmacist/review.php');
check('checkout submits the file as multipart', str_contains($checkout, 'enctype="multipart/form-data"') && str_contains($checkout, 'name="prescription"'));
check('checkout offers the upload for every basket', str_contains($checkout, 'This order does not require a prescription'));
check('guest and account uploads keep the customer association', str_contains($cart, "bindValue(':uploaded_by', null") && str_contains($cart, "bindValue(':uploaded_by', (int) \$user['user_id']"));
check('pharmacist review can view and download the document', str_contains($review, 'View document') && str_contains($review, '>Download</a>'));

foreach (glob($temp . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
    unlink($file);
}
rmdir($temp);

echo $failed === 0 ? "ALL PASS\n" : "FAILURES {$failed}\n";
exit($failed === 0 ? 0 : 1);
