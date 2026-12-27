<?php
require __DIR__ . '/../api/includes/image_security.php';
require __DIR__ . '/../api/includes/asset_storage.php';
function check($ok, $message) { if (!$ok) throw new RuntimeException($message); }
function rejects($fn) { try { $fn(); } catch (Throwable $e) { return; } throw new RuntimeException('Expected rejection'); }
$root = sys_get_temp_dir() . '/zcg-assets-' . bin2hex(random_bytes(8));
mkdir($root, 0700);
$image = imagecreatetruecolor(2, 2);
$png = comicPngBytes($image);
imagesetpixel($image, 0, 0, imagecolorallocate($image, 255, 0, 0));
$changed = comicPngBytes($image);
imagedestroy($image);
try {
    $reads = [];
    $fetch = function ($key) use (&$reads, $png) { $reads[] = $key; return $png; };
    foreach (['backgrounds', 'backgrounds-full'] as $dir) {
        $path = comicCachedAssetFile($dir, 'image.png', $fetch, $root);
        check(file_get_contents($path) === $png, 'Remote image not cached');
        comicCachedAssetFile($dir, 'image.png', fn() => throw new RuntimeException('Unexpected read'), $root);
    }
    check($reads === ['backgrounds/image.png', 'backgrounds-full/image.png'], 'Unexpected object keys');
    $thumb = comicCachedAssetFile('thumbnails', 'thumb_test.png', $fetch, $root);
    comicCachedAssetFile('thumbnails', 'thumb_test.png', fn() => $changed, $root);
    check(file_get_contents($thumb) === $changed, 'Thumbnail cache stayed stale');
    rejects(fn() => comicCachedAssetFile('thumbnails', 'thumb_test.png', fn() => 'invalid', $root));
    check(file_get_contents($thumb) === $changed, 'Bad download replaced cached image');
    rejects(fn() => comicCachedAssetFile('backgrounds', 'bad.png', fn() => 'invalid', $root));
    check(!file_exists($root . '/backgrounds/bad.png'), 'Invalid image cached');
    rejects(fn() => comicCachedAssetFile('backgrounds', '../escape.png', $fetch, $root));
    rejects(fn() => comicCachedAssetFile('../escape', 'image.png', $fetch, $root));
    rejects(fn() => comicCachedAssetFile('backgrounds', 'missing.png', fn() => throw new RuntimeException('Unavailable'), $root));
    symlink($thumb, $root . '/backgrounds/link.png');
    rejects(fn() => comicCachedAssetFile('backgrounds', 'link.png', $fetch, $root));
    rejects(fn() => comicPublishAsset('thumbnails', 'thumb_test.png', $png, fn() => false, $root));
    check(file_get_contents($thumb) === $changed, 'Failed upload replaced local image');
    $uploaded = [];
    comicPublishAsset('thumbnails', 'thumb_test.png', $png, function ($file, $name, $folder) use (&$uploaded) {
        $uploaded = [$name, $folder, file_get_contents($file)]; return true;
    }, $root);
    check($uploaded === ['thumb_test.png', 'thumbnails/', $png], 'Unexpected upload');
    check(file_get_contents($thumb) === $png, 'Successful upload not cached');
    foreach (glob($root . '/*', GLOB_ONLYDIR) as $dir) {
        check(glob($dir . '/.upload-*') === [], 'Temporary upload leaked');
        check(glob($dir . '/.asset-*') === [], 'Temporary download leaked');
    }
    echo "Shared asset cache checks passed\n";
} finally {
    foreach (glob($root . '/*') as $dir) {
        foreach (glob($dir . '/*') as $file) unlink($file);
        rmdir($dir);
    }
    rmdir($root);
}
