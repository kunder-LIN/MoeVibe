import test from 'node:test';
import assert from 'node:assert/strict';
import { deviceLogin, DEVICE_GRANT } from '../lib/device-login.mjs';
import { MoeVibeClient } from '../lib/client.mjs';
import { CodexPlugin } from '../lib/codex-plugin.mjs';

function fixture(t, replies = ['authorization_pending', 'slow_down', 'success']) {
  const root = 'https://example.invalid/sub', url = root + '/mcp';
  const state = { version: 1, sites: {} }, sleeps = [], displays = [], calls = [], requests = [];
  const vault = { run: async fn => fn(state, async () => {}), storageDescription: 'synthetic' };
  const client = new MoeVibeClient(vault, 'site', 'dot');
  const json = (body, status = 200) => new Response(JSON.stringify(body), { status });
  const token = 'synthetic-access-do-not-display', refresh = 'synthetic-refresh-do-not-display';
  t.mock.method(globalThis, 'fetch', async (target, options = {}) => {
    calls.push(target); requests.push({ target, options }); assert.ok(target.startsWith(root + '/')); assert.ok(!target.includes('127.0.0.1'));
    if (target.endsWith('/.well-known/oauth-authorization-server')) return json({ issuer: root, token_endpoint: root + '/moevibe/oauth/token', registration_endpoint: root + '/moevibe/oauth/register', device_authorization_endpoint: root + '/moevibe/oauth/device-authorization', grant_types_supported: [DEVICE_GRANT], scopes_supported: ['read'], moevibe_permission_profiles: [{ id: 'read-only', scopes: ['read'] }] });
    if (target.endsWith('/register')) return json({ client_id: 'synthetic-device-client', moevibe_device_flow: true }, 201);
    if (target.endsWith('/device-authorization')) return json({ device_code: 'A'.repeat(43), user_code: 'BCDFG-HJKLM', verification_uri: root + '/moevibe/oauth/device', expires_in: 600, interval: 5 });
    if (target.endsWith('/token')) {
      assert.equal(options.body.get('grant_type'), DEVICE_GRANT);
      const next = replies.shift();
      if (next === 'network') throw new Error('SECRET ERROR CONTENT');
      if (next !== 'success') return json({ error: next }, 400);
      return json({ access_token: token, refresh_token: refresh, token_type: 'Bearer', expires_in: 900 });
    }
    assert.equal(target, url);
    assert.equal(client.sites(state).site.access_token, token, 'save before first authenticated call');
    return json({ jsonrpc: '2.0', id: 1, result: { content: [{ type: 'text', text: JSON.stringify({ connection_id: 'synthetic-connection', scopes: ['read'] }) }] } });
  });
  const options = { url, profile: 'read-only', pause: async ms => sleeps.push(ms), onDevice: value => displays.push(value), onURL: value => displays.push(value) };
  return { client, vault, state, sleeps, displays, calls, requests, options, token, refresh };
}
test('Device login stays on exact issuer, respects pending/slow_down, saves before verification and exposes no tokens', async t => {
  const f = fixture(t); const result = await deviceLogin(f.client, f.options);
  assert.deepEqual(f.sleeps, [5000, 5000, 10000]);
  assert.equal(result.status, 'authenticated');
  assert.equal(f.client.sites(f.state).site.device_pending, undefined);
  const visible = JSON.stringify([result, f.displays]);
  for (const secret of [f.token, f.refresh, 'A'.repeat(43)]) assert.ok(!visible.includes(secret));
});
for (const [error, status] of [['access_denied','denied'], ['expired_token','login_timeout']]) test('Device login stops on ' + error, async t => {
  const f = fixture(t, [error]);
  await assert.rejects(deviceLogin(f.client, f.options), e => e.status === status);
  assert.equal(f.client.sites(f.state).site.device_pending, undefined);
  assert.equal(f.calls.filter(u => u.endsWith('/token')).length, 1);
});
test('Uncertain token reply is not retried and blocks duplicate login', async t => {
  const f = fixture(t, ['network']);
  await assert.rejects(deviceLogin(f.client, f.options), e => e.status === 'login_uncertain' && !e.message.includes('SECRET'));
  f.client.sites(f.state).site.device_pending.expires_at = 0;
  await assert.rejects(deviceLogin(f.client, f.options), e => e.status === 'login_conflict');
  assert.equal(f.calls.filter(u => u.endsWith('/token')).length, 1);
});
test('Cancellation interrupts pending polling without exposing the device secret', async t => {
  const f = fixture(t); const controller = new AbortController();
  await assert.rejects(deviceLogin(f.client, { ...f.options, signal: controller.signal, onDevice: () => controller.abort() }), e => e.status === 'cancelled');
  assert.equal(f.calls.filter(u => u.endsWith('/token')).length, 0);
});
test('MCP returns short code without token/device_code and uses separate dot namespace', async t => {
  const f = fixture(t, ['success']); let finish;
  const plugin = new CodexPlugin({ vault: f.vault, namespace: 'dot', loginFunction: async (client, opts) => {
    assert.equal(client.namespace, 'dot');
    opts.onDevice({ user_code: 'BCDFG-HJKLM', expires_at: '2026-10-29T01:00:00Z' });
    opts.onURL(f.options.url.replace('/mcp', '/moevibe/oauth/device'));
    await new Promise(resolve => { finish = resolve; }); return { status: 'authenticated' };
  } });
  const result = await plugin.connect({ url: f.options.url });
  assert.equal(result.user_code, 'BCDFG-HJKLM'); assert.equal(result.profile, 'read-only');
  finish(); await plugin.close();
});
test('Explicit new device connection does not inherit a revoked connection identity or journal', async t => {
  const f = fixture(t, ['success']);
  f.client.sites(f.state).site = { url: f.options.url, client_id: 'old-client', connection_id: 'old-connection', device_client: true, status: 'reauth_required', journal: { old: {} } };
  const value = await deviceLogin(f.client, { ...f.options, newConnection: true });
  assert.equal(value.connection_id, 'synthetic-connection');
  const start = f.requests.find(r => r.target.endsWith('/device-authorization'));
  assert.equal(start.options.body.has('connection_id'), false);
  assert.deepEqual(f.client.sites(f.state).site.journal, {});
});
test('Device consent reservation preserves credentials rotated after its initial snapshot', async t => {
  const f = fixture(t, ['access_denied']);
  f.client.sites(f.state).site = { url: f.options.url, client_id: 'synthetic-device-client', connection_id: 'keep', device_client: true, status: 'active', refresh_token: 'old' };
  const fetch = globalThis.fetch;
  t.mock.method(globalThis, 'fetch', async (...args) => {
    if (args[0].endsWith('/.well-known/oauth-authorization-server')) f.client.sites(f.state).site.refresh_token = 'rotated';
    return fetch(...args);
  });
  await assert.rejects(deviceLogin(f.client, f.options), e => e.status === 'denied');
  assert.equal(f.client.sites(f.state).site.refresh_token, 'rotated');
});
test('Logout keeps the public device registration flag but clears credential material', async t => {
  const f = fixture(t);
  f.client.sites(f.state).site = { url: f.options.url, client_id: 'device', device_client: true, status: 'logged_out' };
  await f.client.logout();
  assert.equal(f.client.sites(f.state).site.device_client, true);
  assert.equal(f.client.sites(f.state).site.access_token, undefined);
});
