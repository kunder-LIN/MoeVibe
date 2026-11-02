"""Protocol tests only. These do not establish that a container has executed."""
import copy
import hashlib
import hmac
import http.server
import json
from pathlib import Path
import sys
import threading
import time
import types
import unittest
import tempfile
import uuid
import urllib.error
import urllib.request
from unittest.mock import patch

sys.path.insert(0, str(Path(__file__).parent))
import service


def candidate():
    files = {"demo.php": "<?php return 1;\n", "app.js": "export const n=1;\n"}
    digest = hashlib.sha256(service.canonical({"target":"plugin:synthetic-demo", "baseline":[],
        "files":{k:hashlib.sha256(v.encode()).hexdigest() for k,v in files.items()},"new":True,"vendor":False})).hexdigest()
    return {"target":"plugin:synthetic-demo","files":files,"baseline":[],"new_package":True,"vendor_patch":False,
        "package_digest":digest,"synthetic_data_only":True}


class Protocol(unittest.TestCase):
    def test_build_recipe_has_fixed_paths_and_no_extra_options(self):
        p=dict(candidate(),recipe='wordpress-browser-v1',entry='app.js',output='build/app.js');service.validate_build(p)
        for fields in ({'recipe':'shell'},{'output':'../app.js'},{'output':'app.php'},{'entry':'missing.ts'},{'command':'sh'}):
            with self.subTest(fields=fields),self.assertRaises(ValueError):service.validate_build(dict(p,**fields))

    def test_build_remains_bound_to_source_bytes(self):
        p=dict(candidate(),recipe='wordpress-browser-v1',entry='app.js',output='build/app.js');p['files']['app.js']='changed'
        with self.assertRaises(ValueError):service.validate_build(p)

    def test_async_completion_idempotency_and_binding(self):
        with tempfile.TemporaryDirectory() as folder:
            calls=[]
            def run(payload,cancel):
                calls.append(payload);return {'passed':True,'checks':[{'name':'fixture','status':'passed'}],'preview_html':''}
            jobs=service.PreviewJobs(folder,run);p=candidate();jid=str(uuid.uuid4())
            jobs.submit(jid,p);jobs.pool.shutdown(wait=True)
            self.assertEqual(jobs.status(jid,p['package_digest'])['state'],'passed')
            jobs.submit(jid,p);self.assertEqual(len(calls),1)
            with self.assertRaises(ValueError):jobs.status(jid,'0'*64)

    def test_async_cancellation_and_queue_limit(self):
        with tempfile.TemporaryDirectory() as folder:
            release=threading.Event();started=threading.Event();calls=[]
            def run(payload,cancel):
                calls.append(payload);started.set();release.wait(5);return {'passed':True}
            jobs=service.PreviewJobs(folder,run);p=candidate();ids=[str(uuid.uuid4()) for _ in range(5)]
            try:
                jobs.submit(ids[0],p);self.assertTrue(started.wait(3))
                for jid in ids[1:4]:jobs.submit(jid,p)
                with self.assertRaises(ValueError):jobs.submit(ids[4],p)
                jobs.status(ids[1],p['package_digest'],cancel=True)
                jobs.status(ids[0],p['package_digest'],cancel=True)
            finally:release.set();jobs.pool.shutdown(wait=True)
            self.assertEqual(jobs.status(ids[0],p['package_digest'])['state'],'cancelled')
            self.assertEqual(jobs.status(ids[1],p['package_digest'])['state'],'cancelled')
            self.assertEqual(len(calls),3)

    def test_restarted_job_never_replays_candidate(self):
        with tempfile.TemporaryDirectory() as folder:
            jid=str(uuid.uuid4());root=Path(folder)/'.receipts';root.mkdir()
            (root/(jid+'.json')).write_text(json.dumps(dict(job_id=jid,package_digest='1'*64,state='running',created_at=int(time.time()),result=None)))
            jobs=service.PreviewJobs(folder,lambda *args:self.fail('Job must not replay'))
            self.assertEqual(jobs.status(jid,'1'*64)['state'],'interrupted');jobs.pool.shutdown(wait=True)

    def test_php_empty_baseline_and_exact_digest(self):
        service.validate(candidate())

    def test_modified_bytes_fail_digest(self):
        p=candidate();p["files"]["app.js"]="changed"
        with self.assertRaises(ValueError): service.validate(p)

    def test_traversal_is_rejected(self):
        p=candidate();p["files"]["../escape.php"]="<?php"
        with self.assertRaises(ValueError): service.validate(p)

    def test_real_data_is_rejected(self):
        p=candidate();p["synthetic_data_only"]=False
        with self.assertRaises(ValueError): service.validate(p)

    def test_request_cannot_select_execution_deadline(self):
        p=candidate();p['timeout_seconds']=99999
        with self.assertRaises(ValueError): service.validate(p)

    def test_owner_deadline_is_bounded_before_launch(self):
        for value in (0,29,121,True,'120'):
            with self.subTest(value=value), self.assertRaises(ValueError):
                service.container_command(types.SimpleNamespace(timeout_seconds=value),Path('/unused'),'unused')

    def test_unsigned_request_and_nonce_replay(self):
        key=b"synthetic-test-key-only-01234567890123456789";config=types.SimpleNamespace()
        server=http.server.HTTPServer(("127.0.0.1",0),service.handler(config,key));thread=threading.Thread(target=server.serve_forever,daemon=True);thread.start()
        body=service.canonical({"protocol":"moevibe-runner/1","action":"preview","nonce":"a"*48,"timestamp":int(time.time()),"payload":candidate()})
        def send(signature):
            req=urllib.request.Request(f"http://127.0.0.1:{server.server_port}/v1/run",data=body,headers={"X-MoeVibe-Signature":signature})
            try:return urllib.request.urlopen(req,timeout=5)
            except urllib.error.HTTPError as e:return e
        try:
            with send("bad") as r:self.assertEqual(r.status,401)
            with patch.object(service,"run_container",return_value={"passed":True,"checks":[{"name":"protocol_fixture","status":"passed"}],"preview_html":""}):
                with send(hmac.new(key,body,hashlib.sha256).hexdigest()) as r:
                    data=r.read();self.assertEqual(r.status,200)
                    self.assertTrue(hmac.compare_digest(r.headers["X-MoeVibe-Signature"],hmac.new(key,data,hashlib.sha256).hexdigest()))
                    self.assertEqual(json.loads(data)["package_digest"],candidate()["package_digest"])
                with send(hmac.new(key,body,hashlib.sha256).hexdigest()) as r:self.assertEqual(r.status,422)
        finally:server.shutdown();server.server_close();thread.join(timeout=2)


if __name__ == "__main__": unittest.main()
