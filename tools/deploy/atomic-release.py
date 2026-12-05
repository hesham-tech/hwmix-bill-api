#!/usr/bin/env python3
"""Hostinger release activation. Python 3.6+, no third-party dependencies."""
import hashlib
import json
import os
from pathlib import Path
import re
import signal
import shutil
import subprocess
import sys
import tarfile
import time
import urllib.request

HOME = Path('/home/u715355537')


def profile(role, environment):
    if role not in ('backend', 'frontend') or environment not in ('production', 'staging'):
        raise ValueError('Unknown deployment target')
    app = 'hwnix-bill-' if role == 'backend' else 'hwnix-frontend-'
    base = HOME / 'apps' / (app + environment)
    name = ('bill-api' if role == 'backend' else 'bill') if environment == 'production' else ('staging-api' if role == 'backend' else 'staging')
    return base, HOME / 'domains/hwnix.com/public_html' / name, 'https://' + name + '.hwnix.com'


def digest(path):
    result = hashlib.sha256()
    with open(str(path), 'rb') as stream:
        for chunk in iter(lambda: stream.read(1024 * 1024), b''):
            result.update(chunk)
    return result.hexdigest()


def unpack(archive, destination):
    # No runtime state, links, devices or path traversal may enter a release.
    with tarfile.open(str(archive), 'r:gz') as bundle:
        members = bundle.getmembers()
        for member in members:
            name = member.name
            while name.startswith('./'):
                name = name[2:]
            parts = Path(name).parts
            if name.startswith('/') or '\\' in name or '..' in parts or not (member.isfile() or member.isdir()):
                raise ValueError('Unsafe artifact member')
            if parts and (parts[0].startswith('.env') or parts[0] in ('storage', '.git')
                          or tuple(parts[:2]) == ('public', 'storage')
                          or (tuple(parts[:2]) == ('bootstrap', 'cache') and name.endswith('.php'))):
                raise ValueError('Artifact contains runtime state')
        bundle.extractall(str(destination), members=members)


def point(base, name, target):
    if target.parent != base / 'releases' or target.is_symlink() or not target.is_dir():
        raise ValueError('Release target escapes managed directory')
    link = base / name
    if link.exists() and not link.is_symlink():
        raise ValueError('Refusing to replace a physical pointer')
    temporary = base / (name + '.next.' + str(os.getpid()))
    if temporary.exists() or temporary.is_symlink():
        raise ValueError('Unexpected temporary pointer')
    temporary.symlink_to(str(target))
    os.replace(str(temporary), str(link))


def current(base, name='current'):
    link = base / name
    if not link.is_symlink():
        raise ValueError('Expected managed release pointer')
    target = link.resolve()
    if target.parent != base / 'releases' or target.is_symlink():
        raise ValueError('Unexpected release pointer target')
    return target


def metadata(release):
    path = release / '.deployment-meta.json'
    return json.loads(path.read_text()) if path.is_file() else {}


def save(release, data):
    (release / '.deployment-meta.json').write_text(json.dumps(data, sort_keys=True) + '\n')


def get(url):
    request = urllib.request.Request(url, headers={'Cache-Control': 'no-cache', 'User-Agent': 'HWNIX-Release-Health'})
    with urllib.request.urlopen(request, timeout=20) as response:
        if response.geturl().split('/')[2] != url.split('/')[2] or response.status != 200:
            raise ValueError('Health response changed origin/status')
        return response.read(2 * 1024 * 1024).decode('utf-8')


def healthy(role, origin, revision, legacy=False):
    try:
        marker = '/deployment-revision.txt?release=' + revision
        if get(origin + marker).strip() != revision:
            return False
        if role == 'backend':
            if legacy:
                get(origin + '/up?release=' + revision)
            elif json.loads(get(origin + '/_deployment/health?release=' + revision)).get('revision') != revision:
                return False
        else:
            page = get(origin + '/?release=' + revision)
            if not legacy and ('name="deployment-revision" content="' + revision + '"') not in page:
                return False
        return True
    except Exception:
        return False


def switch(base, release, check):
    previous = current(base)
    try:
        point(base, 'current', release)
        if not check():
            raise RuntimeError('New release health check failed')
        point(base, 'previous', previous)
    except BaseException:
        if current(base) == release:
            point(base, 'current', previous)
        raise
    return previous


def inventory(release):
    files, links = {}, {}
    for directory, directories, names in os.walk(str(release), followlinks=False):
        for name in list(directories) + names:
            path = Path(directory) / name
            relative = str(path.relative_to(release))
            if relative == '.deployment-meta.json':
                continue
            if path.is_symlink():
                links[relative] = os.readlink(str(path))
                if name in directories:
                    directories.remove(name)
            elif path.is_file():
                info = path.stat()
                files[relative] = [info.st_size, info.st_mtime_ns]
    return {'files': files, 'links': links}


def retain(base, keep=3):
    protected = {current(base)}
    if (base / 'previous').is_symlink():
        protected.add(current(base, 'previous'))
    releases = []
    for release in (base / 'releases').iterdir():
        if release.is_symlink() or not release.is_dir():
            continue
        data = metadata(release)
        # Legacy directories and failed/unrecognized releases are never auto-deleted.
        if data.get('kind') == 'artifact' and data.get('status') == 'healthy' and re.fullmatch(r'[a-f0-9]{40}-[a-f0-9]{12}', release.name):
            releases.append((data.get('created', 0), release))
    protected.update(release for _, release in sorted(releases, reverse=True)[:keep])
    for _, release in releases:
        if release in protected:
            continue
        if release.resolve().parent != base / 'releases':
            raise ValueError('Refusing cleanup outside releases')
        for state in (release / '.env', release / 'storage', release / 'public/storage'):
            if state.exists() and not state.is_symlink():
                raise ValueError('Refusing cleanup of physical runtime state')
        if metadata(release).get('inventory') != inventory(release):
            print('WARNING: modified release preserved for manual inspection: ' + release.name, file=sys.stderr)
            continue
        shutil.rmtree(str(release))  # rmtree removes links without following shared state.


def activate(role, environment, revision, checksum):
    import fcntl
    import pwd
    if not re.fullmatch(r'[a-f0-9]{40}', revision) or not re.fullmatch(r'[a-f0-9]{64}', checksum):
        raise ValueError('Invalid revision or checksum')
    base, web, origin = profile(role, environment)
    if pwd.getpwuid(os.getuid()).pw_name != 'u715355537' or base.resolve() != base:
        raise ValueError('Unexpected account/base')
    if not web.is_symlink() or os.readlink(str(web)) != str(base / 'current'):
        raise ValueError('Production/staging must be provisioned before activation')
    if (base / 'releases').resolve() != base / 'releases':
        raise ValueError('Unexpected releases directory')
    with open(str(base / 'deploy.lock'), 'a') as lock:
        fcntl.flock(lock, fcntl.LOCK_EX)
        archive = base / 'incoming' / (revision + '.tgz')
        if archive.is_symlink() or archive.resolve().parent != base / 'incoming' or digest(archive) != checksum:
            raise ValueError('Artifact checksum/path mismatch')
        release = base / 'releases' / (revision + '-' + checksum[:12])
        if release == current(base) and healthy(role, origin, revision):
            print('Already active and healthy: ' + revision)
            return
        if release.exists() or release.is_symlink():
            raise ValueError('Immutable release already exists; inspect failed attempt before retry')
        release.mkdir()
        data = {'kind': 'artifact', 'revision': revision, 'artifact_sha256': checksum, 'created': time.time(), 'status': 'preparing'}
        save(release, data)
        try:
            unpack(archive, release)
            if role == 'backend':
                for name in ('.env', 'storage'):
                    target = base / 'shared' / name
                    if target.resolve() != target or not target.exists():
                        raise ValueError('Missing private shared state')
                    (release / name).symlink_to(str(target))
                (release / 'bootstrap/cache').mkdir(parents=True, exist_ok=True)
                subprocess.check_call(['php', 'tools/deploy/runtime-guard.php', environment, 'prepare'], cwd=str(release))
                (release / 'public/storage').symlink_to(str(base / 'shared/storage/app/public'))
                public = release / 'public'
            else:
                public = release
                if not (public / '.htaccess').is_file():
                    raise ValueError('Missing frontend routing configuration')
                index = public / 'index.html'
                html = index.read_text()
                if '</head>' not in html:
                    raise ValueError('Invalid frontend entrypoint')
                index.write_text(html.replace('</head>', '<meta name="deployment-revision" content="' + revision + '"></head>', 1))
                for suffix in ('.gz', '.br'):
                    compressed = public / ('index.html' + suffix)
                    if compressed.is_file():
                        compressed.unlink()
                data['own_assets'] = [str(p.relative_to(public)) for p in (public / 'assets').rglob('*') if p.is_file()]
                # Preserve chunks for tabs opened on the two previous versions, without infinite accumulation.
                for pointer in ('current', 'previous'):
                    if not (base / pointer).is_symlink():
                        continue
                    old = current(base, pointer)
                    for name in metadata(old).get('own_assets', []):
                        parts = Path(name).parts
                        if not parts or parts[0] != 'assets' or '..' in parts:
                            raise ValueError('Invalid retained asset path')
                        source, destination = old / name, release / name
                        if not destination.exists() and source.is_file() and not source.is_symlink():
                            destination.parent.mkdir(parents=True, exist_ok=True)
                            shutil.copy2(str(source), str(destination))
            (release / '.release-revision').write_text(revision + '\n')
            (public / 'deployment-revision.txt').write_text(revision + '\n')
            def check():
                for _ in range(4):
                    if healthy(role, origin, revision):
                        return True
                    time.sleep(3)
                return False
            switch(base, release, check)
            data['status'] = 'healthy'
            data['inventory'] = inventory(release)
            save(release, data)
            try:
                retain(base)
            except Exception:
                print('WARNING: retention requires inspection; healthy release preserved', file=sys.stderr)
            print('Activated healthy ' + role + ' ' + environment + ' revision ' + revision)
        except BaseException:
            data['status'] = 'failed'
            save(release, data)
            raise


def rollback(role, environment):
    import fcntl
    import pwd
    base, web, origin = profile(role, environment)
    if pwd.getpwuid(os.getuid()).pw_name != 'u715355537' or base.resolve() != base or not web.is_symlink() or os.readlink(str(web)) != str(base / 'current'):
        raise ValueError('Unexpected rollback target')
    with open(str(base / 'deploy.lock'), 'a') as lock:
        fcntl.flock(lock, fcntl.LOCK_EX)
        target = current(base, 'previous')
        data = metadata(target)
        if not data.get('revision'):
            raise ValueError('Previous release metadata missing')
        switch(base, target, lambda: healthy(role, origin, data['revision'], data.get('kind') == 'legacy'))
        print('Restored previous code; database migrations were not reversed.')


if __name__ == '__main__':
    try:
        def interrupted(signum, frame):
            raise RuntimeError('Deployment interrupted')
        for name in ('SIGTERM', 'SIGHUP', 'SIGINT'):
            signal.signal(getattr(signal, name), interrupted)
        if sys.argv[1:2] == ['rollback']:
            rollback(*sys.argv[2:])
        else:
            activate(*sys.argv[1:])
    except Exception as error:
        print('Atomic deployment failed: ' + str(error), file=sys.stderr)
        sys.exit(1)
