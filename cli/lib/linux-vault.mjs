import { constants } from 'node:fs';
import { mkdir, lstat, open, rename, unlink } from 'node:fs/promises';
import { join, resolve, dirname, parse, isAbsolute } from 'node:path';
import { homedir } from 'node:os';
import { randomBytes, randomUUID, createHash, createCipheriv, createDecipheriv } from 'node:crypto';
import { spawn } from 'node:child_process';
import { ClientError } from './vault.mjs';

const unavailable = () => new ClientError('vault_unavailable', 'Linux 憑證保管無法使用。請檢查私有目錄、Python 3 與 MOEVIBE_VAULT_KEY_FILE；保留原檔，不要刪除登入。');
const aad = Buffer.from('MoeVibe Linux vault v1');
export const linuxDirectory = () => join(isAbsolute(process.env.XDG_STATE_HOME || '') ? process.env.XDG_STATE_HOME : join(homedir(), '.local/state'), 'moevibe/auth');

async function ancestors(path) {
  for (let current = dirname(path); current !== parse(current).root; current = dirname(current)) {
    const stat = await lstat(current);
    if (!stat.isDirectory() || stat.isSymbolicLink() || ![0, process.getuid()].includes(stat.uid) || ((stat.mode & 0o022) && !(stat.uid === 0 && (stat.mode & 0o1000)))) throw unavailable();
  }
}
async function privateFile(path, limit) {
  await ancestors(path);
  const handle = await open(path, constants.O_RDONLY | constants.O_NOFOLLOW);
  try {
    const stat = await handle.stat();
    if (!stat.isFile() || stat.uid !== process.getuid() || (stat.mode & 0o077) || stat.nlink !== 1 || stat.size > limit) throw unavailable();
    return await handle.readFile();
  } finally { await handle.close(); }
}
async function locked(path, callback) {
  const child = spawn('python3', [join(import.meta.dirname, 'linux-lock.py')], { stdio: ['pipe', 'pipe', 'pipe'] });
  child.stderr.resume(); child.stdin.on('error', () => {});
  let output = '';
  const finished = new Promise((resolve, reject) => {
    child.once('error', () => reject(unavailable()));
    child.once('exit', code => code === 0 ? resolve() : reject(unavailable()));
  });
  finished.catch(() => {});
  const acquired = new Promise((resolve, reject) => {
    child.stdout.on('data', bytes => { output += bytes; if (output.includes('ready\n')) resolve(); });
    finished.then(() => reject(unavailable()), reject);
  });
  child.stdin.write(JSON.stringify({ path }) + '\n');
  try { await acquired; return await callback(); }
  finally { child.stdin.end('release\n'); await finished; }
}
export class LinuxVault {
  constructor(directory = linuxDirectory()) {
    this.directory = resolve(directory);
    this.storageDescription = 'Linux AES-256-GCM; external private key file; 0700/0600; flock';
  }
  async prepare() {
    try {
      // Validate existing ancestors before recursive creation; never traverse a symlink.
      let parent = this.directory;
      for (;;) {
        try { await lstat(parent); break; } catch (e) { if (e.code !== 'ENOENT') throw e; parent = dirname(parent); }
      }
      await ancestors(join(parent, 'check'));
      await mkdir(this.directory, { recursive: true, mode: 0o700 });
      await ancestors(join(this.directory, 'check'));
      const stat = await lstat(this.directory);
      if (!stat.isDirectory() || stat.isSymbolicLink() || stat.uid !== process.getuid() || (stat.mode & 0o077)) throw unavailable();
      const configured = process.env.MOEVIBE_VAULT_KEY_FILE;
      if (!configured || !isAbsolute(configured)) throw unavailable();
      const keyPath = resolve(configured);
      if (keyPath === this.directory || keyPath.startsWith(this.directory + '/')) throw unavailable();
      const key = await privateFile(keyPath, 32);
      if (key.length !== 32) throw unavailable();
      return key;
    } catch { throw unavailable(); }
  }
  async connection(key, callback) {
    const secret = await this.prepare(); secret.fill(0);
    return locked(join(this.directory, 'connection-' + createHash('sha256').update(key).digest('hex') + '.lock'), callback);
  }
  async run(callback) {
    const key = await this.prepare();
    try {
      return await locked(join(this.directory, 'vault.lock'), async () => {
        const file = join(this.directory, 'credentials.aesgcm');
        let state = { version: 1, sites: {} };
        try {
          const raw = await privateFile(file, 16 * 1024 * 1024);
          if (raw.length < 29 || raw[0] !== 1) throw unavailable();
          const cipher = createDecipheriv('aes-256-gcm', key, raw.subarray(1, 13));
          cipher.setAAD(aad); cipher.setAuthTag(raw.subarray(13, 29));
          const plain = Buffer.concat([cipher.update(raw.subarray(29)), cipher.final()]);
          try { state = JSON.parse(plain.toString('utf8')); } finally { plain.fill(0); }
        } catch (e) { if (e.code !== 'ENOENT') throw unavailable(); }
        if (state.version !== 1 || !state.sites || Array.isArray(state.sites) || typeof state.sites !== 'object') throw unavailable();
        const save = async () => {
          const iv = randomBytes(12), cipher = createCipheriv('aes-256-gcm', key, iv); cipher.setAAD(aad);
          const encrypted = Buffer.concat([cipher.update(JSON.stringify(state), 'utf8'), cipher.final()]);
          const temporary = join(this.directory, randomUUID() + '.tmp');
          try {
            const handle = await open(temporary, 'wx', 0o600);
            try { await handle.writeFile(Buffer.concat([Buffer.from([1]), iv, cipher.getAuthTag(), encrypted])); await handle.sync(); }
            finally { await handle.close(); }
            await rename(temporary, file);
            const dir = await open(this.directory, constants.O_RDONLY);
            try { await dir.sync(); } finally { await dir.close(); }
          } catch { throw unavailable(); }
          finally { await unlink(temporary).catch(e => { if (e.code !== 'ENOENT') throw unavailable(); }); }
        };
        return callback(state, save);
      });
    } finally { key.fill(0); }
  }
}
