// Read-only native-client connectivity check. No model turn, external account,
// production site, or persistent user MCP configuration is created or modified.
import { spawn } from 'node:child_process';
import { mkdir, mkdtemp, readFile, writeFile } from 'node:fs/promises';
import { createHash } from 'node:crypto';
import { createServer } from 'node:http';
import { once } from 'node:events';
import { resolve, join } from 'node:path';
import { createInterface } from 'node:readline';
import { createApp } from '../packages/server/dist/app.js';
import { devConfig } from '../packages/server/dist/config.js';

const root = resolve(import.meta.dirname, '..');
const cache = join(root, '.cache'); await mkdir(cache, { recursive: true });
const runDir = await mkdtemp(join(cache, 'client-verification-'));
const codex = process.env.MOEVIBE_CODEX_EXE ?? join(process.env.APPDATA, 'npm/node_modules/@openai/codex/node_modules/@openai/codex-win32-x64/vendor/x86_64-pc-windows-msvc/bin/codex.exe');
const claude = process.env.MOEVIBE_CLAUDE_EXE ?? join(process.env.USERPROFILE, '.local/bin/claude.exe');
const userFiles = [join(process.env.USERPROFILE, '.codex/config.toml'), join(process.env.USERPROFILE, '.claude.json')];
async function hashes() { return Promise.all(userFiles.map(async (path) => { try { return createHash('sha256').update(await readFile(path)).digest('hex'); } catch (e) { if (e.code === 'ENOENT') return null; throw e; } })); }
const before = await hashes();
const config = devConfig(); config.sites[0].dataFile = join(runDir, 'synthetic-data.json'); config.uiDist = undefined;
const handshakes = [];
const server = createServer().listen(0, '127.0.0.1'); await once(server, 'listening');
config.origin = `http://127.0.0.1:${server.address().port}`;
const app = createApp(config);
server.on('request', (req, res) => {
  let body = ''; req.on('data', (chunk) => { if (body.length < 16384) body += chunk; });
  req.on('end', () => { try { const message = JSON.parse(body); if (message.method === 'initialize') handshakes.push({ method: message.method, client: message.params.clientInfo, protocolVersion: message.params.protocolVersion }); else if (message.method === 'tools/list') handshakes.push({ method: message.method }); } catch {} });
  app(req, res);
});
const env = { ...process.env, MOEVIBE_TEST_BEARER: config.devToken, CLAUDE_CONFIG_DIR: join(runDir, 'claude-profile'), CLAUDE_CODE_DISABLE_NONESSENTIAL_TRAFFIC: '1' };
const override = `mcp_servers={moevibe={url="${config.origin}/mcp",bearer_token_env_var="MOEVIBE_TEST_BEARER"}}`;
async function command(file, args) {
  const child = spawn(file, args, { cwd: runDir, env, windowsHide: true, stdio: ['ignore', 'pipe', 'pipe'] });
  let output = '', error = ''; child.stdout.on('data', (x) => output += x); child.stderr.on('data', (x) => error += x);
  const timer = setTimeout(() => child.kill(), 45000);
  const [code] = await once(child, 'exit'); clearTimeout(timer);
  if (code !== 0) throw new Error(`Client command failed (${code}): ${error.slice(-1000)}`);
  return output;
}
let codexServer;
const report = { checkedAt: new Date().toISOString(), scope: 'Local synthetic MCP handshake and tool discovery only; no model turn or live WordPress.', clients: {}, handshakes };
try {
  const listed = JSON.parse(await command(codex, ['mcp', 'list', '--json', '-c', override]));
  if (!Array.isArray(listed)) throw new Error('Unexpected Codex configuration inventory format');
  // Codex merges tables with the user's configuration. Disable other entries
  // for this subprocess only, before starting any MCP connections.
  if (listed.some((x) => !/^[A-Za-z0-9_-]+$/.test(x.name))) throw new Error('Cannot safely override a nonstandard MCP server name');
  const overrides = ['-c', override, ...listed.filter((x) => x.name !== 'moevibe').flatMap((x) => ['-c', `mcp_servers.${x.name}=${x.transport?.type === 'stdio' ? '{enabled=false,command="moevibe-disabled-check"}' : `{enabled=false,url="${config.origin}/disabled"}`}`])];
  const effective = JSON.parse(await command(codex, ['mcp', 'list', '--json', ...overrides]));
  const enabled = effective.filter((x) => x.enabled !== false);
  if (enabled.length !== 1 || enabled[0].name !== 'moevibe') throw new Error('Refusing to check unrelated configured MCP servers');
  codexServer = spawn(codex, ['app-server', '--stdio', ...overrides, '-c', 'plugins={}', '-c', 'analytics.enabled=false'], { cwd: runDir, env, windowsHide: true, stdio: ['pipe', 'pipe', 'pipe'] });
  const pending = new Map(); let sequence = 0;
  const lines = createInterface({ input: codexServer.stdout });
  lines.on('line', (line) => { try { const message = JSON.parse(line); const p = pending.get(message.id); if (p) { pending.delete(message.id); clearTimeout(p.timer); message.error ? p.reject(new Error(JSON.stringify(message.error))) : p.resolve(message.result); } } catch {} });
  // Consume diagnostics without saving potentially unrelated host configuration details.
  codexServer.stderr.on('data', () => {});
  const rpc = (method, params) => new Promise((resolve, reject) => {
    const id = ++sequence; const timer = setTimeout(() => { pending.delete(id); reject(new Error(`Codex ${method} timed out`)); }, 40000);
    pending.set(id, { resolve, reject, timer }); codexServer.stdin.write(JSON.stringify({ id, method, params }) + '\n');
  });
  await rpc('initialize', { clientInfo: { name: 'moevibe_verification', title: 'MoeVibe local compatibility check', version: '1.0.0' }, capabilities: { experimentalApi: true } });
  codexServer.stdin.write(JSON.stringify({ method: 'initialized' }) + '\n');
  const inventory = await rpc('mcpServerStatus/list', { serverName: 'moevibe', detail: 'toolsAndAuthOnly' });
  const entry = inventory.data?.find((x) => x.name === 'moevibe');
  const names = Object.values(entry?.tools ?? {}).map((x) => x.name).sort();
  if (names.length !== 9 || !names.includes('trash_draft')) throw new Error(`Codex did not discover all expected tools: ${JSON.stringify(names)}`);
  report.clients.codex = { version: (await command(codex, ['--version'])).trim(), initialized: true, tools: names };
  const mcpConfig = JSON.stringify({ type: 'http', url: config.origin + '/mcp', headers: { Authorization: 'Bearer ${MOEVIBE_TEST_BEARER}' } });
  await command(claude, ['mcp', 'add-json', '--scope', 'user', 'moevibe', mcpConfig]);
  const health = await command(claude, ['mcp', 'get', 'moevibe']);
  if (!/Connected/i.test(health)) throw new Error('Claude Code did not report Connected');
  report.clients.claudeCode = { version: (await command(claude, ['--version'])).trim(), health: 'Connected' };
  report.userConfigUnchanged = JSON.stringify(before) === JSON.stringify(await hashes());
  if (!report.userConfigUnchanged) throw new Error('Unexpected user configuration change');
  if (handshakes.filter((x) => x.method === 'initialize').length < 2) throw new Error('Both native handshakes were not observed');
  await mkdir(join(root, 'docs/evidence'), { recursive: true });
  await writeFile(join(root, 'docs/evidence/client-connectivity-20261015.json'), JSON.stringify(report, null, 2) + '\n');
  console.log(JSON.stringify(report, null, 2));
} finally {
  codexServer?.kill(); server.closeAllConnections(); await new Promise((r) => server.close(r));
}
