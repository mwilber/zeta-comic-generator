"""Exercise package filtering and receiver behavior in disposable local homes."""
import importlib.util
import io
import os
from pathlib import Path
import shutil
import subprocess
import tarfile
import tempfile
import unittest

ROOT = Path(__file__).resolve().parents[1]
SHA = 'a' * 40
spec = importlib.util.spec_from_file_location('package_dev', ROOT / '.github/deploy/package-dev.py')
package = importlib.util.module_from_spec(spec)
spec.loader.exec_module(package)


def archive(extra=(), entrypoints=True):
    data = io.BytesIO()
    with tarfile.open(fileobj=data, mode='w:gz') as tar:
        entries = [('index.php', b'new index'), ('api/index.php', b'new API')] if entrypoints else []
        for name, contents in entries + list(extra):
            if isinstance(contents, tarfile.TarInfo):
                tar.addfile(contents)
            else:
                info = tarfile.TarInfo(name)
                info.size = len(contents)
                tar.addfile(info, io.BytesIO(contents))
    return data.getvalue()


class DeployTests(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.home = Path(self.temp.name)
        self.site = self.home / 'dev.comicgenerator.greenzeta.com'
        self.site.mkdir()
        self.protected = {
            'api/includes/key.php': 'private configuration sentinel',
            'vendor/autoload.php': 'dependency sentinel',
            'admin/index.php': 'admin sentinel',
            'backup/old.zip': 'backup sentinel',
            'assets/backgrounds/image.png': 'background sentinel',
            'assets/backgrounds-full/image.png': 'original sentinel',
            'assets/thumbnails/image.png': 'thumbnail sentinel',
            'api/comicpromoter/tmp/image.png': 'temporary image sentinel',
            '.htaccess': 'dev authentication sentinel',
            'api/.htaccess': 'dev API protection sentinel',
        }
        for name, contents in {**self.protected, 'index.php': 'old index', 'removed.php': 'keep removed file'}.items():
            path = self.site / name
            path.parent.mkdir(parents=True, exist_ok=True)
            path.write_text(contents)
        (self.site / 'api/includes/key.php').chmod(0o600)
        self.env = {**os.environ, 'HOME': str(self.home)}
        # macOS has BSD stat and no flock. These adapters allow sync/archive
        # integration tests locally; production uses the server's actual tools.
        if os.uname().sysname == 'Darwin':
            tools = self.home / 'tools'
            tools.mkdir()
            adapters = {
                'flock': '#!/bin/sh\nexit 0\n',
                'stat': '#!/bin/sh\nexec /usr/bin/stat -f %z "$3"\n',
            }
            for name, contents in adapters.items():
                path = tools / name
                path.write_text(contents)
                path.chmod(0o755)
            self.env['PATH'] = str(tools) + ':' + self.env['PATH']

    def tearDown(self):
        self.temp.cleanup()

    def receive(self, payload, branch='feature/test', sha=SHA):
        return subprocess.run(['bash', str(ROOT / 'scripts/server/zcg-receive')],
                              input=payload, capture_output=True,
                              env={**self.env, 'SSH_ORIGINAL_COMMAND': branch + ' ' + sha})

    def test_package_filter(self):
        for path in ['.env', '.github/workflows/deploy-dev.yml', 'a/.ssh/key', 'vendor/x',
                     'docs/example.php', 'tests/example.php', 'README.md', 'dump.sql',
                     'admin/index.php', 'backup/dump.zip', 'api/includes/key.php',
                     'assets/backgrounds/a.png', 'api/comicpromoter/tmp/a.png', 'deployed.txt',
                     'scripts/server/zcg-receive']:
            self.assertFalse(package.include(path), path)
        for path in ['index.php', 'api/index.php', '.htaccess', 'api/.htaccess', 'assets/art.png']:
            self.assertTrue(package.include(path), path)

    def test_sync_preserves_server_files_and_keeps_five_backups(self):
        extra = [(name, b'attempted replacement') for name in self.protected]
        for i, branch in enumerate(['master', 'feature/test', 'action/test', 'models/test', 'master', 'master']):
            result = self.receive(archive(extra), branch, f'{i:040x}')
            self.assertEqual(result.returncode, 0, result.stderr.decode())
        self.assertEqual((self.site / 'index.php').read_text(), 'new index')
        self.assertTrue((self.site / 'removed.php').exists())
        for name, contents in self.protected.items():
            self.assertEqual((self.site / name).read_text(), contents, name)
        self.assertEqual((self.site / 'api/includes/key.php').stat().st_mode & 0o777, 0o600)
        self.assertEqual((self.site / 'index.php').stat().st_mode & 0o777, 0o644)
        self.assertEqual(len(list((self.home / 'zcg-releases').glob('*.previous'))), 5)
        for previous in (self.home / 'zcg-releases').glob('*.previous'):
            for name in self.protected:
                self.assertFalse((previous / name).exists(), name)
        self.assertEqual((self.site / 'deployed.txt').read_text(), 'name=master\nsha=' + f'{5:040x}' + '\n')

    def test_invalid_archives_never_update_site(self):
        payloads = [b'not a gzip archive', archive(entrypoints=False)]
        for name in ['/tmp/escape', '../escape', 'a/../escape', '.user.ini', 'a/.hidden', '.htaccess/evil']:
            payloads.append(archive([(name, b'bad')]))
        for kind in [tarfile.SYMTYPE, tarfile.LNKTYPE, tarfile.FIFOTYPE, tarfile.CHRTYPE]:
            info = tarfile.TarInfo('link')
            info.type = kind
            info.linkname = '/tmp/escape'
            payloads.append(archive([('link', info)]))
        for payload in payloads:
            result = self.receive(payload)
            self.assertNotEqual(result.returncode, 0)
            self.assertEqual((self.site / 'index.php').read_text(), 'old index')

    def test_invalid_labels_never_update_site(self):
        for branch in ['other/test', 'feature/../escape', 'feature//test', 'feature/test/', 'feature/test\nmaster']:
            self.assertNotEqual(self.receive(archive(), branch).returncode, 0, branch)
        self.assertNotEqual(self.receive(archive(), sha='short').returncode, 0)


if __name__ == '__main__':
    unittest.main()
