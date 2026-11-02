"""Private Linux flock; no credentials are received or printed."""
import fcntl
import json
import os
import stat
import sys
import time

try:
    request = json.loads(sys.stdin.readline())
    fd = os.open(request['path'], os.O_RDWR | os.O_CREAT | os.O_NOFOLLOW, 0o600)
    info = os.fstat(fd)
    if not stat.S_ISREG(info.st_mode) or info.st_uid != os.getuid() or info.st_mode & 0o077 or info.st_nlink != 1:
        raise ValueError('private regular file required')
    deadline = time.monotonic() + 10
    while True:
        try:
            fcntl.flock(fd, fcntl.LOCK_EX | fcntl.LOCK_NB)
            break
        except BlockingIOError:
            if time.monotonic() >= deadline:
                raise TimeoutError()
            time.sleep(0.05)
    print('ready', flush=True)
    sys.stdin.readline()  # EOF also releases the kernel lock after a parent crash.
    os.close(fd)
except Exception:
    print('Linux vault lock unavailable', file=sys.stderr)
    sys.exit(1)
