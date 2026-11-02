import test from 'node:test';
import assert from 'node:assert/strict';
import { cp, mkdir, mkdtemp, rename, readFile, rm, copyFile } from 'node:fs/promises';
import { spawn } from 'node:child_process';
import { createInterface } from 'node:readline';
import { once } from 'node:events';
import { join, resolve } from 'node:path';
import { pathToFileURL } from 'node:url';

async function fixture() {
  const base = resolve('.cache/cli-tests'); await mkdir(base, { recursive: true });
  const root = await mkdtemp(join(base, 'installation-')), bundle = join(root, 'installed');
  await cp(resolve(import.meta.dirname, '..'), bundle, { recursive: true, filter: path => !path.includes(`${join('cli', 'test')}`) });
  return { root, bundle, profile: join(root, 'synthetic-auth') };
}
function server(entry, cwd, profile) {
  const child = spawn(process.execPath, [entry, '--profile-dir', profile, '--no-browser'], { cwd, windowsHide: true, stdio: ['pipe', 'pipe', 'pipe'] });
  let stderr = ''; child.stderr.on('data', data => stderr += data);
  const lines = createInterface({ input: child.stdout }), pending = new Map(); let seq = 0;
  child.on('exit', code => { for (const request of pending.values()) { clearTimeout(request.timer); request.reject(new Error('Isolated MCP exited ' + code + ': ' + stderr.slice(-1200))); } pending.clear(); });
  child.stdin.on('error', () => {});
  lines.on('line', line => { const reply = JSON.parse(line), request = pending.get(reply.id); if (request) { clearTimeout(request.timer); pending.delete(reply.id); request.resolve(reply.result); } });
  return {
    rpc: (method, params = {}) => new Promise((resolve, reject) => { const id = ++seq, timer = setTimeout(() => { pending.delete(id); reject(new Error('MCP timeout')); }, 15000); pending.set(id, { resolve, reject, timer }); child.stdin.write(JSON.stringify({ jsonrpc: '2.0', id, method, params }) + '\n'); }),
    close: async () => { for (const p of pending.values()) clearTimeout(p.timer); lines.close(); if (child.exitCode === null) { const exit = once(child, 'exit'); child.stdin.end(); const timer = setTimeout(() => child.kill(), 3000); await exit; clearTimeout(timer); } }
  };
}

test('Installed MCP releases its Windows installation directory while still serving tools', { skip: process.platform !== 'win32' }, async t => {
  const f = await fixture(), oldDirectory = join(f.root, 'old-behavior'); await mkdir(oldDirectory);
  // Control reproduces the old Windows cwd lock with no user installation involved.
  const old = spawn(process.execPath, ['-e', 'process.stdout.write("ready\\n");process.stdin.resume()'], { cwd: oldDirectory, windowsHide: true, stdio: ['pipe', 'pipe', 'ignore'] });
  await once(old.stdout, 'data');
  try { await assert.rejects(rename(oldDirectory, oldDirectory + '-moved'), e => ['EPERM', 'EACCES', 'EBUSY'].includes(e.code)); }
  finally { const exit = once(old, 'exit'); old.stdin.end(); await exit; }
  const current = server(join(f.bundle, 'codex-mcp.mjs'), f.bundle, f.profile); t.after(() => current.close());
  await current.rpc('initialize');
  assert.equal((await current.rpc('tools/list')).tools.length, 9);
  const moved = f.bundle + '-moved'; await rename(f.bundle, moved);
  // Definitions remain in memory, but a deleted helper must not look like bad credentials.
  const missing = await current.rpc('tools/call', { name: 'list_sites', arguments: {} });
  assert.equal(missing.structuredContent.status, 'installation_incomplete');
  await rename(moved, f.bundle);
  const recovered = await current.rpc('tools/call', { name: 'list_sites', arguments: {} });
  assert.equal(recovered.structuredContent.status, 'local_snapshot'); assert.equal(recovered.structuredContent.sites.length, 0);
});

test('Missing helper preserves encrypted login and reports installation repair without CLI login', { skip: process.platform !== 'win32' }, async () => {
  const f = await fixture(), helper = join(f.bundle, 'lib/dpapi.ps1');
  const { Vault } = await import(pathToFileURL(join(f.bundle, 'lib/vault.mjs')));
  const vault = new Vault(f.profile);
  await vault.run(async (state, save) => { state.sites.synthetic = { status: 'active', marker: 'synthetic-preserve-me' }; await save(); });
  const before = await readFile(join(f.profile, 'credentials.dpapi'));
  await rm(helper);
  await assert.rejects(vault.run(() => assert.fail('Must not open credentials')), error => error.status === 'installation_incomplete' && error.message.includes('Install-MoeVibe.cmd') && !error.message.includes('auth login'));
  assert.deepEqual(await readFile(join(f.profile, 'credentials.dpapi')), before);
  await copyFile(resolve(import.meta.dirname, '../lib/dpapi.ps1'), helper);
  assert.equal(await vault.run(state => state.sites.synthetic.marker), 'synthetic-preserve-me');
});
