"""Exercise the own CLI OAuth and stdio flow against an already running disposable native fixture."""
from pathlib import Path
import html
import argparse, base64, hashlib, json, os, queue, re, ssl, subprocess, threading, time
from urllib.request import Request, build_opener, HTTPSHandler, HTTPRedirectHandler
from urllib.parse import urlencode, urlparse, parse_qs
from urllib.error import HTTPError

ROOT=Path(__file__).resolve().parents[1]
parser=argparse.ArgumentParser();parser.add_argument('--cli-entry',type=Path);args=parser.parse_args()
latest=json.loads((ROOT/'.cache/wordpress-native/latest.json').read_text(encoding='utf8'))
run=Path(latest['run']);state=json.loads((run/'state.json').read_text(encoding='utf8'))
assert run.is_relative_to(ROOT/'.cache/wordpress-native') and urlparse(state['url']).hostname=='127.0.0.1'
profile=run/('cli-profile-'+str(time.time_ns()));url=state['url'];CREATE=getattr(subprocess,'CREATE_NO_WINDOW',0)
env={**os.environ,'NODE_EXTRA_CA_CERTS':str(run/'ca.pem'),'MOEVIBE_NATIVE_STATE':str(run/'state.json')}
entry=(args.cli_entry or ROOT/'cli/moevibe.mjs').resolve()
version=re.search(r'MoeVibe CLI ([0-9.]+(?:-[a-z0-9.]+)?) ',entry.read_text(encoding='utf8')).group(1)
base=['node',str(entry),'--site','isolated','--profile-dir',str(profile)]
report={'version':version,'cli_entry':str(entry.relative_to(ROOT)),'scope':'Synthetic local HTTPS WordPress and CurrentUser DPAPI only','checks':[]}
def check(ok,label):
    if not ok:raise AssertionError(label)
    report['checks'].append(label);print('PASS:',label,flush=True)
class NoRedirect(HTTPRedirectHandler):
    def redirect_request(self,*a,**kw):return None
opener=build_opener(HTTPSHandler(context=ssl.create_default_context(cafile=str(run/'ca.pem'))),NoRedirect())
cookies=json.loads((run/'browser-state.json').read_text())['cookies'];cookie='; '.join(c['name']+'='+c['value'] for c in cookies)
def http(target,body=None):
    headers={'Cookie':cookie,'Origin':url} if target.startswith(url+'/') else {}
    if body is not None:body=urlencode(body,doseq=True).encode()
    try:r=opener.open(Request(target,data=body,headers=headers),timeout=30)
    except HTTPError as e:r=e
    return r.status,r.headers,r.read().decode('utf8')
def command(args,expected=0):
    result=subprocess.run(base+args,env=env,cwd=ROOT,capture_output=True,creationflags=CREATE,timeout=45)
    if result.returncode!=expected:raise AssertionError('CLI exit mismatch for '+str(args[:2])+': '+str(result.returncode))
    return json.loads((result.stdout if expected==0 else result.stderr).decode('utf8'))
def owner_auth(args,allow=True):
    proc=subprocess.Popen(base+args+['--no-browser'],env=env,cwd=ROOT,stdin=subprocess.DEVNULL,stdout=subprocess.PIPE,stderr=subprocess.PIPE,creationflags=CREATE)
    messages=queue.Queue()
    def stderr_reader():
        for line in proc.stderr:messages.put(line.decode('utf8').strip())
        messages.put(None)
    thread=threading.Thread(target=stderr_reader,daemon=True);thread.start()
    try:
        deadline=time.monotonic()+35;auth_url=None
        while time.monotonic()<deadline:
            line=messages.get(timeout=35)
            if line is None:break
            if line.startswith(url+'/moevibe/oauth/authorize?'):auth_url=line;break
        if not auth_url:raise AssertionError('CLI did not start local OAuth')
        query=parse_qs(urlparse(auth_url).query);callback=query['redirect_uri'][0]
        check(http(callback+'?state=invalid&code=bad')[0]==400,'CLI callback rejects mismatched state')
        status,headers,_=http(auth_url);check(status==302,'CLI authorization reaches WP owner consent')
        status,_,page=http(headers['Location']);check(status==200,'CLI owner consent page loads')
        nonce=re.search(r'name="_wpnonce" value="([^"]+)"',page).group(1)
        if '--profile' in args:check('name="profile" value="developer"' in page,'CLI purpose arrives preselected on the actual WordPress consent page')
        consent=re.search(r'name="id" value="([^"]+)"',page).group(1)
        available={html.unescape(re.search(r'value="([^"]+)"',tag).group(1)) for tag in re.findall(r'<input[^>]*name="scopes\[\]"[^>]*>',page) if 'disabled=' not in tag}
        selected=[scope for scope in query['scope'][0].split() if scope in available]
        status,headers,_=http(url+'/wp-admin/admin-post.php',{'action':'moevibe_control','command':'consent','_wpnonce':nonce,'id':consent,'decision':'approve' if allow else 'deny','mode':'full' if '--profile' in args else 'ask','profile':query.get('moevibe_profile',['custom'])[0],'scopes[]':selected})
        check(status==302 and headers['Location'].startswith(callback),'Consent returns only to the registered CLI callback')
        check(http(headers['Location'])[0]==200,'CLI consumes owner callback')
        stdout=proc.stdout.read();code=proc.wait(timeout=35)
        if allow:
            check(code==0,'CLI stores verified OAuth grant in Windows DPAPI');return json.loads(stdout)
        check(code==4,'Cancelled scope upgrade returns denied');return None
    finally:
        if proc.poll() is None:proc.terminate();proc.wait(timeout=10)

first=owner_auth(['auth','login','--url',url+'/mcp'])
check(command(['auth','status'])['policy']['scopes']==['read'],'Initial own CLI grant remains read-only')
check(command(['plugins','list'],4)['status']=='insufficient_scope','CLI inventory needs explicit scope upgrade')
owner_auth(['access','request','--scopes','read,plugins:read'],allow=False)
check(command(['auth','status'])['policy']['scopes']==['read'],'Cancelled step-up preserves previous usable login')
scopes=['read','content:draft','content:trash','media:read','site:inspect','plugins:read','themes:read','health:read','cron:read','integrations:discover']
upgraded=owner_auth(['access','request','--scopes',','.join(scopes)])
check(upgraded['connection_id']==first['connection_id'],'Own CLI upgrade retains connection identity')
check(any(x['id']=='moeart-site-bridge/moeart-site-bridge.php' for x in command(['plugins','list'])['items']),'Own CLI reads actual WordPress plugin inventory')
sdk=subprocess.run(['node','scripts/verify-cli-stdio.mjs',str(profile),str(entry)],env=env,cwd=ROOT,capture_output=True,creationflags=CREATE,timeout=45)
check(sdk.returncode==0,'Official MCP SDK uses the same CLI login and discovers exactly the effective tools')
php=ROOT/'.cache/php-8.5.11/php.exe';ini=ROOT/'.cache/wordpress-native/php.ini'
def counts():
    p=subprocess.run([str(php),'-c',str(ini),'wordpress/tests/native-probe.php'],env=env,cwd=ROOT,input=json.dumps({'action':'token_counts','id':first['connection_id']}).encode(),capture_output=True,creationflags=CREATE)
    assert p.returncode==0;return json.loads(p.stdout)
before=counts()
script="import{Vault}from'./cli/lib/vault.mjs';await new Vault(process.argv[1]).run(async(s,save)=>{s.sites.isolated.expires_at=0;await save()})"
assert subprocess.run(['node','--input-type=module','-e',script,str(profile)],env=env,cwd=ROOT,capture_output=True,creationflags=CREATE).returncode==0
children=[subprocess.Popen(base+['auth','status'],env=env,cwd=ROOT,stdout=subprocess.PIPE,stderr=subprocess.PIPE,creationflags=CREATE) for _ in range(2)]
for child in children:
    child.communicate(timeout=45);check(child.returncode==0,'Concurrent CLI process reads shared refreshed login')
after=counts();check(after['access']==before['access']+1 and after['refresh']==before['refresh']+1,'Two processes consume exactly one refresh token')
proposal=run/'cli-proposal.json';proposal.write_text(json.dumps({'type':'post','title':'Synthetic CLI proposal','content':'Never published','request_id':'native-cli-write-01'}))
# Pending receipts are JSON on stdout with an explicit exit code 2.
pending=subprocess.run(base+['call','create_draft','--input',str(proposal)],env=env,cwd=ROOT,capture_output=True,creationflags=CREATE,timeout=45)
receipt=json.loads(pending.stdout);check(pending.returncode==2 and receipt['status']=='pending','Own CLI preserves required human approval and exit code 2')
repeat=subprocess.run(base+['call','create_draft','--input',str(proposal)],env=env,cwd=ROOT,capture_output=True,creationflags=CREATE,timeout=45)
check(repeat.returncode==2 and json.loads(repeat.stdout)['operation_id']==receipt['operation_id'],'Repeated CLI intent reads original operation rather than creating another')
developer=owner_auth(['access','request','--profile','developer'])
check(developer['connection_id']==first['connection_id'] and 'code:patch' in developer['scopes'],'Developer purpose expands the current supported scopes in one OAuth upgrade')
tools=command(['tools','list'])['tools'];check('deploy_code' not in [t['name'] for t in tools],'CLI hides deployment when no isolated runner is configured')
scaffold=run/'cli-scaffold.json';scaffold.write_text(json.dumps({'kind':'plugin','slug':'synthetic-cli-package','name':'Synthetic CLI Package','request_id':'cli-scaffold-01'}))
created=command(['code','scaffold','--input',str(scaffold)]);wid=created['result']['data']['workspace_id']
read=command(['code','show','--workspace',wid]);check(read['data']['target']=='plugin:synthetic-cli-package','CLI code scaffold and show read the encrypted workspace without installation')
validation=command(['code','validate','--workspace',wid,'--request-id','cli-validate-01']);check(validation['result']['result']['passed'],'CLI code validation runs the native PHP parser')
packaged=command(['code','package','--workspace',wid,'--request-id','cli-package-01']);check(packaged['result']['manifest']['installable'] and packaged['result']['manifest']['zip_bytes']>0,'CLI creates an actual installable ZIP from its scaffold')
check(not (run/'wordpress/wp-content/plugins/synthetic-cli-package').exists(),'Packaging a CLI workspace does not deploy or activate the plugin')
image_path=run/'cli-large.png'
image_script="$i=imagecreatetruecolor(512,512);imagefill($i,0,0,imagecolorallocate($i,80,120,200));imagepng($i,$argv[1],0);"
assert subprocess.run([str(php),'-c',str(ini),'-r',image_script,str(image_path)],env=env,capture_output=True,creationflags=CREATE).returncode==0
# The developer upgrade uses full mode. All chunk request IDs remain stable.
uploaded=command(['media','upload','--file',str(image_path),'--request-id','native-large-art-01'])
check(uploaded['status']=='succeeded' and uploaded['result']['data']['width']==512,'Own CLI uploads a real image above the former 128 KiB cap through scoped chunks')
repeated=command(['media','upload','--file',str(image_path),'--request-id','native-large-art-01'])
check(repeated['result']['data']['id']==uploaded['result']['data']['id'],'Repeating the same CLI upload reads original receipts without creating a second attachment')
check(command(['auth','logout'])['remote_revoked'],'Own CLI logout confirms remote grant revocation')
check(command(['auth','status'],3)['status']=='not_authenticated','CLI and local bridge lose the shared login after logout')
report['passed']=len(report['checks']);report['checked_at']=time.strftime('%Y-%m-%dT%H:%M:%S');(ROOT/f'docs/evidence/cli-native-{version}.json').write_text(json.dumps(report,ensure_ascii=False,indent=2)+'\n',encoding='utf8')
print(json.dumps({'passed':report['passed']}))
