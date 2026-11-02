#!/bin/bash
set -euo pipefail
test "$(hostname)" = moevibe-isolated-test
cd /opt/moevibe-runner
python3 - <<'PY'
import json,socket
checks=[]
for name,ip in [('external_https','1.1.1.1'),('host_gateway','10.0.2.2')]:
    try:
        with socket.create_connection((ip,443),timeout=2):pass
        checks.append({'name':name+'_blocked','passed':False})
    except OSError:checks.append({'name':name+'_blocked','passed':True})
open('vm-network-proof.json','w').write(json.dumps(checks,indent=2))
assert all(x['passed'] for x in checks),'VM must be restarted with restricted networking'
print('PASS: VM outbound connections are blocked',flush=True)
PY
python3 qualify_runtime.py --image "$(cat qualified-image.id)" --timeout-seconds 120 --phase isolation
python3 qualify_runtime.py --image "$(cat qualified-image.id)" --timeout-seconds 120 --phase smoke
python3 qualify_runtime.py --image "$(cat qualified-image.id)" --timeout-seconds 120 --phase negative
