"""Download pinned public tooling into .cache; no system installation or live site."""
from pathlib import Path
from urllib.request import urlopen
from zipfile import ZipFile
import hashlib
import json

ROOT = Path(__file__).resolve().parents[1]
CACHE = ROOT / '.cache' / 'wordpress-native'
CACHE.mkdir(parents=True, exist_ok=True)

def fetch(url, name):
    path = CACHE / name
    if not path.exists():
        with urlopen(url, timeout=90) as response, path.open('wb') as output:
            while chunk := response.read(1024 * 1024):
                output.write(chunk)
    return path

composer = fetch('https://getcomposer.org/download/2.10.3/composer.phar', 'composer.phar')
expected = urlopen('https://getcomposer.org/download/2.10.3/composer.phar.sha256sum', timeout=30).read().decode().split()[0]
assert hashlib.sha256(composer.read_bytes()).hexdigest() == expected, 'Composer checksum mismatch'
fetch('https://curl.se/ca/cacert.pem', 'cacert.pem')
base = 'https://archive.mariadb.org/mariadb-11.4.8/winx64-packages/'
name = 'mariadb-11.4.8-winx64.zip'
maria = fetch(base + name, name)
sums = urlopen(base + 'sha256sums.txt', timeout=30).read().decode()
expected = next(line.split()[0] for line in sums.splitlines() if line.split()[-1].lstrip('*./') == name)
assert hashlib.sha256(maria.read_bytes()).hexdigest() == expected, 'MariaDB checksum mismatch'
wp = fetch('https://wordpress.org/wordpress-6.8.3.zip', 'wordpress-6.8.3.zip')
for archive, folder in [(maria, 'mariadb-11.4.8-winx64'), (wp, 'wordpress')]:
    if not (CACHE / folder).exists():
        with ZipFile(archive) as source:
            for entry in source.namelist():
                target = (CACHE / entry).resolve()
                assert target.is_relative_to(CACHE.resolve()), 'Unsafe archive path'
            source.extractall(CACHE)
receipt = [{'file': p.name, 'sha256': hashlib.sha256(p.read_bytes()).hexdigest(), 'bytes': p.stat().st_size}
           for p in [composer, maria, wp]]
(CACHE / 'downloads.json').write_text(json.dumps(receipt, indent=2))
print(json.dumps(receipt, indent=2))
