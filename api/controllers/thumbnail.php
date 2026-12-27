<?php

require_once __DIR__ . '/../includes/asset_storage.php';

$output->response = new stdClass;
require_once __DIR__ . '/../includes/editor_auth.php';
require_once __DIR__ . '/../includes/write_security.php';
require_once __DIR__ . '/../includes/image_security.php';
if (!comicRequireEditor()) { $output->error = 'Editor authentication required'; return; }
try {
    comicEditorWriteRequest();
    if (!is_string($_POST['id'] ?? null) || !preg_match('/\A[a-f0-9]{32}\z/', $_POST['id'])) throw new InvalidArgumentException('Invalid permalink');
    $backgroundName = $_POST['background'] ?? null;
    $background = comicAssetFile('backgrounds', $backgroundName);
    $foreground = comicAssetFile('character_art', ($_POST['foreground'] ?? '') . '.png');
    comicImageInfo(file_get_contents($background));
    comicImageInfo(file_get_contents($foreground));
    $db = (new Database())->getConnection();
    $stmt = $db->prepare('SELECT id FROM comics WHERE permalink = ?');
    $stmt->execute([$_POST['id']]);
    if (!$stmt->fetchColumn()) throw new InvalidArgumentException('Comic not found');
    comicRenderThumbnail($_POST['id'], '/assets/backgrounds/' . $backgroundName, $foreground);
} catch (Throwable $e) {
    if (http_response_code() < 400) http_response_code(400);
    $output->error = $e instanceof InvalidArgumentException ? $e->getMessage() : 'Thumbnail creation failed';
}
