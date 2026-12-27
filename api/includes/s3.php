<?php
use Aws\S3\S3Client;

function comicS3Client() {
    static $client;
    if (!$client) $client = new S3Client([
        'version' => 'latest', 'region' => AWS_REGION,
        'credentials' => ['key' => AWS_ACCESS_KEY, 'secret' => AWS_SECRET_KEY],
        'http' => ['connect_timeout' => 5, 'timeout' => 20],
    ]);
    return $client;
}

function uploadS3($localPath, $fileName, $folderName) {
    try {
        comicS3Client()->putObject([
            'Bucket' => BUCKET_NAME, 'Key' => $folderName . basename($fileName),
            'SourceFile' => $localPath, 'ContentType' => 'image/png',
            // Thumbnails can be regenerated under the same key. Revalidate them.
            'CacheControl' => $folderName === 'thumbnails/' ? 'no-cache' : 'public, max-age=31536000, immutable',
        ]);
        return true;
    } catch (Throwable $e) {
        // Never log SDK errors: they may include signed requests or credentials.
        return false;
    }
}

function comicDownloadS3Asset($key) {
    try {
        $result = comicS3Client()->getObject(['Bucket' => BUCKET_NAME, 'Key' => $key, '@http' => ['stream' => true]]);
        $body = $result['Body'];
        try {
            if ((int)$result['ContentLength'] > COMIC_IMAGE_MAX_BYTES) throw new RuntimeException('Asset exceeds size limit');
            $bytes = '';
            while (!$body->eof() && strlen($bytes) <= COMIC_IMAGE_MAX_BYTES) {
                $chunk = $body->read(min(65536, COMIC_IMAGE_MAX_BYTES + 1 - strlen($bytes)));
                if ($chunk === '' && !$body->eof()) throw new RuntimeException('Incomplete asset response');
                $bytes .= $chunk;
            }
            if (strlen($bytes) > COMIC_IMAGE_MAX_BYTES) throw new RuntimeException('Asset exceeds size limit');
            return $bytes;
        } finally { $body->close(); }
    } catch (Throwable $e) {
        throw new RuntimeException('Shared asset unavailable');
    }
}
