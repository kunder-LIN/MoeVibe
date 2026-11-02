#!/usr/bin/env node
import { serve } from './moevibe.mjs';
import { CodexPlugin, TOOLS, VERSION } from './lib/codex-plugin.mjs';
import { MoeVibeClient } from './lib/client.mjs';
import { Vault } from './lib/vault.mjs';
import { tmpdir } from 'node:os';
import { resolve } from 'node:path';

// Claude Code reuses the Codex plugin runtime under its own `claude` client
// namespace, so it registers a separate OAuth client and connection on the
// site. Never fall back to the codex or unspecified CLI logins.
const label = text => text.replaceAll('Codex', 'Claude Code');
const CLAUDE_TOOLS = TOOLS.map(item => ({ ...item, description: label(item.description) }));

export class ClaudePlugin extends CodexPlugin {
  client(alias) { return new MoeVibeClient(this.vault, alias, 'claude'); }
  async status(alias) {
    const result = await super.status(alias);
    if (!result.versions) return result;
    const { codex_plugin, ...versions } = result.versions;
    return { ...result, versions: { claude_plugin: codex_plugin, ...versions } };
  }
  async rpc(message) {
    const reply = await super.rpc(message);
    if (message.method === 'initialize') reply.result.serverInfo = { name: 'moevibe-claude', version: VERSION };
    if (message.method === 'tools/list') reply.result.tools = CLAUDE_TOOLS;
    return reply;
  }
}

const args = process.argv.slice(2);
let directory, openBrowser = true;
for (let i = 0; i < args.length; i++) {
  if (args[i] === '--profile-dir' && args[i + 1] && !directory) directory = args[++i];
  else if (args[i] === '--no-browser') openBrowser = false;
  else throw new Error('Unsupported option');
}
if (directory) directory = resolve(directory);
// Do not hold the installed plugin directory open; Claude Code updates it in place.
process.chdir(tmpdir());
const plugin = new ClaudePlugin({ vault: new Vault(directory), openBrowser });
const stop = () => { process.stdin.destroy(); void plugin.close(); };
process.once('SIGINT', stop); process.once('SIGTERM', stop);
try { await serve(plugin); } finally { await plugin.close(); }
