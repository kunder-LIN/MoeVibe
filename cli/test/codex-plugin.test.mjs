import { login } from '../lib/login.mjs';
import test from 'node:test';
import assert from 'node:assert/strict';
import { CodexPlugin, TOOLS, VERSION, normalizeSite, siteAlias } from '../lib/codex-plugin.mjs';

const resource = 'https://example.invalid/subsite/mcp', issuer = resource.slice(0, -4);
const json = (value, status = 200) => new Response(JSON.stringify(value), { status });
const result = value => json({ jsonrpc: '2.0', id: 1, result: { content: [{ type: 'text', text: JSON.stringify(value) }] } });
function fixture(t) {
  const state = { version: 1, sites: { legacy: { status: 'active', marker: 'keep' } }, clients: { claude: { sites: { untouched: { status: 'active', marker: 'keep' } } } } };
  const vault = { run: async callback => callback(state, async () => {}) };
  const calls = [], originalFetch = globalThis.fetch;
  let loseWrite = false;
  t.mock.method(globalThis, 'fetch', async (url, options = {}) => {
    if (new URL(url).hostname === '127.0.0.1') return originalFetch(url, options);
    calls.push({ url, method: options.method });
    if (url === issuer + '/.well-known/oauth-authorization-server') return json({ issuer, authorization_endpoint: issuer + '/moevibe/oauth/authorize', token_endpoint: issuer + '/moevibe/oauth/token', registration_endpoint: issuer + '/moevibe/oauth/register', code_challenge_methods_supported: ['S256'], scopes_supported: ['read', 'content:draft'], moevibe_permission_profiles: ['read-only', 'management', 'developer', 'full-access'].map(id => ({ id, scopes: ['read', 'content:draft'] })) });
    if (url.endsWith('/register')) return json({ client_id: 'synthetic-client' }, 201);
    if (url.endsWith('/token')) return json({ access_token: 'synthetic-access-never-output', refresh_token: 'synthetic-refresh-never-output', token_type: 'Bearer', expires_in: 900 });
    if (url.endsWith('/revoke')) return json({ status: 'revoked' });
    assert.equal(url, resource);
    const message = JSON.parse(options.body); calls.at(-1).rpc = message;
    if (message.method === 'initialize') return json({ jsonrpc: '2.0', id: 1, result: { serverInfo: { name: 'moevibe', version: VERSION } } });
    if (message.method === 'tools/list') return json({ jsonrpc: '2.0', id: 1, result: { tools: [{ name: 'site_info', inputSchema: { type: 'object' } }, { name: 'create_draft', inputSchema: { type: 'object', required: ['request_id'] } }] } });
    if (message.params.name === 'get_policy') return result({ connection_id: 'synthetic-connection', scopes: ['read', 'content:draft'] });
    if (message.params.name === 'create_draft') {
      if (loseWrite) throw new Error('synthetic response lost');
      return result({ status: 'pending', operation_id: 'synthetic-op', approval_url: issuer + '/wp-admin/approval' });
    }
    if (message.params.name === 'get_operation') return result({ status: 'pending', operation_id: message.params.arguments.operation_id, approval_url: issuer + '/wp-admin/approval' });
    return result({ name: 'Synthetic site' });
  });
  const plugin = new CodexPlugin({ namespace: 'codex', loginFunction: login, vault, openBrowser: false });
  t.after(() => plugin.close());
  const callback = async (connection, approved = true, badState = false) => {
    const auth = new URL(connection.authorization_url), url = new URL(auth.searchParams.get('redirect_uri'));
    url.searchParams.set('state', badState ? 'incorrect-state' : auth.searchParams.get('state'));
    url.searchParams.set(approved ? 'code' : 'error', approved ? 'synthetic-code' : 'access_denied');
    const response = await originalFetch(url);
    if (!badState) await plugin.pending.get(connection.site).done;
    return response.status;
  };
  const connect = () => plugin.call('connect_site', { url: issuer, open_browser: false });
  return { plugin, state, calls, callback, connect, loseNextWrite: () => { loseWrite = true; } };
}

test('Plugin initializes and advertises setup tools without login, network or vault access', async () => {
  const plugin = new CodexPlugin({ namespace: 'codex', loginFunction: login, vault: { run() { throw new Error('Must not open vault'); } } });
  assert.equal((await plugin.rpc({ id: 1, method: 'initialize' })).result.serverInfo.version, VERSION);
  assert.equal((await plugin.rpc({ id: 2, method: 'tools/list' })).result.tools.length, 9);
  assert.equal(TOOLS.find(t => t.name === 'read_site').annotations.readOnlyHint, true);
  assert.equal(TOOLS.find(t => t.name === 'write_site').annotations.destructiveHint, true);
});

test('Website normalization preserves subdirectories and rejects secret-bearing or ambiguous URLs', () => {
  assert.equal(normalizeSite('https://example.invalid'), 'https://example.invalid/mcp');
  assert.equal(normalizeSite(issuer + '/'), resource);
  assert.equal(normalizeSite(resource + '/'), resource);
  assert.equal(siteAlias(normalizeSite(issuer)), siteAlias(resource));
  for (const url of ['http://example.invalid', 'https://u:p@example.invalid', issuer + '?token=x', issuer + '#secret', issuer + '/\n', 'https:\\example.invalid', 'missing-scheme']) assert.throws(() => normalizeSite(url));
});

test('Quick connect returns before consent, deduplicates pending authorization and rejects invalid callback state', async t => {
  const f = fixture(t), pending = await f.connect();
  assert.equal(pending.status, 'awaiting_authorization');
  assert.equal((await f.connect()).login_id, pending.login_id);
  assert.equal(f.calls.filter(c => c.url.endsWith('/register')).length, 1);
  assert.equal((await f.plugin.call('connection_status', { site: pending.site })).status, 'awaiting_authorization');
  assert.deepEqual((await f.plugin.rpc({ id: 3, method: 'ping' })).result, {});
  await assert.rejects(f.plugin.call('connect_site', { url: issuer, profile: 'developer' }), e => e.status === 'login_conflict');
  assert.equal(await f.callback(pending, true, true), 400);
  assert.equal(f.calls.filter(c => c.url.endsWith('/token')).length, 0);
  assert.equal(await f.callback(pending), 200);
  const status = await f.plugin.call('connection_status', { site: pending.site });
  assert.equal(status.status, 'authenticated'); assert.equal(status.versions.matched, true);
  const listed = await f.plugin.call('list_sites', {});
  assert.deepEqual(listed.sites.map(s => s.site), [pending.site]);
  assert.ok(!JSON.stringify([status, listed]).includes('synthetic-access-never-output'));
  assert.ok(!JSON.stringify([status, listed]).includes('synthetic-refresh-never-output'));
  assert.equal(f.state.sites.legacy.marker, 'keep'); assert.equal(f.state.clients.claude.sites.untouched.marker, 'keep');
});

test('Existing CLI login is reused without new registration and cannot be rebound to another website', async t => {
  const f = fixture(t), pending = await f.connect(); await f.callback(pending);
  assert.equal((await f.connect()).status, 'authenticated');
  assert.equal(f.calls.filter(c => c.url.endsWith('/register')).length, 1);
  await assert.rejects(f.plugin.call('connect_site', { url: 'https://different.invalid', site: pending.site }), e => e.status === 'invalid_input');
  await assert.rejects(f.plugin.call('read_site', { tool: 'site_info' }), e => e.status === 'invalid_input');
});

test('Quick connect recovers an uncertain refresh inside its safety window without opening another authorization', async t => {
  const f = fixture(t), first = await f.connect(); await f.callback(first);
  const record = f.state.clients.codex.sites[first.site];
  Object.assign(record, { status: 'refresh_uncertain', refresh_retry_window: 120, refresh_started_at: Date.now(), expires_at: 0 });
  const connected = await f.connect();
  assert.equal(connected.status, 'authenticated');
  assert.equal(connected.connection_id, record.connection_id);
  assert.equal(f.state.clients.codex.sites[first.site].status, 'active');
  assert.equal(f.plugin.pending.get(first.site).id, first.login_id);
  assert.equal(connected.authorization_url, undefined);
  assert.equal(f.calls.filter(c => c.url.endsWith('/register')).length, 1);
  assert.equal(f.calls.filter(c => c.url.endsWith('/token')).length, 2);
});

test('Expired uncertain refresh preserves the login and never starts consent implicitly', async t => {
  const f = fixture(t), first = await f.connect(); await f.callback(first);
  const record = f.state.clients.codex.sites[first.site];
  Object.assign(record, { status: 'refresh_uncertain', refresh_retry_window: 120, refresh_started_at: Date.now() - 120000, expires_at: 0 });
  const before = structuredClone(record), callsBefore = f.calls.length;
  await assert.rejects(f.connect(), e => e.status === 'refresh_uncertain');
  assert.deepEqual(f.state.clients.codex.sites[first.site], before);
  assert.equal(f.plugin.pending.get(first.site).id, first.login_id);
  assert.equal(f.calls.length, callsBefore);
});

test('Cancelled authorization keeps the previous connection and token; status reports cancellation separately', async t => {
  const f = fixture(t), first = await f.connect(); await f.callback(first);
  const record = structuredClone(f.state.clients.codex.sites[first.site]);
  const pending = await f.plugin.call('connect_site', { url: issuer, site: first.site, profile: 'developer', reauthorize: true, open_browser: false });
  assert.equal(pending.status, 'awaiting_authorization');
  assert.equal((await f.plugin.call('cancel_connection', { site: first.site })).status, 'cancelled');
  assert.deepEqual(f.state.clients.codex.sites[first.site], record);
  const status = await f.plugin.call('connection_status', { site: first.site });
  assert.equal(status.status, 'authenticated'); assert.equal(status.last_login.status, 'cancelled');
  assert.equal(f.calls.filter(c => c.url.endsWith('/token')).length, 1);
});

test('Denied browser consent preserves the existing login and does not exchange an authorization code', async t => {
  const f = fixture(t), first = await f.connect(); await f.callback(first);
  const pending = await f.plugin.call('connect_site', { url: issuer, site: first.site, reauthorize: true, open_browser: false });
  await f.callback(pending, false);
  assert.equal((await f.plugin.call('connection_status', { site: first.site })).last_login.status, 'denied');
  assert.equal(f.calls.filter(c => c.url.endsWith('/token')).length, 1);
});

test('Plugin reads remote schema, prevents writes through read_site and requires stable write IDs', async t => {
  const f = fixture(t), pending = await f.connect(); await f.callback(pending);
  const tools = await f.plugin.call('list_site_tools', { site: pending.site });
  assert.equal(tools.tools[1].access, 'write_site');
  await assert.rejects(f.plugin.call('read_site', { site: pending.site, tool: 'create_draft', arguments: {} }), e => e.status === 'invalid_input');
  await assert.rejects(f.plugin.call('write_site', { site: pending.site, tool: 'create_draft', arguments: { title: 'Synthetic' } }), e => e.status === 'invalid_input');
  await assert.rejects(f.plugin.call('read_site', { site: pending.site, tool: 'arbitrary_sql' }), e => e.status === 'unsupported');
  assert.equal(f.calls.filter(c => c.rpc?.params?.name === 'create_draft').length, 0);
  const input = { site: pending.site, tool: 'create_draft', arguments: { title: 'Synthetic', request_id: 'codex-fixed-write-01' } };
  assert.equal((await f.plugin.call('write_site', input)).result.status, 'pending');
  assert.equal((await f.plugin.call('write_site', input)).result.status, 'pending');
  assert.equal(f.calls.filter(c => c.rpc?.params?.name === 'create_draft').length, 1);
  assert.equal(f.calls.filter(c => c.rpc?.params?.name === 'get_operation').length, 1);
  await assert.rejects(f.plugin.call('write_site', { ...input, arguments: { ...input.arguments, title: 'Different' } }), e => e.status === 'invalid_input');
});

test('Lost write response is reported with operation ID and repeating intent only reads its result', async t => {
  const f = fixture(t), pending = await f.connect(); await f.callback(pending); f.loseNextWrite();
  const message = { id: 9, method: 'tools/call', params: { name: 'write_site', arguments: { site: pending.site, tool: 'create_draft', arguments: { title: 'Synthetic', request_id: 'codex-uncertain-01' } } } };
  const response = await f.plugin.rpc(message);
  assert.equal(response.result.isError, true); assert.equal(response.result.structuredContent.status, 'unknown');
  const operationId = response.result.structuredContent.operation_id; assert.ok(operationId.startsWith('op_'));
  const repeat = await f.plugin.rpc(message); assert.equal(repeat.result.structuredContent.result.operation_id, operationId);
  assert.equal(f.calls.filter(c => c.rpc?.params?.name === 'create_draft').length, 1);
});

test('Disconnect refuses a pending login, then revokes only the selected Codex namespace', async t => {
  const f = fixture(t), pending = await f.connect();
  await assert.rejects(f.plugin.call('disconnect_site', { site: pending.site }), e => e.status === 'login_conflict');
  await f.callback(pending);
  assert.equal((await f.plugin.call('disconnect_site', { site: pending.site })).remote_revoked, true);
  assert.equal(f.state.clients.codex.sites[pending.site].status, 'logged_out');
  assert.equal(f.state.clients.codex.sites[pending.site].access_token, undefined);
  assert.equal(f.state.clients.claude.sites.untouched.marker, 'keep');
});

test('Malformed input and unexpected exceptions produce typed MCP errors without leaking exception text', async () => {
  const plugin = new CodexPlugin({ namespace: 'codex', loginFunction: login, vault: { run() { throw new Error('do-not-leak-this-secret'); } } });
  const response = await plugin.rpc({ id: 1, method: 'tools/call', params: { name: 'list_sites', arguments: {} } });
  assert.ok(response.result.isError); assert.ok(!JSON.stringify(response).includes('do-not-leak'));
  const malformed = await plugin.rpc({ id: 2, method: 'tools/call', params: { name: 'list_sites', arguments: { unexpected: true } } });
  assert.equal(malformed.result.structuredContent.status, 'invalid_input');
  assert.equal((await plugin.rpc({ id: 3, method: 'unknown' })).error.code, -32601);
});

test('Shutdown cancels incomplete consent and creates no credentials', async t => {
  const f = fixture(t), pending = await f.connect();
  await f.plugin.close();
  assert.equal(f.plugin.pending.get(pending.site).status, 'cancelled');
  assert.equal(f.state.clients.codex.sites[pending.site], undefined);
  assert.equal(f.calls.filter(c => c.url.endsWith('/token')).length, 0);
});


test('Explicit highest-access login reaches owner consent without borrowing another client grant', async t => {
  const f = fixture(t);
  const pending = await f.plugin.call('connect_site', { url: issuer, profile: 'full-access', open_browser: false });
  const consent = new URL(pending.authorization_url);
  assert.equal(consent.searchParams.get('moevibe_profile'), 'full-access');
  assert.equal(pending.status, 'awaiting_authorization');
  assert.equal(f.state.clients.claude.sites.untouched.marker, 'keep');
  await f.callback(pending);
  assert.equal((await f.plugin.call('connection_status', { site: pending.site })).status, 'authenticated');
});
