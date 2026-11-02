import test from 'node:test';
import assert from 'node:assert/strict';
import { MoeVibeClient } from '../lib/client.mjs';
import { login } from '../lib/login.mjs';

const resource = 'https://example.invalid/mcp';
const json = (value, status = 200) => new Response(JSON.stringify(value), { status });
const policy = connection => ({ jsonrpc: '2.0', id: 1, result: { content: [{ type: 'text', text: JSON.stringify({ connection_id: connection, scopes: ['read'] }) }] } });
const metadata = { issuer: 'https://example.invalid', authorization_endpoint: 'https://example.invalid/moevibe/oauth/authorize', token_endpoint: 'https://example.invalid/moevibe/oauth/token', registration_endpoint: 'https://example.invalid/moevibe/oauth/register', code_challenge_methods_supported: ['S256'], scopes_supported: ['read'] };
const saved = (status = 'active', expiry = Date.now() + 900000) => ({ status, url: resource, client_id: 'synthetic-client', connection_id: 'synthetic-connection', access_token: 'synthetic-access', refresh_token: 'synthetic-refresh', expires_at: expiry, refresh_retry_window: 0 });
function fixture(site = saved()) {
  const state = { version: 1, sites: { test: site } }, snapshots = [];
  const vault = { run: cb => cb(state, async () => { snapshots.push(structuredClone(state.sites.test)); }) };
  return { state, snapshots, client: new MoeVibeClient(vault, 'test') };
}
// Completes the browser step against the CLI's own loopback callback.
function consent(originalFetch) {
  return async value => {
    const url = new URL(value), callback = new URL(url.searchParams.get('redirect_uri'));
    callback.searchParams.set('state', url.searchParams.get('state')); callback.searchParams.set('code', 'synthetic-code');
    assert.equal((await originalFetch(callback)).status, 200);
  };
}

for (const status of [429, 503]) {
  test(`Refresh rejected with ${status} before processing keeps the unconsumed credential`, async t => {
    const f = fixture(saved('active', 0)); let calls = 0;
    t.mock.method(globalThis, 'fetch', async () => { calls++; return json({ error: 'temporarily_unavailable', executed: false }, status); });
    await assert.rejects(f.client.call('site_info'), e => e.status === 'temporarily_unavailable');
    assert.equal(calls, 1); assert.equal(f.state.sites.test.status, 'active'); assert.equal(f.state.sites.test.refresh_token, 'synthetic-refresh');
  });
}
test('Refresh rejected with an uncertain server error retains the credential', async t => {
  const f = fixture(saved('active', 0)); t.mock.method(globalThis, 'fetch', async () => json({ error: 'server_error' }, 500));
  await assert.rejects(f.client.call('site_info'), e => e.status === 'temporarily_unavailable');
  assert.equal(f.state.sites.test.refresh_token, 'synthetic-refresh');
  assert.equal(f.state.sites.test.status, 'refresh_uncertain');
});

test('Issued credentials are saved before the first MCP call and verified on next use', async t => {
  const f = fixture(saved('reauth_required')), originalFetch = globalThis.fetch; let mcp = 0;
  delete f.state.sites.test.access_token; delete f.state.sites.test.refresh_token;
  t.mock.method(globalThis, 'fetch', async (url, options) => {
    if (url.endsWith('/.well-known/oauth-authorization-server')) return json(metadata);
    if (url.endsWith('/token')) return json({ token_type: 'Bearer', access_token: 'synthetic-new', refresh_token: 'synthetic-new-refresh', expires_in: 900 });
    mcp++;
    if (mcp === 1) throw new Error('first call lost');
    return json(policy('synthetic-connection'));
  });
  await assert.rejects(login(f.client, { url: resource, openBrowser: false, onURL: consent(originalFetch) }), e => e.status === 'network_error');
  const kept = f.state.sites.test;
  assert.equal(kept.access_token, 'synthetic-new'); assert.equal(kept.status, 'active'); assert.equal(kept.unverified, true);
  assert.equal((await f.client.call('get_policy')).connection_id, 'synthetic-connection');
  assert.equal(f.state.sites.test.unverified, undefined); assert.equal(mcp, 3);
});
test('A proxy error page on the first MCP call keeps the issued credential', async t => {
  const f = fixture(saved('reauth_required')), originalFetch = globalThis.fetch;
  t.mock.method(globalThis, 'fetch', async url => {
    if (url.endsWith('/.well-known/oauth-authorization-server')) return json(metadata);
    if (url.endsWith('/token')) return json({ token_type: 'Bearer', access_token: 'synthetic-new', refresh_token: 'synthetic-new-refresh', expires_in: 900 });
    return new Response('<html>502 Bad Gateway</html>', { status: 502 });
  });
  await assert.rejects(login(f.client, { url: resource, openBrowser: false, onURL: consent(originalFetch) }), e => e.status === 'invalid_response');
  assert.equal(f.state.sites.test.access_token, 'synthetic-new'); assert.equal(f.state.sites.test.unverified, true);
});
test('A credential bound to an unexpected connection is discarded, not used', async t => {
  const f = fixture(saved('reauth_required')), originalFetch = globalThis.fetch;
  t.mock.method(globalThis, 'fetch', async url => {
    if (url.endsWith('/.well-known/oauth-authorization-server')) return json(metadata);
    if (url.endsWith('/token')) return json({ token_type: 'Bearer', access_token: 'synthetic-new', refresh_token: 'synthetic-new-refresh', expires_in: 900 });
    return json(policy('other-connection'));
  });
  await assert.rejects(login(f.client, { url: resource, openBrowser: false, onURL: consent(originalFetch) }), e => e.status === 'connection_mismatch');
  assert.equal(f.state.sites.test.status, 'reauth_required'); assert.equal(f.state.sites.test.access_token, undefined);
});
test('Failed exchange during an upgrade keeps the previous working credential', async t => {
  const f = fixture(), originalFetch = globalThis.fetch;
  t.mock.method(globalThis, 'fetch', async url => {
    if (url.endsWith('/.well-known/oauth-authorization-server')) return json(metadata);
    if (url.endsWith('/token')) return json({ error: 'invalid_grant' }, 400);
    assert.fail('must not call MCP after a failed exchange');
  });
  await assert.rejects(login(f.client, { url: resource, openBrowser: false, onURL: consent(originalFetch) }), e => e.status === 'reauth_required');
  assert.equal(f.state.sites.test.status, 'active'); assert.equal(f.state.sites.test.access_token, 'synthetic-access');
  assert.ok(f.snapshots.every(s => s.refresh_token === 'synthetic-refresh'));
});
test('--new refusal for an unconfirmed revocation points to the admin page and forget-device', async t => {
  const f = fixture(saved('revocation_unconfirmed')); t.mock.method(globalThis, 'fetch', () => assert.fail('must reject before networking'));
  await assert.rejects(login(f.client, { newConnection: true, openBrowser: false }), e => e.status === 'invalid_input' && e.message.includes('forget-device'));
});

// Sends the browser back to the CLI the way the consent page's "return to client" form does.
function returnToClient(originalFetch, error, description) {
  return async value => {
    const url = new URL(value), callback = new URL(url.searchParams.get('redirect_uri'));
    callback.searchParams.set('state', url.searchParams.get('state')); callback.searchParams.set('error', error);
    if (description) callback.searchParams.set('error_description', description);
    assert.equal((await originalFetch(callback)).status, 200);
  };
}
for (const [description, expected] of [['connection_revoked', 'connection_inactive'], ['connection_expired', 'connection_inactive'], ['<script>unknown</script>', 'denied'], [null, 'denied'], ['toString', 'denied'], ['constructor', 'denied'], ['__proto__', 'denied'], ['hasOwnProperty', 'denied']]) {
  test(`Returned consent (${description ?? 'plain cancel'}) explains the next step without touching local credentials`, async t => {
    const f = fixture(saved('reauth_required')), originalFetch = globalThis.fetch, before = structuredClone(f.state.sites.test);
    t.mock.method(globalThis, 'fetch', async url => {
      if (url.endsWith('/.well-known/oauth-authorization-server')) return json(metadata);
      assert.fail('must not exchange or call MCP after a returned consent');
    });
    await assert.rejects(login(f.client, { url: resource, openBrowser: false, onURL: returnToClient(originalFetch, 'access_denied', description) }), e => {
      assert.equal(e.status, expected); assert.ok(!e.message.includes('<script>') && !e.message.includes('function') && !e.message.includes('[object'));
      if (expected === 'denied') assert.equal(e.message, '授權未完成（已取消或被網站拒絕）；本機登入未變更。');
      if (expected === 'connection_inactive') assert.ok(e.message.includes('auth status') && e.message.includes('--new'));
      return true;
    });
    assert.deepEqual(f.state.sites.test, before);
  });
}
test('--new refused for a still-active local login points to auth status first', async t => {
  const f = fixture(); t.mock.method(globalThis, 'fetch', () => assert.fail('must reject before networking'));
  await assert.rejects(login(f.client, { newConnection: true, openBrowser: false }), e => e.status === 'invalid_input' && e.message.includes('auth status'));
});
