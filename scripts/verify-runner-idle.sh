#!/bin/bash
set -euo pipefail
python3 - <<'PY'
from pathlib import Path
import json,subprocess,time
names=subprocess.check_output(['docker','ps','-a','--filter','name=moevibe-preview-','--format','{{.Names}}'],text=True).splitlines()
assert not names,'Preview container remains after terminal results'
Path('/opt/moevibe-runner/cleanup-idle.json').write_text(json.dumps({'passed':True,'checks':['no_preview_containers_after_cancellation_and_completed_jobs'],'checked_at':time.time()}))
print('PASS: no preview containers remain after cancellation and completed jobs')
PY
