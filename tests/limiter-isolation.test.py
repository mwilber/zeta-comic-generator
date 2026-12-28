"""Separate installations must not share private rate-limit directories."""
import json
from pathlib import Path
import shutil
import subprocess
import tempfile

repo = Path(__file__).resolve().parents[1]
script = r'''
require $argv[1];
define('RATE_LIMIT', 1);
$_SERVER['REMOTE_ADDR'] = '192.0.2.1';
$paid = comicRateLimitDirectory('paid');
$save = comicRateLimitDirectory('save');
$_SERVER['HTTP_HOST'] = 'untrusted.example';
$_SERVER['HTTP_ORIGIN'] = 'https://untrusted.example';
if ($paid !== comicRateLimitDirectory('paid')) throw new RuntimeException('Request headers changed limiter');
comicPaidRateLimit();
$limited = false;
try { comicPaidRateLimit(); } catch (InvalidArgumentException $e) { $limited = http_response_code() === 429; }
if (!$limited) throw new RuntimeException('Default limiter cap bypassed');
comicSaveRateLimit();
foreach ([$paid, $save] as $dir) {
    if ((fileperms($dir) & 0777) !== 0700) throw new RuntimeException('Limiter directory not private');
}
echo json_encode([$paid, $save]);
'''
created = []
try:
    with tempfile.TemporaryDirectory(prefix='zcg-isolation-') as temp:
        sites = []
        for name in ('dev', 'prod'):
            includes = Path(temp) / name / 'api/includes'
            includes.mkdir(parents=True)
            for file in ('write_security.php', 'request_security.php'):
                shutil.copyfile(repo / 'api/includes' / file, includes / file)
            result = subprocess.run(['php', '-r', script, str(includes / 'request_security.php')],
                                    text=True, capture_output=True, check=True)
            paths = json.loads(result.stdout)
            created.extend(paths)
            sites.append(paths)
        assert len(set(sites[0] + sites[1])) == 4, 'Sites or limiter kinds share state'
        print('Site limiter isolation and private default-state checks passed')
finally:
    for directory in created:
        shutil.rmtree(directory)
