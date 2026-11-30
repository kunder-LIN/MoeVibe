#!/usr/bin/env node
// Assemble the Claude Code marketplace folder from public allowlists, like the
// Codex stage in scripts/package.py. Never copy a user profile or vault.
import { createHash } from 'node:crypto';
import { cpSync, mkdirSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const source = dirname(fileURLToPath(import.meta.url));
const root = resolve(source, '..');
const metadata = JSON.parse(readFileSync(join(source, '.claude-plugin/plugin.json'), 'utf8'));
const version = metadata.version;
if (!readFileSync(join(root, 'cli/lib/codex-plugin.mjs'), 'utf8').includes(`export const VERSION = '${version}';`)) throw new Error('Claude plugin / CLI version mismatch');
if (!readFileSync(join(root, 'cli/moevibe.mjs'), 'utf8').includes(`MoeVibe CLI ${version} `)) throw new Error('Claude plugin / CLI version mismatch');

const stage = resolve(process.argv[2] || join(root, '.cache/claude-package', version));
const pluginFiles = ['.claude-plugin/plugin.json', '.mcp.json', 'skills/connect-wordpress/SKILL.md', 'skills/manage-wordpress/SKILL.md'];
// Same runtime allowlist as the Codex package, plus the Claude entrypoint.
const cliFiles = ['moevibe.mjs', 'lib/client.mjs', 'lib/login.mjs', 'lib/plugin-upload.mjs', 'lib/vault.mjs', 'lib/dpapi.ps1', 'lib/linux-vault.mjs', 'lib/linux-lock.py', 'lib/device-login.mjs', 'lib/codex-plugin.mjs', 'README.zh-TW.md', 'README_DOT.zh-TW.md', 'LICENSE'];
const outerFiles = ['Install-MoeVibe-Claude.cmd', 'Install-MoeVibe-Claude.ps1', 'README.zh-TW.md'];

rmSync(stage, { recursive: true, force: true });
const copy = (from, to) => { mkdirSync(dirname(to), { recursive: true }); cpSync(from, to); };
const files = {};
const sha = path => createHash('sha256').update(readFileSync(path)).digest('hex');
for (const name of pluginFiles) copy(join(source, name), join(stage, 'plugins/moevibe', name));
for (const name of cliFiles) copy(join(root, 'cli', name), join(stage, 'plugins/moevibe/cli', name));
copy(join(source, 'claude-mcp.mjs'), join(stage, 'plugins/moevibe/cli/claude-mcp.mjs'));
for (const name of [...pluginFiles, ...cliFiles.map(n => 'cli/' + n), 'cli/claude-mcp.mjs']) files[name] = sha(join(stage, 'plugins/moevibe', name));
for (const name of outerFiles) copy(join(source, name), join(stage, name));

const marketplace = {
  name: 'moevibe-local',
  owner: { name: 'MoeVibe' },
  metadata: { description: 'Local MoeVibe marketplace for Claude Code.', version },
  plugins: [{ name: 'moevibe', source: './plugins/moevibe', description: metadata.description, version, category: 'productivity' }]
};
mkdirSync(join(stage, '.claude-plugin'), { recursive: true });
writeFileSync(join(stage, '.claude-plugin/marketplace.json'), JSON.stringify(marketplace, null, 2) + '\n');
writeFileSync(join(stage, 'install-manifest.json'), JSON.stringify({ schema_version: 1, name: 'moevibe', client: 'claude', version, files }, null, 2) + '\n');
process.stdout.write(JSON.stringify({ status: 'built', version, stage, files: Object.keys(files).length }) + '\n');
