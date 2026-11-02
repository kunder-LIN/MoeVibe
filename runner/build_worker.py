"""Compile virtual candidate source as uid 1000 inside the preview isolation policy."""
import json
import os
from pathlib import Path
import subprocess
import tempfile

payload = Path('/input/input.json').read_bytes()
env = {'PATH': '/usr/local/bin:/usr/bin:/bin', 'HOME': '/tmp', 'LANG': 'C.UTF-8',
       'ESBUILD_BINARY_PATH': '/opt/compiler/node_modules/@esbuild/linux-x64/bin/esbuild'}
try:
    with tempfile.TemporaryFile() as capture, tempfile.TemporaryFile() as source:
        source.write(payload); source.seek(0)
        proc = subprocess.Popen(['/usr/local/bin/node', '--max-old-space-size=384', '/opt/moevibe/build.cjs'],
            env=env, user=1000, group=1000, extra_groups=[], stdin=source, stdout=capture, stderr=subprocess.DEVNULL)
        proc.wait(timeout=40)
        capture.seek(0); raw=capture.read(1000001)
        if proc.returncode or len(raw)>1000000: raise ValueError('Compile failed')
        result=json.loads(raw)
except Exception:
    result={'passed':False,'checks':[{'name':'isolated_build','status':'failed'}],'files':{}}
print(json.dumps(result,ensure_ascii=False))
