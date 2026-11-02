"""Focused alpha.5 installer and package verification; no unrelated historical suite claims."""
from pathlib import Path
from zipfile import ZipFile
import hashlib, io, json, re

root=Path(__file__).resolve().parents[1]
latest=json.loads((root/'.cache/wordpress-native/latest.json').read_text(encoding='utf8'))
report=json.loads(Path(latest['report']).read_text(encoding='utf8'))
installed=Path(latest['run'])/'wordpress/wp-content/plugins/moeart-site-bridge'
version=re.search(r'^ \* Version: (.+)$',(root/'wordpress/moeart-site-bridge.php').read_text(encoding='utf8'),re.M).group(1)
package=root/f'artifacts/moevibe-wordpress-{version}.zip'
sha=lambda data:hashlib.sha256(data).hexdigest()
assert report['environment']['plugin']==version and report['passed']==len(report['checks'])
assert report['oauth_handoff']['passed']==36 and report['admin_ux']['passed']==33
assert len(report['workspace_drafts']['checks'])==30
assert report['upgrade']['native_installer'] and len(report['upgrade']['checks'])>=8
assert report['package']['sha256']==sha(package.read_bytes())
runtime=0
with ZipFile(package) as z:
    assert z.testzip() is None
    for name in z.namelist():
        p=Path(name);assert p.parts[0]=='moeart-site-bridge' and '\\' not in name
        assert not set(p.parts).intersection({'.cache','.git','.codex','node_modules','vendor','tests','data','..'})
        assert not p.name.startswith('.env') and p.suffix not in {'.pem','.key','.log'}
        relative=p.relative_to('moeart-site-bridge');data=z.read(name)
        assert data==(root/'wordpress'/relative).read_bytes()==(installed/relative).read_bytes(), 'Untested package difference: '+str(relative)
        if p.suffix in {'.php','.js','.css'}:runtime+=1
    cli=z.read('moeart-site-bridge/downloads/moevibe-cli.zip');meta=json.loads(z.read('moeart-site-bridge/downloads/manifest.json'))
    assert meta['version']==version and meta['sha256']==sha(cli) and meta['bytes']==len(cli)
    assert cli==(root/f'artifacts/moevibe-cli-{version}.zip').read_bytes()
    with ZipFile(io.BytesIO(cli)) as c:
        assert c.testzip() is None and len(c.namelist())==7
        assert set(c.namelist())=={'moevibe-cli/'+p for p in meta['files']}
        for p,digest in meta['files'].items():assert sha(c.read('moevibe-cli/'+p))==digest==sha((root/'cli'/p).read_bytes())
for line in (root/'MANIFEST.current.sha256').read_text(encoding='utf8').splitlines():
    digest,name=line.split('  ',1);assert sha((root/name).read_bytes())==digest,'Manifest mismatch: '+name
for line in (root/'MANIFEST.sha256').read_text(encoding='utf8').splitlines():
    digest,name=line.split('  ',1)
    if name=='package-lock.json' or name.startswith('release-originals/'):assert sha((root/name).read_bytes())==digest
browser=json.loads((root/'artifacts/ui-ux-discussion-20261016/browser/report.json').read_text(encoding='utf8'))
assert browser['passed']==56 and browser['errors']==0
browser_install=Path(browser['fixture'])/'wordpress/wp-content/plugins/moeart-site-bridge'
for p in installed.rglob('*'):
    if p.is_file() and p.suffix in {'.php','.js','.css'}:
        assert p.read_bytes()==(browser_install/p.relative_to(installed)).read_bytes(),'Runtime differs from browser-tested fixture: '+str(p.relative_to(installed))
cli_test=json.loads((root/f'docs/evidence/cli-native-{version}.json').read_text(encoding='utf8'));assert cli_test['passed']==46
result={'version':version,'status':'passed','package':package.name,'sha256':sha(package.read_bytes()),'bytes':package.stat().st_size,'all_packaged_files_match_native_installer_and_source':True,'runtime_files':runtime,'native_checks':report['passed'],'upgrade':report['upgrade'],'oauth_handoff':36,'admin_ux':33,'browser':56,'cli_native':46,'production_touched':False,'minimum_version_matrix_rerun':False}
out=root/'artifacts/ui-ux-discussion-20261016/package-verification.json';out.write_text(json.dumps(result,ensure_ascii=False,indent=2)+'\n',encoding='utf8')
print(json.dumps(result,ensure_ascii=False,indent=2))
