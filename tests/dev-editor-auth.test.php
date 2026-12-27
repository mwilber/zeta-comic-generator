<?php
// A disposable home/site layout exercises the real dev path without config files.
$home = sys_get_temp_dir() . '/zcg-auth-' . bin2hex(random_bytes(8));
$includes = $home . '/site/api/includes';
mkdir($includes, 0700, true);
copy(__DIR__ . '/../api/includes/editor_auth.php', $includes . '/editor_auth.php');
require $includes . '/editor_auth.php';
define('DEV_SITE', true);
function check($condition, $message) { if (!$condition) throw new RuntimeException($message); }
try {
    $_SERVER = ['PHP_AUTH_USER'=>'matt', 'PHP_AUTH_PW'=>'test-password'];
    check(!comicRequireEditor(), 'Missing htpasswd must fail closed');
    file_put_contents($home . '/.htpasswd-zcg-dev', "matt:" . password_hash('test-password', PASSWORD_BCRYPT) . "\nother:" . password_hash('other-password', PASSWORD_BCRYPT) . "\n");
    check(comicRequireEditor(), 'Site user denied by dev editor');
    $_SERVER = ['REDIRECT_HTTP_AUTHORIZATION'=>'Basic ' . base64_encode('other:other-password')];
    check(comicRequireEditor(), 'Forwarded site credentials denied');
    $_SERVER = ['PHP_AUTH_USER'=>'matt', 'PHP_AUTH_PW'=>'wrong'];
    check(!comicRequireEditor(), 'Wrong password accepted');
    $_SERVER = ['PHP_AUTH_USER'=>'unknown', 'PHP_AUTH_PW'=>'test-password'];
    check(!comicRequireEditor(), 'Unknown username accepted');
    putenv('COMIC_EDITOR_PASSWORD_HASH=' . password_hash('legacy-password', PASSWORD_BCRYPT));
    $_SERVER = ['PHP_AUTH_USER'=>'editor', 'PHP_AUTH_PW'=>'legacy-password'];
    check(!comicRequireEditor(), 'Dev fell back to separate editor credentials');
    file_put_contents($home . '/.htpasswd-zcg-dev', "matt:invalid-hash\n");
    $_SERVER = ['PHP_AUTH_USER'=>'matt', 'PHP_AUTH_PW'=>'test-password'];
    check(!comicRequireEditor(), 'Malformed hash accepted');
    echo "Shared dev editor authentication checks passed\n";
} finally {
    putenv('COMIC_EDITOR_PASSWORD_HASH');
    @unlink($home . '/.htpasswd-zcg-dev');
    unlink($includes . '/editor_auth.php');
    rmdir($includes); rmdir($home . '/site/api'); rmdir($home . '/site'); rmdir($home);
}
