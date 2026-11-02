"""Trusted root supervisor inside an ephemeral no-network container.

All PHP, Node, database and browser processes drop to UID/GID 1000. They cannot
write this supervisor or its result channel. Only synthetic WordPress data is used.
"""
import hashlib
import json
import os
from pathlib import Path
import shutil
import socket
import subprocess
import sys
import tempfile
import time
import urllib.request

CHECKS = []
SITE = Path("/tmp/site")
ENV = {"PATH": "/usr/local/bin:/usr/bin:/bin", "HOME": "/tmp/home", "LANG": "C.UTF-8"}


def check(name, condition):
    CHECKS.append({"name": name, "status": "passed" if condition else "failed"})
    if not condition: raise RuntimeError(name)


def untrusted(command, **kwargs):
    timeout = kwargs.pop('timeout', 15)
    # A background browser child can inherit stdout after the browser exits.
    # Wait on the actual process, not EOF from every descendant. The anonymous
    # root-owned file lives in bounded tmpfs and is never a trusted result file.
    with tempfile.TemporaryFile(dir='/tmp/trusted') as capture:
        process = subprocess.Popen(command, env=ENV, user=1000, group=1000, extra_groups=[], stdin=subprocess.DEVNULL,
            stdout=capture, stderr=subprocess.DEVNULL, start_new_session=True, **kwargs)
        try:
            process.wait(timeout=timeout)
            capture.seek(0); output=capture.read(500001)
            if len(output)>500000: raise RuntimeError('Candidate output exceeds fixed bounds')
            return subprocess.CompletedProcess(command, process.returncode, output)
        except subprocess.TimeoutExpired:
            # Root has no CAP_KILL. A same-identity helper ends the complete child
            # process group; the outer container deadline remains a second bound.
            subprocess.run(['/bin/kill', '-KILL', '--', '-' + str(process.pid)], env=ENV,
                user=1000, group=1000, extra_groups=[], stdin=subprocess.DEVNULL,
                stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, timeout=2, check=False)
            process.wait(timeout=3)
            raise


def php(code):
    path = Path("/tmp/trusted/step.php"); path.write_text("<?php\n" + code); os.chmod(path, 0o644)
    return untrusted(["/usr/bin/php", "-d", "memory_limit=256M", str(path)])


def stop_child(process):
    # The supervisor does not need CAP_KILL: signal its nonroot children using
    # their own identity, then reap them as their parent.
    if process.poll() is not None: return
    untrusted(['/bin/kill', '-TERM', str(process.pid)], timeout=2)
    try: process.wait(timeout=3)
    except subprocess.TimeoutExpired:
        untrusted(['/bin/kill', '-KILL', str(process.pid)], timeout=2)
        process.wait(timeout=3)


def main():
    browser_seconds = int(sys.argv[1]) if len(sys.argv) > 1 else 35
    if not 15 <= browser_seconds <= 90: raise ValueError('Browser deadline outside fixed bounds')
    payload = json.loads(Path("/input/input.json").read_text())
    # The image contains only a clean WordPress fixture and optional licensed
    # package copies supplied by its owner; it must not contain any production DB.
    shutil.copytree("/opt/wordpress", SITE)
    shutil.copytree('/opt/synthetic-db', '/tmp/db')
    shutil.copy2('/opt/moevibe/wp-config.php', SITE / 'wp-config.php')
    for path in (Path("/tmp/home"), Path("/tmp/trusted")):
        path.mkdir(); os.chmod(path, 0o755)
    for directory, dirs, files in os.walk(SITE):
        # Root intentionally lacks DAC_OVERRIDE. Keep supervisor ownership of
        # directories while granting the synthetic WordPress group write access.
        os.chown(directory, 0, 1000); os.chmod(directory, 0o775)
        for name in files: os.chown(Path(directory) / name, 1000, 1000)
    os.chown("/tmp/home", 1000, 1000); os.chown("/tmp/db", 1000, 1000)
    for directory, dirs, files in os.walk('/tmp/db'):
        os.chown(directory, 1000, 1000)
        for name in files: os.chown(Path(directory) / name, 1000, 1000)
    check('synthetic_database_copied_fresh', Path('/tmp/db/rehearsal').is_dir())
    db = subprocess.Popen(["/usr/sbin/mariadbd", "--datadir=/tmp/db", "--socket=/tmp/db/mysql.sock", "--pid-file=/tmp/db/mysql.pid", "--skip-networking", "--skip-log-bin", "--innodb-buffer-pool-size=32M"], env=ENV, user=1000, group=1000, extra_groups=[], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    try:
        for _ in range(100):
            if Path("/tmp/db/mysql.sock").exists(): break
            if db.poll() is not None: break
            time.sleep(.05)
        check("synthetic_database_ready", Path("/tmp/db/mysql.sock").exists() and db.poll() is None)
        mu = SITE / "wp-content/mu-plugins"; mu.mkdir(exist_ok=True)
        (mu / "isolated.php").write_text("<?php add_filter('pre_http_request',fn()=>new WP_Error('isolated','No outbound traffic')); add_filter('pre_wp_mail',fn()=>true);")
        setup = php("require '/tmp/site/wp-load.php';if(!is_blog_installed()||get_option('active_plugins',array())!==array()){exit(5);}echo 'installed';")
        check("synthetic_wordpress_installed", setup.returncode == 0 and setup.stdout == b"installed")
        kind, slug = payload["target"].split(":", 1)
        target = SITE / "wp-content" / ("plugins" if kind == "plugin" else "themes") / slug
        if payload["new_package"]:
            check("new_target_absent", not target.exists()); target.mkdir(); os.chown(target, 0, 1000); os.chmod(target, 0o775)
        else:
            check("fixture_target_installed", target.is_dir())
            for name, digest in (payload["baseline"] or {}).items():
                path = target / name
                if not path.is_file() or path.is_symlink() or hashlib.sha256(path.read_bytes()).hexdigest() != digest: raise RuntimeError("fixture baseline mismatch")
            CHECKS.append({"name":"fixture_baseline_matches", "status":"passed"})
        for name in payload["baseline"]:
            if name not in payload["files"]: (target / name).unlink()
        for name, text in payload["files"].items():
            path = target / name; path.parent.mkdir(parents=True, exist_ok=True)
            parent = path.parent
            while parent != target:
                os.chown(parent, 0, 1000); os.chmod(parent, 0o775); parent = parent.parent
            if path.exists(): os.chown(path, 0, 1000)
            path.write_text(text); os.chown(path, 1000, 1000)
            if path.suffix == ".php" and untrusted(["/usr/bin/php", "-l", str(path)]).returncode != 0: check("php_syntax", False)
            if path.suffix in (".js", ".mjs", ".cjs") and untrusted(["/usr/local/bin/node", "--check", str(path)]).returncode != 0: check("javascript_syntax", False)
        check("candidate_syntax", True)
        # Fixed native activation recipe; no caller-provided shell or test commands.
        if kind == "plugin":
            action = "$entries=get_plugins('/" + slug + "'); if(count($entries)!==1){exit(5);} $r=activate_plugin('" + slug + "/'.array_key_first($entries)); if(is_wp_error($r)){exit(6);}"
        else:
            action = "$t=wp_get_theme('" + slug + "');if(!$t->exists()||$t->errors()){exit(5);}switch_theme('" + slug + "');"
        activated = php("require '/tmp/site/wp-load.php'; wp_set_current_user(1);require_once ABSPATH.'wp-admin/includes/plugin.php';" + action)
        if activated.returncode != 0:
            CHECKS.append({'name':'native_activation_exit_'+str(abs(activated.returncode)), 'status':'failed'})
        check("native_candidate_activation", activated.returncode == 0)
        web = subprocess.Popen(["/usr/bin/php", "-d", "memory_limit=256M", "-S", "127.0.0.1:8080", "-t", str(SITE)], env=ENV, user=1000, group=1000, extra_groups=[], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        try:
            # Probe the listening socket without executing candidate hooks.
            # Retrying slow HTTP requests would queue duplicate page executions
            # on PHP's single-process development server.
            listening = False
            for _ in range(100):
                try:
                    with socket.create_connection(('127.0.0.1',8080),timeout=.1): pass
                    listening = True; break
                except OSError:
                    if web.poll() is not None: break
                    time.sleep(.05)
            check('frontend_server_ready', listening)
            with urllib.request.urlopen('http://127.0.0.1:8080/',timeout=20) as response:
                check('frontend_http', response.status == 200)
                content = response.read(200001); check('frontend_bounded_output', 0 < len(content) <= 200000)
            browser = untrusted(["/usr/bin/chromium", "--headless=new", "--disable-gpu", "--disable-dev-shm-usage", "--disable-background-networking", "--no-first-run", "--dump-dom", "http://127.0.0.1:8080/"], timeout=browser_seconds)
            check("browser_render", browser.returncode == 0 and b"<html" in browser.stdout[:5000].lower())
            return browser.stdout.decode("utf-8", "replace")[:100000]
        finally:
            stop_child(web)
    finally:
        stop_child(db)


try:
    preview = main()
except BaseException as error:
    # Fixed categories aid environment diagnosis without disclosing candidate
    # messages, paths, source code or subprocess output.
    category = "timeout" if isinstance(error, subprocess.TimeoutExpired) else "permissions" if isinstance(error, PermissionError) else "runtime"
    CHECKS.append({"name":category+"_completed", "status":"failed"}); preview=""
print(json.dumps({"checks":CHECKS, "preview_html":preview}, ensure_ascii=False))
