"""Paired Codex plugin OAuth against a running disposable native WordPress fixture only."""
from pathlib import Path
import argparse, html, json, os, queue, re, ssl, subprocess, threading, time
from urllib.request import Request, build_opener, HTTPSHandler, HTTPRedirectHandler
from urllib.parse import urlencode, urlparse, parse_qs
from urllib.error import HTTPError

ROOT=Path(__file__).resolve().parents[1]
parser=argparse.ArgumentParser();parser.add_argument('--run',type=Path,required=True);args=parser.parse_args()
run=args.run.resolve()
assert run.is_relative_to((ROOT/'.cache/wordpress-native').resolve())
state=json.loads((run/'state.json').read_text(encoding='utf8'));url=state['url']
assert urlparse(url).hostname=='127.0.0.1'
package=run/'downloaded-codex/moevibe-codex'
version=json.loads((package/'install-manifest.json').read_text(encoding='utf8'))['version']
isolated_home=run/('codex-home-'+str(time.time_ns()))
isolated_home.mkdir()
plugin=isolated_home/'plugins/cache/moevibe-local/moevibe'/version
entry=plugin/'cli/codex-mcp.mjs';profile=run/('codex-profile-'+str(time.time_ns()))
projectless=run/'projectless-chat';projectless.mkdir(exist_ok=True)
env={**os.environ,'NODE_EXTRA_CA_CERTS':str(run/'ca.pem'),'CODEX_HOME':str(isolated_home)};CREATE=getattr(subprocess,'CREATE_NO_WINDOW',0)
checks=[];process=None;sequence=0
# create_content prepares a draft snapshot and requires draft-read permission too.
APPROVED_SCOPES={'read','content:create','content:read:drafts','site:inspect'}
def check(ok,label):
    if not ok:raise AssertionError(label)
    checks.append(label)
class NoRedirect(HTTPRedirectHandler):
    def redirect_request(self,*a,**kw):return None
opener=build_opener(HTTPSHandler(context=ssl.create_default_context(cafile=str(run/'ca.pem'))),NoRedirect())
cookies=json.loads((run/'browser-state.json').read_text())['cookies'];cookie='; '.join(c['name']+'='+c['value'] for c in cookies)
def http(target,body=None):
    headers={'Cookie':cookie,'Origin':url} if target.startswith(url+'/') else {}
    if body is not None:body=urlencode(body,doseq=True).encode()
    try:r=opener.open(Request(target,data=body,headers=headers),timeout=30)
    except HTTPError as error:r=error
    return r.status,r.headers,r.read().decode('utf8')
def start():
    global process,messages
    process=subprocess.Popen(['node',str(entry),'--profile-dir',str(profile),'--no-browser'],env=env,cwd=projectless,stdin=subprocess.PIPE,stdout=subprocess.PIPE,stderr=subprocess.DEVNULL,creationflags=CREATE)
    messages=queue.Queue()
    def reader(proc,events):
        for line in proc.stdout:events.put(json.loads(line))
    threading.Thread(target=reader,args=(process,messages),daemon=True).start()
    rpc('initialize',{'protocolVersion':'2025-11-25','capabilities':{},'clientInfo':{'name':'synthetic-pair-test','version':'1.0'}})
def stop():
    if process and process.poll() is None:
        process.stdin.close()
        try:process.wait(timeout=15)
        except subprocess.TimeoutExpired:process.terminate();process.wait(timeout=10)
def rpc(method,params):
    global sequence
    sequence+=1;process.stdin.write((json.dumps({'jsonrpc':'2.0','id':sequence,'method':method,'params':params})+'\n').encode());process.stdin.flush()
    reply=messages.get(timeout=75)
    assert reply['id']==sequence and 'error' not in reply,'MCP protocol error'
    return reply['result']
def tool(name,arguments):
    value=rpc('tools/call',{'name':name,'arguments':arguments})
    if value.get('isError'):raise AssertionError('Tool failed: '+name+' '+value['content'][0]['text'])
    return json.loads(value['content'][0]['text'])
def consent(pending,allow=True):
    target=pending['authorization_url'];assert target.startswith(url+'/moevibe/oauth/authorize?')
    query=parse_qs(urlparse(target).query);callback=query['redirect_uri'][0]
    check(query['code_challenge_method']==['S256'] and urlparse(callback).hostname=='127.0.0.1','Pairing uses PKCE S256 and an exact loopback callback')
    check(http(callback+'?state=invalid&code=bad')[0]==400,'Real callback rejects mismatched OAuth state')
    status,headers,_=http(target);check(status==302,'Plugin authorization reaches the actual WordPress consent route')
    status,_,page=http(headers['Location']);check(status==200 and 'Codex' in page,'Consent identifies the actual Codex client')
    nonce=re.search(r'name="_wpnonce" value="([^"]+)"',page).group(1);consent_id=re.search(r'name="id" value="([^"]+)"',page).group(1)
    available={html.unescape(re.search(r'value="([^"]+)"',tag).group(1)) for tag in re.findall(r'<input[^>]*name="scopes\[\]"[^>]*>',page) if 'disabled=' not in tag}
    selected=sorted(APPROVED_SCOPES)
    check(set(selected).issubset(available) and set(selected).issubset(query['scope'][0].split()),'Current management profile and owner form both offer all four explicit test permissions')
    status,headers,_=http(url+'/wp-admin/admin-post.php',{'action':'moevibe_control','command':'consent','_wpnonce':nonce,'id':consent_id,'decision':'approve' if allow else 'deny','mode':'ask','profile':query.get('moevibe_profile',['custom'])[0],'scopes[]':selected})
    check(status==302 and headers['Location'].startswith(callback),'WordPress returns the decision only to the registered callback')
    check(http(headers['Location'])[0]==200,'Plugin receives the synthetic owner decision')
def settled(site):
    deadline=time.monotonic()+45
    while time.monotonic()<deadline:
        status=tool('connection_status',{'site':site})
        if status['status'] not in ('starting','awaiting_authorization'):return status
        time.sleep(.5)
    raise AssertionError('Pairing did not settle')
try:
    installer=subprocess.run([str(Path(os.environ['SystemRoot'])/'System32/WindowsPowerShell/v1.0/powershell.exe'),'-NoProfile','-NonInteractive','-ExecutionPolicy','Bypass','-File',str(package/'Install-MoeVibe.ps1')],env=env,cwd=projectless,capture_output=True,timeout=90,creationflags=CREATE)
    (run/'codex-installer.log').write_bytes(installer.stdout+installer.stderr)
    check(installer.returncode==0 and entry.is_file(),'WP-downloaded package installs through the shipped launcher without a source project or CLI login')
    start()
    expected_tools={'cancel_connection','connect_site','connection_status','disconnect_site','list_site_tools','list_sites','read_site','upload_plugin_package','write_site'}
    check({t['name'] for t in rpc('tools/list',{})['tools']}==expected_tools,'Downloaded Codex bundle exposes all connection, upload and site tools before login')
    check(tool('list_sites',{})['sites']==[],'Fresh isolated profile has no website access')
    pending=tool('connect_site',{'url':url,'profile':'management','open_browser':False});site=pending['site']
    check(pending['status']=='awaiting_authorization','Quick connection returns a link before owner consent')
    check(tool('connect_site',{'url':url,'profile':'management','open_browser':False})['login_id']==pending['login_id'],'Repeated connect reuses the pending authorization')
    consent(pending)
    connected=settled(site);connection_id=connected['connection_id']
    check(connected['status']=='authenticated' and connected['versions']['matched'],'Actual plugin and WordPress authenticate and report matching release versions')
    check(set(connected['scopes'])==APPROVED_SCOPES,'Only the four scopes explicitly approved in WordPress become effective')
    names=[t['name'] for t in tool('list_site_tools',{'site':site})['tools']]
    check('create_content' in names and 'create_draft' not in names and 'deploy_code' not in names,'Remote tool discovery includes the approved creation tool and excludes legacy draft and deployment tools')
    check(tool('read_site',{'site':site,'tool':'site_info'})['result'] is not None,'Bundled plugin reads the actual WordPress site')
    write={'site':site,'tool':'create_content','arguments':{'post_type':'post','title':'Synthetic paired plugin draft','content':'<p>Local fixture only.</p>','request_id':'codex-pair-write-01'}}
    receipt=tool('write_site',write)['result']
    check(receipt['status']=='pending' and receipt['approval_url'].startswith(url+'/'),'Draft write remains pending for owner approval')
    check(tool('write_site',write)['result']['operation_id']==receipt['operation_id'],'Repeated write intent reads the original operation')
    pending=tool('connect_site',{'url':url,'site':site,'profile':'developer','reauthorize':True,'open_browser':False});consent(pending,False)
    current=settled(site)
    check(current['status']=='authenticated' and current['connection_id']==connection_id and current['last_login']['status']=='denied','Cancelled step-up retains the original real connection')
    cli=subprocess.run(['node',str(plugin/'cli/moevibe.mjs'),'--client','codex','--site',site,'--profile-dir',str(profile),'auth','status'],env=env,capture_output=True,timeout=45,creationflags=CREATE)
    check(cli.returncode==0 and json.loads(cli.stdout)['policy']['connection_id']==connection_id,'Bundled CLI and Codex share the same encrypted authorization')
    stop();start()
    current=tool('connection_status',{'site':site})
    check(current['status']=='authenticated' and current['connection_id']==connection_id,'Restarted plugin uses the existing Windows DPAPI login without reauthorization')
    check(tool('disconnect_site',{'site':site})['remote_revoked'],'Explicit disconnect revokes the actual remote connection')
    check(tool('connection_status',{'site':site})['status']=='logged_out','Revoked local login cannot continue reading the site')
    report={'passed':len(checks),'checks':checks,'scope':'WP-downloaded package, actual isolated Codex installation, projectless cwd, native local HTTPS WordPress and Windows DPAPI; synthetic owner only. Consent in this suite uses HTTP form submission, not browser UI.'}
    (run/'codex-native.json').write_text(json.dumps(report,ensure_ascii=False,indent=2)+'\n',encoding='utf8')
    print(json.dumps(report,ensure_ascii=False))
finally:stop()
