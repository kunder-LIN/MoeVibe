"""One local acceptance entry; no dependency upgrades, production access or audit."""
from pathlib import Path
import argparse, datetime, hashlib, json, os, re, shutil, subprocess, sys

ROOT = Path(__file__).resolve().parents[1]
parser=argparse.ArgumentParser();parser.add_argument('--upgrade-from',type=Path);args=parser.parse_args()
if args.upgrade_from and (not args.upgrade_from.resolve().is_relative_to(ROOT/'artifacts') or not args.upgrade_from.is_file()):
    parser.error('The preserved release must be an existing local artifacts ZIP')
OUT = ROOT/'artifacts'/('verify-local-'+datetime.datetime.now().strftime('%Y%m%d-%H%M%S'))
OUT.mkdir(parents=True)
env = {**os.environ, 'PYTHONUTF8':'1', 'MOEVIBE_EVIDENCE_DIR':str(OUT)}
npm = shutil.which('npm.cmd' if os.name == 'nt' else 'npm')
required = ['node_modules', '.cache/php-8.5.11/php.exe', '.cache/wordpress-native/php.ini', '.cache/wordpress-native/wordpress', '.cache/wordpress-native/mariadb-11.4.8-winx64/bin/mariadbd.exe']
missing = [name for name in required if not (ROOT/name).exists()]
version=re.search(r'^ \* Version: (.+)$',(ROOT/'wordpress/moeart-site-bridge.php').read_text(encoding='utf8'),re.M).group(1)
if not npm or missing:
    raise SystemExit('Local prerequisites unavailable; nothing installed: '+', '.join(missing or ['npm']))
steps = [
    ('action-contract', [sys.executable, 'scripts/sync-cli-tools.py', '--check']),
    ('typecheck', [npm, 'run', 'typecheck']),
    ('workspaces', [npm, 'test']),
    ('build', [npm, 'run', 'build']),
    ('syntax', [sys.executable, 'scripts/verify-syntax.py']),
    ('package', [sys.executable, 'scripts/package.py']),
    ('codex-install', ['node', 'scripts/verify-codex-plugin.mjs']),
    ('components', [sys.executable, 'scripts/verify-component-contracts.py']),
    ('wordpress', [sys.executable, 'scripts/verify-wordpress-native.py', '--architecture', '--plugin-zip', f'artifacts/moevibe-wordpress-{version}.zip']),
    ('archived-connections', [sys.executable, 'scripts/verify-wordpress-native.py', '--archived-connections-only', '--plugin-zip', f'artifacts/moevibe-wordpress-{version}.zip']),
    ('package-identity', [sys.executable, 'scripts/verify-wordpress-package.py', '--local']),
]
if args.upgrade_from:
    next(command for name,command in steps if name=='wordpress').extend(['--upgrade-from',str(args.upgrade_from.resolve())])
def source_hashes():
    return {p.relative_to(ROOT).as_posix():hashlib.sha256(p.read_bytes()).hexdigest() for folder in ('wordpress/includes','wordpress/tests','cli','runner','scripts') for p in (ROOT/folder).rglob('*') if p.is_file() and p.suffix in ('.php','.mjs','.ps1','.py','.cjs')}
report = {'scope':'Current local acceptance only; no production/cloud/browser/container certification', 'started_at':datetime.datetime.now(datetime.timezone.utc).isoformat(), 'steps':[], 'status':'running', 'source_before_sha256':source_hashes()}
def persist():
    (OUT/'verification.json').write_text(json.dumps(report, ensure_ascii=False, indent=2)+'\n', encoding='utf8')
persist()
try:
    for name, command in steps:
        print('Running '+name, flush=True)
        with (OUT/(name+'.log')).open('wb') as log:
            result = subprocess.run(command, cwd=ROOT, env=env, stdout=log, stderr=subprocess.STDOUT, timeout=900, creationflags=getattr(subprocess,'CREATE_NO_WINDOW',0))
        report['steps'].append({'name':name,'command':command,'exit_code':result.returncode,'log':name+'.log'})
        persist()
        if result.returncode:
            raise RuntimeError(name+' failed; inspect '+str(OUT/(name+'.log')))
    latest = json.loads((ROOT/'.cache/wordpress-native/latest.json').read_text(encoding='utf8'))
    native = json.loads(Path(latest['report']).read_text(encoding='utf8'))
    (OUT/'wordpress-native.json').write_text(json.dumps(native, ensure_ascii=False, indent=2)+'\n', encoding='utf8')
    report['native_checks'] = native['passed']
    report['components'] = json.loads((OUT/'component-summary.json').read_text(encoding='utf8'))
    if source_hashes()!=report['source_before_sha256']:
        raise RuntimeError('Sources changed during acceptance; inspect concurrent edits before claiming a stable release.')
    report['status'] = 'passed'
except Exception as error:
    report['status'] = 'failed'; report['error'] = str(error)
    raise
finally:
    report['finished_at'] = datetime.datetime.now(datetime.timezone.utc).isoformat()
    report['source_sha256'] = source_hashes()
    persist()
print(json.dumps({'status':report['status'],'evidence':str(OUT),'native_checks':report.get('native_checks')}, ensure_ascii=False))
