"""Bounded preview queue. Restarted/uncertain jobs are never replayed."""
import concurrent.futures
import hashlib
import json
import os
from pathlib import Path
import re
import threading
import time


class PreviewJobs:
    def __init__(self, root, run):
        self.root = Path(root) / '.receipts'
        self.root.mkdir(parents=True, exist_ok=True, mode=0o700)
        self.run = run
        self.lock = threading.RLock()
        self.pool = concurrent.futures.ThreadPoolExecutor(max_workers=1)
        self.records = {}
        self.cancelled = {}
        for path in self.root.glob('*.json'):
            value = json.loads(path.read_text())
            if value['state'] in ('queued', 'running'):
                value.update(state='interrupted', result=None)
                self.save(value)
            self.records[value['job_id']] = value

    def save(self, value):
        path = self.root / (value['job_id'] + '.json')
        temp = path.with_suffix('.tmp')
        temp.write_text(json.dumps(value), encoding='utf8')
        os.chmod(temp, 0o600)
        temp.replace(path)

    def submit(self, job_id, payload):
        if not re.fullmatch(r'[a-f0-9-]{36}', job_id):
            raise ValueError('Invalid job ID')
        with self.lock:
            if job_id in self.records:
                return self.status(job_id, payload['package_digest'])
            now = int(time.time())
            for old_id, item in list(self.records.items()):
                if item['created_at'] < now - 3600 and item['state'] not in ('queued', 'running'):
                    (self.root / (old_id + '.json')).unlink(missing_ok=True)
                    self.records.pop(old_id); self.cancelled.pop(old_id, None)
            if sum(x['state'] in ('queued', 'running') for x in self.records.values()) >= 4 or len(self.records) >= 100:
                raise ValueError('Preview queue is full')
            value = dict(job_id=job_id, package_digest=payload['package_digest'], state='queued', created_at=now, result=None)
            self.save(value); self.records[job_id] = value
            self.cancelled[job_id] = threading.Event()
            self.pool.submit(self.execute, job_id, payload)
            return self.status(job_id, payload['package_digest'])

    def execute(self, job_id, payload):
        with self.lock:
            value = self.records[job_id]
            if self.cancelled[job_id].is_set(): return
            value['state'] = 'running'; self.save(value)
        try:
            result = self.run(payload, self.cancelled[job_id])
            state = 'passed' if result['passed'] else 'failed'
        except Exception:
            result = None; state = 'failed'
        with self.lock:
            value.update(state='cancelled' if self.cancelled[job_id].is_set() else state,
                         result=None if self.cancelled[job_id].is_set() else result, completed_at=int(time.time()))
            self.save(value)

    def status(self, job_id, digest, cancel=False):
        with self.lock:
            value = self.records.get(job_id)
            if not value or not isinstance(digest, str) or digest != value['package_digest']:
                raise ValueError('Preview job unavailable')
            if cancel and value['state'] in ('queued', 'running'):
                self.cancelled[job_id].set(); value['state'] = 'cancelled'; value['result'] = None; self.save(value)
            return dict(value, elapsed_seconds=max(0, int(value.get('completed_at', time.time())) - value['created_at']))
