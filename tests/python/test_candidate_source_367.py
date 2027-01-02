"""Native, offline controls. Synthetic installed files are never imported."""
import csv
import importlib.util
import io
import json
import marshal
import os
from pathlib import Path
import subprocess
import sys
import tempfile
import unittest
import zipfile
import base64
import hashlib
import py_compile
from unittest.mock import patch


def approved_tooling_site():
    # Ubuntu's distro pip can live in dist-packages rather than sysconfig's
    # purelib. Discover the configured system tool before touching any candidate;
    # the proof subprocess still uses -I -S and only this explicit tooling path.
    result = subprocess.run([sys.executable, '-I', '-B', '-c',
        'import importlib.util,pathlib; p=importlib.util.find_spec("pip"); '
        'assert p is not None and p.origin; print(pathlib.Path(p.origin).resolve().parent.parent)'],
        check=True, capture_output=True, text=True)
    return Path(result.stdout.strip()).resolve(strict=True)

ROOT = Path(__file__).resolve().parents[2]
spec = importlib.util.spec_from_file_location('candidate_source', ROOT / 'lanes/python/verify_candidate_source.py')
proof = importlib.util.module_from_spec(spec)
spec.loader.exec_module(proof)


class InstalledSource(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory(prefix='source-367-')
        self.root = Path(self.temp.name).resolve()
        self.repo = self.root / 'repo'
        self.repo.mkdir()
        (self.repo / 'src/review_package').mkdir(parents=True)
        (self.repo / 'src/review_package/__init__.py').write_bytes(b'VALUE = 1\n')
        (self.repo / 'pyproject.toml').write_text('[project]\nname = "review-package"\nversion = "1.0"\n[project.scripts]\nreview = "review_package:main"\n', encoding='utf-8')
        env = {k: v for k, v in os.environ.items() if not k.upper().startswith('GIT_')}
        subprocess.run(['git', 'init', '-q', str(self.repo)], env=env, check=True, capture_output=True)
        self.git_env = env
        self.git('config', 'core.autocrlf', 'false')
        self.git('add', '.')
        self.git('-c', 'user.name=Fixture', '-c', 'user.email=fixture@example.invalid', 'commit', '-qm', 'Owned source fixture')
        self.commit = self.git('rev-parse', 'HEAD').decode().strip()
        self.venv = self.root / 'venv'
        self.site = self.venv / 'Lib/site-packages'
        self.metadata = self.site / 'review_package-1.0.dist-info'
        self.metadata.mkdir(parents=True)
        self.installed = self.site / 'review_package/__init__.py'
        self.installed.parent.mkdir()
        self.installed.write_bytes(b'VALUE = 1\n')
        (self.metadata / 'METADATA').write_text('Name: review-package\nVersion: 1.0\n', encoding='utf-8')
        (self.metadata / 'direct_url.json').write_text(json.dumps({'url': 'https://github.com/Particle-Academy/review-package', 'vcs_info': {'vcs': 'git', 'commit_id': self.commit}}), encoding='utf-8')
        (self.metadata / 'entry_points.txt').write_text('[console_scripts]\nreview = review_package:main\n', encoding='utf-8')
        self.scripts = self.venv / 'Scripts'
        self.scripts.mkdir()
        self.launcher = self.scripts / 'review.exe'
        self.launcher.write_bytes(b'WRONG LAUNCHER THAT MUST NOT EARN PROOF')
        self.record(['review_package/__init__.py', '../../Scripts/review.exe'])
        def local_git(arguments, phase):
            if arguments[0] == 'clone':
                arguments = [*arguments[:-2], str(self.repo), arguments[-1]]
            result = subprocess.run(['git', *arguments], env=self.git_env, capture_output=True)
            if result.returncode:
                raise RuntimeError('Git fixture failed: ' + result.stderr.decode(errors='replace'))
            return result.stdout
        self.git_patch = patch.object(proof, 'checked_git', local_git)
        self.git_patch.start()
        self.expected = self.root / 'expected-launchers'
        self.plan = proof.prepare(str(self.venv), 'review-package', 'review-package', self.commit,
                                  str(self.root / 'prepare.git'), str(self.expected),
                                  executable=sys.executable, tooling_site=approved_tooling_site())
        # Make the negative control differ in content alone on both platforms,
        # rather than passing because POSIX uses a different launcher filename.
        filename = next(iter(self.plan['launchers']))
        if self.launcher.name != filename:
            renamed = self.launcher.with_name(filename)
            self.launcher.rename(renamed)
            self.launcher = renamed
        self.launcher.chmod(self.plan['launchers'][filename]['mode'])
        self.record(['review_package/__init__.py', '../../Scripts/' + filename])

    def tearDown(self):
        self.git_patch.stop()
        # Bare Git objects are read-only on Windows. These paths are all ours.
        for path in self.root.rglob('*'):
            if path.is_file() and not path.is_symlink():
                path.chmod(0o700)
        self.temp.cleanup()

    def git(self, *args):
        return subprocess.run(['git', '--git-dir=' + str(self.repo / '.git'), '--work-tree=' + str(self.repo), *args], env=self.git_env, check=True, capture_output=True).stdout

    def record(self, names):
        buffer = io.StringIO()
        csv.writer(buffer, lineterminator='\n').writerows((name, '', '') for name in names)
        (self.metadata / 'RECORD').write_text(buffer.getvalue(), encoding='utf-8')

    def test_a_source_is_the_public_repo_or_a_checkout_of_the_same_name(self):
        self.assertEqual('https://github.com/Particle-Academy/review-package', proof.origin_of('review-package', None))
        self.assertEqual('file:///C:/repos/review-package', proof.origin_of('review-package', 'file:///C:/repos/review-package'))
        for origin in ('https://example.com/review-package', 'file:///C:/repos/other', 'file:///C:/repos/review-package?x', 'C:/repos/review-package', ''):
            with self.assertRaisesRegex(RuntimeError, 'Invalid Python source origin'):
                proof.origin_of('review-package', origin)
        with self.assertRaisesRegex(RuntimeError, 'does not identify the selected repository'):
            proof.verify(str(self.venv), 'review-package', 'review-package', self.commit, self.plan, 'file:///C:/repos/review-package')

    def verify(self):
        return proof.verify(str(self.venv), 'review-package', 'review-package', self.commit, self.plan)

    def right_launcher(self):
        # On Linux the same control uses POSIX scripts rather than an .exe.
        self.launcher.unlink()
        filename = next(iter(self.plan['launchers']))
        self.launcher = self.scripts / filename
        self.launcher.write_bytes((self.expected / filename).read_bytes())
        self.launcher.chmod(self.plan['launchers'][filename]['mode'])
        self.record(['review_package/__init__.py', '../../Scripts/' + filename])

    def test_wrong_launcher_bytes_are_refused_not_merely_fingerprinted(self):
        with self.assertRaisesRegex(RuntimeError, 'launcher'):
            self.verify()

    def test_line_ending_conversion_is_refused_against_raw_git(self):
        self.installed.write_bytes(b'VALUE = 1\r\n')
        with self.assertRaisesRegex(RuntimeError, 'source bytes differ'):
            self.verify()

    def test_raw_source_and_independent_launcher_match(self):
        self.right_launcher()
        report = self.verify()
        self.assertEqual(self.commit, report['commit'])
        self.assertEqual('src/review_package/__init__.py', report['files'][0]['git_path'])
        self.assertEqual(1, len(report['launchers']))
        self.assertFalse((self.root / 'prepare.git').exists())

    def test_wrong_repository_metadata_is_refused_even_at_the_right_commit(self):
        self.right_launcher()
        path = self.metadata / 'direct_url.json'
        data = json.loads(path.read_text())
        data['url'] = 'https://github.com/Particle-Academy/different-package'
        path.write_text(json.dumps(data))
        with self.assertRaisesRegex(RuntimeError, 'repository and commit'):
            self.verify()

    def test_a_stale_cached_source_file_is_refused(self):
        self.right_launcher()
        self.installed.write_bytes(b'VALUE = 2\n')
        with self.assertRaisesRegex(RuntimeError, 'source bytes differ'):
            self.verify()

    def test_an_unrecorded_source_file_is_not_invisible(self):
        self.right_launcher()
        (self.installed.parent / 'unrecorded.py').write_bytes(b'UNVERIFIED = True\n')
        with self.assertRaisesRegex(RuntimeError, 'Unrecorded file'):
            self.verify()

    def test_correct_bytecode_is_checked_without_executing_it(self):
        self.right_launcher()
        py_compile.compile(str(self.installed), doraise=True)
        self.assertEqual(1, self.verify()['bytecode_files'])

    def test_wrong_bytecode_payload_with_a_valid_header_is_refused(self):
        self.right_launcher()
        cache = Path(py_compile.compile(str(self.installed), doraise=True))
        cache.write_bytes(cache.read_bytes()[:16] + marshal.dumps(compile('VALUE = 9\n', str(self.installed), 'exec')))
        with self.assertRaisesRegex(RuntimeError, 'bytecode differs'):
            self.verify()

    def test_a_probe_does_not_execute_site_pth_or_candidate_code(self):
        self.right_launcher()
        canary = self.root / 'must-not-exist'
        (self.site / 'canary.pth').write_text('import pathlib; pathlib.Path(' + repr(str(canary)) + ').touch()\n')
        self.verify()
        self.assertFalse(canary.exists())

    def test_duplicate_record_ownership_refuses(self):
        self.right_launcher()
        with (self.metadata / 'RECORD').open('a') as file:
            file.write('review_package/__init__.py,,\n')
        with self.assertRaisesRegex(RuntimeError, 'ambiguous ownership'):
            self.verify()

    def test_native_pip_launcher_matches_the_preinstall_template(self):
        actual = self.root / 'native-venv'
        subprocess.run([sys.executable, '-I', '-B', '-m', 'venv', str(actual)], check=True, capture_output=True)
        python = actual / ('Scripts/python.exe' if os.name == 'nt' else 'bin/python')
        _, site = proof.site_directory(actual)
        expected = self.root / 'native-expected'
        plan = proof.prepare(str(actual), 'review-package', 'review-package', self.commit,
                             str(self.root / 'native.git'), str(expected), executable=str(python), tooling_site=site)
        wheel = self.root / 'review_package-1.0-py3-none-any.whl'
        entries = {
            'review_package/__init__.py': self.installed.read_bytes(),
            'review_package-1.0.dist-info/METADATA': b'Metadata-Version: 2.1\nName: review-package\nVersion: 1.0\n',
            'review_package-1.0.dist-info/WHEEL': b'Wheel-Version: 1.0\nGenerator: owned-fixture\nRoot-Is-Purelib: true\nTag: py3-none-any\n',
            'review_package-1.0.dist-info/entry_points.txt': b'[console_scripts]\nreview = review_package:main\n',
        }
        records = io.StringIO()
        csv.writer(records, lineterminator='\n').writerows((name, 'sha256=' + base64.urlsafe_b64encode(hashlib.sha256(raw).digest()).decode().rstrip('='), len(raw)) for name, raw in entries.items())
        records.write('review_package-1.0.dist-info/RECORD,,\n')
        entries['review_package-1.0.dist-info/RECORD'] = records.getvalue().encode()
        with zipfile.ZipFile(wheel, 'w') as archive:
            for name, raw in entries.items():
                archive.writestr(name, raw)
        environment = {**os.environ, 'SOURCE_DATE_EPOCH': proof.EPOCH, 'PIP_CONFIG_FILE': os.devnull}
        subprocess.run([str(python), '-I', '-B', '-m', 'pip', 'install', '--no-index', '--no-deps', '--no-cache-dir', str(wheel)], env=environment, check=True, capture_output=True)
        # A wheel fixture has a file URL; supply the Git provenance that the
        # product gets from its VCS pip install. This is an offline native
        # launcher control, not a certificate or an actual candidate receipt.
        (site / 'review_package-1.0.dist-info/direct_url.json').write_text((self.metadata / 'direct_url.json').read_text())
        report = proof.verify(str(actual), 'review-package', 'review-package', self.commit, plan)
        self.assertEqual(1, len(report['launchers']))
        self.assertGreaterEqual(report['bytecode_files'], 1)
        canary = self.root / 'site-initialisation-must-not-run'
        (site / 'candidate.pth').write_text('import pathlib; pathlib.Path(' + repr(str(canary)) + ').touch()\n', encoding='utf-8')
        frozen = self.root / 'native-plan.json'
        frozen.write_text(json.dumps(plan), encoding='utf-8')
        child = subprocess.run([str(python), '-I', '-S', '-B', str(ROOT / 'lanes/python/verify_candidate_source.py'),
                                'verify', str(actual), 'review-package', 'review-package', self.commit, str(frozen),
                                hashlib.sha256(frozen.read_bytes()).hexdigest()], capture_output=True)
        self.assertEqual(0, child.returncode, child.stderr.decode(errors='replace'))
        self.assertFalse(canary.exists())
        unsafe = subprocess.run([str(python), '-I', '-B', '-c', 'pass'], capture_output=True)
        self.assertEqual(0, unsafe.returncode)
        self.assertTrue(canary.exists(), 'The same .pth must execute when site is enabled')


if __name__ == '__main__':
    unittest.main()
