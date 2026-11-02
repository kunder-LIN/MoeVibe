"""Fetch verified portable VM tools into the project cache; no host installation.

Only trusted public binaries run here. Candidate code belongs inside the VM.
The Debian image is an upstream pristine image, never a production-site copy.
"""
from concurrent.futures import ThreadPoolExecutor
from pathlib import Path
from urllib.request import Request, urlopen
from zipfile import ZipFile
import hashlib
import json
import subprocess

ROOT = Path(__file__).resolve().parents[1]
CACHE = ROOT / '.cache' / 'isolated-runner'
CACHE.mkdir(parents=True, exist_ok=True)
DOWNLOADS = CACHE / 'downloads'
DOWNLOADS.mkdir(exist_ok=True)


def read(url):
    with urlopen(Request(url, headers={'User-Agent': 'MoeVibe-local-test/1'}), timeout=90) as response:
        return response.read()


def fetch(item):
    name, url, algorithm, expected = item
    path = DOWNLOADS / name
    if not path.exists():
        partial = path.with_suffix(path.suffix + '.part')
        with urlopen(Request(url, headers={'User-Agent': 'MoeVibe-local-test/1'}), timeout=120) as response, partial.open('wb') as output:
            while data := response.read(1024 * 1024):
                output.write(data)
        with partial.open('rb') as stream:
            digest = hashlib.file_digest(stream, algorithm).hexdigest()
        if digest != expected:
            raise RuntimeError('Upstream digest mismatch: ' + name)
        partial.replace(path)
    with path.open('rb') as stream:
        digest = hashlib.file_digest(stream, algorithm).hexdigest()
    if digest != expected:
        raise RuntimeError('Cached digest mismatch: ' + name)
    print('Verified ' + name, flush=True)
    return {'file': name, 'url': url, algorithm: digest, 'bytes': path.stat().st_size}


def main():
    qemu = 'qemu-w64-setup-20260811'
    qemu_sum = read('https://qemu.weilnetz.de/w64/' + qemu + '.sha512').decode().split()[0]
    debian = 'debian-12-genericcloud-amd64.qcow2'
    base = 'https://cloud.debian.org/images/cloud/bookworm/latest/'
    sums = read(base + 'SHA512SUMS').decode()
    debian_sum = next(line.split()[0] for line in sums.splitlines() if line.split()[-1] == debian)
    release = json.loads(read('https://api.github.com/repos/ip7z/7zip/releases/tags/26.04'))
    items = [(qemu + '.exe', 'https://qemu.weilnetz.de/w64/' + qemu + '.exe', 'sha512', qemu_sum),
             (debian, base + debian, 'sha512', debian_sum)]
    for name in ('7zr.exe', '7z2604-x64.exe'):
        asset = next(x for x in release['assets'] if x['name'] == name)
        algorithm, digest = asset['digest'].split(':', 1)
        assert algorithm == 'sha256' and len(digest) == 64
        items.append((name, asset['browser_download_url'], algorithm, digest))
    pycdlib = json.loads(read('https://pypi.org/pypi/pycdlib/1.22.0/json'))
    wheel = next(x for x in pycdlib['urls'] if x['filename'].endswith('.whl'))
    items.append((wheel['filename'], wheel['url'], 'sha256', wheel['digests']['sha256']))
    with ThreadPoolExecutor(max_workers=3) as executor:
        receipts = list(executor.map(fetch, items))
    (CACHE / 'downloads.json').write_text(json.dumps(receipts, indent=2) + '\n', encoding='utf8')
    deps = CACHE / 'python'; deps.mkdir(exist_ok=True)
    with ZipFile(DOWNLOADS / wheel['filename']) as archive:
        for name in archive.namelist():
            if not (deps / name).resolve().is_relative_to(deps.resolve()):
                raise RuntimeError('Unsafe wheel path')
        archive.extractall(deps)
    unpacker = CACHE / '7zip'
    if not (unpacker / '7z.exe').exists():
        subprocess.run([str(DOWNLOADS / '7zr.exe'), 'x', str(DOWNLOADS / '7z2604-x64.exe'), '-o' + str(unpacker), '-y'], check=True, stdout=subprocess.DEVNULL)
    qemu_dir = CACHE / 'qemu'
    if not (qemu_dir / 'qemu-system-x86_64.exe').exists():
        subprocess.run([str(unpacker / '7z.exe'), 'x', str(DOWNLOADS / (qemu + '.exe')), '-o' + str(qemu_dir), '-y'], check=True, stdout=subprocess.DEVNULL)
    subprocess.run([str(qemu_dir / 'qemu-system-x86_64.exe'), '--version'], check=True)
    print('Portable tooling ready in ' + str(CACHE), flush=True)


if __name__ == '__main__':
    main()
