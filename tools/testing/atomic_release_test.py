import importlib.util
import io
import json
import os
from pathlib import Path
import sys
import tarfile
import tempfile
import unittest
from unittest import mock

sys.dont_write_bytecode = True
SPEC = importlib.util.spec_from_file_location('atomic_release', str(Path(__file__).parents[1] / 'deploy/atomic-release.py'))
release = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(release)


class ArtifactSafety(unittest.TestCase):
    def setUp(self):
        self.temporary = tempfile.TemporaryDirectory(prefix='hwnix-atomic-test-')
        self.root = Path(self.temporary.name).resolve()
        self.assertEqual(self.root.parent, Path(tempfile.gettempdir()).resolve())

    def tearDown(self):
        self.temporary.cleanup()

    def archive(self, name, symlink=False):
        file = self.root / 'fixture.tgz'
        with tarfile.open(str(file), 'w:gz') as output:
            member = tarfile.TarInfo(name)
            if symlink:
                member.type, member.linkname = tarfile.SYMTYPE, '/tmp/foreign'
                output.addfile(member)
            else:
                member.size = 7
                output.addfile(member, io.BytesIO(b'fixture'))
        return file

    def test_regular_payload_and_digest(self):
        archive = self.archive('public/index.php')
        destination = self.root / 'release'
        destination.mkdir()
        release.unpack(archive, destination)
        self.assertEqual((destination / 'public/index.php').read_text(), 'fixture')
        self.assertEqual(len(release.digest(archive)), 64)

    def test_runtime_state_traversal_and_links_rejected(self):
        for name in ['../outside', '/absolute', '.env', 'storage/app/test', 'public/storage/file', 'bootstrap/cache/config.php']:
            with self.subTest(name=name), self.assertRaises(ValueError):
                release.unpack(self.archive(name), self.root / 'candidate')
        with self.assertRaises(ValueError):
            release.unpack(self.archive('vendor/link', symlink=True), self.root / 'candidate')

    def test_target_scope(self):
        with self.assertRaises(ValueError):
            release.profile('unknown', 'production')
        with self.assertRaises(ValueError):
            release.profile('backend', '../production')
        self.assertEqual(release.profile('backend', 'staging')[1].name, 'staging-api')

    @unittest.skipIf(os.name == 'nt', 'Linux symlinks/atomic rename exercised on isolated SSH fixture')
    def test_failed_health_rolls_back_and_success_keeps_previous(self):
        base = self.root
        (base / 'releases/old').mkdir(parents=True)
        (base / 'releases/new').mkdir()
        old, new = base / 'releases/old', base / 'releases/new'
        (base / 'current').symlink_to(str(old))
        with self.assertRaises(RuntimeError):
            release.switch(base, new, lambda: False)
        self.assertEqual((base / 'current').resolve(), old)
        release.switch(base, new, lambda: True)
        self.assertEqual((base / 'current').resolve(), new)
        self.assertEqual((base / 'previous').resolve(), old)

    @unittest.skipIf(os.name == 'nt', 'Linux managed pointers and shared symlinks')
    def test_retention_preserves_shared_data_legacy_and_modified_releases(self):
        base = self.root
        (base / 'releases').mkdir()
        (base / 'shared/storage').mkdir(parents=True)
        secret = base / 'shared/.env'
        secret.write_text('fixture-only')
        directories = []
        for number in range(6):
            path = base / 'releases' / ('a' * 40 + '-' + str(number) * 12)
            path.mkdir()
            (path / 'code.txt').write_text('fixture')
            (path / 'storage').symlink_to(str(base / 'shared/storage'))
            (path / '.env').symlink_to(str(secret))
            data = {'kind': 'artifact', 'status': 'healthy', 'created': number, 'inventory': release.inventory(path)}
            release.save(path, data)
            directories.append(path)
        legacy = base / 'releases/legacy-fixture'
        legacy.mkdir()
        release.save(legacy, {'kind': 'legacy'})
        (directories[1] / 'customer-created.txt').write_text('must survive')
        (base / 'current').symlink_to(str(directories[5]))
        (base / 'previous').symlink_to(str(directories[4]))
        release.retain(base)
        self.assertFalse(directories[0].exists())
        self.assertFalse(directories[2].exists())
        self.assertTrue(directories[1].exists())
        self.assertTrue(legacy.exists())
        self.assertTrue(directories[3].exists())
        self.assertEqual(secret.read_text(), 'fixture-only')

    @unittest.skipIf(os.name == 'nt', 'Linux one-time conversion rollback')
    def test_bootstrap_failure_restores_physical_root_and_runtime(self):
        self.bootstrap_failure(False)

    @unittest.skipIf(os.name == 'nt', 'Linux interrupted runtime move')
    def test_bootstrap_link_failure_restores_moved_environment(self):
        self.bootstrap_failure(True)

    def bootstrap_failure(self, fail_link):
        spec = importlib.util.spec_from_file_location('provision', str(Path(__file__).parents[1] / 'deploy/provision-production.py'))
        provision = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(provision)
        home = self.root / 'home'
        (home / 'apps').mkdir(parents=True)
        (home / '.hwnix-ops').mkdir()
        (home / '.hwnix-ops/scheduler.lock').write_text('')
        web = home / 'domains/hwnix.com/public_html/bill-api'
        (web / 'storage/framework').mkdir(parents=True)
        (web / 'public').mkdir()
        (web / '.env').write_text('fixture-only')

        def maintenance(root, command, *args):
            path = root / 'storage/framework/down'
            if command == 'down':
                path.write_text('fixture')
            elif path.exists():
                path.unlink()

        symlink = Path.symlink_to
        def create_link(path, target, *args, **kwargs):
            if fail_link and path == web / '.env':
                raise RuntimeError('synthetic symlink failure')
            return symlink(path, target, *args, **kwargs)

        with mock.patch.object(Path, 'symlink_to', create_link), \
                mock.patch.object(provision.pwd, 'getpwuid', return_value=mock.Mock(pw_name='u715355537')), \
                mock.patch.object(provision, 'HOME', home), mock.patch.object(provision, 'run_php', maintenance), \
                mock.patch.object(provision.subprocess, 'run', return_value=mock.Mock(returncode=0, stdout=b'a' * 64)), \
                mock.patch.object(provision, 'probe', side_effect=RuntimeError('synthetic health failure')):
            with self.assertRaises(RuntimeError):
                provision.provision('backend')
        self.assertTrue(web.is_dir())
        self.assertFalse(web.is_symlink())
        self.assertFalse((web / 'storage').is_symlink())
        self.assertFalse((web / '.env').is_symlink())
        self.assertEqual((web / '.env').read_text(), 'fixture-only')
        self.assertFalse((web / 'storage/framework/down').exists())


if __name__ == '__main__':
    unittest.main()
