"""Keep CLI mutation journaling aligned with the closed PHP action registry."""
import json
from pathlib import Path
import re
import subprocess
import sys

ROOT = Path(__file__).resolve().parents[1]
php = ROOT / '.cache/php-8.5.11/php.exe'
source = "define('ABSPATH', getcwd()); $a=require 'wordpress/includes/management-actions.php'; echo json_encode(array_map(fn($v)=>$v['read'],$a));"
result = subprocess.run([str(php), '-n', '-r', source], cwd=ROOT, capture_output=True, check=True, timeout=10)
actions = json.loads(result.stdout)
writes = ['create_draft', 'update_draft', 'trash_draft'] + [k for k, v in actions.items() if not v]
reads = ['site_info', 'get_policy', 'get_operation', 'list_content', 'get_content', 'list_media', 'access_catalog', 'inspect_site', 'list_plugins', 'list_themes', 'get_site_health', 'list_cron', 'discover_integrations'] + [k for k, v in actions.items() if v]
assert len(writes + reads) == len(set(writes + reads))
path = ROOT / 'cli/lib/client.mjs'
text = path.read_text(encoding='utf8')
updated, count = re.subn(r'export const WRITES = new Set\([^\n]+\);\nconst READS = new Set\([^\n]+\);', 'export const WRITES = new Set(' + json.dumps(writes) + ');\nconst READS = new Set(' + json.dumps(reads) + ');', text)
assert count == 1
if '--check' in sys.argv:
    current_writes=json.loads(re.search(r'export const WRITES = new Set\((\[[^\n]+\])\);',text).group(1))
    current_reads=json.loads(re.search(r'const READS = new Set\((\[[^\n]+\])\);',text).group(1))
    # These are sets: source ordering is not a permission change. Duplicates,
    # missing names and incorrect read/write classification still fail closed.
    if set(writes)!=set(current_writes) or set(reads)!=set(current_reads) or len(current_writes+current_reads)!=len(set(current_writes+current_reads)):
        raise SystemExit('CLI classification drift: run scripts/sync-cli-tools.py and review names AND read/write classifications.')
else:
    path.write_text(updated, encoding='utf8')
print(f'Classified {len(writes)} writes and {len(reads)} reads; all writes retain local idempotency journals.')
