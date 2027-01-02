"""Raw-Git source and pre-install launcher proof. Run with -I -S -B.

Preparation freezes Git identities and the approved pip's ScriptMaker output
before installation. Verification imports no candidate or .pth files. The
install alone gets SOURCE_DATE_EPOCH so Windows ZIP wrappers are reproducible.
"""
import hashlib
from importlib.metadata import distributions
import importlib.util
import json
import marshal
import os
from pathlib import Path, PurePosixPath
import re
import shutil
import struct
import subprocess
import sys
import tomllib

EPOCH = '315532800'  # First representable ZIP date: 1980-01-01.


def checked_git(arguments, phase):
    result = subprocess.run(['git', *arguments], capture_output=True)
    if result.returncode:
        raise RuntimeError('Git source verification failed during ' + phase)
    return result.stdout


def normal(name):
    return re.sub(r'[-_.]+', '-', name).lower()


def identity(repo, commit):
    if not re.fullmatch(r'[a-z0-9][a-z0-9-]*', repo) or not re.fullmatch(r'[0-9a-f]{40}', commit):
        raise RuntimeError('Invalid Python source identity')


def origin_of(repo, origin):
    """The public repo, or a local checkout of the same name. Nothing else is a source."""
    public = 'https://github.com/Particle-Academy/' + repo
    if origin is None or origin == public:
        return public
    if not re.fullmatch(r'file:///[^?#]+/' + re.escape(repo), origin):
        raise RuntimeError('Invalid Python source origin')
    return origin


def site_directory(environment):
    environment = Path(environment).resolve(strict=True)
    sites = [p for p in [environment / 'Lib/site-packages', *environment.glob('lib/python*/site-packages')] if p.is_dir()]
    if len(sites) != 1 or sites[0].is_symlink() or not sites[0].resolve().is_relative_to(environment):
        raise RuntimeError('Cannot identify the installed Python environment')
    return environment, sites[0].resolve(strict=True)


def scripts_directory(environment, site):
    return environment / ('Scripts' if site == environment / 'Lib/site-packages' else 'bin')


def declarations(project):
    if not isinstance(project, dict):
        raise RuntimeError('Invalid declared Python project metadata')
    if any(p in project.get('dynamic', []) for p in ('scripts', 'gui-scripts', 'entry-points')):
        raise RuntimeError('Dynamic Python launchers cannot be verified from the selected commit')
    expected = {}
    for field, group in [('scripts', 'console_scripts'), ('gui-scripts', 'gui_scripts')]:
        values = project.get(field, {})
        if not isinstance(values, dict):
            raise RuntimeError('Invalid declared Python entry points')
        for name, value in values.items():
            if not isinstance(name, str) or not re.fullmatch(r'[A-Za-z0-9][A-Za-z0-9._-]*', name) or not isinstance(value, str):
                raise RuntimeError('Invalid declared Python launcher')
            if name in (row['name'] for row in expected.values()):
                raise RuntimeError('Duplicate declared Python launcher')
            expected[group + ':' + name] = {'group': group, 'name': name, 'value': value.strip()}
    return expected


def generate_launchers(expected, points, executable, site):
    process = subprocess.run([sys.executable, '-I', '-S', '-B', str(Path(__file__).resolve()),
                              'launchers', str(expected), json.dumps(points), executable, str(site)], capture_output=True)
    if process.returncode:
        raise RuntimeError('Cannot freeze independent Python launcher bytes: ' + process.stderr.decode(errors='replace').strip())
    result = json.loads(process.stdout)
    return result['files'], result['pip_version']


def write_launchers(expected, points, executable, site):
    # Explicit approved pre-install tooling path; never process site .pth files.
    sys.path.insert(0, str(site))
    try:
        from pip._internal.operations.install.wheel import PipScriptMaker
        import pip
        maker = PipScriptMaker(None, str(expected))
        maker.executable = executable
        maker.clobber = True
        maker.variants = {''}
        maker.set_mode = True
        old_epoch = os.environ.get('SOURCE_DATE_EPOCH')
        os.environ['SOURCE_DATE_EPOCH'] = EPOCH
        try:
            for point in points.values():
                maker.make(point['name'] + ' = ' + point['value'], {'gui': point['group'] == 'gui_scripts'})
        finally:
            if old_epoch is None:
                os.environ.pop('SOURCE_DATE_EPOCH', None)
            else:
                os.environ['SOURCE_DATE_EPOCH'] = old_epoch
        files = {}
        for path in expected.iterdir():
            if not path.is_file() or path.is_symlink():
                raise RuntimeError('Cannot freeze independent Python launcher bytes')
            files[path.name] = {'sha256': hashlib.sha256(path.read_bytes()).hexdigest(), 'mode': path.stat().st_mode & 0o777}
        return {'files': files, 'pip_version': pip.__version__}
    finally:
        sys.path.remove(str(site))


def prepare(environment, repo, name, commit, source, expected, executable=None, tooling_site=None, origin=None):
    identity(repo, commit)
    origin = origin_of(repo, origin)
    environment, site = site_directory(environment)
    source, expected = Path(source), Path(expected)
    if not source.is_absolute() or source.exists() or source.is_symlink() or expected.exists() or expected.is_symlink():
        raise RuntimeError('Python source preparation needs fresh private paths')
    if source.parent.resolve(strict=True) != source.parent or expected.parent.resolve(strict=True) != expected.parent:
        raise RuntimeError('Python source preparation escaped its private parent')
    try:
        checked_git(['clone', '--quiet', '--bare', '--no-hardlinks', '--',
                     origin, str(source)], 'clone')
        prefix = ['--git-dir=' + str(source), '--work-tree=' + str(source)]
        actual = checked_git([*prefix, 'rev-parse', '--verify', commit + '^{commit}'], 'identity').decode().strip()
        if actual != commit:
            raise RuntimeError('Git source verification resolved another commit')
        tree = {}
        for item in checked_git([*prefix, 'ls-tree', '-r', '-z', '--full-tree', commit], 'tree').split(b'\0'):
            if not item:
                continue
            header, path = item.split(b'\t', 1)
            mode, kind, oid = header.decode('ascii').split(' ')
            if kind == 'blob' and mode in ('100644', '100755'):
                tree[path.decode('utf-8')] = oid
        if 'pyproject.toml' not in tree:
            raise RuntimeError('Python source needs a raw pyproject.toml identity')
        project = tomllib.loads(checked_git([*prefix, 'cat-file', 'blob', tree['pyproject.toml']], 'project metadata').decode('utf-8')).get('project', {})
        if normal(project.get('name', '')) != normal(name):
            raise RuntimeError('Selected Python project names another distribution')
        points = declarations(project)
        expected.mkdir()
        launcher_files, pip_version = generate_launchers(expected, points, executable or sys.executable, tooling_site or site)
        return {'schema': 'flabs.python-source-plan.v2', 'repo': repo, 'name': name, 'commit': commit,
                'environment': str(environment), 'tree': tree, 'points': points,
                'launchers': launcher_files, 'pip_version': pip_version, 'source_date_epoch': EPOCH}
    finally:
        if source.is_symlink():
            source.unlink()
        elif source.exists():
            def writable(function, path, error):
                Path(path).chmod(0o700)
                function(path)
            if sys.version_info >= (3, 12):
                shutil.rmtree(source, onexc=writable)
            else:
                shutil.rmtree(source, onerror=writable)


def no_links(path, root):
    current = path
    while current != root:
        if current.is_symlink() or current.parent == current:
            raise RuntimeError('A link prevents exact Python source verification')
        current = current.parent


def bytecode(path, source):
    raw, content = path.read_bytes(), source.read_bytes()
    if len(raw) < 16 or raw[:4] != importlib.util.MAGIC_NUMBER:
        raise RuntimeError('Python candidate bytecode header differs from its source')
    flags = int.from_bytes(raw[4:8], 'little')
    if flags not in (0, 1, 3):
        raise RuntimeError('Python candidate bytecode has invalid flags')
    if flags == 0:
        expected = struct.pack('<II', int(source.stat().st_mtime) & 0xffffffff, len(content) & 0xffffffff)
    else:
        expected = importlib.util.source_hash(content)
    if raw[8:16] != expected:
        raise RuntimeError('Python candidate bytecode header differs from its source')
    optimization = re.search(r'\.opt-([12])\.pyc$', path.name)
    level = int(optimization.group(1)) if optimization else 0
    try:
        actual = marshal.loads(raw[16:])
        expected_code = compile(content, str(source), 'exec', dont_inherit=True, optimize=level)
    except (ValueError, EOFError, TypeError, SyntaxError) as error:
        raise RuntimeError('Cannot verify Python candidate bytecode') from error
    if actual != expected_code:
        raise RuntimeError('Python candidate bytecode differs from its source')


def verify(environment, repo, name, commit, plan, origin=None):
    identity(repo, commit)
    origin = origin_of(repo, origin)
    environment, site = site_directory(environment)
    if (plan.get('schema') != 'flabs.python-source-plan.v2' or plan.get('repo') != repo or plan.get('name') != name
            or plan.get('commit') != commit or plan.get('environment') != str(environment)
            or plan.get('source_date_epoch') != EPOCH):
        raise RuntimeError('The frozen Python source plan names another selection')
    matches = [d for d in distributions(path=[str(site)]) if normal(d.metadata.get('Name', '')) == normal(name)]
    if len(matches) != 1:
        raise RuntimeError('Python source verification needs one installed distribution')
    dist = matches[0]
    metadata_path = Path(dist._path)
    metadata = metadata_path.resolve(strict=True)
    if not metadata.is_relative_to(site) or not metadata.name.endswith('.dist-info'):
        raise RuntimeError('Installed Python metadata escaped its environment')
    no_links(metadata_path, site)
    direct_path = metadata / 'direct_url.json'
    no_links(direct_path, site)
    direct = json.loads(direct_path.read_text(encoding='utf-8'))
    if (direct.get('vcs_info', {}).get('commit_id') != commit or direct.get('vcs_info', {}).get('vcs') != 'git'
            or direct.get('url', '').removesuffix('.git').rstrip('/') != origin):
        raise RuntimeError('Installed Python metadata does not identify the selected repository and commit')
    points = [p for p in dist.entry_points if p.group in ('console_scripts', 'gui_scripts')]
    installed_points = {p.group + ':' + p.name: {'group': p.group, 'name': p.name, 'value': p.value.strip()} for p in points}
    if installed_points != plan['points'] or len(points) != len(installed_points):
        raise RuntimeError('Installed Python entry points differ from the selected commit')
    if dist.files is None:
        raise RuntimeError('Installed Python source has no RECORD inventory')
    scripts = scripts_directory(environment, site)
    files, launchers, caches, seen = [], [], [], set()
    for item in dist.files:
        relative = PurePosixPath(str(item).replace('\\', '/'))
        if relative.is_absolute():
            raise RuntimeError('Installed Python source escaped site-packages')
        path = Path(dist.locate_file(item))
        no_links(path, environment)
        resolved = path.resolve(strict=True)
        key = os.path.normcase(str(resolved))
        if key in seen or not resolved.is_file():
            raise RuntimeError('Installed Python source has ambiguous ownership')
        seen.add(key)
        if '..' in relative.parts:
            expected = plan['launchers'].get(resolved.name)
            if (resolved.parent != scripts or str(relative) != Path(os.path.relpath(resolved, site)).as_posix() or expected is None
                    or hashlib.sha256(resolved.read_bytes()).hexdigest() != expected['sha256']
                    or resolved.stat().st_mode & 0o777 != expected['mode']):
                raise RuntimeError('Installed Python launcher bytes differ from the frozen pre-install template')
            launchers.append({'installed': str(relative), 'sha256': expected['sha256']})
            continue
        if not resolved.is_relative_to(site):
            raise RuntimeError('Installed Python source escaped site-packages')
        if resolved.is_relative_to(metadata):
            continue
        if '__pycache__' in relative.parts and relative.suffix == '.pyc':
            caches.append(resolved)
            continue
        candidates = [p for p in (str(relative), 'src/' + str(relative)) if p in plan['tree']]
        raw = resolved.read_bytes()
        oid = hashlib.sha1(b'blob ' + str(len(raw)).encode('ascii') + b'\0' + raw, usedforsecurity=False).hexdigest()
        if len(candidates) != 1 or plan['tree'][candidates[0]] != oid:
            raise RuntimeError('Python candidate source bytes differ from commit: ' + str(relative))
        files.append({'installed': str(relative), 'git_path': candidates[0], 'git_blob': oid, 'sha256': hashlib.sha256(raw).hexdigest()})
    if not files or not any(row['installed'].endswith('.py') for row in files):
        raise RuntimeError('No installed Python source was verified')
    if {Path(row['installed']).name for row in launchers} != set(plan['launchers']):
        raise RuntimeError('Installed Python launcher inventory differs from the frozen template')
    owned = {site / row['installed'] for row in files}
    # An omitted RECORD entry must not hide code in the selected package.
    for directory in {site / Path(row['installed']).parts[0] for row in files if '/' in row['installed']}:
        for path in directory.rglob('*'):
            no_links(path, site)
            if path.is_file() and path not in owned:
                if path.suffix == '.pyc' and path.parent.name == '__pycache__':
                    if path not in caches:
                        caches.append(path)
                else:
                    raise RuntimeError('Unrecorded file in the selected Python package: ' + str(path.relative_to(site)))
    for path in caches:
        source = Path(importlib.util.source_from_cache(str(path)))
        if source not in owned:
            raise RuntimeError('Python candidate bytecode has no verified source')
        bytecode(path, source)
    return {'schema': 'flabs.python-source.v2', 'name': name, 'repo': repo, 'commit': commit,
            'files': files, 'launchers': launchers, 'bytecode_files': len(caches), 'pip_version': plan['pip_version']}


if __name__ == '__main__':
    try:
        if sys.argv[1] == 'prepare':
            result = prepare(*sys.argv[2:8], origin=(sys.argv[8:9] or [None])[0])
        elif sys.argv[1] == 'launchers':
            expected, points, executable, site = sys.argv[2:]
            result = write_launchers(Path(expected), json.loads(points), executable, Path(site))
        elif sys.argv[1] == 'verify':
            environment, repo, name, commit, path, digest, *rest = sys.argv[2:]
            raw = Path(path).read_bytes()
            if hashlib.sha256(raw).hexdigest() != digest:
                raise RuntimeError('The frozen Python source plan changed during installation')
            result = verify(environment, repo, name, commit, json.loads(raw), *rest)
        else:
            raise RuntimeError('Unknown Python source verification operation')
        print(json.dumps(result))
    except (OSError, ValueError, RuntimeError, ImportError, KeyError) as error:
        print(str(error), file=sys.stderr)
        sys.exit(1)
