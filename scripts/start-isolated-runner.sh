#!/bin/bash
set -euo pipefail
test "$(hostname)" = moevibe-isolated-test
cd /opt/moevibe-runner
test -s qualified-image.id
python3 - <<'PY'
from pathlib import Path
import hashlib,json
image=Path('qualified-image.id').read_text().strip()
for phase in ('isolation','smoke','negative'):
    report=json.loads(Path('qualification-'+phase+'.json').read_text())
    assert report['passed'] and report['image']==image and report['container_timeout_seconds']==120,'Current image and policy have not passed real qualification'
    for name,digest in report['source_sha256'].items():
        assert hashlib.sha256(Path(name).read_bytes()).hexdigest()==digest,'Runner changed after qualification'
PY
install -d -m 700 /var/lib/moevibe-local /var/tmp/moevibe-jobs
python3 - <<'PY'
from pathlib import Path
import secrets
p=Path('/var/lib/moevibe-local/runner.key')
if not p.exists():
    p.write_text(secrets.token_hex(32));p.chmod(0o600)
PY
cat > /etc/systemd/system/moevibe-test-runner.service <<EOF
[Unit]
Description=Project-local MoeVibe synthetic runner
Requires=docker.service
After=docker.service
[Service]
Type=simple
WorkingDirectory=/opt/moevibe-runner
ExecStart=/usr/bin/python3 -I /opt/moevibe-runner/service.py --key-file /var/lib/moevibe-local/runner.key --image $(cat qualified-image.id) --jobs /var/tmp/moevibe-jobs --timeout-seconds 120
Restart=no
UMask=0077
[Install]
WantedBy=multi-user.target
EOF
systemctl daemon-reload
systemctl start moevibe-test-runner
systemctl is-active moevibe-test-runner
