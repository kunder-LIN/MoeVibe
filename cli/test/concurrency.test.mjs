import test from 'node:test';
import assert from 'node:assert/strict';
import { mkdir, mkdtemp } from 'node:fs/promises';
import { join, resolve } from 'node:path';
import { MoeVibeClient } from '../lib/client.mjs';
import { Vault } from '../lib/vault.mjs';
import { EXIT } from '../moevibe.mjs';

const site = () => ({ status: 'active', url: 'https://example.invalid/mcp', client_id: 'synthetic-client', connection_id: 'synthetic-connection', access_token: 'synthetic-access', refresh_token: 'synthetic-refresh', expires_at: Date.now() + 900000, refresh_retry_window: 0 });
const rpc = value => new Response(JSON.stringify({ jsonrpc: '2.0', id: 1, result: { content: [{ type: 'text', text: JSON.stringify(value) }] } }), { status: 200 });
const deferred = () => { let resolve; const promise = new Promise(r => { resolve = r; }); return { promise, resolve }; };

test('Long RPC releases the native vault and connection locks; duplicate write only reads back', { skip: process.platform !== 'win32' }, async t => {
  const root = resolve('.cache/cli-tests'); await mkdir(root, { recursive: true });
  const directory = await mkdtemp(join(root, 'rpc-concurrency-')), vault = new Vault(directory);
  await vault.run(async (state, save) => { state.sites.test = site(); await save(); });
  const entered = deferred(), release = deferred(), calls = [];
  t.mock.method(globalThis, 'fetch', async (_url, options) => {
    const message = JSON.parse(options.body); calls.push(message.params.name);
    if (message.params.name === 'create_draft') { entered.resolve(); await release.promise; }
    return rpc({ status: message.params.name === 'get_operation' ? 'executing' : 'succeeded' });
  });
  const args = { type: 'post', title: 'Synthetic', content: 'Synthetic', request_id: 'concurrent-write-01' };
  const pending = new MoeVibeClient(vault, 'test').call('create_draft', args);
  try {
    await entered.promise;
    await new Vault(directory).run(async (state, save) => { state.sites.other = { marker: 'independent client' }; await save(); });
    const repeated = await new MoeVibeClient(new Vault(directory), 'test').call('create_draft', args);
    assert.equal(repeated.status, 'executing');
    assert.deepEqual(calls, ['create_draft', 'get_operation']);
  } finally { release.resolve(); await pending; }
  await vault.run(async state => assert.equal(state.sites.other.marker, 'independent client'));
});

test('Refresh network wait releases the shared native vault for another client', { skip: process.platform !== 'win32' }, async t => {
  const root = resolve('.cache/cli-tests'); await mkdir(root, { recursive: true });
  const directory = await mkdtemp(join(root, 'refresh-concurrency-')), vault = new Vault(directory);
  await vault.run(async (state, save) => { state.sites.test = { ...site(), expires_at: 0 }; await save(); });
  t.mock.method(globalThis, 'fetch', async url => {
    if (url.endsWith('/token')) {
      await new Vault(directory).run(async (state, save) => {
        assert.equal(state.sites.test.status, 'refresh_uncertain'); state.sites.other = { marker: 'retained' }; await save();
      });
      return new Response(JSON.stringify({ token_type: 'Bearer', access_token: 'synthetic-new', refresh_token: 'synthetic-new-refresh', expires_in: 900 }));
    }
    return rpc({ name: 'Synthetic' });
  });
  await new MoeVibeClient(vault, 'test').call('site_info');
  await vault.run(async state => { assert.equal(state.sites.other.marker, 'retained'); assert.equal(state.sites.test.access_token, 'synthetic-new'); });
});

test('An old in-flight 401 cannot erase a newer login', async t => {
  const state = { version: 1, sites: { test: site() } }, vault = { run: callback => callback(state, async () => {}) };
  t.mock.method(globalThis, 'fetch', async () => {
    state.sites.test = { ...site(), access_token: 'newer-login', refresh_token: 'newer-refresh' };
    return new Response('{}', { status: 401 });
  });
  await assert.rejects(new MoeVibeClient(vault, 'test').call('site_info'), e => e.status === 'temporarily_unavailable');
  assert.equal(state.sites.test.status, 'active'); assert.equal(state.sites.test.access_token, 'newer-login');
});

test('Partial operation receipts retain item evidence and use a failure exit code', async t => {
  const state = { version: 1, sites: { test: site() } }, vault = { run: callback => callback(state, async () => {}) };
  const result = { status: 'partial', result: { complete: false, items: [{ status: 'succeeded' }, { status: 'unknown' }] } };
  t.mock.method(globalThis, 'fetch', async () => rpc(result));
  assert.deepEqual(await new MoeVibeClient(vault, 'test').call('get_operation', { operation_id: 'op_synthetic' }), result);
  assert.equal(EXIT.partial, 5);
});

test('An old 401 waits for the in-progress login exchange before touching credentials', async t => {
  const state = { version: 1, sites: { test: site() } };
  let queue = Promise.resolve();
  const vault = { run: callback => callback(state, async () => {}), connection: (_key, callback) => {
    const work = queue.then(callback); queue = work.catch(() => {}); return work;
  } };
  const client = new MoeVibeClient(vault, 'test'), entered = deferred(), oldReply = deferred(), exchangeReady = deferred(), exchangeDone = deferred();
  t.mock.method(globalThis, 'fetch', async () => { entered.resolve(); await oldReply.promise; return new Response('{}', { status: 401 }); });
  const rejected = assert.rejects(client.call('site_info'), e => e.status === 'temporarily_unavailable');
  await entered.promise;
  const login = client.session(async session => {
    await session.save(); exchangeReady.resolve(); await exchangeDone.promise;
    session.site.access_token = 'newly-issued-access'; session.site.refresh_token = 'newly-issued-refresh'; await session.save();
  });
  await exchangeReady.promise; oldReply.resolve();
  // Give the old response a chance to reach its credential update while login owns the connection lock.
  await new Promise(resolve => setImmediate(resolve)); exchangeDone.resolve();
  await login; await rejected;
  assert.equal(state.sites.test.status, 'active'); assert.equal(state.sites.test.access_token, 'newly-issued-access');
});
