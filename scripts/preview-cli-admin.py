"""Render real fixture admin HTML on loopback HTTP, without cookies or live mutations.

This is a visual/copy/download harness, not an OAuth browser-flow test. HTTPS API
and login tests are performed separately with the fixture CA verified.
"""
from pathlib import Path
from http.server import SimpleHTTPRequestHandler, ThreadingHTTPServer
import functools, html, json, re, shutil, ssl, os, time
from urllib.request import Request, urlopen
from urllib.parse import urlsplit, parse_qs

root=Path(__file__).resolve().parents[1]
latest=json.loads((root/'.cache/wordpress-native/latest.json').read_text())
run=Path(latest['run']);state=json.loads((run/'state.json').read_text())
assert run.is_relative_to(root/'.cache/wordpress-native') and state['url'].startswith('https://127.0.0.1:')
site=state['url'];wp=run/'wordpress';out=run/'visual-preview';out.mkdir(exist_ok=True)
cookies=json.loads((run/'browser-state.json').read_text())['cookies']
cookie='; '.join(c['name']+'='+c['value'] for c in cookies)
context=ssl.create_default_context(cafile=str(run/'ca.pem'))
tabs=('overview','connect','cli','connections','development','environment','approvals')
for tab in tabs:
    req=Request(site+'/wp-admin/admin.php?page=moeart-site-bridge&tab='+tab,headers={'Cookie':cookie})
    with urlopen(req,context=context,timeout=20) as response: page=response.read().decode('utf8')
    # Strip inline scripts, WordPress background scripts, forms and account links.
    # Keep actual rendered plugin markup and CSS; no session data is served.
    app=re.search(r'<div class="wrap mv-app">.*?</footer></div>',page,re.S).group(0)
    # Retain actual controls for profile-selection QA, but remove all mutation
    # targets, nonces and session fields. This server has no POST handler.
    app=re.sub(r'<form\b[^>]*>','<form class="mv-form" onsubmit="return false">',app)
    app=re.sub(r'<input\b(?=[^>]*type="hidden")(?=[^>]*name="(?:_wpnonce|_wp_http_referer|id|action|command|fingerprint)")[^>]*>','',app)
    app=re.sub(r'\sdata-nonce="[^"]*"','',app)
    def local_attribute(match):
        value=html.unescape(match.group(2))
        if value.startswith(site+'/'): value=value[len(site):]
        parsed=urlsplit(value);query=parse_qs(parsed.query)
        if parsed.path=='/wp-admin/admin.php' and query.get('tab',[''])[0] in tabs:
            value='/'+query['tab'][0]+'.html'
        return match.group(1)+'="'+html.escape(value,quote=True)+'"'
    app=re.sub(r'(href|src)="([^"]+)"',local_attribute,app)
    styles=re.findall(r'<link\b[^>]*rel=[\'"]stylesheet[\'"][^>]*>',page)
    local_styles=''
    for style in styles:
        if site not in style: continue
        href=html.unescape(re.search(r'href=[\'"]([^\'"]+)',style).group(1))
        if '/load-styles.php?' in href:
            with urlopen(href,context=context,timeout=20) as response: css=response.read()
            (out/'wp-admin').mkdir(exist_ok=True)
            (out/'wp-admin/load-styles.css').write_bytes(css)
            style=style.replace(re.search(r'href=[\'"]([^\'"]+)',style).group(1),'/wp-admin/load-styles.css')
        local_styles+=style.replace(site,'')
    body='<!doctype html><html lang="zh-TW"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="icon" href="data:,"><title>MoeVibe CLI + MCP · local rendered preview</title>'+local_styles+'</head><body class="wp-admin wp-core-ui"><main id="wpcontent" style="margin:16px;">'+app+'</main><script src="/wp-content/plugins/moeart-site-bridge/assets/admin.js"></script></body></html>'
    (out/(tab+'.html')).write_text(body,encoding='utf8')
for relative in ('wp-admin/css','wp-includes/css','wp-includes/fonts','wp-content/plugins/moeart-site-bridge/assets','wp-content/plugins/moeart-site-bridge/downloads'):
    shutil.copytree(wp/relative,out/relative,dirs_exist_ok=True)
class Handler(SimpleHTTPRequestHandler):
    def log_message(self,*args): pass
    def end_headers(self):
        self.send_header('Cache-Control','no-store')
        super().end_headers()
server=ThreadingHTTPServer(('127.0.0.1',0),functools.partial(Handler,directory=str(out)))
url=f'http://127.0.0.1:{server.server_port}/cli.html'
(run/'preview.json').write_text(json.dumps({'url':url,'pid':os.getpid(),'stop_file':str(out/'STOP'),'mode':'Rendered native fixture HTML, no authentication or mutation proxy'}))
print(url,flush=True)
server.timeout=.5
try:
    deadline=time.monotonic()+3600
    while time.monotonic()<deadline and not (out/'STOP').exists():server.handle_request()
finally:server.server_close()
