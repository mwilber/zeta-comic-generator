<?php
namespace Aws\S3 {
    class S3Client {
        public static $response;
        public static $request;
        public function __construct($options) {}
        public function getObject($options) {
            self::$request = $options;
            if (self::$response instanceof \Throwable) throw self::$response;
            return self::$response;
        }
    }
}
namespace {
    require __DIR__ . '/../api/includes/image_security.php';
    require __DIR__ . '/../api/includes/s3.php';
    define('AWS_REGION', 'test'); define('AWS_ACCESS_KEY', 'test'); define('AWS_SECRET_KEY', 'test'); define('BUCKET_NAME', 'shared-test-bucket');
    class TestAssetStream {
        public $position = 0;
        public $closed = false;
        public function __construct(public $length, public $stalled = false) {}
        public function eof() { return $this->position >= $this->length; }
        public function read($length) {
            if ($this->stalled) return '';
            $size = min($length, $this->length - $this->position);
            $this->position += $size;
            return str_repeat('x', $size);
        }
        public function close() { $this->closed = true; }
    }
    function check($ok, $message) { if (!$ok) throw new RuntimeException($message); }
    foreach ([[8, 8, false, false], [COMIC_IMAGE_MAX_BYTES + 1, 0, false, true],
              [COMIC_IMAGE_MAX_BYTES + 1, COMIC_IMAGE_MAX_BYTES + 1, false, true],
              [8, 8, true, true]] as [$actual, $declared, $stalled, $shouldFail]) {
        $stream = new TestAssetStream($actual, $stalled);
        \Aws\S3\S3Client::$response = ['Body'=>$stream, 'ContentLength'=>$declared];
        $failed = false;
        try { $bytes = comicDownloadS3Asset('backgrounds/test.png'); }
        catch (RuntimeException $e) { $failed = true; check($e->getMessage() === 'Shared asset unavailable', 'Sensitive SDK error exposed'); }
        check($failed === $shouldFail, 'Unexpected download outcome');
        check($stream->closed, 'Download stream was not closed');
        check($stream->position <= COMIC_IMAGE_MAX_BYTES + 1, 'Download was not bounded');
        if (!$shouldFail) check($bytes === str_repeat('x', 8), 'Incomplete download');
    }
    $request = \Aws\S3\S3Client::$request;
    check($request['Bucket'] === 'shared-test-bucket' && $request['Key'] === 'backgrounds/test.png', 'Incorrect shared bucket or key');
    check($request['@http']['stream'] === true, 'SDK response was not streamed');
    \Aws\S3\S3Client::$response = new RuntimeException('signed-request-secret-sentinel');
    try { comicDownloadS3Asset('backgrounds/test.png'); throw new LogicException('SDK failure accepted'); }
    catch (RuntimeException $e) { check($e->getMessage() === 'Shared asset unavailable', 'SDK details exposed'); }
    echo "Bounded S3 download checks passed\n";
}
