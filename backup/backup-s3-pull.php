<?php
// backup-s3-pull.php
// Downloads the three shared asset folders from S3 into a backup staging folder.
//
// Usage (CLI only):
//   php backup-s3-pull.php <site-root> <staging-dir> [--dry-run]
//
//   <site-root>    the live site folder, e.g. ~/dev.comicgenerator.greenzeta.com
//                  (used for vendor/autoload.php and api/includes/key.php)
//   <staging-dir>  the backup staging folder, e.g. ./261228_zeta-comic-generator
//   --dry-run      list and count objects only; download nothing
//
// Merge rule: S3 wins. Every S3 object is copied over the staged file of the same
// name. Staged files that are not in S3 are kept.
// Exit code 0 = success, anything else = failure (the caller must not zip).

if (PHP_SAPI !== 'cli') { http_response_code(404); exit(1); }
ini_set('display_errors', '0');
ini_set('log_errors', '0');
umask(0077);
set_exception_handler(function (Throwable $e) {
    while (ob_get_level()) ob_end_clean();
    fwrite(STDERR, "backup-s3-pull: initialization failed (details suppressed)\n");
    exit(1);
});

const PREFIXES = ['backgrounds', 'backgrounds-full', 'thumbnails'];

function fail($msg) {
    fwrite(STDERR, "backup-s3-pull: ERROR: $msg\n");
    exit(1);
}

$args = array_slice($argv, 1);
$dryRun = in_array('--dry-run', $args, true);
$args = array_values(array_filter($args, fn($a) => $a !== '--dry-run'));
if (count($args) !== 2) fail('usage: php backup-s3-pull.php <site-root> <staging-dir> [--dry-run]');

$siteRoot = realpath($args[0]);
$staging  = realpath($args[1]);
if (!$siteRoot || !is_dir($siteRoot)) fail('site root not found');
if (!$staging || !is_dir($staging)) fail('staging dir not found');
if (!is_file("$siteRoot/vendor/autoload.php")) fail('vendor/autoload.php not found in site root');
if (!is_file("$siteRoot/api/includes/key.php")) fail('api/includes/key.php not found in site root');

ob_start();
require "$siteRoot/vendor/autoload.php";
require "$siteRoot/api/includes/key.php";
ob_end_clean();
foreach (['AWS_ACCESS_KEY', 'AWS_SECRET_KEY', 'AWS_REGION', 'BUCKET_NAME'] as $c) {
    if (!defined($c) || constant($c) === '') fail("$c is not defined in key.php");
}

use Aws\S3\S3Client;

// Same credentials and region as the app (api/includes/s3.php), with a longer
// timeout because full-size originals can be several MB.
$s3 = new S3Client([
    'version' => 'latest',
    'region' => AWS_REGION,
    'credentials' => ['key' => AWS_ACCESS_KEY, 'secret' => AWS_SECRET_KEY],
    'http' => ['connect_timeout' => 10, 'timeout' => 120],
]);
if (!$dryRun && $staging === $siteRoot) fail('staging must differ from the live site');
if (!$dryRun) {
    foreach (['assets', 'assets/backgrounds', 'assets/backgrounds-full', 'assets/thumbnails'] as $path) {
        if (is_link("$staging/$path")) fail('symlink in staging asset path');
    }
}

// Only report the AWS error code, never the SDK message (it can contain signed requests).
function awsCode(Throwable $e) {
    return $e instanceof Aws\Exception\AwsException ? ($e->getAwsErrorCode() ?: 'unknown') : get_class($e);
}

// 1. List every object under the three prefixes (paginated ListObjectsV2).
$objects = [];   // prefix => [ [key, size], ... ]
$totalBytes = 0;
foreach (PREFIXES as $prefix) {
    $objects[$prefix] = [];
    try {
        $pages = $s3->getPaginator('ListObjectsV2', ['Bucket' => BUCKET_NAME, 'Prefix' => "$prefix/"]);
        foreach ($pages as $page) {
            foreach ($page['Contents'] ?? [] as $o) {
                $key = $o['Key'];
                if ($key === "$prefix/") continue; // Only the exact prefix marker is harmless.
                $rel = substr($key, strlen($prefix) + 1);
                // Keys are flat file names in this app; refuse anything unexpected.
                if (!str_starts_with($key, "$prefix/") || !preg_match('/\A[A-Za-z0-9_.-]+\z/', $rel) || $rel === '.' || $rel === '..') {
                    // Don't silently leave an object out of the backup.
                    fail("unexpected key under $prefix/: $key (adjust the script if this is legitimate)");
                }
                $objects[$prefix][] = [$rel, (int)$o['Size']];
                $totalBytes += (int)$o['Size'];
            }
        }
    } catch (Throwable $e) {
        fail("listing $prefix/ failed (" . awsCode($e) . ")");
    }
    printf("%-17s %6d objects in S3\n", "$prefix/", count($objects[$prefix]));
}
printf("Total in S3: %.1f MB\n", $totalBytes / 1048576);

if ($dryRun) { echo "Dry run: nothing downloaded.\n"; exit(0); }

// 2. Check free disk space (need the download plus room for the zip afterwards).
$free = @disk_free_space($staging);
if ($free !== false && $free < $totalBytes * 2 + 100 * 1048576) {
    fail(sprintf('not enough free disk space: %.1f MB free, need about %.1f MB',
        $free / 1048576, ($totalBytes * 2 + 100 * 1048576) / 1048576));
}

// 3. Download into a temp folder inside the staging folder, then merge.
$tmp = "$staging/.s3-pull-tmp";
if (is_dir($tmp)) fail("$tmp already exists; remove it and retry");

$exit = 0;
try {
    foreach (PREFIXES as $prefix) {
        $dest = "$staging/assets/$prefix";
        if (!is_dir($dest) && !mkdir($dest, 0755, true)) throw new RuntimeException("cannot create assets/$prefix in staging");
        $tmpDir = "$tmp/$prefix";
        if (!mkdir($tmpDir, 0755, true)) throw new RuntimeException("cannot create temp dir");

        $added = 0; $replaced = 0; $same = 0;
        foreach ($objects[$prefix] as [$name, $size]) {
            $tmpFile = "$tmpDir/$name";
            $ok = false;
            for ($attempt = 1; $attempt <= 3 && !$ok; $attempt++) {
                try {
                    $s3->getObject(['Bucket' => BUCKET_NAME, 'Key' => "$prefix/$name", 'SaveAs' => $tmpFile]);
                    clearstatcache(true, $tmpFile);
                    if (!is_file($tmpFile) || filesize($tmpFile) !== $size) throw new RuntimeException('size mismatch');
                    $ok = true;
                } catch (Throwable $e) {
                    @unlink($tmpFile);
                    if ($attempt === 3) throw new RuntimeException("download of $prefix/$name failed (" . awsCode($e) . ")");
                    sleep($attempt * 2);
                }
            }
            $target = "$dest/$name";
            if (!file_exists($target)) $added++;
            elseif (md5_file($target) === md5_file($tmpFile)) $same++;
            else $replaced++;
            chmod($tmpFile, 0600);
            if (!rename($tmpFile, $target)) throw new RuntimeException("cannot move $prefix/$name into staging");
        }
        printf("%-17s added %d, replaced %d (S3 differed), unchanged %d\n", "$prefix/", $added, $replaced, $same);
    }
} catch (Throwable $e) {
    fwrite(STDERR, "backup-s3-pull: ERROR: " . $e->getMessage() . "\n");
    $exit = 1;
} finally {
    // Remove the temp folder; pulled files remain only inside the staging folder.
    if (is_dir($tmp)) {
        foreach (PREFIXES as $prefix) {
            $dir = "$tmp/$prefix";
            if (!is_dir($dir)) continue;
            foreach (scandir($dir) as $name) {
                if ($name !== '.' && $name !== '..') @unlink("$dir/$name");
            }
            @rmdir($dir);
        }
        @rmdir($tmp);
    }
}
if ($exit === 0) echo "S3 pull complete.\n";
exit($exit);
