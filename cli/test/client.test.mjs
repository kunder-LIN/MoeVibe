import test from 'node:test';
import assert from 'node:assert/strict';
import { mkdir, mkdtemp, readFile, writeFile } from 'node:fs/promises';
import { join, resolve } from 'node:path';
import { spawn } from 'node:child_process';
import { once } from 'node:events';
import { Readable, Writable } from 'node:stream';
import { MoeVibeClient, siteURL } from '../lib/client.mjs';
import { Vault } from '../lib/vault.mjs';
import { serve } from '../moevibe.mjs';

function fixture(expiry = Date.now() + 900000) {
  const state = { version: 1, sites: { test: { status: 'active', url: 'https://example.invalid/mcp', client_id: 'synthetic-client', connection_id: 'synthetic-connection', access_token: 'synthetic-access', refresh_token: 'synthetic-refresh', expires_at: expiry, refresh_retry_window: 0 } } };
  let saves = 0;
  const vault = { run: cb => cb(state, async () => { saves++; }) };
  return { state, client: new MoeVibeClient(vault, 'test'), saves: () => saves };
}
const reply = value => new Response(JSON.stringify(value), { status: 200 });
const rpc = value => ({ jsonrpc: '2.0', id: 1, result: { content: [{ type: 'text', text: JSON.stringify(value) }] } });
const write = { jsonrpc: '2.0', id: 1, method: 'tools/call', params: { name: 'create_draft', arguments: { type: 'post', title: 'synthetic', content: 'synthetic', request_id: 'stable-write-01' } } };

test('Unclassified future tools cannot silently bypass the write journal', async t => {
  const f = fixture(); t.mock.method(globalThis, 'fetch', () => assert.fail('must not send'));
  await assert.rejects(f.client.call('future_write'), e => e.status === 'unsupported');
});
test('Dictionary key inputs cannot replace credential or journal prototypes', async t => {
  assert.throws(() => new MoeVibeClient({}, '__proto__'));
  const f = fixture(); const calls = [];
  t.mock.method(globalThis, 'fetch', async (url, options) => { calls.push(JSON.parse(options.body).params.name); return reply(rpc({ status: 'pending' })); });
  const special = { ...write, params: { ...write.params, arguments: { ...write.params.arguments, request_id: '__proto__' } } };
  await f.client.rpc(special); await f.client.rpc(special);
  assert.equal(Object.getPrototypeOf(f.state.sites.test.journal), Object.prototype);
  assert.ok(Object.hasOwn(f.state.sites.test.journal, '__proto__'));
  assert.deepEqual(calls, ['create_draft', 'get_operation']);
});

test('URLs cannot embed secrets, alternate schemes, or a non-MCP path', () => {
  for (const url of ['http://example.invalid/mcp', 'https://u:p@example.invalid/mcp', 'https://example.invalid/mcp?token=bad', 'https://example.invalid/admin']) assert.throws(() => siteURL(url));
  assert.equal(siteURL('https://example.invalid/sub/mcp'), 'https://example.invalid/sub/mcp');
});
test('Expired token rotates only after the uncertain state is durably saved', async t => {
  const f = fixture(0); let calls = 0;
  t.mock.method(globalThis, 'fetch', async (url, options) => {
    calls++;
    if (url.endsWith('/token')) { assert.equal(f.state.sites.test.status, 'refresh_uncertain'); assert.equal(f.saves(), 1); return reply({ token_type: 'Bearer', access_token: 'synthetic-new', refresh_token: 'synthetic-new-refresh', expires_in: 900 }); }
    assert.equal(options.headers.Authorization, 'Bearer synthetic-new'); return reply(rpc({ name: 'test' }));
  });
  await f.client.call('site_info'); assert.equal(calls, 2); assert.equal(f.state.sites.test.status, 'active');
});
test('Lost refresh response cannot reuse an old refresh token', async t => {
  const f = fixture(0); let count = 0;
  t.mock.method(globalThis, 'fetch', async () => { count++; throw new Error('network lost'); });
  await assert.rejects(f.client.call('site_info'));
  await assert.rejects(f.client.call('site_info'), e => e.status === 'refresh_uncertain');
  assert.equal(count, 1); assert.equal(f.state.sites.test.status, 'refresh_uncertain');
});
test('Lost write response switches repeated intent to readback without submitting twice', async t => {
  const f = fixture(); let calls = [];
  t.mock.method(globalThis, 'fetch', async (url, options) => {
    const body = JSON.parse(options.body); calls.push(body.params.name);
    if (calls.length === 1) throw new Error('response lost');
    return reply(rpc({ status: 'succeeded', operation_id: body.params.arguments.operation_id }));
  });
  await assert.rejects(f.client.rpc(write), e => e.status === 'unknown' && e.extra.operation_id.startsWith('op_'));
  await f.client.rpc(write); assert.deepEqual(calls, ['create_draft', 'get_operation']);
});
test('Same request ID cannot carry a different payload, even after lost response', async t => {
  const f = fixture(); t.mock.method(globalThis, 'fetch', async () => { throw new Error(); });
  await assert.rejects(f.client.rpc(write));
  await assert.rejects(f.client.rpc({ ...write, params: { ...write.params, arguments: { ...write.params.arguments, title: 'changed' } } }), e => e.status === 'invalid_input');
});
test('Pending human approval passes through without client-side approval', async t => {
  const f = fixture(); t.mock.method(globalThis, 'fetch', async () => reply(rpc({ status: 'pending', approval_url: 'https://example.invalid/wp-admin/' })));
  const result = await f.client.call('create_draft', write.params.arguments); assert.equal(result.status, 'pending');
});
test('Scope challenge does not automatically reauthorize or retry a write', async t => {
  const f = fixture(); let calls = 0;
  t.mock.method(globalThis, 'fetch', async () => { calls++; return new Response(JSON.stringify({ error: 'insufficient_scope', required_scope: 'content:draft' }), { status: 403 }); });
  await assert.rejects(f.client.rpc(write), e => e.status === 'insufficient_scope'); assert.equal(calls, 1); assert.deepEqual(f.state.sites.test.journal, {});
});
test('Remote revocation stops subsequent CLI and bridge requests locally', async t => {
  const f = fixture(); let calls = 0;
  t.mock.method(globalThis, 'fetch', async url => { calls++; return url.endsWith('/token') ? new Response(JSON.stringify({ error: 'invalid_grant' }), { status: 400 }) : new Response(JSON.stringify({ error: 'invalid_token', executed: false }), { status: 401 }); });
  await assert.rejects(f.client.call('site_info'), e => e.status === 'reauth_required');
  await assert.rejects(f.client.call('site_info'), e => e.status === 'reauth_required'); assert.equal(calls, 2); assert.equal(f.state.sites.test.access_token, undefined);
});
test('Offline logout disables local use without falsely claiming remote revocation', async t => {
  const f = fixture(); t.mock.method(globalThis, 'fetch', async () => { throw new Error(); });
  const result = await f.client.logout(); assert.equal(result.status, 'revocation_unconfirmed'); assert.equal(result.remote_revoked, false); assert.equal(f.state.sites.test.refresh_token, undefined);
});
test('Stdio bridge returns protocol JSON without polluting stdout and survives malformed input', async () => {
  let output = ''; const stream = new Writable({ write(chunk, enc, done) { output += chunk; done(); } });
  await serve({ rpc: async m => ({ jsonrpc: '2.0', id: m.id, result: { tools: [] } }) }, Readable.from(['broken\n', '{"jsonrpc":"2.0","method":"notifications/initialized"}\n', '{"jsonrpc":"2.0","id":7,"method":"tools/list"}\n']), stream);
  const replies = output.trim().split('\n').map(JSON.parse); assert.equal(replies.length, 2); assert.equal(replies[0].error.code, -32700); assert.equal(replies[1].id, 7);
});
test('Real Windows DPAPI encrypts storage, serializes processes and rejects corrupt ciphertext', { skip: process.platform !== 'win32' }, async () => {
  const cache = resolve('.cache/cli-tests'); await mkdir(cache, { recursive: true });
  const folder = await mkdtemp(join(cache, 'vault-')); const vault = new Vault(folder);
  await vault.run(async (s, save) => { s.sites.synthetic = { counter: 0, token: 'synthetic-secret-not-real' }; await save(); });
  assert.ok(!(await readFile(join(folder, 'credentials.dpapi'), 'utf8')).includes('synthetic-secret-not-real'));
  const script = `import { Vault } from ${JSON.stringify(new URL('../lib/vault.mjs', import.meta.url).href)};await new Vault(process.argv[1]).run(async(s,save)=>{const old=s.sites.synthetic.counter;await new Promise(r=>setTimeout(r,100));s.sites.synthetic.counter=old+1;await save()})`;
  const children = [0, 1].map(() => spawn(process.execPath, ['--input-type=module', '-e', script, folder], { windowsHide: true, stdio: 'ignore' }));
  const exits = await Promise.all(children.map(c => once(c, 'exit'))); assert.ok(exits.every(([code]) => code === 0));
  await vault.run(async s => assert.equal(s.sites.synthetic.counter, 2));
  await writeFile(join(folder, 'credentials.dpapi'), 'invalid-ciphertext'); await assert.rejects(vault.run(async () => assert.fail('must not run')));
});
test('A crashed process releases the Windows lock while its persisted uncertainty survives', { skip: process.platform !== 'win32' }, async () => {
  const cache = resolve('.cache/cli-tests'); await mkdir(cache, { recursive: true });
  const folder = await mkdtemp(join(cache, 'crash-')); const vault = new Vault(folder);
  const script = `import{Vault}from ${JSON.stringify(new URL('../lib/vault.mjs', import.meta.url).href)};await new Vault(process.argv[1]).run(async(s,save)=>{s.sites.synthetic={status:'refresh_uncertain'};await save();console.log('ready');await new Promise(()=>{})})`;
  const child = spawn(process.execPath, ['--input-type=module', '-e', script, folder], { windowsHide: true, stdio: ['ignore', 'pipe', 'ignore'] });
  try {
    await new Promise((resolve, reject) => {
      const timer = setTimeout(() => reject(new Error('fixture timeout')), 15000);
      child.stdout.once('data', () => { clearTimeout(timer); resolve(); });
      child.once('error', reject);
    });
    const exited = once(child, 'exit'); child.kill(); await exited;
    await vault.run(async s => assert.equal(s.sites.synthetic.status, 'refresh_uncertain'));
  } finally { child.kill(); }
});
