<?php

declare(strict_types=1);

function upload_max_bytes(): int
{
    $configured = (int) config('uploads.max_bytes', 3145728);

    return $configured > 0 ? $configured : 3145728;
}

function products_upload_directory(): string
{
    $configured = trim((string) config('uploads.products_dir', ''));
    if ($configured !== '') {
        return $configured;
    }

    return panda_public_directory()
        . DIRECTORY_SEPARATOR . 'assets'
        . DIRECTORY_SEPARATOR . 'uploads'
        . DIRECTORY_SEPARATOR . 'products';
}

function product_image_sample_hash(string $path): ?string
{
    static $cache = [];
    $real = realpath($path);
    if ($real === false || !is_file($real)) {
        return null;
    }
    $stamp = filemtime($real) . ':' . filesize($real);
    if (isset($cache[$real]) && $cache[$real]['stamp'] === $stamp) {
        return $cache[$real]['hash'];
    }

    $info = @getimagesize($real);
    $mime = is_array($info) ? (string) ($info['mime'] ?? '') : '';
    $source = match ($mime) {
        'image/jpeg' => @imagecreatefromjpeg($real),
        'image/png' => @imagecreatefrompng($real),
        'image/gif' => @imagecreatefromgif($real),
        'image/webp' => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($real) : false,
        default => false,
    };
    if ($source === false) {
        return null;
    }

    $canvas = imagecreatetruecolor(32, 32);
    if ($canvas === false) {
        imagedestroy($source);
        return null;
    }
    imagecopyresampled($canvas, $source, 0, 0, 0, 0, 32, 32, imagesx($source), imagesy($source));
    imagedestroy($source);
    $bytes = '';
    for ($y = 0; $y < 32; $y++) {
        for ($x = 0; $x < 32; $x++) {
            $bytes .= pack('N', imagecolorat($canvas, $x, $y));
        }
    }
    imagedestroy($canvas);
    $hash = hash('sha256', $bytes);
    $cache[$real] = ['stamp' => $stamp, 'hash' => $hash];

    return $hash;
}

function product_image_conflicts(?string $stored, ?string $productName = null): bool
{
    $file = basename(str_replace('\\', '/', (string) $stored));
    if ($file === '' || $file === '.' || $file === '..') {
        return false;
    }

    // Earlier Loratadine row pointed at this Paracetamol pack. The file may already be gone.
    if ($file === '93e3060676cec97364ed99035be53635.png') {
        return true;
    }

    $label = strtolower(trim((string) $productName));
    if ($label === '' || $label === 'pharmacy product' || str_contains($label, 'paracetamol')) {
        return false;
    }

    // Same photograph as the Paracetamol 500 mg pack, including a re-saved copy with a new filename.
    $fullPath = products_upload_directory() . DIRECTORY_SEPARATOR . $file;
    if (!is_file($fullPath)) {
        return false;
    }

    $hash = hash_file('sha256', $fullPath);
    if ($hash === '9242174a61dc37a1f46a252680b6dac8c6a9202404a3adbe78453bdd0c86a16d') {
        return true;
    }

    return product_image_sample_hash($fullPath) === '8ae700efb6f7b920d35d4203ef88bf312c173fe866343d20988b8123a6278411';
}

function product_image_url(?string $stored, ?string $productName = null): string
{
    $name = basename(str_replace('\\', '/', (string) $stored));
    if ($name === '' || $name === '.' || $name === '..' || product_image_conflicts($stored, $productName)) {
        return asset('img/logo.svg');
    }

    $fullPath = products_upload_directory() . DIRECTORY_SEPARATOR . $name;
    if (!is_file($fullPath)) {
        return asset('img/logo.svg');
    }

    return asset('uploads/products/' . rawurlencode($name)) . '?v=' . (string) filemtime($fullPath);
}

function delete_product_image(?string $stored): void
{
    $name = basename(str_replace('\\', '/', (string) $stored));
    if ($name === '' || $name === '.' || $name === '..') {
        return;
    }

    $directory = realpath(products_upload_directory());
    $fullPath = products_upload_directory() . DIRECTORY_SEPARATOR . $name;
    $realFile = realpath($fullPath);
    if ($directory === false || $realFile === false || !is_file($realFile)) {
        return;
    }

    if (!str_starts_with($realFile, $directory . DIRECTORY_SEPARATOR)) {
        return;
    }

    unlink($realFile);
}

/**
 * Validate an uploaded product image and store a re-encoded copy.
 * Returns ['ok' => bool, 'filename' => string, 'error' => string].
 */
function store_product_image(array $file): array
{
    $errorCode = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($errorCode === UPLOAD_ERR_NO_FILE) {
        return ['ok' => false, 'filename' => '', 'error' => ''];
    }
    if ($errorCode === UPLOAD_ERR_INI_SIZE || $errorCode === UPLOAD_ERR_FORM_SIZE) {
        return ['ok' => false, 'filename' => '', 'error' => 'The image is larger than the upload limit.'];
    }
    if ($errorCode !== UPLOAD_ERR_OK) {
        return ['ok' => false, 'filename' => '', 'error' => 'The image could not be uploaded.'];
    }

    $tmp = (string) ($file['tmp_name'] ?? '');
    $size = (int) ($file['size'] ?? 0);
    if ($tmp === '' || !is_uploaded_file($tmp)) {
        return ['ok' => false, 'filename' => '', 'error' => 'The image could not be uploaded.'];
    }
    if ($size < 1 || $size > upload_max_bytes()) {
        return ['ok' => false, 'filename' => '', 'error' => 'Use an image of 3 MB or smaller.'];
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file($tmp);
    $allowed = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/gif' => 'gif',
        'image/webp' => 'webp',
    ];
    if (!is_string($mime) || !isset($allowed[$mime])) {
        return ['ok' => false, 'filename' => '', 'error' => 'Use a JPG, PNG, GIF, or WebP image.'];
    }

    $imageInfo = @getimagesize($tmp);
    if ($imageInfo === false || ($imageInfo['mime'] ?? '') !== $mime) {
        return ['ok' => false, 'filename' => '', 'error' => 'The file is not a valid image.'];
    }

    if (!function_exists('imagecreatetruecolor')) {
        return ['ok' => false, 'filename' => '', 'error' => 'Image processing is unavailable. Enable the PHP GD extension and restart Apache.'];
    }

    $source = match ($mime) {
        'image/jpeg' => @imagecreatefromjpeg($tmp),
        'image/png' => @imagecreatefrompng($tmp),
        'image/gif' => @imagecreatefromgif($tmp),
        'image/webp' => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($tmp) : false,
        default => false,
    };
    if ($source === false) {
        return ['ok' => false, 'filename' => '', 'error' => 'The file is not a valid image.'];
    }

    $width = imagesx($source);
    $height = imagesy($source);
    if ($width < 1 || $height < 1 || $width > 8000 || $height > 8000) {
        imagedestroy($source);
        return ['ok' => false, 'filename' => '', 'error' => 'The image dimensions are not supported.'];
    }

    $maxSide = 1200;
    $targetWidth = $width;
    $targetHeight = $height;
    if ($width > $maxSide || $height > $maxSide) {
        $scale = min($maxSide / $width, $maxSide / $height);
        $targetWidth = max(1, (int) round($width * $scale));
        $targetHeight = max(1, (int) round($height * $scale));
    }

    $canvas = imagecreatetruecolor($targetWidth, $targetHeight);
    if ($canvas === false) {
        imagedestroy($source);
        return ['ok' => false, 'filename' => '', 'error' => 'The image could not be processed.'];
    }

    if ($mime === 'image/png' || $mime === 'image/gif' || $mime === 'image/webp') {
        imagealphablending($canvas, false);
        imagesavealpha($canvas, true);
        $transparent = imagecolorallocatealpha($canvas, 0, 0, 0, 127);
        imagefilledrectangle($canvas, 0, 0, $targetWidth, $targetHeight, $transparent);
    }

    imagecopyresampled($canvas, $source, 0, 0, 0, 0, $targetWidth, $targetHeight, $width, $height);
    imagedestroy($source);

    $directory = products_upload_directory();
    if (!is_dir($directory) && !mkdir($directory, 0755, true)) {
        imagedestroy($canvas);
        return ['ok' => false, 'filename' => '', 'error' => 'The image folder is not available.'];
    }

    $filename = bin2hex(random_bytes(16)) . '.' . $allowed[$mime];
    $destination = $directory . DIRECTORY_SEPARATOR . $filename;
    $saved = match ($mime) {
        'image/jpeg' => imagejpeg($canvas, $destination, 85),
        'image/png' => imagepng($canvas, $destination, 6),
        'image/gif' => imagegif($canvas, $destination),
        'image/webp' => function_exists('imagewebp') ? imagewebp($canvas, $destination, 85) : false,
        default => false,
    };
    imagedestroy($canvas);

    if ($saved !== true || !is_file($destination) || filesize($destination) < 1) {
        if (is_file($destination)) {
            unlink($destination);
        }
        return ['ok' => false, 'filename' => '', 'error' => 'The image could not be saved.'];
    }

    return ['ok' => true, 'filename' => $filename, 'error' => ''];
}
