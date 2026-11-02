// Real SDK through the dependency-free CLI bridge; only the caller's disposable fixture is used.
import { Client } from '@modelcontextprotocol/sdk/client/index.js';
import { StdioClientTransport } from '@modelcontextprotocol/sdk/client/stdio.js';
import { resolve } from 'node:path';
const client = new Client({ name: 'moevibe-cli-native-test', version: '0.3.0' });
const transport = new StdioClientTransport({ command: process.execPath, args: [process.argv[3] || resolve('cli/moevibe.mjs'), 'mcp', 'serve', '--site', 'isolated', '--profile-dir', process.argv[2]], env: process.env, stderr: 'pipe' });
try {
  await client.connect(transport);
  const tools = (await client.listTools()).tools;
  const catalog = JSON.parse((await client.callTool({name:'access_catalog',arguments:{}})).content[0].text);
  const expected = catalog.features.flatMap(f=>f.effective_tools).sort();
  if (JSON.stringify(tools.map(t=>t.name).sort()) !== JSON.stringify(expected)) throw new Error('effective tools mismatch');
  const plugins = await client.callTool({ name: 'list_plugins', arguments: {} });
  if (plugins.isError || !JSON.parse(plugins.content[0].text).items.some(x => x.id === 'moeart-site-bridge/moeart-site-bridge.php')) throw new Error('inventory mismatch');
  console.log(JSON.stringify({ initialized: true, tools: tools.length, pluginInventory: true }));
} finally { await client.close(); }
