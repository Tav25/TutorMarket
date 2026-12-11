"""Exercise real Git histories and PowerShell; Docker commands use a local test double."""
import os
from pathlib import Path
import shutil
import subprocess
import tempfile
import unittest

PWSH = os.environ.get('MV_TEST_PWSH', 'pwsh')
SOURCE = Path(__file__).resolve().parents[2] / 'scripts' / 'sync.ps1'

class SyncTests(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory(prefix='marlevox-sync-')
        self.root = Path(self.tmp.name)
        self.remote = self.root / 'remote.git'
        self.author = self.root / 'author'
        self.clone = self.root / 'local'
        self.state = self.root / 'state'
        self.state.mkdir()
        self.bin = self.root / 'bin'
        self.bin.mkdir()
        self.env = dict(os.environ, PATH=str(self.bin) + os.pathsep + os.environ['PATH'], MV_SYNC_TEST_STATE=str(self.state))
        self.git(self.root, 'init', '--bare', str(self.remote))
        self.git(self.root, 'clone', str(self.remote), str(self.author))
        self.identity(self.author)
        self.git(self.author, 'checkout', '-b', 'marlevox')
        (self.author / 'scripts').mkdir()
        shutil.copyfile(SOURCE, self.author / 'scripts' / 'sync.ps1')
        (self.author / 'app.txt').write_text('initial')
        self.git(self.author, 'add', '.')
        self.git(self.author, 'commit', '-m', 'initial')
        self.git(self.author, 'push', 'origin', 'marlevox')
        self.git(self.root, 'clone', '--branch', 'marlevox', str(self.remote), str(self.clone))
        self.identity(self.clone)
        (self.bin / 'docker').write_text('''#!/bin/sh
set -eu
printf '%s\\n' "$*" >> "$MV_SYNC_TEST_STATE/calls"
if [ -f "$MV_SYNC_TEST_STATE/unavailable" ]; then exit 1; fi
if [ "$*" = 'compose ps --status running -q wordpress' ]; then
    if [ -f "$MV_SYNC_TEST_STATE/running" ]; then echo wordpress-test; fi
elif [ "$*" = 'compose restart wordpress' ]; then
    if [ -f "$MV_SYNC_TEST_STATE/restart-fail" ]; then exit 1; fi
else exit 9
fi
''')
        (self.bin / 'docker').chmod(0o755)
        (self.state / 'running').touch()

    def tearDown(self):
        self.tmp.cleanup()

    def git(self, cwd, *args):
        result = subprocess.run(['git', *args], cwd=cwd, text=True, capture_output=True)
        self.assertEqual(result.returncode, 0, result.stderr)
        return result.stdout.strip()

    def identity(self, cwd):
        self.git(cwd, 'config', 'user.name', 'Deployment fixture')
        self.git(cwd, 'config', 'user.email', 'deployment@example.invalid')

    def advance(self):
        (self.author / 'app.txt').write_text('updated')
        self.git(self.author, 'commit', '-am', 'update')
        self.git(self.author, 'push', 'origin', 'marlevox')
        return self.git(self.author, 'rev-parse', 'HEAD')

    def sync(self):
        return subprocess.run([PWSH, '-NoProfile', '-File', str(self.clone / 'scripts' / 'sync.ps1')], env=self.env, text=True, capture_output=True, timeout=30)

    def marker(self):
        return self.clone / '.git' / 'marlevox-restart-needed'

    def test_clean_update_and_repeat(self):
        target = self.advance()
        result = self.sync()
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual(self.git(self.clone, 'rev-parse', 'HEAD'), target)
        self.assertEqual((self.clone / 'app.txt').read_text(), 'updated')
        self.assertFalse(self.marker().exists())
        self.assertEqual(self.sync().returncode, 0)
        self.assertEqual((self.state / 'calls').read_text().count('compose restart wordpress'), 1)

    def test_dirty_worktree_is_preserved(self):
        initial = self.git(self.clone, 'rev-parse', 'HEAD')
        self.advance()
        (self.clone / 'app.txt').write_text('my local work')
        result = self.sync()
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual((self.clone / 'app.txt').read_text(), 'my local work')
        self.assertEqual(self.git(self.clone, 'rev-parse', 'HEAD'), initial)
        self.assertFalse((self.state / 'calls').exists())

    def test_wrong_branch_is_preserved(self):
        self.advance()
        self.git(self.clone, 'checkout', '-b', 'local-feature')
        result = self.sync()
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(self.git(self.clone, 'branch', '--show-current'), 'local-feature')
        self.assertEqual((self.clone / 'app.txt').read_text(), 'initial')

    def test_local_commits_are_not_pushed(self):
        remote = self.git(self.author, 'rev-parse', 'HEAD')
        (self.clone / 'app.txt').write_text('local commit')
        self.git(self.clone, 'commit', '-am', 'local')
        head = self.git(self.clone, 'rev-parse', 'HEAD')
        result = self.sync()
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(self.git(self.clone, 'rev-parse', 'HEAD'), head)
        self.assertEqual(self.git(self.remote, 'rev-parse', 'marlevox'), remote)

    def test_diverged_histories_are_not_merged(self):
        self.advance()
        (self.clone / 'app.txt').write_text('conflicting local commit')
        self.git(self.clone, 'commit', '-am', 'local divergence')
        head = self.git(self.clone, 'rev-parse', 'HEAD')
        result = self.sync()
        self.assertNotEqual(result.returncode, 0)
        self.assertEqual(self.git(self.clone, 'rev-parse', 'HEAD'), head)
        self.assertEqual((self.clone / 'app.txt').read_text(), 'conflicting local commit')
        self.assertFalse(self.marker().exists())

    def test_failed_restart_is_retried_after_code_already_updated(self):
        target = self.advance()
        (self.state / 'restart-fail').touch()
        result = self.sync()
        self.assertNotEqual(result.returncode, 0)
        self.assertEqual(self.git(self.clone, 'rev-parse', 'HEAD'), target)
        self.assertTrue(self.marker().exists())
        (self.state / 'restart-fail').unlink()
        result = self.sync()
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertFalse(self.marker().exists())
        self.assertEqual((self.state / 'calls').read_text().count('compose restart wordpress'), 2)

    def test_stopped_site_is_not_started(self):
        self.advance()
        (self.state / 'running').unlink()
        result = self.sync()
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual((self.clone / 'app.txt').read_text(), 'updated')
        self.assertNotIn('compose restart wordpress', (self.state / 'calls').read_text())
        self.assertFalse(self.marker().exists())

    def test_unavailable_docker_preserves_restart_marker(self):
        self.advance()
        (self.state / 'unavailable').touch()
        self.assertNotEqual(self.sync().returncode, 0)
        self.assertTrue(self.marker().exists())
        (self.state / 'unavailable').unlink()
        result = self.sync()
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertFalse(self.marker().exists())

if __name__ == '__main__':
    unittest.main(verbosity=2)
