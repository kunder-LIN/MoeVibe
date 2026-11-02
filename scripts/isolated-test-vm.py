"""Project-local QEMU VM controller. No Windows feature or global settings changes.

Bootstrap has NAT for public package downloads. Normal starts use QEMU restricted
networking with one loopback-only SSH port. No shared host directories/devices.
"""
from pathlib import Path
import argparse
import io
import hashlib
import json
import os
import socket
import subprocess
import sys
import tarfile
import time

ROOT = Path(__file__).resolve().parents[1]
CACHE = ROOT / '.cache' / 'isolated-runner'
VM = CACHE / 'vm'
QEMU = CACHE / 'qemu' / 'qemu-system-x86_64.exe'
IMG = CACHE / 'qemu' / 'qemu-img.exe'
SSH = Path(os.environ.get('WINDIR', 'C:/Windows')) / 'System32/OpenSSH/ssh.exe'
KEYGEN = SSH.with_name('ssh-keygen.exe')
CREATE = getattr(subprocess, 'CREATE_NO_WINDOW', 0)


def call(args, **kwargs):
    return subprocess.run([str(x) for x in args], check=True, creationflags=CREATE, **kwargs)


def port():
    with socket.socket() as sock:
        sock.bind(('127.0.0.1', 0))
        return sock.getsockname()[1]


def seed():
    sys.path.insert(0, str(CACHE / 'python'))
    import pycdlib
    VM.mkdir(exist_ok=True)
    for filename in ('client-key', 'host-key'):
        if not (VM / filename).exists():
            call([KEYGEN, '-q', '-t', 'ed25519', '-N', '', '-f', VM / filename], stdout=subprocess.DEVNULL)
    public = (VM / 'client-key.pub').read_text().strip()
    host_private = (VM / 'host-key').read_text()
    config = {
        'hostname': 'moevibe-isolated-test', 'manage_etc_hosts': True,
        'disable_root': True, 'ssh_pwauth': False,
        'users': [{'name': 'moevibe', 'lock_passwd': True, 'shell': '/bin/bash',
                   'sudo': ['ALL=(ALL) NOPASSWD:ALL'], 'ssh_authorized_keys': [public]}],
        'ssh_keys': {'ed25519_private': host_private,
                     'ed25519_public': (VM / 'host-key.pub').read_text().strip()},
        'write_files': [{'path': '/etc/ssh/sshd_config.d/moevibe.conf',
                         'content': 'PasswordAuthentication no\nPermitRootLogin no\nAllowUsers moevibe\n'}],
        'runcmd': [['sh', '-c', 'echo MOEVIBE_VM_BOOTSTRAPPED']],
    }
    iso = pycdlib.PyCdlib(); iso.new(interchange_level=3, joliet=3, rock_ridge='1.09', vol_ident='CIDATA')
    data = {'user-data': '#cloud-config\n' + json.dumps(config),
            'meta-data': 'instance-id: moevibe-isolated-20261016\nlocal-hostname: moevibe-isolated-test\n'}
    for filename, value in data.items():
        raw = value.encode('utf8')
        iso.add_fp(io.BytesIO(raw), len(raw), iso_path='/' + filename.upper().replace('-', '_') + ';1',
                   rr_name=filename, joliet_path='/' + filename)
    iso.write(str(VM / 'seed.iso')); iso.close()
    if not (VM / 'disk.qcow2').exists():
        call([IMG, 'create', '-f', 'qcow2', '-F', 'qcow2', '-b', CACHE / 'downloads/debian-12-genericcloud-amd64.qcow2', VM / 'disk.qcow2', '24G'])


def ssh_args(state):
    return [str(SSH), '-F', 'NUL', '-i', str(VM / 'client-key'), '-p', str(state['ssh_port']),
            '-o', 'BatchMode=yes', '-o', 'IdentitiesOnly=yes', '-o', 'StrictHostKeyChecking=yes',
            '-o', 'UserKnownHostsFile=' + str(VM / 'known_hosts'), '-o', 'ConnectTimeout=8',
            'moevibe@127.0.0.1']


def start(bootstrap):
    old = json.loads((VM / 'state.json').read_text()) if (VM / 'state.json').exists() else None
    if old:
        try:
            with socket.create_connection(('127.0.0.1', old['qmp_port']), timeout=1):
                raise RuntimeError('The managed VM is already running; stop it before restarting.')
        except OSError:
            pass
    seed()
    ssh_port, qmp_port = port(), port()
    host = (VM / 'host-key.pub').read_text().split()
    (VM / 'known_hosts').write_text(f'[127.0.0.1]:{ssh_port} {host[0]} {host[1]}\n')
    network = 'user,id=net0,' + ('' if bootstrap else 'restrict=on,') + f'hostfwd=tcp:127.0.0.1:{ssh_port}-:22'
    command = [str(QEMU), '-L', str(CACHE / 'qemu/share'), '-machine', 'q35', '-accel', 'tcg,thread=multi',
               '-cpu', 'max', '-smp', '4', '-m', '4096', '-display', 'none', '-monitor', 'none',
               '-serial', 'file:' + str(VM / 'serial.log'), '-qmp', f'tcp:127.0.0.1:{qmp_port},server=on,wait=off',
               '-drive', f'file={VM / "disk.qcow2"},format=qcow2,if=virtio',
               '-drive', f'file={VM / "seed.iso"},format=raw,if=virtio,readonly=on',
               '-netdev', network, '-device', 'virtio-net-pci,netdev=net0', '-no-reboot']
    log = (VM / 'qemu.log').open('wb')
    proc = subprocess.Popen(command, stdin=subprocess.DEVNULL, stdout=log, stderr=log, creationflags=CREATE)
    state = {'pid': proc.pid, 'ssh_port': ssh_port, 'qmp_port': qmp_port,
             'mode': 'bootstrap-public-package-downloads' if bootstrap else 'restricted-no-outbound',
             'shared_host_directories': False, 'memory_mib': 4096, 'vcpus': 4, 'accelerator': 'tcg'}
    (VM / 'state.json').write_text(json.dumps(state, indent=2) + '\n')
    print(json.dumps(state), flush=True)
    deadline = time.monotonic() + 420
    while time.monotonic() < deadline:
        if proc.poll() is not None:
            raise RuntimeError('QEMU exited: ' + (VM / 'qemu.log').read_text(errors='replace')[:1500])
        result = subprocess.run(ssh_args(state) + ['true'], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, creationflags=CREATE)
        if result.returncode == 0:
            print('VM ready; SSH identity verified against the generated fixture host key.', flush=True)
            return
        time.sleep(3)
    raise TimeoutError('VM boot did not complete within 7 minutes; inspect the local serial log.')


def qmp_stop():
    state = json.loads((VM / 'state.json').read_text())
    with socket.create_connection(('127.0.0.1', state['qmp_port']), timeout=10) as sock:
        stream = sock.makefile('rwb')
        if 'QMP' not in json.loads(stream.readline()):raise RuntimeError('Managed QMP identity unavailable')
        stream.write(b'{"execute":"qmp_capabilities"}\n'); stream.flush()
        stream.readline()
        stream.write(b'{"execute":"system_powerdown"}\n'); stream.flush()
    deadline=time.monotonic()+45
    while time.monotonic()<deadline:
        try:
            with socket.create_connection(('127.0.0.1',state['qmp_port']),timeout=1):pass
        except OSError:
            print('VM stopped; the virtual disk is preserved.');return
        time.sleep(1)
    raise TimeoutError('Graceful shutdown still pending; do not restart or delete the virtual disk.')


def push_runner(code_only=False):
    state = json.loads((VM / 'state.json').read_text())
    archive = CACHE / 'runner-build.tar'
    with tarfile.open(archive, 'w') as bundle:
        for path in (ROOT / 'runner').iterdir():
            if path.is_file() and (path.suffix in {'.py', '.md', '.cjs'} or path.name in {'Dockerfile', '.dockerignore', 'compiler-lock.json'}):
                bundle.add(path, arcname=path.name, recursive=False)
        compiler_root=ROOT/'.cache/isolated-runner/compiler/node_modules'
        for package in json.loads((ROOT/'runner/compiler-lock.json').read_text()):
            for relative, digest in package['files'].items():
                path=compiler_root/package['package']/relative
                if hashlib.sha256(path.read_bytes()).hexdigest()!=digest: raise ValueError('Compiler file hash mismatch')
                bundle.add(path,arcname='compiler/node_modules/'+package['package']+'/'+relative,recursive=False)
        for path in (ROOT / 'runner/policies').iterdir():
            if path.is_file():bundle.add(path, arcname='policies/'+path.name, recursive=False)
        if not code_only:
            bundle.add(ROOT / '.cache/wordpress-native/wordpress-6.8.3.zip', arcname='wordpress-6.8.3.zip', recursive=False)
    with archive.open('rb') as source:
        call(ssh_args(state) + ['sudo mkdir -p /opt/moevibe-runner && sudo tar -xf - -C /opt/moevibe-runner'], stdin=source)
    print('Copied only runner sources and pristine WordPress distribution into the test VM.')


def tunnel():
    state = json.loads((VM / 'state.json').read_text())
    if state['mode'] != 'restricted-no-outbound':
        raise RuntimeError('Restart the VM without --bootstrap before connecting executable previews.')
    key = call(ssh_args(state) + ['sudo cat /var/lib/moevibe-local/runner.key'], capture_output=True).stdout.strip()
    if len(key) < 32: raise RuntimeError('Synthetic runner key unavailable')
    host_port = port()
    args = ssh_args(state)
    args[-1:-1] = ['-o', 'ExitOnForwardFailure=yes', '-L', f'127.0.0.1:{host_port}:127.0.0.1:8768', '-N']
    log = (VM / 'tunnel.log').open('wb')
    proc = subprocess.Popen(args, stdin=subprocess.DEVNULL, stdout=log, stderr=log, creationflags=CREATE)
    time.sleep(1)
    if proc.poll() is not None: raise RuntimeError('SSH loopback tunnel failed')
    (VM / 'runner-config.json').write_text(json.dumps({'url':f'http://127.0.0.1:{host_port}','key':key.decode('ascii')}))
    (VM / 'tunnel.json').write_text(json.dumps({'pid':proc.pid,'local_port':host_port,'scope':'Synthetic local VM only'}))
    print('Loopback runner tunnel ready. Synthetic configuration saved privately under .cache; no key printed.')


def collect_evidence():
    state = json.loads((VM / 'state.json').read_text())
    names = ['qualification-isolation.json','qualification-smoke.json','qualification-negative.json','vm-network-proof.json','built-image.json','cleanup-idle.json']
    script = "from pathlib import Path\nimport json\np=Path('/opt/moevibe-runner')\nprint(json.dumps({n:json.loads((p/n).read_text()) for n in " + repr(names) + " if (p/n).is_file()}))\n"
    result = call(ssh_args(state) + ['sudo python3 -'], input=script.encode(), capture_output=True)
    values = json.loads(result.stdout)
    destination = ROOT / 'docs/evidence/isolated-runner'; destination.mkdir(exist_ok=True)
    for name, value in values.items():
        if name not in names: raise RuntimeError('Unexpected evidence filename')
        (destination / name).write_text(json.dumps(value, indent=2) + '\n',encoding='utf8')
    receipts=json.loads((CACHE/'downloads.json').read_text())
    (destination/'host-environment.json').write_text(json.dumps({'scope':'Project-local portable VM only',
        'vm':{k:v for k,v in state.items() if k not in ('pid','ssh_port','qmp_port')},
        'downloads':receipts,'production_touched':False,'windows_global_installation':False},indent=2)+'\n')
    print('Collected public synthetic verification receipts: ' + ', '.join(values))


if __name__ == '__main__':
    parser = argparse.ArgumentParser()
    sub = parser.add_subparsers(dest='action', required=True)
    start_args = sub.add_parser('start'); start_args.add_argument('--bootstrap', action='store_true')
    sub.add_parser('stop')
    sub.add_parser('tunnel')
    sub.add_parser('collect-evidence')
    upload = sub.add_parser('push-runner'); upload.add_argument('--code-only', action='store_true')
    run = sub.add_parser('run'); run.add_argument('script', type=Path)
    config = parser.parse_args()
    if config.action == 'start': start(config.bootstrap)
    elif config.action == 'stop': qmp_stop()
    elif config.action == 'push-runner': push_runner(config.code_only)
    elif config.action == 'tunnel': tunnel()
    elif config.action == 'collect-evidence': collect_evidence()
    elif config.action == 'run':
        state = json.loads((VM / 'state.json').read_text())
        script = config.script.resolve()
        if not script.is_relative_to(ROOT): raise ValueError('Test scripts must be inside the project.')
        with script.open('rb') as source:
            call(ssh_args(state) + ['sudo', 'bash', '-se'], stdin=source)
