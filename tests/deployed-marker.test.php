<?php
require __DIR__ . '/../api/includes/deployed_marker.php';
$file = tempnam(sys_get_temp_dir(), 'zcg-marker-');
try {
    foreach (['master', 'feature/example', 'action/example', 'models/example'] as $branch) {
        file_put_contents($file, "name=$branch\nsha=" . str_repeat('a', 40) . "\n");
        clearstatcache();
        if (comicDeployedMarker($file) !== "<!-- zcg: $branch @ aaaaaaa -->") throw new RuntimeException('Valid branch rejected');
    }
    foreach (['other/example', 'feature/../escape', 'feature//example', 'feature/example/', 'feature/-->'] as $branch) {
        file_put_contents($file, "name=$branch\nsha=" . str_repeat('a', 40) . "\n");
        clearstatcache();
        if (comicDeployedMarker($file) !== null) throw new RuntimeException('Invalid branch accepted');
    }
    foreach (["name=master\nsha=short\n", str_repeat('a', 513), "name=master\nname=feature/x\nsha=" . str_repeat('a', 40)] as $contents) {
        file_put_contents($file, $contents);
        clearstatcache();
        if (comicDeployedMarker($file) !== null) throw new RuntimeException('Invalid marker accepted');
    }
    echo "Deployment marker checks passed\n";
} finally {
    unlink($file);
}
