"""Syntax checks for project-owned release code; dependencies are unchanged."""
from pathlib import Path
import datetime,hashlib,json,py_compile,subprocess,re,os
ROOT=Path(__file__).resolve().parents[1]
files=sorted(p for p in (ROOT/'wordpress').rglob('*.php') if not {'lib','vendor','tests'}.intersection(p.relative_to(ROOT/'wordpress').parts))
for p in files:
    result=subprocess.run([str(ROOT/'.cache/php-8.5.11/php.exe'),'-c',str(ROOT/'.cache/wordpress-native/php.ini'),'-l',str(p)],capture_output=True)
    if result.returncode:raise RuntimeError(result.stderr.decode('utf8','replace'))
node_files=[ROOT/'wordpress/assets/admin.js',ROOT/'runner/build.cjs',ROOT/'scripts/verify-codex-plugin.mjs',*sorted((ROOT/'cli').rglob('*.mjs'))]
for relative in node_files:
    subprocess.run(['node','--check',str(ROOT/relative)],check=True,capture_output=True)
for p in sorted((ROOT/'runner').glob('*.py'))+sorted((ROOT/'scripts').glob('*.py')):py_compile.compile(str(p),doraise=True)
report={'passed':True,'php_files':len(files),'node_files':len(node_files),'python':'All runner and project script modules compile','checked_at':datetime.datetime.now(datetime.timezone.utc).isoformat(),'runtime_sha256':{p.relative_to(ROOT).as_posix():hashlib.sha256(p.read_bytes()).hexdigest() for p in files}}
version=re.search(r'^ \* Version: (.+)$',(ROOT/'wordpress/moeart-site-bridge.php').read_text(encoding='utf8'),re.M).group(1)
out=Path(os.environ.get('MOEVIBE_EVIDENCE_DIR',ROOT/'artifacts'/('syntax-'+datetime.datetime.now().strftime('%Y%m%d-%H%M%S'))));out.mkdir(parents=True,exist_ok=True)
(out/'syntax.json').write_text(json.dumps(report,indent=2)+'\n',encoding='utf8')
print('Syntax passed: PHP',len(files),'files; Node',len(node_files),'files; Python runner/scripts.')
