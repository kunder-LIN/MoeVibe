// Invoked only by the disposable native WordPress HTTPS suite. Never uses a real vault.
import assert from 'node:assert/strict';
import { readFile, realpath } from 'node:fs/promises';
import { fileURLToPath } from 'node:url';
import { relative, isAbsolute } from 'node:path';
import { MoeVibeClient, tokensInto, endpoint } from '../lib/client.mjs';

const file = await realpath(process.argv[2]);
const root = await realpath(fileURLToPath(new URL('../../.cache/wordpress-native/', import.meta.url)));
const within = relative(root, file);
assert.ok(within && !within.startsWith('..') && !isAbsolute(within));
const fixture = JSON.parse(await readFile(file, 'utf8'));
assert.equal(new URL(fixture.url).hostname, '127.0.0.1');
assert.equal(new URL(fixture.url).protocol, 'https:');
const site = { url: fixture.url, client_id: fixture.client_id, connection_id: fixture.connection_id };
tokensInto(site, fixture.tokens); site.expires_at = 0;
const state = { sites: { native: site } };
const saved = [], checks = [];
const vault = { run: cb => cb(state, async () => saved.push(structuredClone(state.sites.native))) };
const client = new MoeVibeClient(vault, 'native');
const check = (ok, name) => { assert.ok(ok, name); checks.push(name); };
const originalFetch = globalThis.fetch;
const exchanges = [];
let committedPair;
globalThis.fetch = async (url, options) => {
  const response = await originalFetch(url, options);
  if (url === endpoint(site, 'token')) {
    exchanges.push(options.body.toString());
    if (exchanges.length === 1) {
      assert.equal(response.status, 200);
      committedPair = await response.json();
      // The real server committed the rotation; only its response is lost to the CLI.
      throw new Error('Synthetic post-commit response loss');
    }
  }
  return response;
};
try {
  const policy = await client.call('get_policy');
  check(policy.connection_id === site.connection_id && exchanges.length === 2 && exchanges[0] === exchanges[1], 'Real CLI recovers a lost committed HTTPS refresh with the identical request');
  check(state.sites.native.access_token === committedPair.access_token && state.sites.native.refresh_token === committedPair.refresh_token && saved[0].status === 'refresh_uncertain', 'Real server returns the same pair and CLI persists its recovered active login');
  state.sites.native.access_token = 'synthetic-invalid-access';
  const pending = await client.call('create_draft', { type: 'post', title: 'Synthetic refresh recovery', content: '<p>Isolated fixture only.</p>', request_id: 'native-refresh-write-001' });
  check(exchanges.length === 3 && pending.status === 'pending', 'Real MCP pre-execution 401 refreshes once and submits the original draft request');
  const repeated = await client.call('create_draft', { type: 'post', title: 'Synthetic refresh recovery', content: '<p>Isolated fixture only.</p>', request_id: 'native-refresh-write-001' });
  check(repeated.operation_id === pending.operation_id && repeated.status === 'pending', 'Repeated write intent reads the same pending operation without duplicate creation');
  const revoked = await originalFetch(endpoint(site, 'revoke'), { method: 'POST', headers: { Authorization: 'Bearer ' + state.sites.native.access_token, 'Content-Type': 'application/json' }, body: '{}' });
  assert.equal(revoked.status, 200);
  await assert.rejects(client.call('site_info'), error => error.status === 'reauth_required');
  check(state.sites.native.status === 'reauth_required' && !state.sites.native.refresh_token, 'Explicit remote revocation stops automatic renewal and clears rejected credentials');
} finally { globalThis.fetch = originalFetch; }
process.stdout.write(JSON.stringify({ passed: checks.length, checks, production_touched: false }));
