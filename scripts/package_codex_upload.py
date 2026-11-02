"""Repackage the verified installer payload as a single-plugin upload ZIP."""
from io import BytesIO
from pathlib import Path
from zipfile import ZipFile, ZipInfo, ZIP_DEFLATED
import argparse
import hashlib
import json


PLUGIN_FILES = frozenset((
    '.codex-plugin/plugin.json', '.mcp.json', 'assets/moevibe-icon.png',
    'skills/connect-wordpress/SKILL.md', 'skills/manage-wordpress/SKILL.md',
    'cli/moevibe.mjs', 'cli/codex-mcp.mjs', 'cli/lib/codex-plugin.mjs',
    'cli/lib/client.mjs', 'cli/lib/login.mjs', 'cli/lib/plugin-upload.mjs', 'cli/lib/vault.mjs',
    'cli/lib/dpapi.ps1', 'cli/lib/linux-vault.mjs', 'cli/lib/linux-lock.py', 'cli/lib/device-login.mjs', 'cli/README.zh-TW.md', 'cli/README_DOT.zh-TW.md', 'cli/LICENSE',
))


def create_upload_archive(source, output):
    """Keep runtime bytes unchanged; exclude the enclosing marketplace/installer."""
    source, output = Path(source), Path(output)
    if source.resolve() == output.resolve():
        raise ValueError('Upload output must differ from the preserved installer ZIP')
    prefix = 'moevibe-codex/plugins/moevibe/'
    with ZipFile(source) as archive:
        names = archive.namelist()
        if len(names) != len(set(names)) or archive.testzip() is not None:
            raise ValueError('Installer ZIP is corrupt or contains duplicate entries')
        integrity = json.loads(archive.read('moevibe-codex/install-manifest.json'))
        if set(integrity['files']) != PLUGIN_FILES:
            raise ValueError('Installer integrity manifest differs from the public payload allowlist')
        if {name[len(prefix):] for name in names if name.startswith(prefix)} != PLUGIN_FILES:
            raise ValueError('Installer payload contains missing or unexpected files')
        payload = {name: archive.read(prefix + name) for name in PLUGIN_FILES}
        for name, data in payload.items():
            if hashlib.sha256(data).hexdigest() != integrity['files'][name]:
                raise ValueError('Installer payload hash mismatch: ' + name)
        manifest = json.loads(payload['.codex-plugin/plugin.json'])
        if manifest['name'] != 'moevibe' or manifest['version'] != integrity['version']:
            raise ValueError('Plugin identity differs from the installer manifest')

    buffer = BytesIO()
    with ZipFile(buffer, 'w', compression=ZIP_DEFLATED) as archive:
        for name, data in sorted(payload.items()):
            info = ZipInfo('moevibe/' + name, (2026, 10, 15, 0, 0, 0))
            info.compress_type = ZIP_DEFLATED
            info.external_attr = 0o100644 << 16
            archive.writestr(info, data)
    data = buffer.getvalue()
    if output.exists() and output.read_bytes() != data:
        raise ValueError('Refusing to replace a different existing upload release: ' + str(output))
    output.parent.mkdir(parents=True, exist_ok=True)
    output.write_bytes(data)
    return {'file': output.name, 'bytes': len(data), 'sha256': hashlib.sha256(data).hexdigest(),
            'entries': len(payload)}


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('source', type=Path, help='Preserved moevibe-codex installer ZIP')
    parser.add_argument('output', type=Path, help='Separate ZIP for Add plugin / Upload')
    args = parser.parse_args()
    print(json.dumps(create_upload_archive(args.source, args.output), indent=2))
