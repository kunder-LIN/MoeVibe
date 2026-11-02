"""Owner-operated runner gateway. Candidate code executes only inside a locked-down container.

The signing key stays in this process and is NEVER passed to the container.
Build and qualify the image on an existing isolated test host before connecting it.
"""
import argparse
import hashlib
import hmac
import http.server
import json
import os
from pathlib import Path
import re
import shutil
import subprocess
import tempfile
import time
import threading
import importlib.util
# The service runs with Python -I. Load only this root-owned sibling module,
# never a module from the candidate directory, current directory or PYTHONPATH.
_jobs_spec = importlib.util.spec_from_file_location('moevibe_trusted_jobs', Path(__file__).with_name('jobs.py'))
_jobs_module = importlib.util.module_from_spec(_jobs_spec)
_jobs_spec.loader.exec_module(_jobs_module)
PreviewJobs = _jobs_module.PreviewJobs


def canonical(value):
    return json.dumps(value, ensure_ascii=False, sort_keys=True, separators=(",", ":")).replace("\u2028", "\\u2028").replace("\u2029", "\\u2029").encode("utf-8")


def validate(payload):
    if not isinstance(payload, dict) or set(payload) != {"target", "files", "baseline", "new_package", "vendor_patch", "package_digest", "synthetic_data_only"}:
        raise ValueError("Invalid payload fields")
    if not re.fullmatch(r"(plugin|theme):[a-zA-Z0-9][a-zA-Z0-9_-]{1,99}", payload["target"]):
        raise ValueError("Invalid target")
    files = payload["files"]
    if not isinstance(files, dict) or not 1 <= len(files) <= 300 or not all(isinstance(x, bool) for x in [payload["new_package"], payload["vendor_patch"]]) or payload["synthetic_data_only"] is not True:
        raise ValueError("Invalid package")
    total = 0
    for name, text in files.items():
        if not re.fullmatch(r"[A-Za-z0-9_][A-Za-z0-9_./-]{0,239}", name) or any(x in ("", ".", "..") for x in name.split("/")) or not isinstance(text, str) or "\0" in text:
            raise ValueError("Invalid source")
        size = len(text.encode("utf-8")); total += size
        if size > 2097152: raise ValueError("File too large")
    if total > 33554432 or len(set(n.lower() for n in files)) != len(files):
        raise ValueError("Package bounds exceeded")
    baseline = payload["baseline"]
    if not (isinstance(baseline, dict) or baseline == []) or len(baseline) > 300:
        raise ValueError("Invalid baseline")
    for name, digest in (baseline or {}).items():
        if not re.fullmatch(r"[A-Za-z0-9_][A-Za-z0-9_./-]{0,239}", name) or any(x in ("", ".", "..") for x in name.split("/")) or not re.fullmatch(r"[0-9a-f]{64}", digest):
            raise ValueError("Invalid baseline entry")
    expected = hashlib.sha256(canonical({"target": payload["target"], "baseline": baseline,
        "files": {n: hashlib.sha256(t.encode("utf-8")).hexdigest() for n, t in files.items()},
        "new": payload["new_package"], "vendor": payload["vendor_patch"]})).hexdigest()
    if not hmac.compare_digest(expected, payload["package_digest"]): raise ValueError("Digest mismatch")


def container_command(config, path, name):
    """The production launch policy is also used by native qualification probes."""
    seconds = getattr(config, 'timeout_seconds', 48)
    if type(seconds) is not int or not 30 <= seconds <= 120:
        raise ValueError('Container deadline must be 30 to 120 seconds')
    return [config.docker, "run", "--rm", "--pull=never", "--name", name,
        "--network=none", "--read-only", "--cap-drop=ALL", "--cap-add=SETUID", "--cap-add=SETGID", "--cap-add=CHOWN",
        "--security-opt=no-new-privileges:true", "--security-opt=seccomp=" + str(Path(__file__).parent / "policies/moevibe-seccomp.json"),
        "--pids-limit=256", "--memory=768m", "--cpus=2", "--user=0:0",
        "--tmpfs=/tmp:rw,noexec,nodev,nosuid,size=512m,mode=1777", "--mount", f"type=bind,src={path},dst=/input,readonly",
        "--entrypoint=/usr/bin/python3", config.image, "-I", "/opt/moevibe/worker.py", str(min(90, seconds - 10))]


def validate_build(payload):
    candidate = {k:v for k,v in payload.items() if k not in ('recipe','entry','output')}
    validate(candidate)
    if payload.get('recipe') != 'wordpress-browser-v1': raise ValueError('Unsupported build recipe')
    for field in ('entry','output'):
        name=payload.get(field,'')
        if not isinstance(name,str) or not re.fullmatch(r'[A-Za-z0-9_][A-Za-z0-9_./-]{0,239}',name) or any(p in ('','.','..') for p in name.split('/')):
            raise ValueError('Invalid build path')
    if payload['entry'] not in payload['files'] or not re.search(r'\.(ts|tsx|jsx|js)$',payload['entry']) or not payload['output'].endswith('.js') or payload['entry']==payload['output']:
        raise ValueError('Invalid build entry or output')


def run_container(payload, config, cancel=None, build=False):
    (validate_build if build else validate)(payload)
    # Only this generated directory is shared with the container. No host home,
    # Docker socket, service key, environment secrets or real site data is mounted.
    with tempfile.TemporaryDirectory(prefix="moevibe-preview-", dir=config.jobs) as folder:
        path = Path(folder); os.chmod(path, 0o755)
        (path / "input.json").write_bytes(canonical(payload)); os.chmod(path / "input.json", 0o644)
        name = "moevibe-preview-" + os.urandom(12).hex()
        command = container_command(config, path, name)
        if build: command[-2:] = ['/opt/moevibe/build_worker.py']
        with tempfile.TemporaryFile() as capture:
            proc = subprocess.Popen(command, stdin=subprocess.DEVNULL, stdout=capture, stderr=subprocess.DEVNULL)
            deadline = time.monotonic() + getattr(config, 'timeout_seconds', 48)
            try:
                while proc.poll() is None:
                    if (cancel is not None and cancel.is_set()) or time.monotonic() >= deadline:
                        subprocess.run([config.docker, "rm", "--force", name], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, timeout=10, check=False)
                        proc.wait(timeout=10)
                        return {"passed": False, "checks": [{"name": "cancelled" if cancel is not None and cancel.is_set() else "isolated_runtime_timeout", "status": "failed"}], "preview_html": ""}
                    time.sleep(.1)
                capture.seek(0)
                result = subprocess.CompletedProcess(command, proc.returncode, capture.read(2000001 if build else 500001))
            finally:
                if proc.poll() is None:
                    subprocess.run([config.docker, "rm", "--force", name], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, timeout=10, check=False)
                    proc.kill(); proc.wait(timeout=5)
        if result.returncode or len(result.stdout) > (2000000 if build else 500000):
            return {"passed": False, "checks": [{"name": "isolated_runtime", "status": "failed"}], "preview_html": ""}
        value = json.loads(result.stdout)
        if not isinstance(value.get("checks"), list) or not value["checks"] or len(value["checks"]) > 80:
            raise ValueError("Worker result unavailable")
        for item in value["checks"]:
            if not re.fullmatch(r"[a-z0-9_]{1,100}", item.get("name", "")) or item.get("status") not in ("passed", "failed", "blocked"):
                raise ValueError("Worker check invalid")
        value["passed"] = all(x["status"] == "passed" for x in value["checks"])
        value["preview_html"] = str(value.get("preview_html", ""))[:100000]
        return value


def handler(config, key):
    seen = {}
    nonce_lock = threading.Lock()
    build_slot = threading.BoundedSemaphore(1)
    def execute_preview(payload, cancel):
        with build_slot: return run_container(payload, config, cancel)
    jobs = PreviewJobs(config.jobs, execute_preview) if hasattr(config, "jobs") else None

    class Handler(http.server.BaseHTTPRequestHandler):
        def log_message(self, *_): pass  # Never log request bodies, keys or candidate source.

        def do_POST(self):
            if self.path not in ("/v1/run", "/v1/jobs", "/v1/status", "/v1/cancel", "/v1/health", "/v1/build"): self.send_error(404); return
            try:
                self.connection.settimeout(10)
                length = int(self.headers.get("Content-Length", "0"))
                if not 0 < length <= 64 * 1024 * 1024: raise ValueError()
                raw = self.rfile.read(length)
                signature = self.headers.get("X-MoeVibe-Signature", "")
                if not hmac.compare_digest(hmac.new(key, raw, hashlib.sha256).hexdigest(), signature):
                    self.send_error(401); return
                request = json.loads(raw); now = int(time.time())
                nonce = request.get("nonce", "")
                actions = {"/v1/run":"preview", "/v1/jobs":"submit", "/v1/status":"status", "/v1/cancel":"cancel", "/v1/health":"health", "/v1/build":"build"}
                with nonce_lock:
                    for old, stamp in list(seen.items()):
                        if stamp < now - 120: del seen[old]
                    if request.get("protocol") != "moevibe-runner/1" or request.get("action") != actions[self.path] or not re.fullmatch(r"[a-f0-9]{48}", nonce) or abs(now - request.get("timestamp", 0)) > 60 or nonce in seen or len(seen) >= 5000:
                        raise ValueError()
                    seen[nonce] = now
                payload = request["payload"]
                digest = payload.get("package_digest", "")
                if self.path == '/v1/build':
                    if not build_slot.acquire(blocking=False): raise ValueError('Compiler busy')
                    try: result = run_container(payload, config, build=True)
                    finally: build_slot.release()
                elif self.path == "/v1/run":
                    if not build_slot.acquire(blocking=False): raise ValueError('Runner busy')
                    try: result = run_container(payload, config)
                    finally: build_slot.release()
                elif self.path == "/v1/jobs":
                    candidate = dict(payload); job_id = candidate.pop('job_id'); validate(candidate)
                    result = jobs.submit(job_id, candidate)
                elif self.path in ("/v1/status", "/v1/cancel"):
                    if set(payload) != {'job_id', 'package_digest'}: raise ValueError()
                    result = jobs.status(payload['job_id'], digest, self.path == '/v1/cancel')
                else:
                    if payload != {'package_digest': '0'*64}: raise ValueError()
                    result = {'service_ready': True, 'async_protocol': 1, 'image': config.image, 'max_queued': 4, 'runtime_tested': False}
                result.update(protocol="moevibe-runner/1", nonce=nonce, timestamp=int(time.time()), package_digest=digest, isolation="container-no-network-synthetic-db")
                response = canonical(result)
                self.send_response(200); self.send_header("Content-Type", "application/json"); self.send_header("Cache-Control", "no-store")
                self.send_header("Content-Length", str(len(response)))
                self.send_header("X-MoeVibe-Signature", hmac.new(key, response, hashlib.sha256).hexdigest()); self.end_headers(); self.wfile.write(response)
            except (ValueError, KeyError, TypeError, OSError, subprocess.SubprocessError):
                self.send_error(422, "Runner request could not be confirmed")
    return Handler


if __name__ == "__main__":
    parser = argparse.ArgumentParser()
    parser.add_argument("--key-file", type=Path, required=True)
    parser.add_argument("--image", required=True, help="Qualified local image pinned as name@sha256:digest")
    parser.add_argument("--jobs", type=Path, required=True)
    parser.add_argument("--port", type=int, default=8768)
    parser.add_argument("--docker", default="docker")
    parser.add_argument("--timeout-seconds", type=int, default=48, help="Owner-selected container deadline, 30 to 120 seconds")
    config = parser.parse_args()
    if not 30 <= config.timeout_seconds <= 120: parser.error('Container deadline must be 30 to 120 seconds')
    if not re.fullmatch(r"(?:[A-Za-z0-9._:/-]+@)?sha256:[a-f0-9]{64}", config.image): parser.error("Image must be pinned by digest or local content ID")
    key = config.key_file.read_bytes().strip()
    if len(key) < 32: parser.error("Use a separate service key of at least 32 bytes")
    config.jobs.mkdir(parents=True, exist_ok=True); os.chmod(config.jobs, 0o700)
    config.docker = shutil.which(config.docker) or parser.error("Container runtime unavailable")
    http.server.ThreadingHTTPServer(("127.0.0.1", config.port), handler(config, key)).serve_forever()
