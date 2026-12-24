#!/usr/bin/env python3

import fcntl
import hashlib
import json
import os
import re
import shlex
import subprocess
import tempfile
from pathlib import Path


STATE = Path.home() / '.htl-updates'
REPOSITORY = STATE / 'release.git'
DESTINATION = Path.home() / 'public_html/plugin-updates/htl-shop-tools'
GIT = '/usr/local/cpanel/3rdparty/lib/path-bin/git'
REMOTE = 'ssh://git@ssh.github.com:443/tamarLevanoni/htl-shop-tools.git'
PUBLIC_URL = 'https://th-lod.org/plugin-updates/htl-shop-tools/'
LIMIT = 20 * 1024 * 1024


def version_number(version):
    if not isinstance(version, str) or not re.fullmatch(r'[0-9]+\.[0-9]+\.[0-9]+', version):
        raise ValueError('Invalid plugin version.')
    return tuple(map(int, version.split('.')))


def atomic_write(path, data):
    with tempfile.NamedTemporaryFile(dir=str(path.parent), prefix='.htl-', delete=False) as handle:
        temporary = Path(handle.name)
        try:
            handle.write(data)
            handle.flush()
            os.fsync(handle.fileno())
            os.chmod(str(temporary), 0o644)
            os.replace(str(temporary), str(path))
        finally:
            if temporary.exists():
                temporary.unlink()


def sync():
    ssh = ['/bin/ssh', '-i', str(STATE / 'github-read'), '-o', 'IdentitiesOnly=yes',
           '-o', 'StrictHostKeyChecking=yes', '-o', 'UserKnownHostsFile=' + str(STATE / 'known_hosts'),
           '-o', 'BatchMode=yes', '-o', 'ConnectTimeout=15']
    environment = dict(os.environ, GIT_SSH_COMMAND=' '.join(map(shlex.quote, ssh)))
    repository = [GIT, '--git-dir', str(REPOSITORY)]
    if not (REPOSITORY / 'HEAD').is_file():
        subprocess.check_call([GIT, 'init', '--bare', '--quiet', str(REPOSITORY)])
    subprocess.check_call(repository + ['fetch', '--quiet', '--depth=1', '--no-tags', REMOTE, 'refs/heads/published'],
                          env=environment, timeout=55)

    data = subprocess.check_output(repository + ['show', 'FETCH_HEAD:manifest.json'])
    manifest = json.loads(data)
    version = manifest['version']
    candidate = version_number(version)
    name = 'htl-shop-tools-{}.zip'.format(version)
    if manifest['package'] != PUBLIC_URL + name:
        raise ValueError('Unexpected package URL.')

    target = DESTINATION / name
    current = DESTINATION / 'manifest.json'
    if current.is_file():
        existing = json.loads(current.read_bytes())
        if version_number(existing['version']) > candidate:
            raise ValueError('Refusing to replace a newer published release.')
        if existing['version'] == version and existing != manifest:
            raise ValueError('Refusing to change an already published version.')

    blob = 'FETCH_HEAD:' + name
    size = int(subprocess.check_output(repository + ['cat-file', '-s', blob]))
    if not 0 < size < LIMIT:
        raise ValueError('The package exceeds the updater size limit.')
    package = subprocess.check_output(repository + ['show', blob])
    if hashlib.sha256(package).hexdigest() != manifest['sha256']:
        raise ValueError('Package checksum differs from the manifest.')

    if target.is_file():
        if target.read_bytes() != package:
            raise ValueError('An existing package has different contents.')
    else:
        atomic_write(target, package)
    if not current.is_file() or current.read_bytes() != data:
        atomic_write(current, data)
    print('Published {} to {}'.format(version, PUBLIC_URL))


if __name__ == '__main__':
    with (STATE / 'publish.lock').open('a') as lock:
        fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        sync()
