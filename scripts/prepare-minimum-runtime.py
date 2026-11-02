"""Project-local PHP 8.2 and WordPress 6.5 matrix; official HTTPS distributions only."""
from pathlib import Path
from zipfile import ZipFile
import hashlib, io, json, re, urllib.request
ROOT=Path(__file__).resolve().parents[1]
def fetch(url):
    with urllib.request.urlopen(url,timeout=90) as response:return response.read(100000001)
def unpack(raw,dest):
    with ZipFile(io.BytesIO(raw)) as package:
        assert not package.testzip()
        for name in package.namelist():assert not Path(name).is_absolute() and '..' not in Path(name).parts and '\\' not in name and ':' not in name
        package.extractall(dest)
metadata=json.loads(fetch('https://downloads.php.net/~windows/releases/releases.json'))['8.2']
assert re.fullmatch(r'8\.2\.[0-9]+',metadata['version'])
item=metadata['nts-vs16-x64']['zip'];url='https://downloads.php.net/~windows/releases/'+item['path']
raw=fetch(url);assert hashlib.sha256(raw).hexdigest()==item['sha256']
dest=ROOT/'.cache'/('php-'+metadata['version']);dest.mkdir(exist_ok=True)
unpack(raw,dest)
ini=(ROOT/'.cache/wordpress-native/php.ini').read_text().replace('E:/CODEX/MoeVibe/.cache/php-8.5.11/ext',(dest/'ext').as_posix())
(dest/'moevibe-test.ini').write_text(ini)
urlwp='https://wordpress.org/wordpress-6.5.zip';raw=fetch(urlwp);sha1=fetch(urlwp+'.sha1').decode().strip()
assert re.fullmatch('[0-9a-f]{40}',sha1) and hashlib.sha1(raw).hexdigest()==sha1
wp=ROOT/'.cache/integration-packages/wordpress-6.5.zip';wp.write_bytes(raw)
report={'php':{'version':metadata['version'],'url':url,'sha256':item['sha256']},'wordpress':{'version':'6.5','url':urlwp,'official_sha1':sha1,'sha256':hashlib.sha256(raw).hexdigest()},'global_installation':False}
(ROOT/'docs/evidence/minimum-runtime-downloads.json').write_text(json.dumps(report,indent=2)+'\n')
print(json.dumps({'php_dir':str(dest),'wordpress_zip':str(wp),'verified':True}))
