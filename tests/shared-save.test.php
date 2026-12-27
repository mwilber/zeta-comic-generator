<?php
namespace Aws\S3 {
    class S3Client {
        public static $calls = [];
        public static $failAt = 0;
        public function __construct($options) {}
        public function putObject($options) {
            self::$calls[] = $options;
            if (count(self::$calls) === self::$failAt) throw new \RuntimeException('Simulated upload failure');
        }
    }
}
namespace {
    function check($ok, $message) { if (!$ok) throw new RuntimeException($message); }
    if (!isset($argv[1])) {
        for ($failure = 0; $failure <= 7; $failure++) {
            passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' ' . $failure, $status);
            check($status === 0, 'Save scenario failed: ' . $failure);
        }
        echo "Shared save success and all seven upload-failure checks passed\n";
        exit;
    }
    $root = sys_get_temp_dir() . '/zcg-save-' . bin2hex(random_bytes(8));
    mkdir($root . '/api/controllers', 0700, true);
    mkdir($root . '/api/includes', 0700, true);
    mkdir($root . '/assets/backgrounds', 0700, true);
    mkdir($root . '/assets/character_art', 0700, true);
    foreach (['image_security', 'write_security', 'asset_storage', 's3'] as $file) copy(__DIR__ . '/../api/includes/' . $file . '.php', $root . '/api/includes/' . $file . '.php');
    copy(__DIR__ . '/../api/controllers/save.php', $root . '/api/controllers/save.php');
    define('AWS_REGION', 'test'); define('AWS_ACCESS_KEY', 'test'); define('AWS_SECRET_KEY', 'test'); define('BUCKET_NAME', 'test');
    class Database {
        public static $db;
        public function getConnection() { return self::$db; }
    }
    Database::$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    Database::$db->exec('CREATE TABLE comics (id INTEGER PRIMARY KEY, title TEXT, prompt TEXT, json TEXT, summary TEXT, seriesId TEXT, permalink TEXT); CREATE TABLE backgrounds (comic_id INTEGER, panel INTEGER, filename TEXT)');
    \Aws\S3\S3Client::$failAt = (int)$argv[1];
    $im = imagecreatetruecolor(2, 2);
    imagepng($im, $root . '/assets/backgrounds/source.png');
    imagepng($im, $root . '/assets/character_art/foreground.png');
    imagedestroy($im);
    $_SERVER = ['REQUEST_METHOD'=>'POST', 'REMOTE_ADDR'=>'test-' . bin2hex(random_bytes(8))];
    $_POST = ['title'=>'Test', 'prompt'=>'Test', 'script'=>json_encode(['panels'=>array_fill(0, 3, ['dialog'=>[]])]), 'fg2'=>'foreground.png'];
    for ($i=1; $i<=3; $i++) $_POST['bkg' . $i] = '/assets/backgrounds/source.png';
    $output = (object)['error'=>''];
    try {
        include $root . '/api/controllers/save.php';
        $failed = (int)$argv[1] > 0;
        check(Database::$db->query('SELECT COUNT(*) FROM comics')->fetchColumn() == ($failed ? 0 : 1), 'Comic published after upload failure');
        check(Database::$db->query('SELECT COUNT(*) FROM backgrounds')->fetchColumn() == ($failed ? 0 : 3), 'Background records not rolled back');
        check(($output->error !== '') === $failed, 'Incorrect save response');
        if (!$failed) {
            check(count(\Aws\S3\S3Client::$calls) === 7, 'Missing asset uploads');
            foreach (\Aws\S3\S3Client::$calls as $call) {
                check($call['ContentType'] === 'image/png', 'Missing content type');
                $isThumb = str_starts_with($call['Key'], 'thumbnails/');
                check($call['CacheControl'] === ($isThumb ? 'no-cache' : 'public, max-age=31536000, immutable'), 'Incorrect cache policy');
            }
        }
    } finally {
        @unlink(sys_get_temp_dir() . '/zeta-save-limits/' . hash('sha256', $_SERVER['REMOTE_ADDR']));
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) { if ($file->isDir()) rmdir($file->getPathname()); else unlink($file->getPathname()); }
        rmdir($root);
    }
}
