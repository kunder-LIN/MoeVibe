import test from 'node:test';
import assert from 'node:assert/strict';
import { MoeVibeClient } from '../lib/client.mjs';

const url = 'https://example.invalid/mcp';
const json = (v, status = 200) => new Response(JSON.stringify(v), { status });
const token = () => ({ access_token: 'synthetic-new-access', refresh_token: 'synthetic-new-refresh', token_type: 'Bearer', expires_in: 900, moevibe_refresh_retry_window: 120 });
const rpc = value => json({ jsonrpc: '2.0', id: 1, result: { content: [{ type: 'text', text: JSON.stringify(value) }] } });
function fixture(extra = {}) {
  const state = { version: 1, sites: { test: { url, status: 'active', client_id: 'synthetic-client', connection_id: 'synthetic-connection', access_token: 'synthetic-old-access', refresh_token: 'synthetic-old-refresh', expires_at: 0, refresh_retry_window: 120, ...extra } } };
  const saved = [];
  const vault = { run: cb => cb(state, async () => saved.push(structuredClone(state.sites.test))) };
  return { state, saved, client: new MoeVibeClient(vault, 'test') };
}

for (const failure of ['network', 'proxy', 'server', 'unconfirmed-503']) {
  test(`Lost refresh (${failure}) retries exactly the same request once and adopts the recovered pair`, async t => {
    const f = fixture(), requests = []; let mcp = 0;
    t.mock.method(globalThis, 'fetch', async (target, options) => {
      if (target.endsWith('/token')) {
        requests.push(options.body.toString());
        if (requests.length === 1) {
          if (failure === 'network') throw new Error('synthetic response loss');
          if (failure === 'proxy') return new Response('<html>Bad gateway</html>', { status: 502 });
          if (failure === 'unconfirmed-503') return json({ error: 'temporarily_unavailable' }, 503);
          return json({ error: 'server_error' }, 500);
        }
        return json(token());
      }
      mcp++; assert.equal(options.headers.Authorization, 'Bearer synthetic-new-access'); return rpc({ name: 'Synthetic' });
    });
    assert.equal((await f.client.call('site_info')).name, 'Synthetic');
    assert.equal(requests.length, 2); assert.equal(requests[0], requests[1]); assert.equal(mcp, 1);
    assert.equal(f.state.sites.test.status, 'active'); assert.equal(f.state.sites.test.refresh_started_at, undefined);
    assert.equal(f.saved[0].status, 'refresh_uncertain');
  });
}
test('Persistent server failure has a retry bound and never deletes the login', async t => {
  const f = fixture(); let count = 0;
  t.mock.method(globalThis, 'fetch', async () => { count++; return json({ error: 'server_error' }, 500); });
  await assert.rejects(f.client.call('site_info'), e => e.status === 'temporarily_unavailable');
  assert.equal(count, 2); assert.equal(f.state.sites.test.refresh_token, 'synthetic-old-refresh');
  assert.equal(f.state.sites.test.status, 'refresh_uncertain');
});
test('A restarted client can recover an interrupted refresh within the advertised window', async t => {
  const f = fixture({ status: 'refresh_uncertain', refresh_started_at: Date.now() - 2000 });
  t.mock.method(globalThis, 'fetch', async target => target.endsWith('/token') ? json(token()) : rpc({ ok: true }));
  assert.equal((await f.client.call('site_info')).ok, true);
});
test('An old interrupted refresh is never resent outside the recovery window', async t => {
  const f = fixture({ status: 'refresh_uncertain', refresh_started_at: Date.now() - 121000 });
  t.mock.method(globalThis, 'fetch', () => assert.fail('expired retry must not send'));
  await assert.rejects(f.client.call('site_info'), e => e.status === 'refresh_uncertain');
  assert.equal(f.state.sites.test.refresh_token, 'synthetic-old-refresh');
});
test('Legacy login discovers the exact site recovery contract before its first refresh', async t => {
  const f = fixture(); delete f.state.sites.test.refresh_retry_window; const calls = [];
  t.mock.method(globalThis, 'fetch', async target => {
    calls.push(target);
    if (target.endsWith('/.well-known/oauth-authorization-server')) return json({ issuer: 'https://example.invalid', token_endpoint: 'https://example.invalid/moevibe/oauth/token', moevibe_refresh_retry_window: 120 });
    return target.endsWith('/token') ? json(token()) : rpc({ ok: true });
  });
  await f.client.call('site_info'); assert.equal(calls.length, 3); assert.equal(f.state.sites.test.refresh_retry_window, 120);
});
for (const error of ['invalid_grant', 'invalid_client', 'access_denied']) {
  test(`Explicit OAuth ${error} stops recovery and clears only the rejected login`, async t => {
    const f = fixture(); let count = 0;
    t.mock.method(globalThis, 'fetch', async () => { count++; return json({ error }, 400); });
    await assert.rejects(f.client.call('site_info'), e => e.status === 'reauth_required');
    assert.equal(count, 1); assert.equal(f.state.sites.test.refresh_token, undefined);
  });
}
test('A stale access token refreshes on 401 even when the local deadline has not elapsed', async t => {
  const f = fixture({ expires_at: Date.now() + 900000 }); let mcp = 0, refreshes = 0;
  t.mock.method(globalThis, 'fetch', async (target, options) => {
    if (target.endsWith('/token')) { refreshes++; return json(token()); }
    mcp++; return mcp === 1 ? json({ error: 'invalid_token', executed: false }, 401) : rpc({ ok: true });
  });
  assert.equal((await f.client.call('site_info')).ok, true); assert.equal(refreshes, 1); assert.equal(mcp, 2);
});
test('A write is retried only after an explicit pre-execution 401, preserving request_id', async t => {
  const f = fixture({ expires_at: Date.now() + 900000 }); const calls = [];
  t.mock.method(globalThis, 'fetch', async (target, options) => {
    if (target.endsWith('/token')) return json(token());
    calls.push(JSON.parse(options.body));
    return calls.length === 1 ? json({ error: 'invalid_token', executed: false }, 401) : rpc({ status: 'pending' });
  });
  const args = { request_id: 'persistent-write-01', type: 'post', title: 'Synthetic' };
  assert.equal((await f.client.call('create_draft', args)).status, 'pending');
  assert.equal(calls.length, 2); assert.deepEqual(calls[0], calls[1]);
});
test('A write with an ambiguous 401 is never resubmitted or forgotten', async t => {
  const f = fixture({ expires_at: Date.now() + 900000 }); let count = 0;
  t.mock.method(globalThis, 'fetch', async () => { count++; return json({ error: 'invalid_token' }, 401); });
  await assert.rejects(f.client.call('create_draft', { request_id: 'ambiguous-write-01', type: 'post', title: 'Synthetic' }), e => e.status === 'unknown');
  assert.equal(count, 1); assert.ok(f.state.sites.test.journal['ambiguous-write-01']); assert.equal(f.state.sites.test.status, 'active');
});
test('A second access rejection does not cause an endless refresh loop or discard new tokens', async t => {
  const f = fixture({ expires_at: Date.now() + 900000 }); let mcp = 0, refreshes = 0;
  t.mock.method(globalThis, 'fetch', async target => {
    if (target.endsWith('/token')) { refreshes++; return json(token()); }
    mcp++; return json({ error: 'invalid_token', executed: false }, 401);
  });
  await assert.rejects(f.client.call('site_info'), e => e.status === 'temporarily_unavailable');
  assert.equal(refreshes, 1); assert.equal(mcp, 2); assert.equal(f.state.sites.test.refresh_token, 'synthetic-new-refresh');
});
