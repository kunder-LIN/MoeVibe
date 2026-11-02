"""Regenerate bundled permission metadata from the reviewed catalog, without granting it."""
import json
import pathlib
import re

ROOT = pathlib.Path(__file__).resolve().parents[1]
rows = []
group = ''
for line in (ROOT / 'docs/PERMISSIONS-CATALOG.zh-TW.md').read_text(encoding='utf-8').splitlines():
    if line.startswith('## '):
        group = line[3:]
    match = re.match(r'\| ([A-J]\d\d) `([^`]+)`[^|]*\|(.+)\|$', line)
    if match:
        columns = [v.strip() for v in match[3].split('|')]
        rows.append(dict(id=match[1], scope=match[2], label=columns[0], approval=columns[1], boundary=columns[2], phase=columns[3], group=group))
assert len(rows) == 87 and len({r['id'] for r in rows}) == 87
(ROOT / 'wordpress/includes/catalog.json').write_text(json.dumps(rows, ensure_ascii=False, indent=2) + '\n', encoding='utf-8')
profiles = json.loads((ROOT / 'docs/permission-profiles.plan.json').read_text(encoding='utf-8'))
runtime = {k: profiles[k] for k in ('schema_version', 'profile_version', 'profiles', 'excluded')}
(ROOT / 'wordpress/includes/profiles.json').write_text(json.dumps(runtime, ensure_ascii=False, indent=2) + '\n', encoding='utf-8')
print(f'Bundled {len(rows)} catalog rows and {len(runtime["profiles"])} profiles; no grants changed.')
