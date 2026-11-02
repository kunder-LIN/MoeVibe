from pathlib import Path
import hashlib,json,unittest
root=Path(__file__).resolve().parents[1]
suite=unittest.defaultTestLoader.discover(str(root/'runner'),pattern='test_protocol.py')
result=unittest.TextTestRunner(verbosity=1).run(suite)
report={'passed':result.testsRun-len(result.errors)-len(result.failures),'failures':len(result.failures),'errors':len(result.errors),'scope':'Protocol tests with explicit container substitutes; actual isolation qualification is separate.','source_sha256':{n:hashlib.sha256((root/'runner'/n).read_bytes()).hexdigest() for n in ('service.py','jobs.py','test_protocol.py')}}
(root/'docs/evidence/isolated-runner/protocol.json').write_text(json.dumps(report,indent=2)+'\n')
raise SystemExit(0 if result.wasSuccessful() else 1)
