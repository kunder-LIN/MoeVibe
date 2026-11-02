"""Real signed queue cancellation. Uses only the project-local synthetic VM."""
from pathlib import Path
import hashlib,hmac,json,secrets,time,urllib.request,uuid
ROOT=Path(__file__).resolve().parents[1]
c=json.loads((ROOT/'.cache/isolated-runner/vm/runner-config.json').read_text())
assert c['url'].startswith('http://127.0.0.1:')
import sys
sys.path.insert(0,str(ROOT/'runner'))
import service
files={'cancel-proof.php':'<?php /* Plugin Name: Synthetic cancellation */ while(true){}'}
digest=hashlib.sha256(service.canonical({'target':'plugin:synthetic-cancel','baseline':[],'files':{p:hashlib.sha256(v.encode()).hexdigest() for p,v in files.items()},'new':True,'vendor':False})).hexdigest()
job=str(uuid.uuid4())
def call(action,payload):
    route={'submit':'jobs','status':'status','cancel':'cancel'}[action]
    request={'protocol':'moevibe-runner/1','action':action,'nonce':secrets.token_hex(24),'timestamp':int(time.time()),'payload':payload}
    raw=service.canonical(request)
    req=urllib.request.Request(c['url']+'/v1/'+route,data=raw,headers={'X-MoeVibe-Signature':hmac.new(c['key'].encode(),raw,hashlib.sha256).hexdigest()})
    with urllib.request.urlopen(req,timeout=15) as r:
        reply=r.read();assert hmac.compare_digest(r.headers['X-MoeVibe-Signature'],hmac.new(c['key'].encode(),reply,hashlib.sha256).hexdigest());value=json.loads(reply)
        assert value['nonce']==request['nonce'] and value['package_digest']==digest
        return value
report={'checks':[],'scope':'Real authenticated async runner in local no-outbound VM; synthetic infinite PHP candidate'}
start=call('submit',{'job_id':job,'target':'plugin:synthetic-cancel','files':files,'baseline':[],'new_package':True,'vendor_patch':False,'package_digest':digest,'synthetic_data_only':True})
assert start['state'] in ('queued','running');report['checks'].append('signed_submit_returns_background_receipt')
payload={'job_id':job,'package_digest':digest}
deadline=time.monotonic()+30
while time.monotonic()<deadline:
    if call('status',payload)['state']=='running':break
    time.sleep(.5)
else:raise RuntimeError('Preview never started')
time.sleep(5)
cancelled=call('cancel',payload);assert cancelled['state']=='cancelled' and cancelled['result'] is None
report['checks'].append('running_preview_cancellation_never_returns_passing_evidence')
time.sleep(3)
assert call('status',payload)['state']=='cancelled';report['checks'].append('subsequent_query_keeps_the_original_job_cancelled')
report['passed']=len(report['checks']);report['checked_at']=time.time();report['source_sha256']={n:hashlib.sha256((ROOT/'runner'/n).read_bytes()).hexdigest() for n in ('service.py','jobs.py')}
(ROOT/'docs/evidence/isolated-runner/cancellation.json').write_text(json.dumps(report,indent=2)+'\n')
print(json.dumps({'passed':report['passed'],'checks':report['checks']}))
