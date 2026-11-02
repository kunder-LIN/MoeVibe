"""Create reproducible source and installable WordPress ZIPs, excluding secrets/state."""
from pathlib import Path
from zipfile import ZipFile, ZIP_DEFLATED, ZipInfo
import hashlib
import json
import re
import shutil
from package_codex_upload import create_upload_archive

ROOT = Path(__file__).resolve().parents[1]
OUT = ROOT / "artifacts"
OUT.mkdir(exist_ok=True)
SKIP = {"node_modules", ".git", ".cache", ".codex", ".claude", ".tmp", "artifacts", "coverage", "test-results", "playwright-report", "data", "dist", "__pycache__", "vendor", "output", "outputs", "games", ".playwright-cli"}

def included(base, exclude=()):
    # Prune build caches before walking; never inspect or package fixture secrets.
    import os
    for directory, dirs, files in os.walk(base):
        dirs[:] = sorted(d for d in dirs if d not in SKIP and d not in exclude)
        for name in sorted(files):
            f = Path(directory) / name
            if name in exclude or f.relative_to(base).as_posix() in exclude:
                continue
            if not name.startswith(".env") and f.suffix not in {".log", ".pem", ".key"} and not f.is_symlink():
                yield f

def archive(name, base, prefix, exclude=(), only=None):
    path = OUT / name
    with ZipFile(path, "w", compression=ZIP_DEFLATED) as z:
        for f in sorted((base / p for p in only) if only is not None else included(base, exclude)):
            if not f.is_file() or f.is_symlink():
                raise SystemExit('Missing or linked release input: ' + str(f))
            rel = f.relative_to(base)
            info = ZipInfo((Path(prefix) / rel).as_posix(), (2026, 10, 15, 0, 0, 0))
            info.compress_type = ZIP_DEFLATED
            info.external_attr = 0o100644 << 16
            z.writestr(info, f.read_bytes())
    return {"file": name, "bytes": path.stat().st_size, "sha256": hashlib.sha256(path.read_bytes()).hexdigest()}

plugin = ROOT / "wordpress"
if not (plugin / "moeart-site-bridge.php").is_file():
    raise SystemExit("WordPress plugin entrypoint is missing; refusing incomplete package.")
version = re.search(r"^ \* Version: ([0-9.]+(?:-[a-z0-9.]+)?)$", (plugin / "moeart-site-bridge.php").read_text(encoding="utf8"), re.M).group(1)
for required in ("lib/autoload.php", "lib/DEPENDENCIES.json", "includes/bootstrap.php", "includes/registry.php", "includes/catalog.json", "includes/inventory.php", "includes/cli.php", "includes/codex.php", "includes/profiles.php", "includes/profiles.json", "includes/management-actions.php", "includes/native-admin.php", "includes/oauth-device.php", "includes/github-releases.php", "includes/updater.php", "includes/development.php", "includes/development-ui.php", "includes/management-integrations.php", "includes/management-backup.php", "recovery/engine.php", "recovery/restore-backup.php", "assets/admin.css", "assets/admin-compact.css", "assets/admin.js", "INSTALL.zh-TW.md", "VERIFICATION.zh-TW.md"):
    if not (plugin / required).is_file():
        raise SystemExit("Missing required plugin file: " + required)
# Build the dependency-free client first, from an explicit allowlist. Only these
# public source files may enter the downloadable archive, never a local profile.
cli_files = ("moevibe.mjs", "lib/client.mjs", "lib/login.mjs", "lib/plugin-upload.mjs", "lib/vault.mjs", "lib/dpapi.ps1", "lib/linux-vault.mjs", "lib/linux-lock.py", "lib/device-login.mjs", "README.zh-TW.md", "README_DOT.zh-TW.md", "LICENSE")
if f'MoeVibe CLI {version} ' not in (ROOT/'cli/moevibe.mjs').read_text(encoding='utf8'):
    raise SystemExit('CLI/plugin version mismatch')
cli = archive(f"moevibe-cli-{version}.zip", ROOT / "cli", "moevibe-cli", only=cli_files)
downloads = plugin / 'downloads'
downloads.mkdir(exist_ok=True)
(downloads/'moevibe-cli.zip').write_bytes((OUT/cli['file']).read_bytes())
(downloads/'manifest.json').write_text(json.dumps({
    'schema_version': 1, 'version': version, 'sha256': cli['sha256'], 'bytes': cli['bytes'],
    'platform': 'Windows/Linux', 'node_minimum': 24,
    'files': {p: hashlib.sha256((ROOT/'cli'/p).read_bytes()).hexdigest() for p in cli_files}
}, indent=2)+'\n', encoding='utf8')
# Assemble the desktop plugin and marketplace from public allowlists. Never copy a user profile.
codex_source = ROOT/'codex-plugin'
codex_metadata = json.loads((codex_source/'.codex-plugin/plugin.json').read_text(encoding='utf8'))
if codex_metadata['version'] != version or f"export const VERSION = '{version}';" not in (ROOT/'cli/lib/codex-plugin.mjs').read_text(encoding='utf8'):
    raise SystemExit('Codex/WordPress version mismatch')
stage = ROOT/'.cache/codex-package'/version
stage.mkdir(parents=True, exist_ok=True)
codex_files = ('.codex-plugin/plugin.json', '.mcp.json', 'assets/moevibe-icon.png', 'skills/connect-wordpress/SKILL.md', 'skills/manage-wordpress/SKILL.md')
for field in ('logo', 'logoDark', 'composerIcon', 'composerIconDark'):
    if codex_metadata['interface'].get(field) != './assets/moevibe-icon.png':
        raise SystemExit('Missing paired Codex branding: ' + field)
if (codex_source/'assets/moevibe-icon.png').read_bytes() != (plugin/'assets/moevibe-icon.png').read_bytes():
    raise SystemExit('Codex/WordPress brand icon mismatch')
runtime_files = (*cli_files, 'codex-mcp.mjs', 'lib/codex-plugin.mjs')
release_files = []
for name in codex_files:
    relative='plugins/moevibe/'+name; target=stage/relative; target.parent.mkdir(parents=True,exist_ok=True)
    shutil.copyfile(codex_source/name,target); release_files.append(relative)
for name in runtime_files:
    relative='plugins/moevibe/cli/'+name; target=stage/relative; target.parent.mkdir(parents=True,exist_ok=True)
    shutil.copyfile(ROOT/'cli'/name,target); release_files.append(relative)
for name in ('Install-MoeVibe.ps1','Install-MoeVibe.cmd','Verify-MoeVibe.mjs','README.zh-TW.md'):
    shutil.copyfile(codex_source/name,stage/name); release_files.append(name)
catalog='.agents/plugins/marketplace.json'; (stage/catalog).parent.mkdir(parents=True,exist_ok=True)
(stage/catalog).write_text(json.dumps({'name':'moevibe-local','interface':{'displayName':'MoeVibe Local'},'plugins':[{'name':'moevibe','source':{'source':'local','path':'./plugins/moevibe'},'policy':{'installation':'AVAILABLE','authentication':'ON_INSTALL'},'category':'Productivity'}]},ensure_ascii=False,indent=2)+'\n',encoding='utf8')
release_files.append(catalog)
integrity = 'install-manifest.json'
(stage/integrity).write_text(json.dumps({'schema_version':1,'name':'moevibe','version':version,'files':{p.removeprefix('plugins/moevibe/'):hashlib.sha256((stage/p).read_bytes()).hexdigest() for p in release_files if p.startswith('plugins/moevibe/')}},indent=2)+'\n',encoding='utf8')
release_files.append(integrity)
codex = archive(f'moevibe-codex-{version}.zip', stage, 'moevibe-codex', only=release_files)
codex_upload = create_upload_archive(OUT/codex['file'], OUT/f'moevibe-codex-upload-{version}.zip')
(downloads/'moevibe-codex.zip').write_bytes((OUT/codex['file']).read_bytes())
(downloads/'codex-manifest.json').write_text(json.dumps({'schema_version':1,'version':version,'sha256':codex['sha256'],'bytes':codex['bytes'],'platform':'Windows','node_minimum':24,'files':{p:hashlib.sha256((stage/p).read_bytes()).hexdigest() for p in release_files}},indent=2)+'\n',encoding='utf8')
manifest = ROOT / "MANIFEST.current.sha256"
manifest.write_text("".join(hashlib.sha256(f.read_bytes()).hexdigest() + "  " + f.relative_to(ROOT).as_posix() + "\n" for f in sorted(included(ROOT)) if f != manifest), encoding="utf8")
files = [archive(f"moevibe-wordpress-{version}.zip", plugin, "moeart-site-bridge", ("tests", "composer.json", "composer.lock")), archive(f"moevibe-source-{version}.zip", ROOT, "moevibe"), cli, codex, codex_upload]
for item in files:
    with ZipFile(OUT / item['file']) as zipped:
        if zipped.testzip() is not None:
            raise SystemExit("ZIP CRC validation failed")
        for name in zipped.namelist():
            parts = Path(name).parts
            if name.startswith('/') or '..' in parts or any(p in SKIP for p in parts):
                raise SystemExit("Unsafe ZIP path: " + name)
        item['entries'] = len(zipped.namelist())
for tgz in sorted(OUT.glob("*.tgz")):
    files.append({"file": tgz.name, "bytes": tgz.stat().st_size, "sha256": hashlib.sha256(tgz.read_bytes()).hexdigest()})
(OUT / f"checksums-{version}.json").write_text(json.dumps(files, indent=2) + "\n")
(OUT / "checksums.json").write_text(json.dumps(files, indent=2) + "\n")
print(json.dumps(files, indent=2))
