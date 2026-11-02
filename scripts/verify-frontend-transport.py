"""Native cURL against a synthetic loopback HTTP server; never contacts a public host."""
from pathlib import Path
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
import json, os, subprocess, threading, time

root=Path(__file__).resolve().parents[1]
seen=[]
class Handler(BaseHTTPRequestHandler):
    def log_message(self,*args): pass
    def do_GET(self):
        seen.append(self.path)
        if self.path=='/slow': time.sleep(.8)
        self.send_response(302 if self.path=='/redirect' else 200)
        self.send_header('Content-Type','text/html')
        if self.path=='/large-header': self.send_header('X-Synthetic','a'*17000)
        if self.path=='/redirect': self.send_header('Location','http://127.0.0.1/private')
        self.end_headers()
        body=json.dumps(dict(self.headers)).encode() if self.path=='/headers' else b'a'*(524289 if self.path=='/oversized' else 4)
        try:self.wfile.write(body)
        except (BrokenPipeError,ConnectionResetError,ConnectionAbortedError):pass
server=ThreadingHTTPServer(('127.0.0.1',0),Handler)
thread=threading.Thread(target=server.serve_forever,daemon=True);thread.start()
checks=[]
try:
    for case in ('headers','uppercase','oversized','large-header','redirect','slow'):
        result=subprocess.run([str(root/'.cache/php-8.5.11/php.exe'),'-c',str(root/'.cache/wordpress-native/php.ini'),str(root/'wordpress/tests/frontend-transport.php'),str(server.server_port),case],
            env={**os.environ,'http_proxy':'http://127.0.0.1:1','HTTP_PROXY':'http://127.0.0.1:1'},capture_output=True,text=True,encoding='utf8',timeout=8,creationflags=getattr(subprocess,'CREATE_NO_WINDOW',0))
        assert result.returncode==0,result.stderr
        value=json.loads(result.stdout)
        if case in ('headers','uppercase'):
            headers={k.lower():v for k,v in json.loads(value['body']).items()}
            assert value['ok'] and value['peer']=='127.0.0.1' and headers['host']==f'public.example.org:{server.server_port}'
            assert not {'cookie','authorization','x-wp-nonce','referer'}.intersection(headers)
            assert headers['accept']=='text/html'
            checks.append('Native cURL pins DNS, preserves Host, bypasses proxy and forwards no cookie/auth/nonce: '+case)
        elif case=='redirect':
            assert value['ok'] and value['status']==302 and '/private' not in seen
            checks.append('Native cURL never automatically follows a redirect')
        else:
            assert not value['ok'],case
            checks.append('Native cURL enforces '+case+' limit')
    report={'passed':len(checks),'checks':checks,'scope':'Synthetic loopback HTTP transport; no external DNS/network or production data'}
    (root/'artifacts/alpha8-20261016/frontend-transport.json').write_text(json.dumps(report,indent=2)+'\n',encoding='utf8')
    print(json.dumps(report,indent=2))
finally:server.shutdown();server.server_close();thread.join(timeout=2)
