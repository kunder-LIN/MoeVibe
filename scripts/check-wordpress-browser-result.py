"""Read back the synthetic draft after approving it in the isolated browser."""
from pathlib import Path
from urllib.request import Request, urlopen
import json, ssl

root = Path(__file__).resolve().parents[1]
latest = json.loads((root / '.cache/wordpress-native/latest.json').read_text())
state = json.loads((Path(latest['run']) / 'state.json').read_text())
context = ssl.create_default_context(cafile=str(Path(latest['run']) / 'ca.pem'))
def call(name, arguments):
    body = json.dumps({'jsonrpc':'2.0','id':1,'method':'tools/call','params':{'name':name,'arguments':arguments}}).encode()
    headers = {'Authorization':'Bearer '+state['access_token'],'Content-Type':'application/json','Accept':'application/json, text/event-stream','MCP-Protocol-Version':'2025-11-25'}
    with urlopen(Request(state['url']+'/mcp',data=body,headers=headers),context=context,timeout=20) as response:
        result = json.load(response)['result']
    assert not result.get('isError'), 'MCP tool returned an error'
    return json.loads(result['content'][0]['text'])
operation = call('get_operation',{'operation_id':state['browser_operation']})
assert operation['status']=='succeeded' and operation['executed'] is True
post = call('get_content',{'id':operation['result']['id']})
assert post['status']=='draft' and post['title']=='由你確認的草稿範例'
result = {'browserApprovalReceipt':'succeeded','postReadback':'draft','syntheticTitleMatches':True,'productionAccess':False}
(root / 'docs/evidence/wordpress-browser-readback-20261015.json').write_text(json.dumps(result,indent=2)+'\n',encoding='utf8')
print(json.dumps(result))
