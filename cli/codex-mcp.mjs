#!/usr/bin/env node
import { serve } from './moevibe.mjs';
import { CodexPlugin } from './lib/codex-plugin.mjs';
import { Vault } from './lib/vault.mjs';
import { tmpdir } from 'node:os';
import { resolve } from 'node:path';

// Windows keeps the process working directory open. Do not lock the installed
// plugin directory: Codex must be able to update or remove it while we run.
// Every bundled dependency is resolved from import.meta, never from this cwd.

const args = process.argv.slice(2);
let directory, openBrowser = true;
for (let i = 0; i < args.length; i++) {
  if (args[i] === '--profile-dir' && args[i + 1] && !directory) directory = args[++i];
  else if (args[i] === '--no-browser') openBrowser = false;
  else throw new Error('Unsupported option');
}
if (directory) directory = resolve(directory);
process.chdir(tmpdir());
const plugin = new CodexPlugin({ vault: new Vault(directory), openBrowser });
const stop = () => { process.stdin.destroy(); void plugin.close(); };
process.once('SIGINT', stop); process.once('SIGTERM', stop);
try { await serve(plugin); } finally { await plugin.close(); }
