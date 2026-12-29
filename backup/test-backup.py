#!/usr/bin/env python3
"""Isolated integration checks; never uses project credentials or real services."""
import os
import pathlib
import shutil
import subprocess
import tempfile
import unittest
import zipfile

HERE = pathlib.Path(__file__).resolve().parent


class BackupTests(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory(prefix='zcg-test-')
        self.addCleanup(self.temp.cleanup)
        self.root = pathlib.Path(self.temp.name)
        self.site = self.root / 'site with spaces'
        self.out = self.root / 'private'
        for folder in ['api/includes', 'vendor', 'assets/backgrounds', 'backup', '.git']:
            (self.site / folder).mkdir(parents=True)
        (self.site / 'api/includes/key.php').write_text('''<?php
define('DB_HOST', 'localhost'); define('DB_USER', 'fixture');
define('DB_NAME', 'fixture_db'); define('DB_PASS', "quote\\\" slash\\\\ tab\\t line\\n");
define('AWS_ACCESS_KEY', 'fixture'); define('AWS_SECRET_KEY', 'fixture');
define('AWS_REGION', 'us-east-2'); define('BUCKET_NAME', 'fixture');
''')
        (self.site / 'vendor/autoload.php').write_text('''<?php
namespace Aws\\S3;
class S3Client {
    public function __construct($options) {}
    public function getPaginator($operation, $options) {
        $p = $options['Prefix'];
        if (getenv('TEST_FAIL') === 'list') throw new \\RuntimeException('SECRET');
        return [['Contents' => [['Key' => $p . 'shared.png', 'Size' => 3]]],
                ['Contents' => [['Key' => $p . '.hidden', 'Size' => 3]]]];
    }
    public function getObject($options) {
        if (getenv('TEST_FAIL') === 'download') throw new \\RuntimeException('SECRET');
        file_put_contents($options['SaveAs'], 's3!');
    }
}
''')
        (self.site / 'assets/backgrounds/shared.png').write_text('stale')
        (self.site / 'assets/backgrounds/local.png').write_text('local')
        (self.site / 'backup/excluded').write_text('excluded')
        (self.site / '.git/excluded').write_text('excluded')
        self.dump = self.root / 'mysqldump'
        self.dump.write_text('''#!/bin/bash
set -eu
[[ "$1" = --defaults-file=* ]]
[[ -f "${1#*=}" ]]
for option in "$@"; do
  if [[ "$option" = --events && "${TEST_FAIL:-}" = events ]]; then
    echo "mysqldump: Couldn't execute SHOW EVENTS: Access denied SECRET" >&2
    exit 2
  fi
done
if [[ "${BACKUP_DB_EVENTS:-0}" = 1 ]]; then
  [[ " $* " = *' --events '* ]]
else
  [[ " $* " = *' --skip-events '* ]]
fi
if [[ "${BACKUP_DB_ROUTINES:-0}" = 1 ]]; then
  [[ " $* " = *' --routines '* ]]
else
  [[ " $* " = *' --skip-routines '* ]]
fi
if [[ "${TEST_FAIL:-}" = dump ]]; then
  echo 'mysqldump: Got error: 1045: Access denied SECRET' >&2
  exit 1
fi
printf '%s\\n' '-- fixture SQL' '-- Dump completed on fixture'
''')
        self.dump.chmod(0o700)
        self.env = dict(os.environ, SOURCE_DIR=str(self.site), OUT_DIR=str(self.out),
                        MYSQLDUMP_BIN=str(self.dump), SITE='fixture')

    def run_backup(self, *args):
        return subprocess.run([str(HERE / 'backup.sh'), *args], cwd='/',
                              env=self.env, text=True, capture_output=True)

    def test_success_and_merge(self):
        # Materialize source links; S3 must not write into their live targets.
        external = self.root / 'live-thumbnails'
        external.mkdir()
        (external / 'shared.png').write_text('live')
        (self.site / 'assets/thumbnails').symlink_to(external, target_is_directory=True)
        result = self.run_backup()
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual((external / 'shared.png').read_text(), 'live')
        archives = list(self.out.glob('*.zip'))
        self.assertEqual(len(archives), 1)
        self.assertEqual(archives[0].stat().st_mode & 0o777, 0o600)
        with zipfile.ZipFile(archives[0]) as archive:
            names = archive.namelist()
            prefix = names[0].split('/')[0] + '/'
            for folder in ['backgrounds', 'backgrounds-full', 'thumbnails']:
                self.assertEqual(archive.read(prefix + f'assets/{folder}/shared.png'), b's3!')
                self.assertEqual(archive.read(prefix + f'assets/{folder}/.hidden'), b's3!')
            self.assertEqual(archive.read(prefix + 'assets/backgrounds/local.png'), b'local')
            self.assertTrue(any(name.endswith('_backup.sql') for name in names))
            self.assertFalse(any('/backup/' in n or '/vendor/' in n or '/.git/' in n for n in names))
        self.assertEqual(list(self.out.iterdir()), archives)

    def test_failure_cleanup(self):
        for mode in ['dump', 'list', 'download']:
            with self.subTest(mode=mode):
                self.env['TEST_FAIL'] = mode
                result = self.run_backup()
                self.assertNotEqual(result.returncode, 0)
                self.assertNotIn('SECRET', result.stdout + result.stderr)
                if mode == 'dump':
                    self.assertIn('exit status 1; MySQL error 1045', result.stderr)
                    self.assertIn('database access or privilege denied', result.stderr)
                self.assertEqual(list(self.out.iterdir()), [])

    def test_database_only_check(self):
        # S3 and site copy must not run for a database-only check.
        self.env['TEST_FAIL'] = 'list'
        (self.site / 'broken-link').symlink_to('nonexistent')
        result = self.run_backup('--check-db')
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertIn('Database dump check completed', result.stdout)
        self.assertEqual(list(self.out.iterdir()), [])

    def test_optional_database_program_exports(self):
        self.env['TEST_FAIL'] = 'events'
        result = self.run_backup('--check-db')
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertIn('events=excluded; routines=excluded', result.stdout)
        self.env['BACKUP_DB_EVENTS'] = '1'
        result = self.run_backup('--check-db')
        self.assertNotEqual(result.returncode, 0)
        self.assertIn('mentions events', result.stderr)
        self.assertNotIn('SECRET', result.stderr)
        self.assertEqual(list(self.out.iterdir()), [])
        self.env['TEST_FAIL'] = ''
        self.env['BACKUP_DB_ROUTINES'] = '1'
        result = self.run_backup('--check-db')
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertIn('events=included; routines=included', result.stdout)

    def test_dreamhost_recursive_diagnostics_excluded(self):
        diagnostics = self.site / '.dh-diag'
        diagnostics.mkdir()
        (diagnostics / 'diag').symlink_to('.', target_is_directory=True)
        result = self.run_backup()
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        with zipfile.ZipFile(next(self.out.glob('*.zip'))) as archive:
            self.assertFalse(any('/.dh-diag' in name for name in archive.namelist()))
        self.assertTrue((diagnostics / 'diag').is_symlink())

    def test_lock_and_dry_run(self):
        result = self.run_backup('--dry-run')
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertFalse(self.out.exists())
        self.out.mkdir()
        lock = self.out / '.zcg-backup.lock'
        lock.mkdir()
        result = self.run_backup()
        self.assertNotEqual(result.returncode, 0)
        self.assertTrue(lock.exists())

    def test_output_under_source_rejected(self):
        self.env['OUT_DIR'] = str(self.site / 'backup/output')
        result = self.run_backup()
        self.assertNotEqual(result.returncode, 0)
        self.assertIn('outside the site root', result.stderr)

    def test_mysql_option_escaping(self):
        client = shutil.which('mysqldump')
        if not client:
            self.skipTest('real client not available for option parsing check')
        config = self.root / 'mysql.cnf'
        result = subprocess.run(['php', str(HERE / 'backup-db.php'), str(self.site), str(config)],
                                capture_output=True)
        self.assertEqual(result.returncode, 0)
        self.assertEqual(config.stat().st_mode & 0o777, 0o600)
        parsed = subprocess.run([client, '--defaults-file=' + str(config), '--print-defaults'],
                                capture_output=True, text=True)
        self.assertEqual(parsed.returncode, 0)
        self.assertIn(r'password="quote\" slash\\ tab\t line\n"', config.read_text())
        self.assertIn('--host=localhost', parsed.stdout)
        self.assertIn('--user=fixture', parsed.stdout)


if __name__ == '__main__':
    unittest.main()
