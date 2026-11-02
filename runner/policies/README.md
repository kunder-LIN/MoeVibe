# Chromium sandbox syscall policy

`playwright-seccomp.json` and `PLAYWRIGHT-LICENSE` are unchanged upstream files;
their pinned source and digests are recorded in `PROVENANCE.json`.

`moevibe-seccomp.json` is a separately maintained derivative. It keeps the
deny-by-default policy and adds two narrowly defined compatibility rules:

* Allow the `chroot` syscall needed by Chromium inside its new user namespace.
  The outer supervisor is still not granted `CAP_SYS_CHROOT` or `CAP_SYS_ADMIN`.
* Deny `clone3` with `ENOSYS` (38), allowing libc to use the already filtered
  `clone` fallback instead of treating a default `EPERM` as a fatal thread error.

Neither profile disables seccomp. Chromium is launched as UID/GID 1000 without
`--no-sandbox`. The actual network, mount, identity and result-channel boundaries
must be verified with `qualify_runtime.py` for the current image and policy.
