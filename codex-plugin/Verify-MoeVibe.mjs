// Shipped installer check. Never opens the user's vault or contacts a website.
import { readFile, lstat, mkdtemp, rm } from 'node:fs/promises';
import { createHash } from 'node:crypto';
import { spawn } from 'node:child_process';
import { createInterface } from 'node:readline';
import { join, resolve, dirname, basename } from 'node:path';
import { tmpdir } from 'node:os';

const packageRoot = import.meta.dirname;
const args = process.argv.slice(2);
let target, sourceOnly = false;
for (let i = 0; i < args.length; i++) {
  if (args[i] === '--source-only') sourceOnly = true;
  else if (args[i] === '--target' && args[i + 1] && !target) target = resolve(args[++i]);
  else throw new Error('Unsupported installer check option');
}
const digest = bytes => createHash('sha256').update(bytes).digest('hex');
async function verifyFiles(root, files) {
  for (const [relative, expected] of Object.entries(files)) {
    if (!/^[a-zA-Z0-9._/-]+$/.test(relative) || relative.split('/').some(p => !p || p === '.' || p === '..') || !/^[a-f0-9]{64}$/.test(expected)) throw new Error('Invalid package manifest');
    let current = root;
    if (!(await lstat(current)).isDirectory() || (await lstat(current)).isSymbolicLink()) throw new Error('Invalid installation directory');
    for (const part of relative.split('/')) {
      current = join(current, part);
      if ((await lstat(current)).isSymbolicLink()) throw new Error('Linked package file refused');
    }
    if (!(await lstat(current)).isFile() || digest(await readFile(current)) !== expected) throw new Error('Package file check failed: ' + relative);
  }
}
async function smoke(root) {
  const scratch = await mkdtemp(join(tmpdir(), 'moevibe-install-check-'));
  let child, lines;
  const pending = new Map(); let sequence = 0;
  try {
    child = spawn(process.execPath, [join(root, 'cli/codex-mcp.mjs'), '--profile-dir', join(scratch, 'empty-auth'), '--no-browser'], { cwd: scratch, windowsHide: true, stdio: ['pipe', 'pipe', 'pipe'] });
    child.stderr.resume();
    const rejectPending = () => { for (const entry of pending.values()) { clearTimeout(entry.timer); entry.reject(new Error('Installed MoeVibe could not start')); } pending.clear(); };
    child.on('error', rejectPending); child.on('exit', rejectPending); child.stdin.on('error', rejectPending);
    lines = createInterface({ input: child.stdout });
    lines.on('line', line => {
      try {
        const message = JSON.parse(line), entry = pending.get(message.id);
        if (!entry) return;
        pending.delete(message.id); clearTimeout(entry.timer);
        if (message.error) entry.reject(new Error('Installed tool protocol failed')); else entry.resolve(message.result);
      } catch { /* Unrecognized process output is never forwarded. */ }
    });
    const rpc = (method, params = {}) => new Promise((resolve, reject) => {
      const id = ++sequence, timer = setTimeout(() => { pending.delete(id); reject(new Error('Installed tool check timed out')); }, 20000);
      pending.set(id, { resolve, reject, timer }); child.stdin.write(JSON.stringify({ jsonrpc: '2.0', id, method, params }) + '\n');
    });
    const initialized = await rpc('initialize', { protocolVersion: '2025-11-25', capabilities: {}, clientInfo: { name: 'moevibe-installer-check', version: '1' } });
    const tools = await rpc('tools/list');
    if (!['connect_site', 'connection_status', 'list_sites'].every(name => tools.tools?.some(tool => tool.name === name))) throw new Error('Connection tools are missing');
    const listed = await rpc('tools/call', { name: 'list_sites', arguments: {} });
    const value = listed.structuredContent;
    if (listed.isError || value?.status !== 'local_snapshot' || value.sites?.length !== 0) throw new Error('Windows credential helper check failed');
    return { runtime: initialized.serverInfo.version, tools: tools.tools.length, empty_profile: true, project_required: false };
  } finally {
    for (const entry of pending.values()) clearTimeout(entry.timer);
    lines?.close();
    if (child && child.exitCode === null) {
      await new Promise(resolve => { const timer = setTimeout(() => { child.kill(); resolve(); }, 3000); child.once('exit', () => { clearTimeout(timer); resolve(); }); child.stdin.end(); });
    }
    // Only remove the fresh disposable directory created by this check.
    if (dirname(scratch) === resolve(tmpdir()) && basename(scratch).startsWith('moevibe-install-check-')) await rm(scratch, { recursive: true, force: true });
  }
}
try {
  const manifest = JSON.parse(await readFile(join(packageRoot, 'install-manifest.json'), 'utf8'));
  if (manifest.schema_version !== 1 || manifest.name !== 'moevibe' || !manifest.files || Object.keys(manifest.files).length < 14) throw new Error('Invalid package manifest');
  await verifyFiles(join(packageRoot, 'plugins/moevibe'), manifest.files);
  let runtime;
  if (!sourceOnly) { if (!target) throw new Error('Missing installed directory'); await verifyFiles(target, manifest.files); runtime = await smoke(target); if (runtime.runtime !== manifest.version) throw new Error('Installed version does not match'); }
  console.log(JSON.stringify({ status: 'passed', version: manifest.version, files: Object.keys(manifest.files).length, ...(runtime || {}) }));
} catch (error) {
  console.error('MoeVibe installation check failed: ' + (error.code === 'ENOENT' ? 'package files are missing' : error.message));
  process.exitCode = 1;
}
