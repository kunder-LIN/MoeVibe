"""Portable preview of the disposable WP renderer, with every write/session target removed."""
from pathlib import Path
from urllib.request import Request, urlopen
from urllib.parse import urlsplit, parse_qs
import html, json, re, ssl

root=Path(__file__).resolve().parents[1]
latest=json.loads((root/'.cache/wordpress-native/latest.json').read_text(encoding='utf8'))
run=Path(latest['run']);assert run.is_relative_to(root/'.cache/wordpress-native')
site=latest['url'];assert urlsplit(site).hostname=='127.0.0.1'
cookies=json.loads((run/'browser-state.json').read_text(encoding='utf8'))['cookies']
cookie='; '.join(c['name']+'='+c['value'] for c in cookies)
context=ssl.create_default_context(cafile=str(run/'ca.pem'))
out=root/'artifacts/ui-ux-discussion-20261016/preview';out.mkdir(exist_ok=True)
pages={name:name for name in ('overview','connect','cli','connections','development','environment','approvals','activity','legacy')}
pages.update({'inactive':'connections&view=inactive','archived':'connections&view=archived'})
css=(root/'wordpress/assets/admin.css').read_text(encoding='utf8')+'\n'+(root/'wordpress/assets/admin-compact.css').read_text(encoding='utf8')
css+='\nbody{margin:0;background:#f0f0f1;font-family:system-ui,sans-serif}button,input,select,textarea{font:inherit}.mv-app{margin:24px auto;padding:0 16px}.button{display:inline-block;border:1px solid #7a68b0;color:#503c8c;background:white;text-decoration:none;cursor:pointer}.button-primary{color:white}.preview-note{padding:10px 18px;background:#fff5df;color:#68460f;font-size:13px}a{color:#5366a3}button{cursor:pointer}'
script=(root/'wordpress/assets/admin.js').read_text(encoding='utf8')
for name,query in pages.items():
    req=Request(site+'/wp-admin/admin.php?page=moeart-site-bridge&tab='+query,headers={'Cookie':cookie})
    with urlopen(req,context=context,timeout=20) as response: source=response.read().decode('utf8')
    app=re.search(r'<div class="wrap mv-app">.*?</footer></div>',source,re.S).group(0)
    app=re.sub(r'<form\b[^>]*>','<form class="mv-form" onsubmit="return false">',app)
    app=re.sub(r'<input\b(?=[^>]*type="hidden")(?=[^>]*name="(?:_wpnonce|_wp_http_referer|id|action|command|fingerprint|connection_id)")[^>]*>','',app)
    app=re.sub(r'\sdata-nonce="[^"]*"','',app)
    def links(match):
        value=html.unescape(match.group(1));url=urlsplit(value);params=parse_qs(url.query);tab=params.get('tab',[''])[0]
        if url.path=='/wp-admin/admin.php' and tab in pages:
            dest=params.get('view',[''])[0] if tab=='connections' else tab
            value=(dest if dest in pages else tab)+'.html'
        else:value='#'
        return 'href="'+html.escape(value,quote=True)+'"'
    app=re.sub(r'href="([^"]+)"',links,app)
    app=re.sub(r'data-preview="[^"]*"','',app)
    assert '_wpnonce' not in app and 'data-nonce=' not in app
    body='<!doctype html><html lang="zh-TW"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta http-equiv="Content-Security-Policy" content="default-src \'none\'; style-src \'unsafe-inline\'; script-src \'unsafe-inline\'; img-src data:; form-action \'none\'; connect-src \'none\'"><title>MoeVibe 介面預覽</title><style>'+css+'</style><body><div class="preview-note">互動預覽・本機合成資料｜可展開連線、切換分頁及用途；儲存、封存與授權按鈕不會送出。</div>'+app+'<script>'+script+'</script></body></html>'
    (out/(name+'.html')).write_text(body,encoding='utf8')
print('Exported '+str(len(pages))+' session-free local preview pages: '+str(out/'connections.html'))
