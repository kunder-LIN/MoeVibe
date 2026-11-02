import test from 'node:test';
import assert from 'node:assert/strict';
import { mkdtemp, mkdir, writeFile, readFile, chmod, symlink, stat } from 'node:fs/promises';
import { randomBytes } from 'node:crypto';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { spawn } from 'node:child_process';
import { once } from 'node:events';
import { Vault } from '../lib/vault.mjs';

const linux = { skip: process.platform !== 'linux' };
async function setup(t) {
  const root = await mkdtemp(join(tmpdir(), 'moevibe-linux-test-'));
  const key = join(root, 'secret'); await writeFile(key, randomBytes(32), { mode: 0o600 });
  const old = process.env.MOEVIBE_VAULT_KEY_FILE; process.env.MOEVIBE_VAULT_KEY_FILE = key;
  t.after(() => { if (old === undefined) delete process.env.MOEVIBE_VAULT_KEY_FILE; else process.env.MOEVIBE_VAULT_KEY_FILE = old; });
  return { root, key, vault: new Vault(join(root, 'auth')) };
}
test('Linux encrypts at rest, persists across instances, rejects tampering and wrong key', linux, async t => {
  const f = await setup(t);
  await f.vault.run(async (s, save) => { s.sites.test = { secret: 'synthetic-private-credential' }; await save(); });
  const path = join(f.vault.directory, 'credentials.aesgcm'); const raw = await readFile(path);
  assert.ok(!raw.includes('synthetic-private-credential'));
  assert.equal((await stat(path)).mode & 0o777, 0o600);
  assert.equal((await stat(f.vault.directory)).mode & 0o777, 0o700);
  await new Vault(f.vault.directory).run(s => assert.equal(s.sites.test.secret, 'synthetic-private-credential'));
  const originalKey = await readFile(f.key);
  await writeFile(f.key, randomBytes(32)); await assert.rejects(f.vault.run(() => {}), e => e.status === 'vault_unavailable');
  await writeFile(f.key, originalKey);
  raw[raw.length - 1] ^= 1; await writeFile(path, raw);
  await assert.rejects(f.vault.run(() => {}), e => e.status === 'vault_unavailable');
});
test('Linux refuses missing/public key, symlink and nonprivate directories', linux, async t => {
  const f = await setup(t);
  delete process.env.MOEVIBE_VAULT_KEY_FILE; await assert.rejects(f.vault.run(() => {}));
  process.env.MOEVIBE_VAULT_KEY_FILE = f.key; await chmod(f.key, 0o644); await assert.rejects(f.vault.run(() => {}));
  await chmod(f.key, 0o600); const link = join(f.root, 'linked-secret'); await symlink(f.key, link);
  process.env.MOEVIBE_VAULT_KEY_FILE = link; await assert.rejects(f.vault.run(() => {}));
  process.env.MOEVIBE_VAULT_KEY_FILE = f.key; await chmod(f.vault.directory, 0o755); await assert.rejects(f.vault.run(() => {}));
});
test('Linux serializes independent processes and releases kernel lock after crash', linux, async t => {
  const f = await setup(t);
  const module = new URL('../lib/vault.mjs', import.meta.url).href;
  const script = `import{Vault}from ${JSON.stringify(module)};await new Vault(process.argv[1]).run(async(s,save)=>{s.sites.count=(s.sites.count||0)+1;await new Promise(r=>setTimeout(r,100));await save()})`;
  const children = [0,1,2].map(() => spawn(process.execPath, ['--input-type=module','-e',script,f.vault.directory], { stdio: 'ignore' }));
  const results = await Promise.all(children.map(child => once(child, 'exit'))); assert.ok(results.every(([code]) => code === 0));
  await f.vault.run(s => assert.equal(s.sites.count, 3));
  const crash = spawn(process.execPath, ['--input-type=module','-e',`import{Vault}from ${JSON.stringify(module)};await new Vault(process.argv[1]).run(async()=>{console.log('ready');await new Promise(()=>{})})`,f.vault.directory], { stdio: ['ignore','pipe','ignore'] });
  await once(crash.stdout, 'data'); const exited = once(crash, 'exit'); crash.kill('SIGKILL'); await exited;
  await f.vault.run(s => assert.equal(s.sites.count, 3));
});
