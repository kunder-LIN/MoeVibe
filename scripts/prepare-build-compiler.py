"""Fetch only exact package-lock compiler archives, verify integrity, never run npm hooks."""
from pathlib import Path
import base64, hashlib, io, json, tarfile, urllib.request

ROOT=Path(__file__).resolve().parents[1]
lock=json.loads((ROOT/'package-lock.json').read_text())['packages']
target=ROOT/'.cache/isolated-runner/compiler/node_modules'; target.mkdir(parents=True,exist_ok=True)
receipts=[]
for name in ('esbuild','typescript','@esbuild/linux-x64'):
    item=lock['node_modules/'+name]
    expected={'esbuild':'0.28.2','typescript':'5.9.3','@esbuild/linux-x64':'0.28.2'}[name]
    assert item['version']==expected and item['resolved'].startswith('https://registry.npmjs.org/')
    raw=urllib.request.urlopen(item['resolved'],timeout=45).read(30000001)
    assert len(raw)<=30000000
    algorithm,digest=item['integrity'].split('-',1)
    assert algorithm=='sha512' and base64.b64encode(hashlib.sha512(raw).digest()).decode()==digest
    hashes={}
    with tarfile.open(fileobj=io.BytesIO(raw),mode='r:gz') as archive:
        for member in archive.getmembers():
            path=Path(member.name)
            assert not member.issym() and not member.islnk() and not path.is_absolute() and '..' not in path.parts
            if not member.isfile():continue
            relative=path.relative_to('package')
            allowed=relative.as_posix() in ('package.json','LICENSE','LICENSE.txt','NOTICE.txt','lib/main.js','lib/typescript.js','bin/esbuild') or (name=='typescript' and relative.parent==Path('lib') and relative.name.startswith('lib.') and relative.name.endswith('.d.ts'))
            if not allowed:continue
            data=archive.extractfile(member).read(); dest=target/name/relative;dest.parent.mkdir(parents=True,exist_ok=True);dest.write_bytes(data)
            hashes[relative.as_posix()]=hashlib.sha256(data).hexdigest()
    receipts.append({'package':name,'version':expected,'url':item['resolved'],'integrity':item['integrity'],'files':hashes})
(ROOT/'runner/compiler-lock.json').write_text(json.dumps(receipts,indent=2)+'\n')
print('Verified three locked compiler packages; no installation scripts executed.')
