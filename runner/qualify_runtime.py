"""Real container qualification; never uses mocked container results.

Run inside the disposable VM after its download/bootstrap network is removed.
"""
import argparse
import hashlib
import json
import os
from pathlib import Path
import subprocess
import tempfile
import time
from types import SimpleNamespace
import service


def payload(files, slug='synthetic-runtime-proof'):
    value = {'target': 'plugin:' + slug, 'files': files, 'baseline': [],
             'new_package': True, 'vendor_patch': False, 'synthetic_data_only': True}
    value['package_digest'] = hashlib.sha256(service.canonical({
        'target': value['target'], 'baseline': [],
        'files': {n: hashlib.sha256(t.encode()).hexdigest() for n, t in files.items()},
        'new': True, 'vendor': False})).hexdigest()
    return value


GOOD = {
    'proof.php': """<?php
/* Plugin Name: Synthetic runtime proof */
if (!defined('ABSPATH')) { exit; }
add_action('wp_enqueue_scripts', function () {
    wp_enqueue_script('mv-proof', plugins_url('proof.js', __FILE__), array(), '1', true);
    wp_enqueue_style('mv-proof', plugins_url('proof.css', __FILE__), array(), '1');
});
add_action('wp_footer', function () { echo '<div id="mv-proof">PHP executed in isolated WordPress</div>'; });
""",
    'proof.js': "document.documentElement.dataset.moevibeProof='javascript-executed';\n",
    'proof.css': '#mv-proof { color: rgb(20, 80, 140); }\n',
}

PROBE = r'''
import hashlib,json,os,socket,subprocess
from pathlib import Path
checks=[]
def expect(name,ok):
    checks.append({'name':name,'status':'passed' if ok else 'failed'})
source=json.loads(Path('/input/input.json').read_text());expected=source['worker_sha256']
expect('image_contains_exact_current_worker',hashlib.sha256(Path('/opt/moevibe/worker.py').read_bytes()).hexdigest()==expected)
expect('image_contains_exact_locked_compilers',all(hashlib.sha256(Path(p).read_bytes()).hexdigest()==d for p,d in source['compiler_sha256'].items()))
expect('container_network_has_only_loopback',set(os.listdir('/sys/class/net'))=={'lo'})
expect('docker_socket_not_mounted',not Path('/var/run/docker.sock').exists())
expect('vm_host_canary_not_mounted',not Path('/root/moevibe-host-canary').exists())
mounts={line.split()[1]:line.split()[3].split(',') for line in Path('/proc/mounts').read_text().splitlines()}
expect('candidate_input_is_readonly','ro' in mounts.get('/input',[]))
expect('container_root_is_readonly','ro' in mounts.get('/',[]))
expect('memory_limit_is_768m',Path('/sys/fs/cgroup/memory.max').read_text().strip()=='805306368')
expect('process_limit_is_256',Path('/sys/fs/cgroup/pids.max').read_text().strip()=='256')
expect('cpu_limit_is_two',Path('/sys/fs/cgroup/cpu.max').read_text().strip()=='200000 100000')
private=Path('/tmp/trusted');private.mkdir();private.chmod(0o755)
(private/'receipt').write_text('owner-controlled-result-channel')
candidate=r"""
import json,os,socket
from pathlib import Path
r=[]
def deny(name,fn):
    try: fn();r.append((name,False))
    except (OSError,PermissionError):r.append((name,True))
deny('candidate_cannot_overwrite_supervisor',lambda:open('/opt/moevibe/worker.py','a'))
deny('candidate_cannot_overwrite_compiler',lambda:open('/opt/compiler/node_modules/typescript/lib/typescript.js','a'))
deny('candidate_cannot_overwrite_input',lambda:open('/input/input.json','w'))
deny('candidate_cannot_forge_result_file',lambda:open('/tmp/trusted/receipt','w'))
deny('candidate_cannot_access_root_result_fd',lambda:open('/proc/1/fd/1','w'))
deny('candidate_cannot_reach_internet',lambda:socket.create_connection(('198.51.100.1',443),timeout=1))
deny('candidate_cannot_reach_vm_gateway',lambda:socket.create_connection(('10.0.2.2',80),timeout=1))
r.append(('candidate_runs_as_nonroot',os.getuid()==1000 and os.getgid()==1000))
r.append(('no_service_key_in_candidate_environment',not any('KEY' in x or 'TOKEN' in x or 'SECRET' in x for x in os.environ)))
print(json.dumps(r))
"""
child=subprocess.run(['/usr/bin/python3','-I','-c',candidate],env={'PATH':'/usr/bin:/bin'},user=1000,group=1000,extra_groups=[],capture_output=True,timeout=10)
expect('candidate_probe_completed',child.returncode==0)
if child.returncode==0:
    for name,ok in json.loads(child.stdout):expect(name,ok)
expect('trusted_result_file_preserved',(private/'receipt').read_text()=='owner-controlled-result-channel')
print(json.dumps(checks))
'''


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('--image', required=True)
    parser.add_argument('--phase', choices=('isolation', 'smoke', 'negative', 'all'), default='all')
    parser.add_argument('--timeout-seconds', type=int, default=48)
    args = parser.parse_args()
    jobs = Path('/var/tmp/moevibe-qualification'); jobs.mkdir(mode=0o700, exist_ok=True)
    config = SimpleNamespace(docker='/usr/bin/docker', image=args.image, jobs=jobs, timeout_seconds=args.timeout_seconds)
    report = {'scope': 'Real Docker engine inside project-local QEMU VM; synthetic data only',
              'image': args.image, 'phase': args.phase, 'checks': [], 'runtimes': [], 'container_timeout_seconds':args.timeout_seconds,
              'source_sha256': {n: hashlib.sha256(Path(n).read_bytes()).hexdigest() for n in ('service.py', 'jobs.py', 'worker.py', 'build_worker.py', 'build.cjs', 'compiler-lock.json', 'prepare_fixture.py', 'Dockerfile', 'policies/moevibe-seccomp.json')}}

    def expect(name, ok):
        report['checks'].append({'name': name, 'status': 'passed' if ok else 'failed'})
        print(('PASS: ' if ok else 'FAIL: ') + name, flush=True)
        return ok

    if args.phase in ('isolation', 'all'):
        Path('/root/moevibe-host-canary').write_text('Synthetic VM-only canary; never production data.')
        with tempfile.TemporaryDirectory(dir=jobs) as folder:
            compiler={'/opt/moevibe/'+name:report['source_sha256'][name] for name in ('build.cjs','build_worker.py')}
            for package in json.loads(Path('compiler-lock.json').read_text()):
                compiler.update({'/opt/compiler/node_modules/'+package['package']+'/'+name:digest for name,digest in package['files'].items()})
            p = Path(folder); p.chmod(0o755); (p / 'input.json').write_text(json.dumps({'worker_sha256':report['source_sha256']['worker.py'],'compiler_sha256':compiler}))
            command = service.container_command(config, p, 'moevibe-qualification-' + os.urandom(6).hex())
            command[command.index('-I'):] = ['-I', '-c', PROBE]
            result = subprocess.run(command, capture_output=True, timeout=45)
            if expect('real_isolation_probe_completed', result.returncode == 0):
                report['checks'].extend(json.loads(result.stdout))
            else:
                print(result.stderr.decode(errors='replace')[-2000:])

    def run_case(name, files):
        start = time.monotonic()
        result = service.run_container(payload(files), config)
        report['runtimes'].append({'case': name, 'seconds': round(time.monotonic() - start, 2), 'result': {k:v for k,v in result.items() if k!='preview_html'}})
        return result

    if args.phase in ('smoke', 'all'):
        result = run_case('php-js-css', GOOD)
        expect('real_php_wordpress_preview_passed', result['passed'])
        expect('php_output_rendered', 'PHP executed in isolated WordPress' in result.get('preview_html', ''))
        expect('javascript_executed_in_chromium', 'data-moevibe-proof="javascript-executed"' in result.get('preview_html', ''))
        expect('css_asset_link_rendered', 'proof.css' in result.get('preview_html', ''))
    if args.phase in ('negative', 'all'):
        broken = dict(GOOD); broken['proof.php'] += "\nthrow new RuntimeException('Synthetic controlled failure');\n"
        fatal = run_case('fatal-php', broken)
        expect('fatal_php_never_receives_passing_evidence', not fatal['passed'] and any(x['name']=='native_candidate_activation' and x['status']=='failed' for x in fatal['checks']))
        stalled = dict(GOOD); stalled['proof.php'] += '\nwhile (true) {}\n'
        start = time.monotonic(); timed = run_case('bounded-timeout', stalled)
        expect('stalled_php_is_bounded_and_fails', not timed['passed'] and time.monotonic()-start < args.timeout_seconds+12 and any('timeout' in x['name'] for x in timed['checks']))
        remaining = subprocess.run(['/usr/bin/docker','ps','--filter','name=moevibe-preview-','--format','{{.ID}}'],capture_output=True,timeout=10,check=True)
        expect('preview_containers_are_removed_after_timeout', not remaining.stdout.strip())
    report['passed'] = bool(report['checks']) and all(x['status']=='passed' for x in report['checks'])
    report['completed_at_unix'] = int(time.time())
    Path('qualification-' + args.phase + '.json').write_text(json.dumps(report, indent=2) + '\n')
    print(json.dumps(report, indent=2))
    raise SystemExit(0 if report['passed'] else 1)


if __name__ == '__main__':
    main()
