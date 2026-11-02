import test from 'node:test';
import assert from 'node:assert/strict';
import { Readable, Writable } from 'node:stream';
import { MoeVibeClient } from '../lib/client.mjs';
import { login } from '../lib/login.mjs';
import { serve } from '../moevibe.mjs';

const resource = 'https://example.invalid/mcp';
const policy = connection => ({ jsonrpc: '2.0', id: 1, result: { content: [{ type: 'text', text: JSON.stringify({ connection_id: connection, scopes: ['read'] }) }] } });
const json = (value, status = 200) => new Response(JSON.stringify(value), { status });
const saved = id => ({ status: 'active', url: resource, connection_id: id, client_id: id, access_token: 'synthetic-' + id, refresh_token: 'synthetic-refresh-' + id, expires_at: Date.now() + 900000 });
function fixture() {
  const state = { version: 1, sites: { test: saved('legacy') } };
  const vault = { run: fn => fn(state, async () => {}) };
  return { state, vault, codex: new MoeVibeClient(vault, 'test', 'codex'), claude: new MoeVibeClient(vault, 'test', 'claude') };
}

test('Two OAuth logins register distinct names, clients and grants; legacy entry is unchanged', async t => {
  const f = fixture(), originalFetch = globalThis.fetch, registrations = [];
  t.mock.method(globalThis, 'fetch', async (url, options) => {
    if (url.endsWith('/.well-known/oauth-authorization-server')) return json({ issuer: 'https://example.invalid', authorization_endpoint: 'https://example.invalid/moevibe/oauth/authorize', token_endpoint: 'https://example.invalid/moevibe/oauth/token', registration_endpoint: 'https://example.invalid/moevibe/oauth/register', code_challenge_methods_supported: ['S256'], scopes_supported: ['read'] });
    if (url.endsWith('/register')) { registrations.push(JSON.parse(options.body)); return json({ client_id: 'synthetic-' + registrations.length }, 201); }
    if (url.endsWith('/token')) { const id = new URLSearchParams(options.body).get('client_id'); return json({ token_type: 'Bearer', access_token: id, refresh_token: id + '-refresh', expires_in: 900 }); }
    assert.equal(url, resource); return json(policy(options.headers.Authorization.slice(7) + '-connection'));
  });
  const onURL = async value => {
    const url = new URL(value), callback = new URL(url.searchParams.get('redirect_uri'));
    callback.searchParams.set('state', url.searchParams.get('state')); callback.searchParams.set('code', 'synthetic-code');
    assert.equal((await originalFetch(callback)).status, 200);
  };
  const one = await login(f.codex, { url: resource, openBrowser: false, onURL });
  const two = await login(f.claude, { url: resource, openBrowser: false, onURL });
  assert.match(registrations[0].client_name, /^Codex/); assert.match(registrations[1].client_name, /^Claude Code/);
  assert.notEqual(one.connection_id, two.connection_id);
  assert.equal(f.state.sites.test.connection_id, 'legacy');
  assert.equal(f.state.clients.codex.sites.test.connection_id, one.connection_id);
  assert.equal(f.state.clients.claude.sites.test.connection_id, two.connection_id);
});

test('Namespace never falls back to the legacy credential and rejects unsafe names', async t => {
  const f = fixture(); t.mock.method(globalThis, 'fetch', () => assert.fail('must not use legacy credential'));
  await assert.rejects(f.codex.call('site_info'), e => e.status === 'not_authenticated');
  for (const ns of ['default', '__proto__', 'constructor', 'toString', '../codex', 'Codex', '']) assert.throws(() => new MoeVibeClient(f.vault, 'test', ns));
  assert.equal(new MoeVibeClient(f.vault, 'test', 'editor-2').namespace, 'editor-2');
});

test('--new cannot silently orphan active or uncertain grants', async t => {
  const f = fixture(); t.mock.method(globalThis, 'fetch', () => assert.fail('must reject before networking'));
  for (const status of ['active', 'refresh_uncertain', 'revocation_unconfirmed']) {
    f.codex.sites(f.state).test = { ...saved('codex'), status };
    await assert.rejects(login(f.codex, { newConnection: true, openBrowser: false }), e => e.status === 'invalid_input');
    assert.equal(f.codex.sites(f.state).test.status, status);
  }
});

test('Same request id is journaled independently per client, including the stdio bridge', async t => {
  const f = fixture(); f.codex.sites(f.state).test = saved('codex'); f.claude.sites(f.state).test = saved('claude'); const sent = [];
  t.mock.method(globalThis, 'fetch', async (_, options) => { sent.push([options.headers.Authorization, JSON.parse(options.body).params.name]); return json(policy('irrelevant')); });
  const message = { jsonrpc: '2.0', id: 1, method: 'tools/call', params: { name: 'trash_code_workspace', arguments: { request_id: 'same-request-01' } } };
  await f.codex.rpc(message);
  let output = ''; await serve(f.claude, Readable.from([JSON.stringify(message) + '\n']), new Writable({ write(chunk, _, done) { output += chunk; done(); } }));
  await f.codex.rpc(message);
  assert.equal(JSON.parse(output).id, 1);
  assert.deepEqual(sent, [['Bearer synthetic-codex', 'trash_code_workspace'], ['Bearer synthetic-claude', 'trash_code_workspace'], ['Bearer synthetic-codex', 'get_operation']]);
  assert.notEqual(f.codex.sites(f.state).test.journal['same-request-01'].operation_id, f.claude.sites(f.state).test.journal['same-request-01'].operation_id);
});

test('Logout revokes only the selected client, retains public registration and erases tokens', async t => {
  const f = fixture(); f.codex.sites(f.state).test = { ...saved('codex'), redirect_uri: 'http://127.0.0.1:30001/moevibe/callback' }; f.claude.sites(f.state).test = saved('claude');
  t.mock.method(globalThis, 'fetch', async (url, options) => { if (url.endsWith('/revoke')) { assert.equal(options.headers.Authorization, 'Bearer synthetic-codex'); return json({ status: 'revoked' }); } return json(policy('claude')); });
  assert.equal((await f.codex.logout()).remote_revoked, true);
  const out = f.codex.sites(f.state).test;
  assert.equal(out.client_id, 'codex'); assert.ok(out.redirect_uri); assert.equal(out.access_token, undefined); assert.equal(out.refresh_token, undefined); assert.equal(out.connection_id, undefined);
  assert.equal((await f.claude.call('get_policy')).connection_id, 'claude'); assert.equal(f.state.sites.test.status, 'active');
});

test('All five restored tools use the correct journal/readback path', async t => {
  const f = fixture(), client = new MoeVibeClient(f.vault, 'test'), calls = [];
  t.mock.method(globalThis, 'fetch', async (_, options) => { calls.push(JSON.parse(options.body).params.name); return json(policy('legacy')); });
  for (const name of ['list_code_workspaces', 'read_code_diff']) await client.call(name);
  for (const name of ['trash_code_workspace', 'restore_code_workspace', 'build_code']) {
    await assert.rejects(client.call(name), e => e.status === 'invalid_input');
    await client.call(name, { request_id: 'fixture-' + name }); await client.call(name, { request_id: 'fixture-' + name });
  }
  assert.deepEqual(calls, ['list_code_workspaces', 'read_code_diff', 'trash_code_workspace', 'get_operation', 'restore_code_workspace', 'get_operation', 'build_code', 'get_operation']);
});
