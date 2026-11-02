"""Current CLI, bundle and runner contracts; no historical count assertions."""
from pathlib import Path
import datetime, hashlib, json, os, re, subprocess, sys
ROOT=Path(__file__).resolve().parents[1]
version=re.search(r'^ \* Version: (.+)$',(ROOT/'wordpress/moeart-site-bridge.php').read_text(),re.M).group(1)
stamp=datetime.datetime.now(datetime.timezone.utc).isoformat()
OUT=Path(os.environ.get('MOEVIBE_EVIDENCE_DIR',ROOT/'artifacts'/('components-'+datetime.datetime.now().strftime('%Y%m%d-%H%M%S'))))
OUT.mkdir(parents=True,exist_ok=True)
def run(args):
    p=subprocess.run([str(x) for x in args],cwd=ROOT,capture_output=True,timeout=240)
    text=(p.stdout+p.stderr).decode('utf8','replace')
    if p.returncode:raise RuntimeError(text[-4000:])
    return text
def sha(path):return hashlib.sha256(path.read_bytes()).hexdigest()
def save(name,value):(OUT/name).write_text(json.dumps(value,indent=2)+'\n',encoding='utf8')
out=run(['node','--test','--test-reporter=tap',*sorted((ROOT/'cli/test').glob('*.test.mjs'))])
(OUT/'cli-tests.log').write_text(out,encoding='utf8')
counts={key:int(re.search(r'^# '+key+r' (\d+)$',out,re.M).group(1)) for key in ('tests','pass','fail','cancelled','skipped','todo')}
allowed_skips = {
    'Linux encrypts at rest, persists across instances, rejects tampering and wrong key',
    'Linux refuses missing/public key, symlink and nonprivate directories',
    'Linux serializes independent processes and releases kernel lock after crash',
} if os.name == 'nt' else set()
skipped_names = re.findall(r'^ok \d+ - (.*?) # SKIP(?: .*)?$', out, re.M)
if counts['pass']==0 or counts['tests']!=counts['pass']+counts['skipped'] or any(counts[k] for k in ('fail','cancelled','todo')) or counts['skipped']!=len(skipped_names) or set(skipped_names)!=allowed_skips:
    raise RuntimeError('CLI contracts must pass; only the explicit Linux-only tests may be skipped on Windows.')
for required in ('Lost refresh response cannot reuse an old refresh token','Lost write response switches repeated intent','Long RPC releases the native vault','Refresh network wait releases the shared native vault','An old in-flight 401 cannot erase a newer login','Partial operation receipts retain item evidence'):
    if not re.search(r'^ok \d+ - '+re.escape(required),out,re.M):raise RuntimeError('Missing required CLI contract: '+required)
save('cli-unit.json',dict(version=version,counts=counts,checked_at=stamp,command='node --test --test-reporter=tap cli/test/*.test.mjs',scope='Native Windows DPAPI and CLI contracts; Linux-only tests reported separately',skipped_tests=skipped_names,runtime_sha256={p.relative_to(ROOT/'cli').as_posix():sha(p) for p in (ROOT/'cli').rglob('*') if p.suffix in ('.mjs','.ps1') and 'test' not in p.parts}))
out=run([ROOT/'.cache/php-8.5.11/php.exe','-c',ROOT/'.cache/wordpress-native/php.ini',ROOT/'wordpress/tests/cli-bundle.php'])
bundle=json.loads(out)
if bundle['passed']!=len(bundle['checks']) or bundle['passed']==0:raise RuntimeError('Bundle contract did not produce complete evidence.')
bundle['verified_code_sha256']=sha(ROOT/'wordpress/includes/cli.php');bundle['checked_at']=stamp
save('cli-bundle.json',bundle)
out=run([ROOT/'.cache/php-8.5.11/php.exe','-c',ROOT/'.cache/wordpress-native/php.ini',ROOT/'wordpress/tests/codex-bundle.php'])
codex_bundle=json.loads(out)
if codex_bundle['passed']!=len(codex_bundle['checks']) or not codex_bundle['passed']:raise RuntimeError('Codex bundle contracts did not pass.')
codex_bundle['verified_code_sha256']=sha(ROOT/'wordpress/includes/codex.php');codex_bundle['checked_at']=stamp
save('codex-bundle.json',codex_bundle)
out=run([sys.executable,ROOT/'runner/test_protocol.py']);match=re.search(r'Ran (\d+) tests?',out)
if not match or int(match[1])==0 or not re.search(r'^OK\s*$',out,re.M):raise RuntimeError('Runner protocol did not pass.')
(OUT/'runner-protocol.log').write_text(out,encoding='utf8')
save('runner-protocol.json',dict(scope='Protocol/deadline/queue only; container execution is substituted',passed=int(match[1]),failures=0,errors=0,completed_at=stamp,source_sha256={n:sha(ROOT/'runner'/n) for n in ('service.py','jobs.py','test_protocol.py')}))
summary=dict(cli=counts['pass'],cli_skipped=counts['skipped'],cli_skipped_tests=skipped_names,bundle=bundle['passed'],codex_bundle=codex_bundle['passed'],runner_protocol=int(match[1]),evidence=str(OUT))
save('component-summary.json',summary);print(json.dumps(summary))
