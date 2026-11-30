"""Real WordPress + InnoDB + HTTPS tests, isolated under .cache, no production access."""
from pathlib import Path
import argparse, base64, hashlib, html, http.cookiejar, io, json, os, re, secrets, shutil, socket, ssl, subprocess, sys, time
from urllib.request import Request, build_opener, HTTPCookieProcessor, HTTPSHandler, HTTPRedirectHandler
from urllib.parse import urlencode, urlparse, parse_qs
from urllib.error import HTTPError
from zipfile import ZipFile

ROOT = Path(__file__).resolve().parents[1]
CACHE = ROOT / '.cache' / 'wordpress-native'
PHP = ROOT / '.cache' / 'php-8.5.11' / 'php.exe'
INI = CACHE / 'php.ini'
MARIA = CACHE / 'mariadb-11.4.8-winx64' / 'bin'
CREATE = getattr(subprocess,'CREATE_NO_WINDOW',0)
VERSION = re.search(r'^ \* Version: ([0-9.]+(?:-[a-z0-9.]+)?)$', (ROOT/'wordpress/moeart-site-bridge.php').read_text(encoding='utf8'), re.M).group(1)
parser=argparse.ArgumentParser();parser.add_argument('--serve',action='store_true');parser.add_argument('--architecture',action='store_true');parser.add_argument('--optimization-only',action='store_true');parser.add_argument('--plugin-zip',type=Path);parser.add_argument('--upgrade-from',type=Path);parser.add_argument('--management-only',action='store_true');parser.add_argument('--full-access-only',action='store_true');parser.add_argument('--native-admin-only',action='store_true');parser.add_argument('--updater-only',action='store_true');parser.add_argument('--integrations',action='store_true');parser.add_argument('--core-update',action='store_true');parser.add_argument('--development-only',action='store_true');parser.add_argument('--runner-config',type=Path);parser.add_argument('--php-dir',type=Path);parser.add_argument('--wordpress-zip',type=Path)
parser.add_argument('--archived-connections-only',action='store_true')
args=parser.parse_args()
if args.php_dir:
    phpdir=args.php_dir.resolve()
    if not phpdir.is_relative_to((ROOT/'.cache').resolve()):parser.error('Test PHP must be in the project cache')
    PHP=phpdir/'php.exe';INI=phpdir/'moevibe-test.ini'
if args.wordpress_zip and args.integrations:parser.error('Custom WordPress distribution and integrations are separate matrix entries')
if args.upgrade_from and not args.plugin_zip:parser.error('--upgrade-from requires the target --plugin-zip')
run = CACHE / ('run-' + time.strftime('%Y%m%d-%H%M%S'));run.mkdir()
def port():
    with socket.socket() as s: s.bind(('127.0.0.1',0));return s.getsockname()[1]
dbport,phpport,tlsport=port(),port(),port()
url=f'https://127.0.0.1:{tlsport}'
state={'wp':str(run/'wordpress'),'db_port':dbport,'db_password':secrets.token_urlsafe(32),'admin_password':secrets.token_urlsafe(32),'url':url,'integrations':args.integrations}
runner_url=None
if args.development_only:
    if not args.runner_config:parser.error('--development-only requires a local synthetic --runner-config')
    runner_file=args.runner_config.resolve()
    if not runner_file.is_relative_to((ROOT/'.cache').resolve()):parser.error('Synthetic runner configuration must be inside .cache')
    runner=json.loads(runner_file.read_text());runner_url=runner['url'].rstrip('/')+'/v1/run'
    if urlparse(runner_url).hostname!='127.0.0.1' or urlparse(runner_url).scheme!='http':parser.error('Local verification requires a loopback runner tunnel')
    state['runner_config']=str(runner_file)
statefile=run/'state.json';statefile.write_text(json.dumps(state))
env={**os.environ,'MOEVIBE_NATIVE_STATE':str(statefile),'OPENSSL_CONF':str(PHP.parent/'extras/ssl/openssl.cnf'),'RANDFILE':str(run/'openssl.rnd')}
processes=[]; report={'checks':[],'scope':'Disposable WordPress, native PHP and MariaDB over local HTTPS; synthetic credentials only.'}
def check(ok,label):
    if not ok: raise AssertionError(label)
    report['checks'].append(label);print('PASS:',label,flush=True)
def command(cmd,**kw):
    result=subprocess.run([str(x) for x in cmd],env=kw.pop('env',env),capture_output=True,creationflags=CREATE,timeout=kw.pop('timeout',120),**kw)
    if result.returncode: raise RuntimeError('Local command failed: '+result.stderr.decode('utf8','replace')[-1800:])
    return result.stdout.decode('utf8','replace')
class NoRedirect(HTTPRedirectHandler):
    def redirect_request(self,*a,**kw): return None
try:
    if args.integrations or args.wordpress_zip:
        with ZipFile(args.wordpress_zip or ROOT/'.cache/integration-packages/wordpress-7.1.3.zip') as z:
            if z.testzip() or any(not n.startswith('wordpress/') or '..' in Path(n).parts or '\\' in n for n in z.namelist()):raise RuntimeError('Invalid WordPress fixture package')
            z.extractall(run)
        if args.integrations:
            for name,folder in [('woocommerce','woocommerce.11.2.1'),('contact-form-7','contact-form-7.6.1.7')]:
                shutil.copytree(ROOT/'.cache/integration-packages/sources'/folder/name,run/'wordpress/wp-content/plugins'/name)
            shutil.copytree(ROOT/'.cache/integration-packages/sources/avada-7.15.6/Avada',run/'wordpress/wp-content/themes/Avada')
    else:
        shutil.copytree(CACHE/'wordpress',run/'wordpress')
    if args.plugin_zip:
        with ZipFile(args.upgrade_from or args.plugin_zip) as package:
            if package.testzip() or any(not n.startswith('moeart-site-bridge/') or '..' in Path(n).parts or '\\' in n for n in package.namelist()):
                raise RuntimeError('Invalid plugin package')
            package.extractall(run/'wordpress/wp-content/plugins')
        report['package']={'name':args.plugin_zip.name,'sha256':hashlib.sha256(args.plugin_zip.read_bytes()).hexdigest()}
    else:
        shutil.copytree(ROOT/'wordpress',run/'wordpress/wp-content/plugins/moeart-site-bridge',ignore=shutil.ignore_patterns('tests','vendor','composer.json','composer.lock'))
    mu=run/'wordpress/wp-content/mu-plugins';mu.mkdir(exist_ok=True)
    (mu/'no-network.php').write_text("<?php add_filter('pre_http_request',fn()=>new WP_Error('test_no_outbound','Test fixture blocks outbound HTTP.')); add_filter('pre_wp_mail',fn()=>true);",encoding='utf8')
    allowed_roots = [url+'/']
    if runner_url: allowed_roots.append(runner_url.rsplit('/v1/run',1)[0]+'/v1/')
    (mu/'no-network.php').write_text("<?php add_filter('pre_http_request',function($pre,$args,$url){foreach("+str(allowed_roots).replace('[','array(').replace(']',')')+" as $prefix){if(str_starts_with($url,$prefix)){return false;}}return new WP_Error('test_no_outbound','Only fixed local test endpoints allowed');},10,3); add_filter('pre_wp_mail',fn()=>true);",encoding='utf8')
    command([MARIA/'mariadb-install-db.exe','--datadir='+str(run/'db'),'--port='+str(dbport),'--silent'])
    db_log=(run/'database.log').open('wb')
    db=subprocess.Popen([str(MARIA/'mariadbd.exe'),'--defaults-file='+str(run/'db/my.ini'),'--bind-address=127.0.0.1','--port='+str(dbport),'--skip-log-bin','--console'],stdout=db_log,stderr=db_log,creationflags=CREATE);processes.append(db)
    for _ in range(100):
        try:
            with socket.create_connection(('127.0.0.1',dbport),timeout=.2):break
        except OSError:time.sleep(.2)
    setup=command([PHP,'-c',INI,ROOT/'wordpress/tests/native-setup.php'])
    report['environment']=json.loads(setup)
    if args.upgrade_from:
        upgrade_checks=[]
        for phase in ('prepare','verify'):
            result=json.loads(command([PHP,'-c',INI,ROOT/'wordpress/tests/native-upgrade.php',phase,args.plugin_zip.resolve()]))
            for label in result['checks']:check(True,label);upgrade_checks.append(label)
        report['environment']['plugin']=result['version']
        report['upgrade']={'from':args.upgrade_from.name,'from_sha256':hashlib.sha256(args.upgrade_from.read_bytes()).hexdigest(),'checks':upgrade_checks,'native_installer':True}
    # The router runs behind our loopback-only TLS proxy. It is a fixture,
    # never shipped in the plugin and never trusts a client-supplied TLS header.
    router=run/'router.php'
    router.write_text("<?php $_SERVER['HTTPS']='on'; $path=parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH); if($path!=='/' && is_file(__DIR__.'/wordpress'.$path)){return false;} require __DIR__.'/wordpress/index.php';",encoding='utf8')
    certconfig=run/'cert.cnf'
    certconfig.write_text('[req]\ndistinguished_name=dn\nprompt=no\n[dn]\nCN=127.0.0.1\n[ca]\nbasicConstraints=critical,CA:TRUE\nkeyUsage=critical,keyCertSign,cRLSign\nsubjectKeyIdentifier=hash\n[server]\nsubjectAltName=IP:127.0.0.1,DNS:localhost\nbasicConstraints=critical,CA:FALSE\nkeyUsage=critical,digitalSignature,keyEncipherment\nextendedKeyUsage=serverAuth\nsubjectKeyIdentifier=hash\nauthorityKeyIdentifier=keyid,issuer\n')
    certscript=run/'cert.php'
    certscript.write_text("<?php $c=['config'=>__DIR__.'/cert.cnf','private_key_bits'=>2048,'digest_alg'=>'sha256'];$ca=openssl_pkey_new($c);$r=openssl_csr_new(['commonName'=>'MoeVibe isolated test CA'],$ca,$c);$root=openssl_csr_sign($r,null,$ca,2,$c+['x509_extensions'=>'ca']);openssl_x509_export_to_file($root,__DIR__.'/ca.pem');$k=openssl_pkey_new($c);$r=openssl_csr_new(['commonName'=>'127.0.0.1'],$k,$c);$x=openssl_csr_sign($r,$root,$ca,2,$c+['x509_extensions'=>'server']);openssl_pkey_export_to_file($k,__DIR__.'/key.pem',null,$c);openssl_x509_export_to_file($x,__DIR__.'/cert.pem');")
    command([PHP,'-c',INI,certscript])
    with (mu/'no-network.php').open('a',encoding='utf8') as f:f.write(" add_filter('http_request_args',function($args,$url){if(str_starts_with($url,"+json.dumps(url+'/')+")){$args['sslcertificates']="+json.dumps(str(run/'ca.pem')).replace('\\','/')+";}return $args;},10,2);")
    serverlog=(run/'php.log').open('wb')
    # Native write probes execute in a separate CLI process; disable the HTTP
    # fixture's independent opcode cache so its next request reads those bytes.
    php=subprocess.Popen([str(PHP),'-c',str(INI),'-d','opcache.enable=0','-S',f'127.0.0.1:{phpport}','-t',str(run/'wordpress'),str(router)],env=env,stdout=serverlog,stderr=serverlog,creationflags=CREATE);processes.append(php)
    proxy=run/'tls-proxy.mjs'
    proxy.write_text("import https from 'node:https';import http from 'node:http';import fs from 'node:fs';https.createServer({key:fs.readFileSync(new URL('key.pem',import.meta.url)),cert:fs.readFileSync(new URL('cert.pem',import.meta.url))},(req,res)=>{const upstream=http.request({hostname:'127.0.0.1',port:"+str(phpport)+",path:req.url,method:req.method,headers:req.headers},r=>{res.writeHead(r.statusCode,r.headers);r.pipe(res)});upstream.on('error',()=>{res.writeHead(502);res.end()});req.pipe(upstream)}).listen("+str(tlsport)+",'127.0.0.1');")
    proxylog=(run/'tls-proxy.log').open('wb')
    proxyproc=subprocess.Popen(['node',str(proxy)],stdout=proxylog,stderr=proxylog,creationflags=CREATE);processes.append(proxyproc)
    context=ssl.create_default_context(cafile=str(run/'ca.pem'))
    jar=http.cookiejar.CookieJar();owner=build_opener(HTTPCookieProcessor(jar),HTTPSHandler(context=context),NoRedirect());anonymous=build_opener(HTTPSHandler(context=context),NoRedirect())
    def request(path,body=None,headers=None,client=None,method=None):
        if body is not None and not isinstance(body,bytes):body=urlencode(body,doseq=True).encode()
        req=Request(url+path,data=body,headers=headers or {},method=method)
        try:r=(client or anonymous).open(req,timeout=25)
        except HTTPError as e:r=e
        return r.status,r.headers,r.read().decode('utf8','replace')
    for _ in range(50):
        if proxyproc.poll() is not None:
            raise RuntimeError('Local TLS proxy stopped: '+(run/'tls-proxy.log').read_text(encoding='utf8',errors='replace')[-1800:])
        try:request('/wp-login.php');break
        except OSError:time.sleep(.2)
    first_status, first_headers, first_body = request('/mcp')
    if first_status != 503: print('Initial MCP diagnostic:',first_status,first_headers.get('Location',''),first_body[:350],flush=True)
    check(first_status==503,'MCP disabled on initial activation')
    request('/wp-login.php',client=owner)
    code,headers,_=request('/wp-login.php',{'log':'moevibe_owner','pwd':state['admin_password'],'wp-submit':'Log In','redirect_to':url+'/wp-admin/','testcookie':'1'},client=owner)
    check(code==302,'Real WordPress owner cookie login')
    def admin(tab='overview'):
        s,h,b=request('/wp-admin/admin.php?page=moeart-site-bridge&tab='+tab,client=owner);check(s==200,'Admin page '+tab.split('&')[0]+' renders');return b
    def nonce(body):return re.search(r'name="_wpnonce" value="([^"]+)"',body).group(1)
    def probe(action,**data):return json.loads(command([PHP,'-c',INI,ROOT/'wordpress/tests/native-probe.php'],input=json.dumps({'action':action,**data}).encode()))
    def subject(tokens):return json.loads(base64.urlsafe_b64decode(tokens['access_token'].split('.')[1]+'==='))['sub']
    n=nonce(admin('environment'))
    disabled_cli=admin('cli')
    check('先到「設定與環境」啟用 MCP' in disabled_cli and 'id="mv-cli-login"' not in disabled_cli,'CLI page does not offer login commands while MCP is disabled')
    disabled_codex=admin('codex')
    check('id="mv-codex-management"' not in disabled_codex and '啟用 MCP' in disabled_codex,'Codex setup page withholds connection prompts while MCP is disabled')
    def control(command,fields=None,client=owner,csrf=n):
        return request('/wp-admin/admin-post.php',{'action':'moevibe_control','command':command,'_wpnonce':csrf,**(fields or {})},headers={'Origin':url},client=client)
    enabled_status,enabled_headers,enabled_body=control('enable')
    if enabled_status!=302:
        print('Local enable diagnostic:',enabled_status,enabled_headers.get('Location',''),re.sub(r'<[^>]+>',' ',enabled_body)[-1200:],flush=True)
    check(enabled_status==302,'Enable MCP through authenticated backend form')
    if args.archived_connections_only:
        suite=[PHP,'-c',INI,ROOT/'wordpress/tests/archived-connections.php']
        fixture=json.loads(command([*suite,'prepare']))
        for label in fixture['checks']:check(True,label)
        archived='connections&view=archived'
        first,second=admin(archived),admin(archived+'&list_page=2')
        boxes=r'<input type="checkbox" form="mv-archive-selection" name="connection_ids\[\]" value="([^"]+)">'
        page_one,page_two=re.findall(boxes,first),re.findall(boxes,second)
        check(len(page_one)==12 and len(page_two)==5 and set(page_one+page_two)==set(fixture['ids']),'Two archive pages offer exactly the 17 owner records for selection')
        check('value="all"' in second and '全部 17 筆封存連線' in second and '還原顯示' in second,'The last page offers whole-list deletion and individual restore')
        check('mv-archive-selection' not in admin('connections')+admin('connections&view=inactive'),'Bulk deletion controls appear only in the archived authorized connections tab')

        def review(scope,ids=()):
            return admin(archived+'&'+urlencode({'list_page':2,'review_removal':scope,'connection_ids[]':ids},doseq=True))
        def submission(page,scope,ids=()):
            token=re.search(r'name="archive_selection_nonce" value="([^"]+)"',page).group(1)
            return {'removal_scope':scope,'connection_ids[]':ids,'list_page':2,'archive_selection_nonce':token,'confirm_removal':'1'}
        for bad_ids in ([],[page_two[0],fixture['active']],[page_two[0],fixture['inactive']],[page_two[0],fixture['foreign']]):
            check('name="archive_selection_nonce"' not in review('selected',bad_ids),'Empty or ineligible selections cannot advance to confirmation')
        selected=fixture['ids'][:2]
        selection=review('selected',selected)
        check('確認永久刪除 2 筆' in selection and all(key in selection for key in selected),'Selected review identifies the exact two records')
        fields=submission(selection,'selected',selected)
        delete='delete_archived_connections'
        check(control(delete,{**fields,'confirm_removal':''})[0]==400,'A valid preview alone cannot confirm deletion')
        check(control(delete,{**fields,'archive_selection_nonce':''})[0]==400,'Deletion requires the confirmation for this selection')
        check(control(delete,fields,csrf='invalid')[0]==403,'Deletion requires the owner CSRF nonce')
        check(control(delete,{**fields,'connection_ids[]':[selected[0],fixture['ids'][2]]})[0]==400,'Changing the selected set invalidates confirmation')
        s,h,_=control(delete,fields,csrf=nonce(selection))
        check(s==302 and 'deleted_connections=2' in h['Location'],'Confirmed selection deletes exactly the two reviewed grants')
        check(control(delete,fields)[0]==400,'Replaying a completed confirmation does not repeat deletion')

        skipped=fixture['ids'][-1]
        bulk=review('all')
        check('確認永久刪除 15 筆' in bulk and 'name="connection_ids[]"' not in bulk,'Whole-list review spans both pages without posting an unbounded ID list')
        all_fields=submission(bulk,'all')
        check(control('unarchive_connection',{'id':skipped})[0]==302,'Another tab can restore one reviewed archive')
        check(control(delete,all_fields)[0]==400 and '確認永久刪除 14 筆' in review('all'),'A changed archive set stops the entire original batch')
        check(control('archive_connection',{'id':skipped})[0]==302,'The restored test grant can be archived again')
        fresh=review('all')
        s,h,_=control(delete,submission(fresh,'all'),csrf=nonce(fresh))
        check(s==302 and 'deleted_connections=15' in h['Location'],'Fresh whole-list confirmation deletes all remaining records across pages')
        s,_,body=request(h['Location'].removeprefix(url),client=owner)
        check(s==200 and '已刪除 15 筆封存連線' in body and '尚無封存紀錄' in body,'The last-page redirect shows an empty archive and its receipt')
        verified=json.loads(command([*suite,'verify'],input=json.dumps(fixture).encode()))
        for label in verified['checks']:check(True,label)
        report['passed']=len(report['checks'])
        (run/'report.json').write_text(json.dumps(report,ensure_ascii=False,indent=2),encoding='utf8')
        print(json.dumps({'passed':report['passed'],'run':str(run)}),flush=True)
        sys.exit(0)
    if args.updater_only or args.full_access_only or args.architecture:
        updates_page=admin('updates')
        check('未設定更新來源' in updates_page and 'name="automatic" value="1" checked' not in updates_page,'Update page starts unconfigured with automatic installation off')
        fields={'repository':'synthetic-owner/moevibe','channel':'stable','automatic':'1'}
        check(control('updates_save',fields,csrf='invalid')[0]==403,'Update settings reject an invalid owner nonce')
        check(request('/wp-admin/admin-post.php',{'action':'moevibe_control','command':'updates_save','_wpnonce':n,**fields},headers={'Origin':'https://foreign.invalid'},client=owner)[0]==403,'Update settings reject cross-origin owner POSTs')
        check(control('updates_save',fields,client=anonymous)[0] in (400,403),'Anonymous clients cannot configure automatic installation')
        check(control('updates_save',fields)[0]==302,'Owner can configure the GitHub publisher using the actual backend form')
        configured=admin('updates')
        check('synthetic-owner/moevibe' in configured and '自動安裝：已開啟' in configured,'Backend readback displays the saved publisher and automatic setting')
        check(control('updates_save',{'repository':'','channel':'stable'})[0]==302,'Owner can remove the publisher and turn off background installation')
        for suite in (('oauth-device','github-updater') if args.updater_only else ('oauth-device',)):
            result=json.loads(command([PHP,'-c',INI,ROOT/('wordpress/tests/'+suite+'.php')],timeout=300))
            report[suite]=result
            for item in result['checks']:check(True,item)
        if args.updater_only:
            report.update(passed=len(report['checks']),status='passed',fixture=str(run),completed_at=time.strftime('%Y-%m-%dT%H:%M:%S%z'))
            (run/'report.json').write_text(json.dumps(report,ensure_ascii=False,indent=2),encoding='utf8')
            (CACHE/'latest.json').write_text(json.dumps({'run':str(run),'url':url,'report':str(run/'report.json')}))
            print(json.dumps({'passed':report['passed'],'run':str(run),'url':url}),flush=True)
            sys.exit(0)
    if args.optimization_only:
        result=json.loads(command([PHP,'-c',INI,ROOT/'wordpress/tests/optimization.php'],timeout=300))
        for item in result['checks']:check(True,item)
        report.update(status='passed',fixture=str(run),environment=report['environment'],scope=result['scope'],completed_at=time.strftime('%Y-%m-%dT%H:%M:%S%z'))
        (ROOT/'docs/evidence/optimization-native.json').write_text(json.dumps(report,ensure_ascii=False,indent=2)+'\n',encoding='utf8')
        print('Optimization checks:',len(report['checks']),flush=True)
        sys.exit(0)
    if args.development_only:
        for case in ('default','custom','zero','excessive','string'):
            deadline=json.loads(command([PHP,'-c',INI,ROOT/'wordpress/tests/runner-deadline.php',case]))
            for item in deadline['checks']:check(True,item)
        deployed=json.loads(command([PHP,'-c',INI,ROOT/'wordpress/tests/development-runtime.php','deploy'],timeout=480))
        report['deployment']=deployed
        for item in deployed['checks']:check(True,item)
        status,_,frontend=request('/')
        check(status==200 and 'PHP executed in isolated WordPress' in frontend,'Deployed PHP renders on the actual local HTTPS frontend')
        status,_,script=request('/wp-content/plugins/synthetic-runtime-native/proof.js')
        check(status==200 and 'javascript-executed' in script and 'createElement' in script,'Compiled TypeScript and JSX JavaScript is served with the reviewed content')
        status,_,style=request('/wp-content/plugins/synthetic-runtime-native/proof.css')
        check(status==200 and 'rgb(20, 80, 140)' in style,'Deployed CSS is served with the reviewed content')
        rolled=json.loads(command([PHP,'-c',INI,ROOT/'wordpress/tests/development-runtime.php','rollback']))
        report['rollback']=rolled
        for item in rolled['checks']:check(True,item)
        status,_,frontend=request('/')
        check(status==200 and 'PHP executed in isolated WordPress' not in frontend,'Frontend remains available and the candidate output is gone after rollback')
        for case in ('child','vendor'):
            package_result=json.loads(command([PHP,'-c',INI,ROOT/'wordpress/tests/development-packages.php',case],timeout=270))
            report[case]=package_result
            for item in package_result['checks']:check(True,item)
        report['environment']['php']=command([PHP,'-r','echo PHP_VERSION;']).strip()
        report.update(status='passed',fixture=str(run),completed_at=time.strftime('%Y-%m-%dT%H:%M:%S%z'),runtime_preview_tested=True)
        (ROOT/'docs/evidence/development-runtime.json').write_text(json.dumps(report,ensure_ascii=False,indent=2)+'\n',encoding='utf8')
        print('Development lifecycle checks:',len(report['checks']),flush=True)
        sys.exit(0)
    if args.native_admin_only or args.full_access_only or args.architecture:
        native_admin=json.loads(command([PHP,'-c',INI,ROOT/'wordpress/tests/native-admin.php']))
        report['native_admin']=native_admin
        for item in native_admin['checks']:check(True,item)
        ticket=json.loads((run/'native-admin-browser.json').read_text(encoding='utf8'))
        fragment=parse_qs(urlparse(ticket['login_url']).fragment)
        delegated=build_opener(HTTPCookieProcessor(http.cookiejar.CookieJar()),HTTPSHandler(context=context),NoRedirect())
        landing='/wp-login.php?action=moevibe-admin-session'
        status,headers,body=request(landing,client=delegated)
        check(status==200 and "form-action 'self'" in headers.get('Content-Security-Policy','') and fragment['ticket'][0] not in body,'Dashboard landing is same-origin and does not echo the URL fragment ticket')
        challenge=re.search(r'name="challenge" value="([a-f0-9]+)"',body).group(1)
        claim={'session_id':ticket['session_id'],'ticket':fragment['ticket'][0],'challenge':challenge}
        check(request(landing,claim,headers={'Origin':'https://foreign.invalid'},client=delegated)[0]==403,'Real HTTPS login rejects a cross-origin POST before consuming the handoff')
        status,headers,_=request(landing,claim,headers={'Origin':url},client=delegated)
        check(status==303 and headers.get('Location')==url+'/wp-admin/','One-time HTTPS exchange redirects to the native dashboard')
        for screen in ('index.php','plugins.php','themes.php','users.php','options-general.php'):
            status,_,body=request('/wp-admin/'+screen,client=delegated)
            check(status==200 and 'wpadminbar' in body,'Delegated administrator can use native screen '+screen)
        status,_,body=request('/wp-admin/admin.php?page=moeart-site-bridge&tab=environment',client=delegated)
        delegated_nonce=nonce(body)
        check(control('disable',client=delegated,csrf=delegated_nonce)[0]==403,'A valid delegated admin nonce still cannot change MoeVibe owner controls')
        check(control('updates_save',{'repository':'synthetic-owner/moevibe','channel':'stable','automatic':'1'},client=delegated,csrf=delegated_nonce)[0]==403,'Delegated admin cannot grant background updater authority')
        check(request('/moevibe/oauth/device',client=delegated)[0]==403,'Delegated browser cannot approve a device-code connection')
        check(request('/moevibe/oauth/authorize',client=delegated)[0]==403,'Delegated browser cannot approve a new OAuth connection')
        check(request(landing,claim,headers={'Origin':url},client=delegated)[0]==403,'Real HTTPS exchange cannot replay a consumed link')
        check(request('/wp-admin/admin-post.php',{'action':'moeart_bridge_save'},client=delegated)[0]==403,'Delegated browser cannot change legacy MoeVibe access settings')
        closed=json.loads(command([PHP,'-c',INI,ROOT/'wordpress/tests/native-admin-control.php','revoke']))
        check(closed['status']=='revoked' and request('/wp-admin/index.php',client=delegated)[0]==302,'Revocation removes access on the next native dashboard request')
        check(request('/wp-admin/index.php',client=owner)[0]==200,'The owner original browser remains logged in after delegated revocation')
        command([PHP,'-c',INI,ROOT/'wordpress/tests/native-admin-control.php','renew'])
        if args.native_admin_only:
            report.update(passed=len(report['checks']),status='passed',fixture=str(run),completed_at=time.strftime('%Y-%m-%dT%H:%M:%S%z'))
            (run/'report.json').write_text(json.dumps(report,ensure_ascii=False,indent=2),encoding='utf8')
            (CACHE/'latest.json').write_text(json.dumps({'run':str(run),'url':url,'report':str(run/'report.json')}))
            print(json.dumps({'passed':report['passed'],'run':str(run),'url':url}),flush=True)
            if args.serve:
                print('Local native dashboard fixture ready; create STOP in its run folder to end.',flush=True)
                deadline=time.monotonic()+3600
                while time.monotonic()<deadline and not (run/'STOP').exists():time.sleep(1)
            sys.exit(0)
    if args.full_access_only or args.architecture:
        full_access=json.loads(command([PHP,'-c',INI,ROOT/'wordpress/tests/full-access.php']))
        report['full_access']=full_access
        for item in full_access['checks']:check(True,item)
        plugin_updates=json.loads(command([PHP,'-c',INI,ROOT/'wordpress/tests/plugin-updates.php'],timeout=240))
        report['plugin_updates']=plugin_updates
        for item in plugin_updates['checks']:check(True,item)
        github_updates=json.loads(command([PHP,'-c',INI,ROOT/'wordpress/tests/github-updater.php'],timeout=300))
        report['github-updater']=github_updates
        for item in github_updates['checks']:check(True,item)
        if args.full_access_only:
            report['passed']=len(report['checks'])
            report.update(status='passed',fixture=str(run),completed_at=time.strftime('%Y-%m-%dT%H:%M:%S%z'))
            (run/'report.json').write_text(json.dumps(report,ensure_ascii=False,indent=2),encoding='utf8')
            (CACHE/'latest.json').write_text(json.dumps({'run':str(run),'url':url,'report':str(run/'report.json')}))
            sys.exit(0)
    if args.management_only or args.core_update:
        alpha8=json.loads(command([PHP,'-c',INI,ROOT/'wordpress/tests/alpha8.php']))
        report['alpha8']=alpha8
        for item in alpha8['checks']:check(True,item)
        result=json.loads(command([PHP,'-c',INI,ROOT/'wordpress/tests/management.php']))
        report['management']=result
        for item in result['checks']:check(True,item)
        governance=json.loads(command([PHP,'-c',INI,ROOT/'wordpress/tests/governance.php']))
        report['governance']=governance
        for item in governance['checks']:check(True,item)
        workflows=json.loads(command([PHP,'-c',INI,ROOT/'wordpress/tests/site-workflows.php']))
        report['site_workflows']=workflows
        for item in workflows['checks']:check(True,item)
        if args.core_update:
            core=json.loads(command([PHP,'-c',INI,ROOT/'wordpress/tests/core-update.php'],timeout=240))
            finish=json.loads(command([PHP,'-c',INI,ROOT/'wordpress/tests/core-finish.php'],timeout=120))
            report['core_update']={'checks':core['checks']+finish['checks']}
            for item in report['core_update']['checks']:check(True,item)
            check(request('/')[0]==200,'Updated core serves the actual frontend over local HTTPS')
        if args.integrations:
            integration=json.loads(command([PHP,'-c',INI,ROOT/'wordpress/tests/integrations.php']))
            report['integrations']=integration
            for item in integration['checks']:check(True,item)
            packages=json.loads(command([PHP,'-c',INI,ROOT/'wordpress/tests/packages.php']))
            report['packages']=packages
            for item in packages['checks']:check(True,item)
            recovery=json.loads(command([PHP,'-c',INI,ROOT/'wordpress/tests/recovery.php'],timeout=240))
            report['recovery']=recovery
            for item in recovery['checks']:check(True,item)
        report['completed_at']=time.strftime('%Y-%m-%dT%H:%M:%S%z')
        report['status']='passed';report['fixture']=str(run)
        receipt=ROOT/('docs/evidence/core-update-development.json' if args.core_update else 'docs/evidence/management-development.json')
        receipt.write_text(json.dumps(report,ensure_ascii=False,indent=2)+'\n',encoding='utf8')
        print('Management checks:',len(result['checks']),flush=True)
        if args.serve:
            print('Fixture:',run,flush=True)
            print('Local HTTPS management fixture ready. Create STOP in the run folder to shut down.',flush=True)
            deadline=time.monotonic()+3600
            while time.monotonic()<deadline and not (run/'STOP').exists():time.sleep(1)
        sys.exit(0)
    cli_page=admin('cli')
    check('CLI 與本機 MCP' in cli_page and 'id="mv-cli-login"' in cli_page,'Integrated CLI page is reachable from the WordPress backend')
    generated={key:html.unescape(re.search(r'<textarea id="mv-cli-'+key+r'"[^>]*>(.*?)</textarea>',cli_page,re.S).group(1)) for key in ('login','status','plugins','access','mcp')}
    generated['profiles']={key:html.unescape(value) for key,value in re.findall(r'<option value="(read-only|content|management|developer|full-access)" data-command="([^"]+)"',cli_page)}
    alias='site-'+hashlib.sha256((url+'/mcp').encode()).hexdigest()[:8]
    check("--url '"+url+"/mcp'" in generated['login'] and "--profile 'management'" in generated['login'],'Login command contains the current site endpoint and the website management profile')
    check(set(generated['profiles'])=={'management','developer','full-access'} and "--profile 'developer'" in generated['profiles']['developer'],'Backend offers management, advanced and highest-access login commands')
    check(all('--site '+alias in generated[k] for k in ('login','status','plugins','access')),'Generated CLI commands share a stable site-specific alias')
    config=json.loads(generated['mcp'])['mcpServers']['moevibe']
    check(config['command']=='node' and config['args'][1:]==['mcp','serve','--site',alias,'--client','codex'],'Generated local MCP configuration uses the same CLI alias and Codex namespace')
    download=html.unescape(re.search(r'download="moevibe-cli-[^"]+" href="([^"]+)"',cli_page).group(1))
    check(download.startswith(url+'/wp-content/plugins/moeart-site-bridge/'),'CLI download comes from the installed plugin on the same site')
    with anonymous.open(download,timeout=25) as response: client_zip=response.read()
    bundle=run/'downloaded-cli.zip';bundle.write_bytes(client_zip)
    manifest=json.loads((run/'wordpress/wp-content/plugins/moeart-site-bridge/downloads/manifest.json').read_text())
    check(manifest['version']==VERSION and manifest['bytes']==len(client_zip) and manifest['sha256']==hashlib.sha256(client_zip).hexdigest(),'Downloaded CLI matches the bundled version, size and SHA-256')
    check(client_zip==(ROOT/f'artifacts/moevibe-cli-{VERSION}.zip').read_bytes(),'Backend download is byte-identical to the standalone CLI release')
    with ZipFile(io.BytesIO(client_zip)) as zipped:
        check(zipped.testzip() is None and set(zipped.namelist())=={'moevibe-cli/'+p for p in manifest['files']},'Nested CLI ZIP contains exactly the public source allowlist')
        for p,digest in manifest['files'].items():check(hashlib.sha256(zipped.read('moevibe-cli/'+p)).hexdigest()==digest,'Downloaded CLI file verified: '+p)
        zipped.extractall(run/'downloaded-cli')
    check('MoeVibe CLI '+VERSION in command(['node',run/'downloaded-cli/moevibe-cli/moevibe.mjs','--help']),'CLI downloaded from WordPress starts without npm install')
    check(request('/wp-admin/admin.php?page=moeart-site-bridge&tab=cli',client=anonymous)[0] in (302,403),'Anonymous users cannot view the administration page')
    # Retain credential-free HTML only for a separate loopback browser rendering check.
    (run/'cli-page.html').write_text(cli_page,encoding='utf8')
    codex_page=admin('codex')
    check('Codex 快速連線' in codex_page and 'Install-MoeVibe.cmd' in codex_page,'Actual WordPress admin exposes the paired Codex installation flow')
    for mode in ('management','developer','read-only'):
        prompt=html.unescape(re.search(r'<textarea id="mv-codex-'+mode+r'"[^>]*>(.*?)</textarea>',codex_page,re.S).group(1))
        check(url+'/mcp' in prompt and alias in prompt and mode in prompt,'Codex connection prompt preserves this site, CLI alias and purpose: '+mode)
    codex_download=html.unescape(re.search(r'download="moevibe-codex-[^"]+" href="([^"]+)"',codex_page).group(1))
    check(codex_download.startswith(url+'/wp-content/plugins/moeart-site-bridge/downloads/'),'Codex bundle download stays on the installed WordPress site')
    with anonymous.open(codex_download,timeout=25) as response: codex_zip=response.read()
    codex_manifest=json.loads((run/'wordpress/wp-content/plugins/moeart-site-bridge/downloads/codex-manifest.json').read_text())
    check(codex_manifest['version']==VERSION and codex_manifest['bytes']==len(codex_zip) and codex_manifest['sha256']==hashlib.sha256(codex_zip).hexdigest(),'Downloaded Codex bundle matches its release version, size and digest')
    check(codex_zip==(ROOT/f'artifacts/moevibe-codex-{VERSION}.zip').read_bytes(),'WordPress and standalone Codex downloads are byte-identical')
    with ZipFile(io.BytesIO(codex_zip)) as zipped:
        check(zipped.testzip() is None and set(zipped.namelist())=={'moevibe-codex/'+p for p in codex_manifest['files']},'Codex ZIP contains exactly its public allowlist')
        for name,digest in codex_manifest['files'].items():check(hashlib.sha256(zipped.read('moevibe-codex/'+name)).hexdigest()==digest,'Downloaded Codex file verified: '+name)
        zipped.extractall(run/'downloaded-codex')
    check(request('/wp-admin/admin.php?page=moeart-site-bridge&tab=codex',client=anonymous)[0] in (302,403),'Codex setup administration remains restricted to the WordPress owner')
    (run/'codex-page.html').write_text(codex_page,encoding='utf8')
    (run/'cli-commands.json').write_text(json.dumps(generated),encoding='utf8')
    s,h,b=request('/mcp');check(s==401 and 'resource_metadata=' in h.get('WWW-Authenticate',''),'Unauthenticated MCP returns OAuth discovery challenge')
    s,h,b=request('/.well-known/oauth-protected-resource/mcp');check(s==200 and json.loads(b)['resource']==url+'/mcp','Protected resource metadata matches exact endpoint')
    s,h,b=request('/.well-known/oauth-authorization-server');check(s==200 and json.loads(b)['code_challenge_methods_supported']==['S256'],'OAuth discovery advertises S256 only')
    check(request('/wp-admin/admin.php?page=moeart-site-bridge',client=owner)[1].get('X-Frame-Options')=='DENY','Owner approval UI cannot be framed')
    check(request('/wp-admin/admin.php?page=moeart-site-bridge',client=owner)[1].get('Referrer-Policy')=='same-origin','Owner form preserves same-origin POST identity without cross-site referrer disclosure')
    for invalid_origin in ('null','https://attacker.invalid'):
        check(request('/wp-admin/admin-post.php',{'action':'moevibe_control','command':'disable','_wpnonce':n},headers={'Origin':invalid_origin},client=owner)[0]==403,'Owner control rejects '+invalid_origin+' Origin with a valid login and nonce')
    check(request('/mcp',headers={'Origin':'https://attacker.invalid'})[0]==403,'Cross-origin MCP rejected')
    check(control('disable',csrf='invalid')[0]==403,'Invalid administrator CSRF rejected')
    check(control('disable',client=anonymous)[0] in (302,400,403) and request('/mcp')[0]==401,'No owner cookie cannot change controls')
    def register(name='Synthetic MCP client'):
        body={'client_name':name,'redirect_uris':['http://127.0.0.1:9876/callback'],'token_endpoint_auth_method':'none','grant_types':['authorization_code','refresh_token'],'response_types':['code']}
        s,h,b=request('/moevibe/oauth/register',json.dumps(body).encode(),{'Content-Type':'application/json'})
        check(s==201,'Register public PKCE client without granting access');return json.loads(b)
    client=register()
    def authorize(mode='ask',scopes=('read','content:draft','content:trash','media:read'),client=client,existing='',extra=None):
        verifier=secrets.token_urlsafe(48);challenge=base64.urlsafe_b64encode(hashlib.sha256(verifier.encode()).digest()).decode().rstrip('=')
        q={'response_type':'code','client_id':client['client_id'],'redirect_uri':client['redirect_uris'][0],'scope':' '.join(scopes),'state':secrets.token_urlsafe(20),'code_challenge':challenge,'code_challenge_method':'S256','resource':url+'/mcp'}
        if existing:q['connection_id']=existing
        check(request('/moevibe/oauth/authorize?'+urlencode({**q,'code_challenge_method':'plain'}),client=owner)[0]==400,'PKCE plain downgrade rejected')
        check(request('/moevibe/oauth/authorize?'+urlencode({**q,'redirect_uri':'https://attacker.invalid/callback'}),client=owner)[0] in (400,401),'Unregistered redirect rejected')
        s,h,b=request('/moevibe/oauth/authorize?'+urlencode(q),client=owner)
        check(s==302 and 'consent=' in h.get('Location',''),'Authorization awaits owner consent in WP admin')
        consent=parse_qs(urlparse(h['Location']).query)['consent'][0]
        page=admin('connect&consent='+consent)
        check('核准這個連線' in page and client['client_id'] in page,'Consent displays exact client and permissions')
        available={html.unescape(re.search(r'value="([^"]+)"',tag).group(1)) for tag in re.findall(r'<input[^>]*name="scopes\[\]"[^>]*>',page) if 'disabled=' not in tag}
        selected=[scope for scope in scopes if scope in available]
        s,h,b=control('consent',{'id':consent,'decision':'approve','mode':mode,'scopes[]':selected,**(extra or {})},csrf=nonce(page))
        check(s==302 and h.get('Location','').startswith(client['redirect_uris'][0]),'Owner approval issues authorization code to registered callback')
        values=parse_qs(urlparse(h['Location']).query);check(values['state'][0]==q['state'],'OAuth state round-trip')
        form={'grant_type':'authorization_code','client_id':client['client_id'],'redirect_uri':client['redirect_uris'][0],'code':values['code'][0],'code_verifier':verifier,'resource':url+'/mcp'}
        check(request('/moevibe/oauth/token',{**form,'resource':'https://attacker.invalid/mcp'},{'Content-Type':'application/x-www-form-urlencoded'})[0]==400,'Wrong OAuth resource rejected')
        check(request('/moevibe/oauth/token',{**form,'code_verifier':secrets.token_urlsafe(48)},{'Content-Type':'application/x-www-form-urlencoded'})[0]==400,'Wrong PKCE verifier rejected')
        s,h,b=request('/moevibe/oauth/token',form,{'Content-Type':'application/x-www-form-urlencoded'})
        check(s==200,'Exchange one-time code with PKCE for OAuth tokens')
        tokens=json.loads(b);check(tokens['expires_in']<=900 and 'refresh_token' in tokens,'Short-lived access and refresh credentials')
        return tokens,form
    tokens,tokenform=authorize()
    service=probe('connection',id=subject(tokens));check(service['roles']==['moeart_bridge'] and not service['can_manage'] and not service['can_edit'] and not service['app_passwords'],'Auto-created account has only restricted role and no Application Password channel')
    def rpc(method,params=None,tokens=tokens,ident=1,extra=None):
        body={'jsonrpc':'2.0','id':ident,'method':method,'params':params or {}}
        headers={'Authorization':'Bearer '+tokens['access_token'],'Content-Type':'application/json','Accept':'application/json, text/event-stream','MCP-Protocol-Version':'2025-11-25',**(extra or {})}
        s,h,b=request('/mcp',json.dumps(body).encode(),headers)
        return s,json.loads(b) if b else None
    def tool(name,arguments=None,tokens=tokens):
        s,b=rpc('tools/call',{'name':name,'arguments':arguments or {}},tokens=tokens)
        if s==403 and b.get('error')=='insufficient_scope':return {'isError':True,'http_status':403,**b}
        if s!=200: print('MCP diagnostic:',name,s,b.get('error'),flush=True)
        check(s==200,'MCP call '+name+' responds')
        result=b['result'];return result if result.get('isError') else json.loads(result['content'][0]['text'])
    s,b=rpc('initialize',{'protocolVersion':'2025-11-25','capabilities':{},'clientInfo':{'name':'native-verification','version':'1'}})
    check(s==200 and b['result']['serverInfo']['name']=='moevibe','MCP initialize over actual HTTPS/PHP')
    s,b=rpc('tools/list');check(len(b['result']['tools'])==10,'Legacy scopes expose 9 original tools plus permission catalog')
    check(tool('site_info')['draft_only'],'Site identifies draft-only boundary')
    check(tool('get_policy')['important_deletion']=='always_requires_owner_approval','Mandatory deletion approval policy exposed')
    check(tool('list_content',{'status':'draft'})['items']==[],'Other authors drafts excluded')
    create={'type':'post','title':'安全測試草稿','content':'<p>保留的重要文字</p>','excerpt':'摘要','request_id':'synthetic-create-01'}
    pending=tool('create_draft',create);check(pending['status']=='pending' and not pending['executed'],'Ask mode defers creation')
    check(tool('list_content',{'status':'draft'})['items']==[],'Pending creation writes no post')
    check(tool('create_draft',create)['operation_id']==pending['operation_id'],'Duplicate proposal returns same operation')
    check(tool('create_draft',{**create,'title':'different'})['isError'],'Same request ID cannot change payload')
    def review(op,allow=True,expected=302):
        page=admin('approvals&operation='+op['operation_id']);fingerprint=re.search(r'name="fingerprint" value="([^"]+)"',page).group(1)
        s,h,b=control('review',{'id':op['operation_id'],'fingerprint':fingerprint,'decision':'approve' if allow else 'deny','reviewed':'1'},csrf=nonce(page));check(s==expected,'Owner '+('rejects stale' if expected==400 else ('approves' if allow else 'rejects'))+' exact operation');return fingerprint
    fingerprint=review(pending)
    done=tool('get_operation',{'operation_id':pending['operation_id']});check(done['status']=='succeeded','Approved draft created')
    post=done['result'];check(post['status']=='draft','Post remains a draft')
    check(control('review',{'id':pending['operation_id'],'fingerprint':fingerprint,'decision':'approve','reviewed':'1'})[0]==400,'Repeated approval cannot execute twice')
    # Use a second independently approved connection for full-mode and isolation checks.
    full,_=authorize('full')
    check(tool('get_operation',{'operation_id':pending['operation_id']},tokens=full)['isError'],'Other connection cannot inspect operation')
    made=tool('create_draft',{**create,'request_id':'full-create-01'},tokens=full)
    check(made['status']=='succeeded','Full mode creates owned draft without extra approval')
    fp=made['result']; fid=fp['id']
    appended=tool('update_draft',{'id':fid,'revision':fp['revision'],'content':fp['content']+'<p>新增文字</p>','request_id':'full-append-01'},tokens=full)
    check(appended['status']=='succeeded','Full mode non-destructive append allowed')
    fp=appended['result']
    removal=tool('update_draft',{'id':fid,'revision':fp['revision'],'content':'','request_id':'full-remove-01'},tokens=full)
    check(removal['status']=='pending','Full mode removal still requires human approval')
    review(removal,False);check(tool('get_content',{'id':fid},tokens=full)['content']==fp['content'],'Rejected removal preserves draft')
    trash=tool('trash_draft',{'id':fid,'revision':fp['revision'],'request_id':'full-trash-01'},tokens=full)
    check(trash['status']=='pending','Full mode trash always waits for approval')
    review(trash);check(tool('get_operation',{'operation_id':trash['operation_id']},tokens=full)['status']=='succeeded','Approved draft moves to trash')
    check(tool('update_draft',{'id':1,'revision':'0'*64,'title':'changed','request_id':'published-change-01'},tokens=full)['isError'],'Published post cannot be changed')
    check(tool('delete_post',{'id':1},tokens=full)['isError'],'No arbitrary or permanent-delete tool')
    check(rpc('tools/list',extra={'MCP-Protocol-Version':'invalid'})[0]==400,'Unsupported protocol version rejected')
    # Preview safety, expiry, revision races and all permission modes.
    stale=tool('update_draft',{'id':post['id'],'revision':post['revision'],'title':'Agent change','request_id':'stale-proposal-01'})
    probe('edit',id=post['id']);review(stale,expected=400)
    check(tool('get_operation',{'operation_id':stale['operation_id']})['status']!='succeeded' and tool('get_content',{'id':post['id']})['title']=='Changed by human after proposal','A later human edit invalidates the old approval')
    expire=tool('create_draft',{**create,'request_id':'expire-create-01'});probe('expire',kind='operation',id=expire['operation_id'])
    check(tool('get_operation',{'operation_id':expire['operation_id']})['status']=='expired','Expired request is never executable')
    xss=tool('create_draft',{**create,'content':'<script>alert(1)</script><p>safe</p>','request_id':'xss-create-01'})
    page=admin('approvals&operation='+xss['operation_id']);check('&lt;script&gt;' in page and '<script>alert(1)</script>' not in page,'Approval preview escapes proposed HTML')
    review(xss);sanitized=tool('get_operation',{'operation_id':xss['operation_id']})['result'];check('<script' not in sanitized['content'],'Real WordPress KSES removes executable markup')
    auto,_=authorize('auto');created=tool('create_draft',{**create,'request_id':'auto-create-01'},tokens=auto);check(created['status']=='succeeded','Auto mode permits draft creation')
    ap=created['result'];edit=tool('update_draft',{'id':ap['id'],'revision':ap['revision'],'title':'Needs approval','request_id':'auto-update-01'},tokens=auto);check(edit['status']=='pending','Auto mode updates require approval')
    moved=tool('trash_draft',{'id':ap['id'],'revision':ap['revision'],'request_id':'auto-trash-01'},tokens=auto);check(moved['status']=='pending','Auto mode deletion requires approval')
    readonly,_=authorize('full',('read',));s,b=rpc('tools/list',tokens=readonly);check(len(b['result']['tools'])==6,'Read-only tools include the permission catalog')
    check(tool('create_draft',create,tokens=readonly)['isError'],'Full mode cannot escalate a read-only grant')
    # 0.3.0 registry and consent upgrade coverage, still confined to this disposable site.
    all_scopes=json.loads(request('/.well-known/oauth-protected-resource/mcp')[2])['scopes_supported']
    check({'plugins:read','content:publish','code:patch'}.issubset(all_scopes) and 'settings:secrets' not in all_scopes and all('<id>' not in x for x in all_scopes),'Implemented management scopes are discoverable without secrets or wildcard integrations')
    catalog=tool('access_catalog',tokens=readonly)
    check(set(all_scopes)=={x['scope'] for x in catalog['features']} and all(x['scope'] not in all_scopes for x in catalog['planned']),'Catalog separates implemented scopes from unavailable or owner-only features')
    check(tool('list_plugins',tokens=readonly)['http_status']==403,'Plugin inventory returns HTTP 403 step-up challenge without scope')
    check(control('policy',{'id':subject(readonly),'mode':'full','scopes[]':['read','plugins:read']})[0]==302,'Owner can select a new desired permission on an existing connection')
    check(tool('get_policy',tokens=readonly)['scopes']==['read'] and 'plugins:read' in tool('get_policy',tokens=readonly)['desired_scopes'],'Desired permission does not silently expand old credentials')
    check('有新功能可授權' in admin('connections'),'UI distinguishes optional new permissions from an invalid connection')
    check(control('policy',{'id':subject(readonly),'mode':'full','scopes[]':['read','settings:secrets']})[0]==400,'Unknown and manual-only scopes cannot be stored as grants')
    other_client=register('Other synthetic client')
    cross={'response_type':'code','client_id':other_client['client_id'],'redirect_uri':other_client['redirect_uris'][0],'scope':'read','state':'synthetic-cross-client','code_challenge':'A'*43,'code_challenge_method':'S256','resource':url+'/mcp','connection_id':subject(tokens)}
    check(request('/moevibe/oauth/authorize?'+urlencode(cross),client=owner)[0]==400,'Different OAuth client cannot take over an existing connection')
    inventory,_=authorize('full',all_scopes,extra={'profile':'developer','preset_name':'Synthetic developer preset'})
    check('Synthetic developer preset' in admin('connections'),'Initial OAuth consent can save a reusable named purpose preset')
    s,b=rpc('tools/list',tokens=inventory)
    names=[x['name'] for x in b['result']['tools']];effective=[t for f in tool('access_catalog',tokens=inventory)['features'] for t in f['effective_tools']]
    check(len(names)==len(set(names)) and set(names)==set(effective) and {'create_content','publish_content','create_user'}.issubset(names),'Discovery exactly matches the effective action snapshot and current environment')
    details=tool('inspect_site',tokens=inventory);check(details['wordpress_version']==report['environment']['wordpress'] and details['moevibe_version']==VERSION,'Inventory distinguishes WordPress and plugin versions')
    plugins=tool('list_plugins',tokens=inventory)
    check(any(x['id']=='moeart-site-bridge/moeart-site-bridge.php' and x['active'] for x in plugins['items']) and any(x['kind']=='mu-plugin' for x in plugins['items']),'Actual plugin inventory includes active MoeVibe and MU fixture')
    check(plugins['updates']['network_refresh_performed'] is False and 'package' not in json.dumps(plugins),'Inventory does not fetch or expose download credentials')
    check(len(tool('list_plugins',{'page':1,'per_page':1},tokens=inventory)['items'])==1,'Plugin inventory pagination bounds results')
    check(tool('list_plugins',{'per_page':101},tokens=inventory)['isError'],'Inventory rejects oversized pages')
    check(any(t['active'] for t in tool('list_themes',tokens=inventory)['items']),'Theme inventory identifies active theme')
    check('checksums' in json.dumps(tool('get_site_health',tokens=inventory)).lower(),'Health describes unimplemented checksum boundary')
    check(tool('list_cron',tokens=inventory)['arguments_excluded'],'Cron never returns job arguments')
    check(all(not x['available'] for x in tool('discover_integrations',tokens=inventory)['items']),'Discovery disables integration adapters when their plugins are absent')
    probe('snapshot_action',id=subject(inventory),tool='list_plugins',allow=False)
    s,b=rpc('tools/list',tokens=inventory);check('list_plugins' not in [t['name'] for t in b['result']['tools']],'Frozen action list does not auto-enable actions outside the consent snapshot')
    check(tool('list_plugins',tokens=inventory)['isError'],'Execution enforces the frozen action list as well as discovery')
    probe('snapshot_action',id=subject(inventory),tool='list_plugins',allow=True)
    probe('owner_cap',cap='activate_plugins',allowed=False)
    s,b=rpc('tools/list',tokens=inventory);check('list_plugins' not in [t['name'] for t in b['result']['tools']],'Current owner capability loss hides inventory tools')
    check(tool('list_plugins',tokens=inventory)['isError'],'Direct calls cannot bypass current owner capabilities')
    probe('owner_cap',cap='activate_plugins',allowed=True)
    old_pending=tool('create_draft',{**create,'request_id':'old-consent-pending-01'})
    upgraded,upgradeform=authorize('ask',all_scopes,existing=subject(tokens))
    check(tool('get_operation',{'operation_id':old_pending['operation_id']},tokens=upgraded)['status']=='cancelled','Scope upgrade cancels old pending operations')
    check(subject(upgraded)==subject(tokens) and tool('get_content',{'id':post['id']},tokens=upgraded)['id']==post['id'],'Step-up preserves service account and original draft ownership')
    check(rpc('tools/list',tokens=tokens)[0]==401,'Pre-upgrade access token is invalidated')
    old_refresh={'grant_type':'refresh_token','client_id':client['client_id'],'refresh_token':tokens['refresh_token'],'resource':url+'/mcp'}
    check(request('/moevibe/oauth/token',old_refresh,{'Content-Type':'application/x-www-form-urlencoded'})[0] in (400,401),'Pre-upgrade refresh token cannot mint new credentials')
    check(rpc('tools/list',tokens=upgraded)[0]==200,'Stale credential replay does not revoke the new grant')
    tokens=upgraded
    # Existing default arguments intentionally retain the old token; update test helper defaults explicitly.
    rpc.__defaults__=(None,tokens,1,None);tool.__defaults__=(None,tokens)
    check(control('policy',{'id':subject(inventory),'mode':'full','scopes[]':['read']})[0]==302 and tool('list_plugins',tokens=inventory)['http_status']==403,'Scope reduction immediately blocks issued inventory tokens')
    revoke_headers={'Authorization':'Bearer '+inventory['access_token'],'Content-Type':'application/json'}
    check(request('/moevibe/oauth/revoke',b'{}',revoke_headers)[0]==200 and rpc('tools/list',tokens=inventory)[0]==401,'Client logout revokes its whole connection')
    legacy=probe('legacy');basic={'Authorization':'Basic '+base64.b64encode((legacy['user']+':'+legacy['password']).encode()).decode()}
    check(request('/?rest_route=/moeart/v1/site',headers=basic)[0]==200,'Existing legacy REST read remains compatible')
    check(request('/?rest_route=/moeart/v1/drafts',json.dumps({'type':'post','title':'bypass','content':'bypass'}).encode(),{**basic,'Content-Type':'application/json'})[0]==403,'Legacy Application Password cannot bypass WP approval with a write')
    check(request('/?rest_route=/wp/v2/posts',headers=basic)[0]==403,'Restricted account cannot use native WP REST routes')
    stored=probe('storage',token=tokens['access_token']);check(not any(stored.values()),'OAuth token, private key and proposal content are not stored in cleartext records')
    check(control('revoke',{'id':subject(auto)})[0]==302 and rpc('tools/list',tokens=auto)[0]==401,'Revocation invalidates an already issued access token')
    revoked_page=admin('approvals&operation='+edit['operation_id'])
    check('連線已失效' in revoked_page and 'name="fingerprint"' not in revoked_page,'Revoked connection hides pending approval controls')
    probe('role_expand',id=subject(readonly));check(rpc('tools/list',tokens=readonly)[0]==401,'Expanded service account capabilities fail closed')
    # A refresh token is single-use; replay revokes the whole connection family.
    rotation,original=authorize('ask')
    refresh={'grant_type':'refresh_token','client_id':client['client_id'],'refresh_token':rotation['refresh_token'],'resource':url+'/mcp'}
    s,h,b=request('/moevibe/oauth/token',refresh,{'Content-Type':'application/x-www-form-urlencoded'})
    if s!=200: print('Refresh diagnostic:',s,b[:800],flush=True)
    check(s==200,'Refresh token rotation works');rotated=json.loads(b)
    recovered=json.loads(request('/moevibe/oauth/token',refresh,{'Content-Type':'application/x-www-form-urlencoded'})[2])
    check(recovered['access_token']==rotated['access_token'] and recovered['refresh_token']==rotated['refresh_token'],'Lost refresh response can recover the identical token pair within the bounded window')
    successor={**refresh,'refresh_token':rotated['refresh_token']}
    check(request('/moevibe/oauth/token',successor,{'Content-Type':'application/x-www-form-urlencoded'})[0]==200,'Recovered successor still rotates normally')
    check(request('/moevibe/oauth/token',refresh,{'Content-Type':'application/x-www-form-urlencoded'})[0] in (400,401),'Rotated refresh token cannot be reused')
    check(rpc('tools/list',tokens=rotated)[0]==401,'Refresh replay revokes all access in that connection')
    replay,replayform=authorize('ask');check(request('/moevibe/oauth/token',replayform,{'Content-Type':'application/x-www-form-urlencoded'})[0] in (400,401),'Authorization code is single-use')
    check(rpc('tools/list',tokens=replay)[0]==401,'Authorization code replay invalidates its connection')
    cli_tokens,_=authorize('ask')
    cli_fixture=run/'cli-refresh-fixture.json'
    cli_fixture.write_text(json.dumps({'url':url+'/mcp','client_id':client['client_id'],'connection_id':subject(cli_tokens),'tokens':cli_tokens}),encoding='utf8')
    native_cli=json.loads(command(['node',ROOT/'cli/test/native-refresh.mjs',cli_fixture],env={**os.environ,'NODE_EXTRA_CA_CERTS':str(run/'ca.pem')}))
    for label in native_cli['checks']:check(True,label)
    report['cli_native_refresh']=native_cli
    check(control('disable')[0]==302 and rpc('tools/list')[0]==503,'Emergency pause blocks already authorized requests')
    check(control('enable')[0]==302 and rpc('tools/list')[0]==200,'Owner can resume after emergency pause')
    drafts=json.loads(command([PHP,'-c',INI,ROOT/'wordpress/tests/workspace-drafts.php']))
    for label in drafts['checks']:check(True,label)
    report['workspace_drafts']=drafts
    handoff=json.loads(command([PHP,'-c',INI,ROOT/'wordpress/tests/oauth-handoff.php']))
    for label in handoff['checks']:check(True,label)
    report['oauth_handoff']=handoff
    persistent=json.loads(command([PHP,'-c',INI,ROOT/'wordpress/tests/oauth-persistent.php']))
    for label in persistent['checks']:check(True,label)
    report['oauth_persistent']=persistent
    ux=json.loads(command([PHP,'-c',INI,ROOT/'wordpress/tests/admin-ux.php']))
    for label in ux['checks']:check(True,label)
    report['admin_ux']=ux
    for tab in ('overview','connect','codex','cli','connections','approvals','activity','development','environment','updates','legacy'):admin(tab)
    browser_proposal=tool('create_draft',{**create,'title':'由你確認的草稿範例','content':'<p>AI 建議的內容會先顯示在這裡，核准後才會寫入網站。</p>','request_id':'browser-review-01'})
    check(browser_proposal['status']=='pending','Browser verification proposal remains pending without a post write')
    # Keep synthetic credentials only in the excluded fixture for optional native/browser clients.
    client_read,_=authorize('full',('read','site:inspect'))
    state['client_read_access_token']=client_read['access_token']
    state['access_token']=tokens['access_token'];state['full_access_token']=full['access_token'];state['browser_operation']=browser_proposal['operation_id'];statefile.write_text(json.dumps(state))
    storage={'cookies':[{'name':c.name,'value':c.value,'domain':c.domain,'path':c.path,'expires':c.expires or -1,'httpOnly':True,'secure':True,'sameSite':'Lax'} for c in jar],'origins':[]}
    (run/'browser-state.json').write_text(json.dumps(storage))
    paired=json.loads(command([sys.executable,ROOT/'scripts/verify-codex-native.py','--run',run],timeout=240))
    for label in paired['checks']:check(True,label)
    report['codex_pair']=paired
    if args.architecture:
        for suite in ('alpha8','management','governance','site-workflows','architecture-regressions'):
            result=json.loads(command([PHP,'-c',INI,ROOT/('wordpress/tests/'+suite+'.php')],timeout=240))
            report[suite]=result
            for label in result['checks']:check(True,label)
    report['passed']=len(report['checks']);report['environment']['php']=command([PHP,'-r','echo PHP_VERSION;']).strip()
    (run/'report.json').write_text(json.dumps(report,ensure_ascii=False,indent=2),encoding='utf8')
    (CACHE/'latest.json').write_text(json.dumps({'run':str(run),'url':url,'report':str(run/'report.json')}))
    print(json.dumps({'passed':report['passed'],'run':str(run),'url':url}),flush=True)
    if args.serve:
        print('Local fixture ready. Create STOP in the run folder to shut down.',flush=True)
        deadline=time.monotonic()+3600
        while time.monotonic()<deadline and not (run/'STOP').exists():time.sleep(1)
finally:
    for process in reversed(processes):
        process.terminate()
        try:process.wait(timeout=10)
        except subprocess.TimeoutExpired:process.kill()
