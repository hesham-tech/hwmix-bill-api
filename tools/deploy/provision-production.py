#!/usr/bin/env python3
"""One-time, reversible conversion of existing production roots. Does not migrate DB."""
import datetime
import fcntl
import hashlib
import json
import os
from pathlib import Path
import pwd
import signal
import subprocess
import sys
import time
import urllib.request

HOME = Path('/home/u715355537')


def run_php(root, *args):
    result = subprocess.run(['php', 'artisan'] + list(args), cwd=str(root), stdout=subprocess.PIPE, stderr=subprocess.PIPE)
    if result.returncode:
        raise RuntimeError('Application maintenance command failed')


def probe(origin, role, revision):
    for _ in range(4):
        try:
            with urllib.request.urlopen(origin + '/deployment-revision.txt?bootstrap=' + revision, timeout=20) as response:
                assert response.status == 200 and response.read(256).decode().strip() == revision
            with urllib.request.urlopen(origin + ('/up' if role == 'backend' else '/') + '?bootstrap=' + revision, timeout=20) as response:
                assert response.status == 200
            return
        except Exception:
            time.sleep(2)
    raise RuntimeError('Bootstrap web verification failed')


def provision(role):
    if role not in ('backend', 'frontend') or pwd.getpwuid(os.getuid()).pw_name != 'u715355537':
        raise ValueError('Unknown role/account')
    app = 'hwnix-bill-production' if role == 'backend' else 'hwnix-frontend-production'
    name = 'bill-api' if role == 'backend' else 'bill'
    base = HOME / 'apps' / app
    web = HOME / 'domains/hwnix.com/public_html' / name
    if web.is_symlink():
        if os.readlink(str(web)) != str(base / 'current'):
            raise ValueError('Unexpected existing web link')
        print('Already provisioned: ' + role)
        return
    if not web.is_dir() or web.resolve() != web or base.exists():
        raise ValueError('Physical root/base preflight rejected')
    original_public = web / 'public' if role == 'backend' else web
    if (original_public / 'deployment-revision.txt').exists() or (web / '.deployment-meta.json').exists():
        raise ValueError('Unrecognized existing deployment metadata')
    if os.stat(str(web)).st_dev != os.stat(str(HOME / 'apps')).st_dev:
        raise ValueError('Atomic rename requires one filesystem')
    # Keep the live scheduler from entering this application's root during conversion.
    scheduler = None
    if role == 'backend':
        path = HOME / '.hwnix-ops/scheduler.lock'
        if not path.is_file():
            raise ValueError('Verified production scheduler lock is missing')
        scheduler = open(str(path), 'a')
        fcntl.flock(scheduler, fcntl.LOCK_EX)
        if (web / 'storage/framework/down').exists() or not (web / '.env').is_file() or (web / '.env').is_symlink() or (web / 'storage').is_symlink():
            raise ValueError('Refusing pre-existing maintenance or unexpected runtime state')
    base.mkdir(mode=0o755)
    (base / 'releases').mkdir(mode=0o755)
    (base / 'incoming').mkdir(mode=0o700)
    (base / 'shared').mkdir(mode=0o755)
    revision = 'legacy-' + datetime.datetime.utcnow().strftime('%Y%m%dT%H%M%S')
    legacy = base / 'releases' / revision
    moved_root = False
    moved = []
    maintenance = False
    with open(str(base / 'deploy.lock'), 'a') as lock:
        fcntl.flock(lock, fcntl.LOCK_EX)
        try:
            if role == 'backend':
                code = '$c=require "bootstrap/cache/config.php";$d=$c["database"]["connections"][$c["database"]["default"]];echo hash("sha256",json_encode([$c["database"]["default"],(string)$d["host"],(string)$d["port"],(string)$d["database"],(string)$d["username"]],JSON_UNESCAPED_SLASHES));'
                result = subprocess.run(['php', '-r', code], cwd=str(web), stdout=subprocess.PIPE, stderr=subprocess.PIPE)
                pin = result.stdout.decode().strip()
                if result.returncode or len(pin) != 64 or any(c not in '0123456789abcdef' for c in pin):
                    raise ValueError('Cached database identity preflight failed')
                identity = base / 'shared/database-identity.sha256'
                identity.write_text(pin + '\n')
                identity.chmod(0o600)
                run_php(web, 'down', '--retry=30')
                maintenance = True
                for item in ('.env', 'storage'):
                    source, target = web / item, base / 'shared' / item
                    os.rename(str(source), str(target))
                    moved.append(item)
                    source.symlink_to(str(target))
                (base / 'shared/.env').chmod(0o600)
            (base / 'current').symlink_to(str(legacy))
            prepared = base / 'web-root.next'
            prepared.symlink_to(str(base / 'current'))
            os.rename(str(web), str(legacy))
            moved_root = True
            os.rename(str(prepared), str(web))
            public = legacy / 'public' if role == 'backend' else legacy
            marker = public / 'deployment-revision.txt'
            if marker.exists():
                raise ValueError('Unrecognized pre-existing revision marker')
            marker.write_text(revision + '\n')
            meta = {'kind': 'legacy', 'status': 'healthy', 'revision': revision, 'created': time.time()}
            if role == 'frontend':
                meta['own_assets'] = [str(p.relative_to(legacy)) for p in (legacy / 'assets').rglob('*') if p.is_file()]
            (legacy / '.deployment-meta.json').write_text(json.dumps(meta) + '\n')
            (base / 'managed.json').write_text(json.dumps({'version': 1, 'role': role, 'environment': 'production'}) + '\n')
            if role == 'backend':
                run_php(legacy, 'up')
                maintenance = False
            probe('https://' + name + '.hwnix.com', role, revision)
            print('Provisioned and healthy: ' + role + '; retained original release ' + revision)
        except BaseException:
            if moved_root:
                if web.is_symlink() and os.readlink(str(web)) == str(base / 'current'):
                    web.unlink()
                if not web.exists():
                    os.rename(str(legacy), str(web))
            if role == 'backend':
                for item in reversed(moved):
                    link = web / item
                    if link.is_symlink() and os.readlink(str(link)) == str(base / 'shared' / item):
                        link.unlink()
                    if not link.exists() and not link.is_symlink():
                        os.rename(str(base / 'shared' / item), str(link))
                    elif not (link.is_file() if item == '.env' else link.is_dir()) or link.is_symlink():
                        raise RuntimeError('Runtime restoration blocked by unexpected path')
                if maintenance or (web / 'storage/framework/down').exists():
                    run_php(web, 'up')
            marker = (web / 'public' if role == 'backend' else web) / 'deployment-revision.txt'
            if marker.is_file() and not marker.is_symlink() and marker.read_text().strip() == revision:
                marker.unlink()
            meta_file = web / '.deployment-meta.json'
            if meta_file.is_file() and json.loads(meta_file.read_text()).get('revision') == revision:
                meta_file.unlink()
            # Preserve forensic state without blocking a clean retry or deleting anything.
            if web.is_dir() and not web.is_symlink():
                os.rename(str(base), str(base.parent / (base.name + '.failed.' + revision)))
            print('Bootstrap failed; original physical root/runtime restored', file=sys.stderr)
            raise
        finally:
            if scheduler:
                scheduler.close()


if __name__ == '__main__':
    def interrupted(signum, frame):
        raise RuntimeError('Provisioning interrupted')
    for name in ('SIGTERM', 'SIGHUP', 'SIGINT'):
        signal.signal(getattr(signal, name), interrupted)
    provision(*sys.argv[1:])
