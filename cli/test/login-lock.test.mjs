import test from 'node:test';
import assert from 'node:assert/strict';
import { mkdir, mkdtemp } from 'node:fs/promises';
import { join, resolve } from 'node:path';
import { MoeVibeClient } from '../lib/client.mjs';
import { login } from '../lib/login.mjs';
import { Vault } from '../lib/vault.mjs';

const resource = 'https://example.invalid/mcp';
const json = (value, status = 200) => new Response(JSON.stringify(value), { status });
const policy = connection => ({ jsonrpc: '2.0', id: 1, result: { content: [{ type: 'text', text: JSON.stringify({ connection_id: connection, scopes: ['read'] }) }] } });
const metadata = { issuer: 'https://example.invalid', authorization_endpoint: 'https://example.invalid/moevibe/oauth/authorize', token_endpoint: 'https://example.invalid/moevibe/oauth/token', registration_endpoint: 'https://example.invalid/moevibe/oauth/register', code_challenge_methods_supported: ['S256'], scopes_supported: ['read'] };
function site(fetchCalls) {
  return async (url, options) => {
    fetchCalls?.push(url);
    if (url.endsWith('/.well-known/oauth-authorization-server')) return json(metadata);
    if (url.endsWith('/register')) return json({ client_id: 'synthetic-client' }, 201);
    if (url.endsWith('/token')) return json({ token_type: 'Bearer', access_token: 'synthetic-new', refresh_token: 'synthetic-new-refresh', expires_in: 900 });
    return json(policy('synthetic-connection'));
  };
}
async function approve(originalFetch, value) {
  const url = new URL(value), callback = new URL(url.searchParams.get('redirect_uri'));
  callback.searchParams.set('state', url.searchParams.get('state')); callback.searchParams.set('code', 'synthetic-code');
  assert.equal((await originalFetch(callback)).status, 200);
}

test('Waiting for browser consent releases the real vault lock for other clients', { skip: process.platform !== 'win32' }, async t => {
  const cache = resolve('.cache/cli-tests'); await mkdir(cache, { recursive: true });
  const folder = await mkdtemp(join(cache, 'login-lock-')), originalFetch = globalThis.fetch;
  t.mock.method(globalThis, 'fetch', site());
  const onURL = async value => {
    // A second client takes the same vault while consent is pending; this times out if login still holds the lock.
    await new Vault(folder).run(async (s, save) => { s.sites.other = { status: 'active', marker: 'other-client' }; await save(); });
    await approve(originalFetch, value);
  };
  const result = await login(new MoeVibeClient(new Vault(folder), 'test', 'claude'), { url: resource, openBrowser: false, onURL });
  assert.equal(result.status, 'authenticated');
  await new Vault(folder).run(async s => {
    assert.equal(s.sites.other.marker, 'other-client');
    assert.equal(s.clients.claude.sites.test.access_token, 'synthetic-new');
  });
});

test('A login that changed during consent is abandoned without exchanging the code', async t => {
  const state = { version: 1, sites: {} }, vault = { run: cb => cb(state, async () => {}) }, calls = [], originalFetch = globalThis.fetch;
  t.mock.method(globalThis, 'fetch', site(calls));
  const onURL = async value => {
    state.sites.test = { status: 'active', url: resource, client_id: 'other-process', connection_id: 'other-connection', access_token: 'other-access', refresh_token: 'other-refresh', expires_at: Date.now() + 900000 };
    await approve(originalFetch, value);
  };
  await assert.rejects(login(new MoeVibeClient(vault, 'test'), { url: resource, openBrowser: false, onURL }), e => e.status === 'login_conflict');
  assert.ok(!calls.some(url => url.endsWith('/token')));
  assert.equal(state.sites.test.access_token, 'other-access');
});

test('Tokens rotated by a refresh during consent are kept as the base for the new login', async t => {
  const state = { version: 1, sites: { test: { status: 'active', url: resource, client_id: 'synthetic-client', connection_id: 'synthetic-connection', access_token: 'old-access', refresh_token: 'old-refresh', expires_at: Date.now() + 900000, journal: { 'kept-request-01': { hash: 'h', operation_id: 'op_x', status: 'unknown' } } } } };
  const vault = { run: cb => cb(state, async () => {}) }, originalFetch = globalThis.fetch;
  t.mock.method(globalThis, 'fetch', async (url, options) => {
    if (url.endsWith('/token')) return json({ error: 'invalid_grant' }, 400);
    return site()(url, options);
  });
  const onURL = async value => { Object.assign(state.sites.test, { access_token: 'rotated-access', refresh_token: 'rotated-refresh' }); await approve(originalFetch, value); };
  await assert.rejects(login(new MoeVibeClient(vault, 'test'), { url: resource, openBrowser: false, onURL }), e => e.status === 'reauth_required');
  assert.equal(state.sites.test.refresh_token, 'rotated-refresh'); assert.ok(state.sites.test.journal['kept-request-01']);
});
