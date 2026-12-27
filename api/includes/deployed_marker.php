<?php
// The receiver writes this marker; only development sites display it.
function comicDeployedMarker($file) {
    if (!is_readable($file) || filesize($file) > 512) return null;
    $contents = file_get_contents($file);
    if (!preg_match('/\Aname=([A-Za-z0-9][A-Za-z0-9._\/-]{0,199})\nsha=([0-9a-f]{40})\n?\z/', $contents, $m)) return null;
    $name = $m[1];
    if (str_contains($name, '..') || str_contains($name, '//') || str_ends_with($name, '/')) return null;
    if ($name !== 'master' && !preg_match('~\A(?:feature|action|models)/.+\z~', $name)) return null;
    return '<!-- zcg: ' . htmlspecialchars($name, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
        . ' @ ' . substr($m[2], 0, 7) . ' -->';
}
