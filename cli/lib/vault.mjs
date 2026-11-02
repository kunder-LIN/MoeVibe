import { spawn } from 'node:child_process';
import { mkdir, lstat, readFile, open, rename, unlink } from 'node:fs/promises';
import { join, resolve } from 'node:path';
import { homedir } from 'node:os';
import { randomUUID, createHash } from 'node:crypto';
import { lstatSync } from 'node:fs';
import { LinuxVault } from './linux-vault.mjs';

const script = join(import.meta.dirname, 'dpapi.ps1');
const powershell = join(process.env.SystemRoot || 'C:\\Windows', 'System32/WindowsPowerShell/v1.0/powershell.exe');
export class ClientError extends Error {
  constructor(status, message, extra = {}) { super(message); this.status = status; this.extra = extra; }
}
function requireHelper() {
  try { if (lstatSync(script).isFile()) return; } catch (error) { if (!['ENOENT', 'ENOTDIR'].includes(error.code)) throw new ClientError('installation_unreadable', 'Windows 無法讀取 MoeVibe 外掛程式。請關閉 Codex 後重新執行下載套件的 Install-MoeVibe.cmd，再開新聊天。'); }
  throw new ClientError('installation_incomplete', 'MoeVibe 外掛檔案不完整。請關閉 Codex 後重新執行下載套件的 Install-MoeVibe.cmd，再開新聊天；既有網站授權會保留，不必操作命令列。');
}
function helper(input, hold = false) {
  if (process.platform !== 'win32') throw new ClientError('unsupported', '目前憑證保管僅支援 Windows。');
  requireHelper();
  const child = spawn(powershell, ['-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-File', script], { windowsHide: true, stdio: ['pipe', 'pipe', 'pipe'] });
  let output = '', ready = false;
  const finished = new Promise((resolve, reject) => {
    child.on('error', () => reject(new ClientError('vault_unavailable', '無法啟動 Windows 憑證保管。')));
    child.on('close', code => {
      if (code === 0) return resolve(output.trim());
      try { requireHelper(); } catch (error) { reject(error); return; }
      reject(new ClientError('vault_unavailable', 'Windows 憑證保管暫時無法使用或正忙碌。請稍後再查連線狀態；不要刪除登入或建立重複授權。'));
    });
  });
  // Never pass helper stderr through: it must not become a channel for plaintext credentials.
  child.stderr.resume();
  const acquired = hold ? new Promise((resolve, reject) => {
    child.stdout.on('data', data => {
      output += data.toString('utf8');
      if (hold && !ready && output.includes('ready\n')) { ready = true; resolve(); }
      if (hold && !ready && output.includes('ready\r\n')) { ready = true; resolve(); }
    });
    finished.catch(reject);
  }) : null;
  if (!hold) child.stdout.on('data', data => { output += data.toString('utf8'); });
  child.stdin.on('error', () => {});
  child.stdin.write(JSON.stringify(input) + '\n');
  if (!hold) { child.stdin.end(); return finished; }
  return { acquired, release: async () => { child.stdin.end('release\n'); await finished; } };
}
async function regular(path, directory = false) {
  try {
    const info = await lstat(path);
    if (info.isSymbolicLink() || (directory ? !info.isDirectory() : !info.isFile())) throw new ClientError('vault_unavailable', '憑證路徑不是預期的一般檔案或資料夾。');
  } catch (e) { if (e.code !== 'ENOENT') throw e; }
}
export class Vault {
  constructor(directory) {
    if (process.platform === 'linux') return new LinuxVault(directory);
    if (process.platform !== 'win32') throw new ClientError('unsupported', '目前支援 Windows 與 Linux。');
    this.directory = resolve(directory || join(process.env.LOCALAPPDATA || homedir(), 'MoeVibe', 'auth'));
    this.storageDescription = 'Windows CurrentUser DPAPI with private ACL';
  }
  async connection(key, callback) {
    requireHelper();
    await regular(this.directory, true); await mkdir(this.directory, { recursive: true });
    await helper({ op: 'secure', path: this.directory });
    const file = join(this.directory, 'connection-' + createHash('sha256').update(key).digest('hex') + '.lock');
    await regular(file);
    const lock = helper({ op: 'lock', path: file }, true); await lock.acquired;
    try { return await callback(); } finally { await lock.release(); }
  }
  async run(callback) {
    requireHelper();
    await regular(this.directory, true); await mkdir(this.directory, { recursive: true });
    await helper({ op: 'secure', path: this.directory });
    const file = join(this.directory, 'credentials.dpapi'), lockfile = join(this.directory, 'vault.lock');
    await regular(lockfile);
    const lock = helper({ op: 'lock', path: lockfile }, true); await lock.acquired;
    try {
      await regular(file);
      let state = { version: 1, sites: {} };
      try { state = JSON.parse(await helper({ op: 'decrypt', data: await readFile(file, 'utf8') })); }
      catch (e) { if (e.code !== 'ENOENT') throw e; }
      if (state.version !== 1 || !state.sites || typeof state.sites !== 'object') throw new ClientError('vault_unavailable', '憑證格式無法辨識。');
      const save = async () => {
        const encrypted = await helper({ op: 'encrypt', data: JSON.stringify(state) });
        const temporary = join(this.directory, randomUUID() + '.tmp');
        const handle = await open(temporary, 'wx', 0o600);
        try { await handle.writeFile(encrypted, 'utf8'); await handle.sync(); } finally { await handle.close(); }
        try { await rename(temporary, file); } finally { await unlink(temporary).catch(e => { if (e.code !== 'ENOENT') throw e; }); }
      };
      return await callback(state, save);
    } finally { await lock.release(); }
  }
}
