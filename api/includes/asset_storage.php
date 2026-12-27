<?php
require_once __DIR__ . '/s3.php';

function comicAssetCacheDirectory($directory, $assetsRoot = null) {
    if (!in_array($directory, ['backgrounds', 'backgrounds-full', 'thumbnails'], true)) throw new InvalidArgumentException('Invalid shared asset directory');
    $path = ($assetsRoot ?? dirname(__DIR__, 2) . '/assets') . '/' . $directory;
    if (!is_dir($path) && !@mkdir($path, 0755, true) && !is_dir($path)) throw new RuntimeException('Cannot create asset cache');
    $root = realpath($path);
    if (!$root) throw new RuntimeException('Asset cache unavailable');
    return $root;
}

function comicSharedAssetName($name) {
    if (!is_string($name) || !preg_match('/\A[a-zA-Z0-9_.-]+\.(png|jpg|jpeg|webp)\z/i', $name)) throw new InvalidArgumentException('Invalid asset name');
}

function comicCachedAssetFile($directory, $name, $fetch = null, $assetsRoot = null) {
    comicSharedAssetName($name);
    $root = comicAssetCacheDirectory($directory, $assetsRoot);
    $path = $root . '/' . $name;
    if (is_link($path)) throw new InvalidArgumentException('Invalid cache file');
    // Background names are immutable. Thumbnails reuse keys and always refresh
    // on server-side reads so one instance cannot retain another's old image.
    if ($directory !== 'thumbnails' && is_file($path)) {
        if (filesize($path) > COMIC_IMAGE_MAX_BYTES) throw new InvalidArgumentException('Image exceeds size limit');
        return $path;
    }
    $bytes = ($fetch ?? 'comicDownloadS3Asset')($directory . '/' . $name);
    comicImageInfo($bytes);
    comicWriteAssetCache($root, $path, $bytes);
    return $path;
}

function comicWriteAssetCache($root, $path, $bytes) {
    $temp = tempnam($root, '.asset-');
    if (!$temp || dirname($temp) !== $root) {
        if ($temp) @unlink($temp);
        throw new RuntimeException('Cannot create asset cache file');
    }
    try {
        if (file_put_contents($temp, $bytes) !== strlen($bytes) || !chmod($temp, 0644)
            || !rename($temp, $path)) throw new RuntimeException('Cannot write asset cache');
    } finally { if (is_file($temp)) @unlink($temp); }
}

function comicPublishAsset($directory, $name, $bytes, $upload = null, $assetsRoot = null) {
    comicSharedAssetName($name);
    comicImageInfo($bytes);
    $root = comicAssetCacheDirectory($directory, $assetsRoot);
    $temp = tempnam($root, '.upload-');
    if (!$temp || dirname($temp) !== $root) {
        if ($temp) @unlink($temp);
        throw new RuntimeException('Cannot create asset upload file');
    }
    try {
        if (file_put_contents($temp, $bytes) !== strlen($bytes)) throw new RuntimeException('Cannot write asset upload');
        if (!(($upload ?? 'uploadS3')($temp, $name, $directory . '/'))) throw new RuntimeException('Shared asset upload failed');
        // Publish the local copy only after S3 has accepted the upload.
        if (!chmod($temp, 0644) || !rename($temp, $root . '/' . $name)) throw new RuntimeException('Cannot publish asset cache');
    } finally { if (is_file($temp)) @unlink($temp); }
}

function comicPngBytes($image) {
    ob_start();
    try {
        if (!imagepng($image)) throw new RuntimeException('Cannot encode image');
        return ob_get_contents();
    } finally { ob_end_clean(); }
}

function comicRenderThumbnail($id, $background, $foreground) {
    $back = @imagecreatefromstring(comicReadImage($background));
    $front = @imagecreatefromstring(file_get_contents($foreground));
    if (!$back || !$front) {
        if ($back) imagedestroy($back);
        if ($front) imagedestroy($front);
        throw new RuntimeException('Cannot decode thumbnail source');
    }
    $result = null;
    try {
        $width = imagesx($back); $height = imagesy($back);
        $result = imagecreatetruecolor($width, $height);
        imagecopy($result, $back, 0, 0, 0, 0, $width, $height);
        imagecopyresampled($result, $front, 0, 0, 0, 0, $width, $height, imagesx($front), imagesy($front));
        comicPublishAsset('thumbnails', 'thumb_' . $id . '.png', comicPngBytes($result));
    } finally {
        imagedestroy($back); imagedestroy($front);
        if ($result) imagedestroy($result);
    }
}
