<?php

require_once __DIR__ . '/s3.php';

function upload_dir(): string
{
    $dir = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'uploads';
    if (!is_dir($dir)) {
        mkdir($dir, 0777, true);
    }
    foreach (['categories', 'products'] as $sub) {
        $path = $dir . DIRECTORY_SEPARATOR . $sub;
        if (!is_dir($path)) {
            mkdir($path, 0777, true);
        }
    }
    return $dir;
}

function image_mime(string $ext): string
{
    return match ($ext) {
        'jpg', 'jpeg' => 'image/jpeg',
        'png' => 'image/png',
        'webp' => 'image/webp',
        'gif' => 'image/gif',
        default => 'application/octet-stream',
    };
}

function save_uploaded_file(array $file, string $folder): ?string
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        return null;
    }

    $ext = strtolower(pathinfo($file['name'] ?? '', PATHINFO_EXTENSION));
    if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif'], true)) {
        json_error('Only JPG, PNG, WEBP or GIF images are allowed');
    }
    if (($file['size'] ?? 0) > 5 * 1024 * 1024) {
        json_error('Image must be under 5MB');
    }

    $name = $folder . '/' . uniqid('img_', true) . '.' . $ext;
    $tmp = $file['tmp_name'] ?? '';
    if ($tmp === '' || !is_uploaded_file($tmp)) {
        json_error('Could not save image', 500);
    }

    if (s3_enabled()) {
        return s3_put_file($tmp, $name, image_mime($ext));
    }

    $cfg = s3_config();
    if (!empty($cfg['enabled'])) {
        json_error('S3 is on but AWS keys are missing. Set AWS_ACCESS_KEY_ID and AWS_SECRET_ACCESS_KEY on Hostinger', 500);
    }

    $dest = upload_dir() . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $name);
    if (!move_uploaded_file($tmp, $dest)) {
        json_error('Could not save image', 500);
    }
    return $name;
}

function delete_uploaded_file(?string $path): void
{
    if (!$path) {
        return;
    }
    if (preg_match('#^https?://#i', $path)) {
        $key = s3_key_from_url($path);
        if ($key) {
            s3_delete_object($key);
        }
        return;
    }
    $dest = upload_dir() . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, ltrim($path, '/'));
    if (is_file($dest)) {
        @unlink($dest);
    }
}

function image_url(?string $path): ?string
{
    if (!$path) {
        return null;
    }
    if (preg_match('#^https?://#i', $path)) {
        return $path;
    }
    $script = $_SERVER['SCRIPT_NAME'] ?? '/onlinesalePlatform/api/index.php';
    $root = preg_replace('#/api(?:/index\.php)?$#', '', $script);
    return rtrim($root, '/') . '/uploads/' . ltrim($path, '/');
}
