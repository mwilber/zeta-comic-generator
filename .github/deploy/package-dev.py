#!/usr/bin/env python3
"""Package tracked runtime files from the requested commit with git archive."""
import os
from pathlib import PurePosixPath
import re
import subprocess
import sys


def include(path):
    parts = PurePosixPath(path).parts
    if any(part.startswith('.') and part != '.htaccess' for part in parts):
        return False
    if any(part in ('vendor', 'docs', 'tests') for part in parts):
        return False
    if path.endswith(('.md', '.sql')):
        return False
    if parts[0] in ('admin', 'backup') or path == 'deployed.txt':
        return False
    return not any(path == prefix or path.startswith(prefix + '/') for prefix in (
        'api/includes/key.php', 'api/comicpromoter/tmp', 'scripts/server',
        'assets/backgrounds', 'assets/backgrounds-full', 'assets/thumbnails',
    ))


def main():
    sha, output = sys.argv[1:]
    if not re.fullmatch(r'[0-9a-f]{40}', sha):
        raise SystemExit('Expected a full commit SHA')
    paths = subprocess.check_output(['git', 'ls-tree', '-rz', '--name-only', sha])
    selected = [os.fsdecode(p) for p in paths.split(b'\0') if p and include(os.fsdecode(p))]
    if not {'index.php', 'api/index.php'}.issubset(selected):
        raise SystemExit('Missing application entry points')
    subprocess.run(['git', 'archive', '--format=tar.gz', '-o', output, sha, '--',
                    *(':(literal)' + path for path in selected)], check=True)


if __name__ == '__main__':
    main()
