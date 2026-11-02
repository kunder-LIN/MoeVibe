"""Isolated native OAuth diagnostics; uses only cached PHP/WordPress/MariaDB."""
from pathlib import Path
import argparse, hashlib, http.cookiejar, json, os, queue, secrets, shutil, socket, ssl, subprocess, threading, time
from urllib.request import Request, build_opener, HTTPSHandler, HTTPCookieProcessor, HTTPRedirectHandler
from urllib.error import HTTPError
from urllib.parse import urlencode, urlparse, parse_qs
import re

ROOT=Path(__file__).resolve().parents[1]
CACHE=ROOT/'.cache/wordpress-native'
PHP=ROOT/'.cache/php-8.5.11/php.exe'
INI=CACHE/'php.ini'
MARIA=CACHE/'mariadb-11.4.8-winx64/bin'
ARTIFACT=ROOT/'artifacts/oauth-diagnostics-20261016'
ARTIFACT.mkdir(parents=True,exist_ok=True)
parser=argparse.ArgumentParser();parser.add_argument('--baseline',action='store_true');parser.add_argument('--cli-recovery',action='store_true');args=parser.parse_args()
if args.baseline and args.cli_recovery:parser.error('CLI recovery applies to the current implementation only')
mode='baseline' if args.baseline else 'current'
run=CACHE/('diagnostics-'+mode+'-'+time.strftime('%Y%m%d-%H%M%S'));run.mkdir()
CREATE=getattr(subprocess,'CREATE_NO_WINDOW',0)
def port():
    with socket.socket() as s:s.bind(('127.0.0.1',0));return s.getsockname()[1]
dbport,phpport,tlsport=port(),port(),port();url=f'https://127.0.0.1:{tlsport}'
state={'wp':str(run/'wordpress'),'db_port':dbport,'db_password':secrets.token_urlsafe(32),'admin_password':secrets.token_urlsafe(32),'url':url}
statefile=run/'state.json';statefile.write_text(json.dumps(state))
env={**os.environ,'MOEVIBE_NATIVE_STATE':str(statefile),'OPENSSL_CONF':str(PHP.parent/'extras/ssl/openssl.cnf')}
processes=[];logs=[];report={'mode':mode,'checks':[],'production_touched':False,'fixture':str(run)}
def command(cmd,**kw):
    r=subprocess.run([str(x) for x in cmd],env=env,capture_output=True,creationflags=CREATE,timeout=kw.pop('timeout',120),**kw)
    if r.returncode:raise RuntimeError('Fixture command failed: '+r.stderr.decode('utf8','replace')[-1800:])
    return r.stdout.decode('utf8','replace')
def check(ok,label):
    if not ok:raise AssertionError(label)
    report['checks'].append(label);print('PASS:',label,flush=True)
def probe(action,**data):
    return json.loads(command([PHP,'-c',INI,ROOT/'wordpress/tests/oauth-diagnostics.php','probe'],input=json.dumps({'action':action,**data}).encode()))
def start(cmd,logname):
    log=(run/logname).open('wb');logs.append(log)
    p=subprocess.Popen([str(x) for x in cmd],env=env,stdout=log,stderr=log,creationflags=CREATE);processes.append(p);return p
class NoRedirect(HTTPRedirectHandler):
    def redirect_request(self,*a,**kw):return None
try:
    shutil.copytree(CACHE/'wordpress',run/'wordpress')
    plugin=run/'wordpress/wp-content/plugins/moeart-site-bridge'
    shutil.copytree(ROOT/'wordpress',plugin,ignore=shutil.ignore_patterns('tests','vendor','composer.json','composer.lock'))
    if args.baseline:
        snapshot=ARTIFACT/'before/wordpress/includes'
        for name in ('oauth.php','oauth-entities.php','http.php','store.php','admin.php'):
            shutil.copy2(snapshot/name,plugin/'includes'/name)
    report['source_sha256']={'wordpress/includes/'+p.name:hashlib.sha256(p.read_bytes()).hexdigest() for p in (plugin/'includes').glob('*.php')}
    report['test_sha256']={name:hashlib.sha256((ROOT/name).read_bytes()).hexdigest() for name in ('wordpress/tests/oauth-diagnostics.php','scripts/verify-oauth-diagnostics.py')}
    mu=run/'wordpress/wp-content/mu-plugins';mu.mkdir(exist_ok=True)
    (mu/'no-network.php').write_text("<?php add_filter('pre_http_request',fn()=>new WP_Error('test_no_outbound','Outbound HTTP blocked'));add_filter('pre_wp_mail',fn()=>true);",encoding='utf8')
    command([MARIA/'mariadb-install-db.exe','--datadir='+str(run/'db'),'--port='+str(dbport),'--silent'])
    start([MARIA/'mariadbd.exe','--defaults-file='+str(run/'db/my.ini'),'--bind-address=127.0.0.1','--port='+str(dbport),'--skip-log-bin','--console'],'database.log')
    for _ in range(100):
        try:
            with socket.create_connection(('127.0.0.1',dbport),timeout=.2):break
        except OSError:time.sleep(.2)
    report['environment']=json.loads(command([PHP,'-c',INI,ROOT/'wordpress/tests/native-setup.php']))
    report['environment']['php']=command([PHP,'-r','echo PHP_VERSION;'])
    native=json.loads(command([PHP,'-c',INI,ROOT/'wordpress/tests/oauth-diagnostics.php',mode]))
    for label in native['checks']:check(True,label)
    if not args.baseline:
        probe('reset_rates')
        handoff=json.loads(command([PHP,'-c',INI,ROOT/'wordpress/tests/oauth-handoff.php']))
        for label in handoff['checks']:check(True,label)
        report['handoff_checks']=handoff['passed']
        # Real HTTP entry guards and authenticated owner pages, behind a local TLS proxy.
        (run/'cert.cnf').write_text('[req]\ndistinguished_name=dn\nprompt=no\n[dn]\nCN=127.0.0.1\n[ca]\nbasicConstraints=critical,CA:TRUE\nkeyUsage=critical,keyCertSign,cRLSign\nsubjectKeyIdentifier=hash\n[server]\nsubjectAltName=IP:127.0.0.1,DNS:localhost\nbasicConstraints=critical,CA:FALSE\nkeyUsage=critical,digitalSignature,keyEncipherment\nextendedKeyUsage=serverAuth\nsubjectKeyIdentifier=hash\nauthorityKeyIdentifier=keyid,issuer\n')
        (run/'cert.php').write_text("<?php $c=['config'=>__DIR__.'/cert.cnf','private_key_bits'=>2048,'digest_alg'=>'sha256'];$ca=openssl_pkey_new($c);$r=openssl_csr_new(['commonName'=>'MoeVibe isolated test CA'],$ca,$c);$root=openssl_csr_sign($r,null,$ca,2,$c+['x509_extensions'=>'ca']);openssl_x509_export_to_file($root,__DIR__.'/ca.pem');$k=openssl_pkey_new($c);$r=openssl_csr_new(['commonName'=>'127.0.0.1'],$k,$c);$x=openssl_csr_sign($r,$root,$ca,2,$c+['x509_extensions'=>'server']);openssl_pkey_export_to_file($k,__DIR__.'/key.pem',null,$c);openssl_x509_export_to_file($x,__DIR__.'/cert.pem');")
        command([PHP,'-c',INI,run/'cert.php'])
        (run/'router.php').write_text("<?php $_SERVER['HTTPS']='on';$path=parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH);if($path!=='/'&&is_file(__DIR__.'/wordpress'.$path)){return false;}require __DIR__.'/wordpress/index.php';")
        start([PHP,'-c',INI,'-S',f'127.0.0.1:{phpport}','-t',run/'wordpress',run/'router.php'],'php.log')
        (run/'proxy.mjs').write_text("import https from 'node:https';import http from 'node:http';import fs from 'node:fs';const counts={};https.createServer({key:fs.readFileSync(new URL('key.pem',import.meta.url)),cert:fs.readFileSync(new URL('cert.pem',import.meta.url))},(req,res)=>{const p=new URL(req.url,'http://127.0.0.1').pathname;if(req.method==='POST'&&['/mcp','/moevibe/oauth/token'].includes(p)){counts[p]=(counts[p]||0)+1;fs.writeFileSync(new URL('request-counts.json',import.meta.url),JSON.stringify(counts))}const upstream=http.request({hostname:'127.0.0.1',port:"+str(phpport)+",path:req.url,method:req.method,headers:req.headers},r=>{res.writeHead(r.statusCode,r.headers);r.pipe(res)});upstream.on('error',()=>{res.writeHead(502);res.end()});req.pipe(upstream)}).listen("+str(tlsport)+",'127.0.0.1');")
        start(['node',run/'proxy.mjs'],'proxy.log')
        context=ssl.create_default_context(cafile=str(run/'ca.pem'))
        anonymous=build_opener(HTTPSHandler(context=context),NoRedirect())
        owner=build_opener(HTTPSHandler(context=context),HTTPCookieProcessor(http.cookiejar.CookieJar()),NoRedirect())
        def request(path,body=None,headers=None,client=None):
            if body is not None and not isinstance(body,bytes):body=urlencode(body,doseq=True).encode()
            try:r=(client or anonymous).open(Request(url+path,data=body,headers=headers or {}),timeout=20)
            except HTTPError as e:r=e
            return r.status,r.headers,r.read().decode('utf8','replace')
        for _ in range(50):
            try:request('/wp-login.php');break
            except OSError:time.sleep(.2)
        probe('reset_rates');session=probe('init')
        def reason_present(reason,route='token'):
            return any(json.loads(r['data']['object'] or '{}').get('reason')==reason and json.loads(r['data']['object'] or '{}').get('route')==route for r in probe('audit'))
        form={'Content-Type':'application/x-www-form-urlencoded'}
        probe('enabled',value=False)
        check(request('/moevibe/oauth/token',{},form)[0]==503 and reason_present('not_ready'),'HTTP unavailable gate retains 503 and emits bounded diagnostics')
        probe('enabled',value=True)
        check(request('/moevibe/oauth/token',{},dict(form,Host='wrong.invalid'))[0]==403 and reason_present('host_mismatch'),'HTTP Host gate retains 403 without logging the supplied Host')
        check(request('/moevibe/oauth/token',{},dict(form,Origin='https://other.invalid'))[0]==403 and reason_present('origin_mismatch'),'HTTP Origin gate retains 403 without logging the supplied Origin')
        check(request('/moevibe/oauth/token',b'{}',{'Content-Type':'application/json'})[0]==415 and reason_present('form_required'),'HTTP token Content-Type rejection is diagnosable')
        check(request('/moevibe/oauth/token',b'resource[]=synthetic',form)[0]==400 and reason_present('invalid_form'),'HTTP non-scalar form rejection is diagnosable')
        check(request('/moevibe/oauth/register',b'{',{'Content-Type':'application/json'})[0]==400 and reason_present('invalid_json','register'),'HTTP registration JSON rejection is diagnosable')
        refresh={'grant_type':'refresh_token','client_id':session['client']['client_id'],'refresh_token':session['tokens']['refresh_token']}
        s,_,b=request('/moevibe/oauth/token',refresh,form)
        check(s==400 and json.loads(b)['error']=='invalid_request' and reason_present('resource_missing'),'V1 is reproduced through the real HTTPS token endpoint')
        refresh['resource']=url+'/mcp';s,_,b=request('/moevibe/oauth/token',refresh,form)
        check(s==200,'Missing-resource HTTP rejection leaves refresh usable when resubmitted correctly')
        valid_tokens=json.loads(b);probe('revoke',id=session['connection'])
        s,_,b=request('/mcp',b'{"jsonrpc":"2.0","id":1,"method":"ping"}',{'Content-Type':'application/json','Accept':'application/json, text/event-stream','Authorization':'Bearer '+valid_tokens['access_token']})
        check(s==401 and json.loads(b)=={'error':'invalid_token'} and reason_present('connection_revoked','mcp'),'MCP retains generic public 401 while owner audit records revoked-connection cause')
        request('/wp-login.php',client=owner)
        s,_,_=request('/wp-login.php',{'log':'moevibe_owner','pwd':state['admin_password'],'wp-submit':'Log In','redirect_to':url+'/wp-admin/','testcookie':'1'},client=owner)
        check(s==302,'F6 uses a real WordPress browser-owner login session')
        query={'response_type':'code','client_id':session['client']['client_id'],'redirect_uri':session['client']['redirect_uris'][0],'scope':'read','state':'synthetic-recovery-state','code_challenge':'A'*43,'code_challenge_method':'S256','resource':url+'/mcp','connection_id':session['connection']}
        for state_name,label in [('revoked','原連線已撤銷'),('expired','原連線已到期')]:
            if state_name=='expired':probe('expire',id=session['connection'])
            s,h,b=request('/moevibe/oauth/authorize?'+urlencode(query),client=owner)
            check(s==302,'F6 '+state_name+' same-owner/client target reaches consent page')
            location=h['Location'];s,_,page=request(location.removeprefix(url),client=owner)
            check(s==200 and label in page and 'auth status' in page and '--new' in page and 'name="decision" value="approve"' not in page,'F6 '+state_name+' page explains recovery without offering implicit reactivation')
            consent_id=parse_qs(urlparse(location).query)['consent'][0]
            nonce=re.search(r'name="_wpnonce" value="([^"]+)"',page).group(1)
            s,_,b=request('/wp-admin/admin-post.php',{'action':'moevibe_control','command':'consent','id':consent_id,'_wpnonce':nonce,'decision':'approve','scopes[]':['read'],'mode':'ask'},headers={'Origin':url},client=owner)
            check(s==400 and label in b and probe('state',id=session['connection'])['state']==state_name,'F6 forged approval POST cannot revive '+state_name+' grant')
            s,h,b=request('/wp-admin/admin-post.php',{'action':'moevibe_control','command':'consent','id':consent_id,'_wpnonce':nonce,'decision':'deny'},headers={'Origin':url},client=owner)
            callback=urlparse(h.get('Location',''));params=parse_qs(callback.query)
            check(s==302 and (callback.scheme,callback.netloc,callback.path)==('https','client.invalid','/callback') and params=={'error':['access_denied'],'error_description':['connection_'+state_name],'state':['synthetic-recovery-state']} and probe('state',id=session['connection'])['state']==state_name,'F6 '+state_name+' return button ends login at the registered callback with a fixed safe reason')
            s,_,_=request('/wp-admin/admin-post.php',{'action':'moevibe_control','command':'consent','id':consent_id,'_wpnonce':nonce,'decision':'deny'},headers={'Origin':url},client=owner)
            check(s==400,'F6 '+state_name+' denied consent cannot be replayed')
        foreign=probe('init');query['client_id']=foreign['client']['client_id']
        s,_,b=request('/moevibe/oauth/authorize?'+urlencode(query),client=owner)
        check(s==400 and 'connection_unavailable' in b and '原連線已到期' not in b,'F6 foreign client receives no inactive-connection disclosure')
        s,_,b=request('/wp-admin/admin.php?page=moeart-site-bridge&tab=activity&activity_kind=oauth',client=owner)
        check(s==200 and 'host_mismatch' in b and 'resource_missing' in b,'Owner can read structured diagnostics through actual WordPress admin HTTP')
        if args.cli_recovery:
            env['NODE_EXTRA_CA_CERTS']=str(run/'ca.pem')
            report['cli_sha256']={name:hashlib.sha256((ROOT/name).read_bytes()).hexdigest() for name in ('cli/moevibe.mjs','cli/lib/login.mjs','cli/lib/client.mjs','cli/lib/vault.mjs')}
            def cli_auth(profile,allow):
                base=['node',str(ROOT/'cli/moevibe.mjs'),'--client','codex','--site','isolated','--profile-dir',str(profile)]
                proc=subprocess.Popen(base+['auth','login','--url',url+'/mcp','--no-browser'],env=env,cwd=ROOT,stdin=subprocess.DEVNULL,stdout=subprocess.PIPE,stderr=subprocess.PIPE,creationflags=CREATE)
                messages=queue.Queue();captured=[]
                def reader():
                    for line in proc.stderr:
                        line=line.decode('utf8').strip();captured.append(line);messages.put(line)
                    messages.put(None)
                thread=threading.Thread(target=reader,daemon=True);thread.start()
                try:
                    auth_url=None;deadline=time.monotonic()+40
                    while time.monotonic()<deadline:
                        line=messages.get(timeout=max(.1,deadline-time.monotonic()))
                        if line is None:break
                        if line.startswith(url+'/moevibe/oauth/authorize?'):auth_url=line;break
                    if not auth_url:raise AssertionError('Local CLI did not produce a fixture authorization request')
                    q=parse_qs(urlparse(auth_url).query);callback=q['redirect_uri'][0]
                    if urlparse(callback).hostname!='127.0.0.1':raise AssertionError('Non-loopback CLI callback rejected')
                    s,h,_=request(auth_url.removeprefix(url),client=owner)
                    if s!=302:raise AssertionError('CLI authorization did not reach owner consent')
                    s,_,page=request(h['Location'].removeprefix(url),client=owner)
                    if s!=200:raise AssertionError('CLI consent page unavailable')
                    nonce=re.search(r'name="_wpnonce" value="([^"]+)"',page).group(1)
                    consent_id=re.search(r'name="id" value="([^"]+)"',page).group(1)
                    s,h,_=request('/wp-admin/admin-post.php',{'action':'moevibe_control','command':'consent','id':consent_id,'_wpnonce':nonce,'decision':'approve' if allow else 'deny','scopes[]':['read'],'mode':'ask'},headers={'Origin':url},client=owner)
                    if s!=302 or h.get('Location','').split('?',1)[0]!=callback:raise AssertionError('Consent returned an unexpected CLI callback')
                    returned=anonymous.open(Request(h['Location']),timeout=20)
                    if returned.status!=200:raise AssertionError('CLI callback rejected owner response')
                    returned.read();proc.wait(timeout=30);thread.join(timeout=3)
                    if allow:
                        if proc.returncode!=0:raise AssertionError('Synthetic CLI initial login failed')
                        return json.loads(proc.stdout.read()),page
                    if proc.returncode!=3:raise AssertionError('Inactive CLI grant returned an unexpected exit code')
                    result=json.loads(next(line for line in reversed(captured) if line.startswith('{')))
                    return result,page
                finally:
                    if proc.poll() is None:proc.terminate();proc.wait(timeout=10)
                    for pipe in (proc.stdout,proc.stderr):pipe.close()
            for action,label in [('revoke','已撤銷'),('expire','已到期')]:
                profile=run/('cli-recovery-'+action)
                initial,_=cli_auth(profile,True)
                check(initial['status']=='authenticated','Native CLI '+action+' fixture completes real PKCE and DPAPI storage')
                vault_import=json.dumps((ROOT/'cli/lib/vault.mjs').as_uri())
                seed="import{Vault}from "+vault_import+";await new Vault(process.argv[1]).run(async(s,save)=>{s.clients.codex.sites.isolated.journal={'synthetic-unknown-01':{status:'unknown'}};await save()})"
                command(['node','--input-type=module','-e',seed,str(profile)])
                vault_hash=hashlib.sha256((profile/'credentials.dpapi').read_bytes()).hexdigest()
                probe(action,id=initial['connection_id'])
                before_counts=json.loads((run/'request-counts.json').read_text())
                result,page=cli_auth(profile,False)
                check(result['status']=='connection_inactive' and label in result['message'] and 'auth status' in result['message'] and '--new' in result['message'] and label in page,'Native CLI '+action+' receives the real F6 return button and exits with recovery guidance')
                check(hashlib.sha256((profile/'credentials.dpapi').read_bytes()).hexdigest()==vault_hash,'Native CLI '+action+' cancellation preserves encrypted tokens and unknown journal unchanged')
                check(json.loads((run/'request-counts.json').read_text())==before_counts,'Native CLI '+action+' cancellation sends no token exchange or MCP request')
                status=subprocess.run(['node',str(ROOT/'cli/moevibe.mjs'),'--client','codex','--site','isolated','--profile-dir',str(profile),'auth','status'],env=env,cwd=ROOT,capture_output=True,creationflags=CREATE,timeout=40)
                payload=json.loads(status.stderr.decode('utf8'))
                check(status.returncode==3 and payload['status']=='reauth_required','Native CLI '+action+' auth status synchronizes the stale active local grant')
    report['status']='passed'
except BaseException as error:
    report['status']='failed';report['failure']=str(error);raise
finally:
    for process in reversed(processes):
        process.terminate()
        try:process.wait(timeout=10)
        except subprocess.TimeoutExpired:process.kill();process.wait(timeout=10)
    for log in logs:log.close()
    report['completed_at']=time.strftime('%Y-%m-%dT%H:%M:%S%z');report['checks_count']=len(report['checks'])
    (ARTIFACT/(run.name+'-report.json')).write_text(json.dumps(report,ensure_ascii=False,indent=2)+'\n',encoding='utf8')
    (ARTIFACT/(mode+'-native.json')).write_text(json.dumps(report,ensure_ascii=False,indent=2)+'\n',encoding='utf8')
