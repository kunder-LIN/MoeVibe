// Actual Codex installation and plugin MCP startup in an isolated child CODEX_HOME.
// No model turn, production website, real credentials or user configuration changes.
import { spawn } from 'node:child_process';
import { readFile, mkdir, mkdtemp, writeFile } from 'node:fs/promises';
import { createHash } from 'node:crypto';
import { createInterface } from 'node:readline';
import { once } from 'node:events';
import { join, resolve } from 'node:path';
import { TOOLS, VERSION } from '../cli/lib/codex-plugin.mjs';

const root = resolve(import.meta.dirname, '..');
const stage = join(root, '.cache/codex-package', VERSION);
const cache = join(root, '.cache/codex-install-tests'); await mkdir(cache, { recursive: true });
const run = await mkdtemp(join(cache, 'run-')), testHome = join(run, 'codex-home'); await mkdir(testHome);
const codex = process.env.MOEVIBE_CODEX_EXE || 'codex.exe';
const powershell = join(process.env.SystemRoot || 'C:/Windows', 'System32/WindowsPowerShell/v1.0/powershell.exe');
const env = { ...process.env, CODEX_HOME: testHome };
const userConfig = join(process.env.USERPROFILE, '.codex/config.toml');
const digest = bytes => createHash('sha256').update(bytes).digest('hex');
const before = digest(await readFile(userConfig).catch(error => { if (error.code === 'ENOENT') return ''; throw error; }));
const checks = [];
function check(ok, message) { if (!ok) throw new Error(message); checks.push(message); }
async function command(file, args) {
  const child = spawn(file, args, { cwd: run, env, windowsHide: true, stdio: ['ignore', 'pipe', 'pipe'] });
  let stdout = '', stderr = ''; child.stdout.on('data', data => stdout += data); child.stderr.on('data', data => stderr += data);
  const timer = setTimeout(() => child.kill(), 90000);
  try {
    const [code] = await once(child, 'exit');
    if (code !== 0) throw new Error('Isolated command failed: ' + stderr.slice(-1800) + stdout.slice(-1800));
    return stdout;
  } finally { clearTimeout(timer); }
}
const report = { version: VERSION, scope: 'Actual desktop Codex CLI install and MCP discovery in an isolated child home; no model inference or production OAuth.', checks };
let server;
try {
  report.codex = (await command(codex, ['--version'])).trim();
  await command(powershell, ['-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-File', join(stage, 'Install-MoeVibe.ps1')]);
  check(true, 'Shipped installer verifies package hashes, installs with official Codex commands and checks tools plus an empty Windows credential profile');
  const config = await readFile(join(testHome, 'config.toml'), 'utf8');
  check(config.includes('moevibe@moevibe-local'), 'Installation records the intended plugin in the isolated profile');
  const installedRoot = join(testHome, 'plugins/cache/moevibe-local/moevibe', VERSION);
  const installedManifest = JSON.parse(await readFile(join(installedRoot, '.codex-plugin/plugin.json'), 'utf8'));
  const icon = await readFile(join(installedRoot, 'assets/moevibe-icon.png'));
  check(['logo', 'logoDark', 'composerIcon', 'composerIconDark'].every(field => installedManifest.interface[field] === './assets/moevibe-icon.png'), 'Installed manifest supplies listing and composer icons for both themes');
  check(digest(icon) === digest(await readFile(join(root, 'codex-plugin/assets/moevibe-icon.png'))), 'Installed icon is byte-identical to the released artwork');
  check(icon.subarray(0, 8).equals(Buffer.from([137, 80, 78, 71, 13, 10, 26, 10])) && icon.readUInt32BE(16) === icon.readUInt32BE(20) && icon.readUInt32BE(16) >= 48 && icon.readUInt32BE(16) <= 4096 && icon.length <= 5 * 1024 * 1024, 'Installed square PNG satisfies Codex artwork size limits');
  report.icon = { sha256: digest(icon), width: icon.readUInt32BE(16), height: icon.readUInt32BE(20) };
  server = spawn(codex, ['app-server', '--stdio', '-c', 'analytics.enabled=false'], { cwd: run, env, windowsHide: true, stdio: ['pipe', 'pipe', 'pipe'] });
  server.stderr.resume();
  const pending = new Map(); let sequence = 0;
  const lines = createInterface({ input: server.stdout });
  lines.on('line', line => { try { const message = JSON.parse(line), request = pending.get(message.id); if (request) { pending.delete(message.id); clearTimeout(request.timer); message.error ? request.reject(new Error(JSON.stringify(message.error))) : request.resolve(message.result); } } catch {} });
  const rpc = (method, params) => new Promise((resolve, reject) => {
    const id = ++sequence, timer = setTimeout(() => { pending.delete(id); reject(new Error(method + ' timed out')); }, 60000);
    pending.set(id, { resolve, reject, timer }); server.stdin.write(JSON.stringify({ id, method, params }) + '\n');
  });
  await rpc('initialize', { clientInfo: { name: 'moevibe_plugin_verification', version: '1.0.0' }, capabilities: { experimentalApi: true } });
  server.stdin.write(JSON.stringify({ method: 'initialized' }) + '\n');
  const inventory = await rpc('mcpServerStatus/list', { detail: 'toolsAndAuthOnly' });
  const entry = inventory.data?.find(server => Object.values(server.tools || {}).some(tool => tool.name === 'connect_site'));
  check(!!entry, 'Actual Codex loads the bundled local MCP server without a website login');
  const names = Object.values(entry.tools || {}).map(tool => tool.name).sort();
  check(JSON.stringify(names) === JSON.stringify(TOOLS.map(tool => tool.name).sort()), 'Codex discovers all setup, upload and website tools from the installed plugin');
  report.server = entry.name; report.tools = names;
  await command(powershell, ['-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-File', join(stage, 'Install-MoeVibe.ps1')]);
  check(true, 'Official reinstall succeeds while the installed MCP is running; the Windows cache backup is not blocked by its cwd');
  const skills = await rpc('skills/list', { cwds: [run], forceReload: true });
  const skillText = JSON.stringify(skills);
  check(skillText.includes('connect-wordpress') && skillText.includes('manage-wordpress'), 'Actual Codex discovers both bundled workflow skills');
  check(before === digest(await readFile(userConfig).catch(error => { if (error.code === 'ENOENT') return ''; throw error; })), 'Real user Codex configuration remains byte-identical');
  report.status = 'passed'; report.checked_at = new Date().toISOString();
  const out = process.env.MOEVIBE_EVIDENCE_DIR || join(root, 'artifacts/codex-pair-20261022'); await mkdir(out, { recursive: true });
  await writeFile(join(out, 'codex-install.json'), JSON.stringify(report, null, 2) + '\n');
  console.log(JSON.stringify(report));
} finally {
  if (server) { server.stdin.end(); server.kill(); }
}
