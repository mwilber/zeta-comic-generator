<?php
// Authentication is mandatory; missing configuration fails closed.
function comicRequireEditor() {
    $username = $_SERVER['PHP_AUTH_USER'] ?? '';
    $password = $_SERVER['PHP_AUTH_PW'] ?? '';
    // Internal API rewrites can prefix the forwarded header more than once.
    // An empty current header must not hide credentials from an earlier pass.
    $authorization = '';
    foreach ($_SERVER as $key => $value) {
        if (preg_match('/^(?:REDIRECT_)*HTTP_AUTHORIZATION$/', $key) && is_string($value) && $value !== '') {
            $authorization = $value;
            if ($key === 'HTTP_AUTHORIZATION') break;
        }
    }
    if ((!$username || !isset($_SERVER['PHP_AUTH_PW'])) && preg_match('/^Basic\s+(.+)$/i', $authorization, $match)) {
        $decoded = base64_decode($match[1], true);
        if ($decoded !== false && strpos($decoded, ':') !== false) {
            [$username, $password] = explode(':', $decoded, 2);
        }
    }
    if (defined('DEV_SITE') && DEV_SITE === true) {
        // Dev uses the same bcrypt htpasswd entries as Apache. The file lives
        // in the site user's home, outside the web root and deployment package.
        $authenticated = comicVerifyHtpasswd(dirname(__DIR__, 3) . '/.htpasswd-zcg-dev', $username, $password);
    } else {
        $hash = defined('COMIC_EDITOR_PASSWORD_HASH') ? COMIC_EDITOR_PASSWORD_HASH : getenv('COMIC_EDITOR_PASSWORD_HASH');
        $authenticated = $hash && $username === 'editor' && password_verify($password, $hash);
    }
    if (!$authenticated) {
        http_response_code(401);
        header('WWW-Authenticate: Basic realm="Comic editor", charset="UTF-8"');
        return false;
    }
    return true;
}

function comicVerifyHtpasswd($file, $username, $password) {
    if (!is_string($username) || $username === '' || strpbrk($username, ":\r\n") !== false
        || !is_string($password)) return false;
    $handle = @fopen($file, 'r');
    if (!$handle) return false;
    try {
        while (($line = fgets($handle)) !== false) {
            $entry = explode(':', rtrim($line, "\r\n"), 2);
            if (count($entry) === 2 && $entry[0] === $username) {
                return password_verify($password, $entry[1]);
            }
        }
        return false;
    } finally {
        fclose($handle);
    }
}
