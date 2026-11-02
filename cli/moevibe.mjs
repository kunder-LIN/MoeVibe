#!/usr/bin/env node
import { readFile } from 'node:fs/promises';
import { createInterface } from 'node:readline';
import { pathToFileURL } from 'node:url';
import { randomUUID } from 'node:crypto';
import { createHash } from 'node:crypto';
import { basename } from 'node:path';
import { Vault, ClientError } from './lib/vault.mjs';
import { MoeVibeClient } from './lib/client.mjs';
import { login } from './lib/login.mjs';
import { deviceLogin } from './lib/device-login.mjs';

export const EXIT = { ok: 0, pending: 2, not_authenticated: 3, reauth_required: 3, insufficient_scope: 4, denied: 4, failed: 5, partial: 5, unknown: 5, refresh_uncertain: 5, revocation_unconfirmed: 5, temporarily_unavailable: 5, login_conflict: 5, connection_inactive: 3, unsupported: 6, invalid_input: 64 };
function argumentsFor(argv) {
  const args = [], options = {};
  const booleans = new Set(['json', 'no-browser', 'device-code', 'new', 'help']);
  const valued = new Set(['client', 'site', 'url', 'scopes', 'profile', 'profile-dir', 'input', 'target', 'workspace', 'change', 'deployment', 'revision', 'validation', 'preview', 'file', 'request-id']);
  for (let i = 0; i < argv.length; i++) {
    const item = argv[i];
    if (!item.startsWith('--')) { args.push(item); continue; }
    const key = item.slice(2);
    if (key in options || (!booleans.has(key) && !valued.has(key))) throw new ClientError('invalid_input', '不支援或重複的命令選項。');
    options[key] = booleans.has(key) ? true : argv[++i];
    if (options[key] === undefined || String(options[key]).startsWith('--')) throw new ClientError('invalid_input', '選項缺少值。');
  }
  return { args, options };
}
const help = `MoeVibe CLI 0.4.0-alpha.19 · Node.js 24+ · Windows / Linux
node cli/moevibe.mjs <command> --site <alias> [--client codex|claude|<custom>] [--json]
  auth login --url https://example.com/mcp [--profile read-only|content|management|developer|full-access] [--device-code] [--no-browser] [--new]
  auth status | auth logout | auth forget-device
  access list | access request [--profile developer | --scopes read,plugins:read]
  plugins list | themes list | site inspect | health | cron list | integrations list
  tools list | call <tool> [--input arguments.json] | operations status <id>
  code pull --target plugin:slug
  code show --workspace <id> [--file relative/path.php]
  code propose --workspace <id> --input changes.json [--revision sha256]
  code validate | code preview | code package --workspace <id>
  code progress --workspace <id> [--preview <id>]
  code cancel --preview <id>
  media upload --file image.png [--request-id <fixed-id>]
  code deploy --workspace <id> --validation <id> --preview <id>
  code rollback --deployment <id>
  mcp serve
--client <name> 分開保存各客戶端的授權；登入、呼叫與 stdio 必須使用同一代號。
未指定 --client 時沿用舊版未分類登入，不會自動遷移或共用給 Codex／Claude。
--profile-dir <path> 指定本機加密登入目錄；CLI 與 stdio 必須使用同一目錄、客戶端與別名。
重要寫入由網站核准。寫入 JSON 必須提供固定 request_id；CLI 不提供自核准或強制繞過選項。
`;
export async function uploadFile(client, file, requestId, pause = ms => new Promise(resolve => setTimeout(resolve, ms))) {
  if (!/^[A-Za-z0-9._-]{8,40}$/.test(requestId)) throw new ClientError('invalid_input', '上傳 request-id 限 8–40 個英數字、點、底線或連字號。');
  const bytes = await readFile(file);
  if (!bytes.length || bytes.length > 33554432 || !/\.(png|jpe?g|webp)$/i.test(file)) throw new ClientError('invalid_input', '請選擇 32 MiB 以下的 PNG、JPEG 或 WebP；實際上限依網站設定。');
  const sha = value => createHash('sha256').update(value).digest('hex');
  const start = await client.call('begin_media_upload', { filename: basename(file), bytes: bytes.length, sha256: sha(bytes), request_id: requestId + ':begin' });
  if (start.status !== 'succeeded') return { ...start, request_id: requestId };
  const upload = start.result;
  for (let offset = 0; offset < bytes.length; offset += upload.chunk_bytes) {
    const chunk = bytes.subarray(offset, offset + upload.chunk_bytes);
    const result = await client.call('append_media_upload', { upload_id: upload.upload_id, offset, data_base64: chunk.toString('base64'), sha256: sha(chunk), request_id: requestId + ':chunk:' + offset });
    if (result.status !== 'succeeded') return { ...result, request_id: requestId, upload_id: upload.upload_id };
    await pause(550); // Stay under the site's per-connection request rate.
  }
  return { ...await client.call('upload_media', { upload_id: upload.upload_id, request_id: requestId + ':finish' }), request_id: requestId };
}
export async function serve(client, input = process.stdin, output = process.stdout) {
  const lines = createInterface({ input, crlfDelay: Infinity });
  for await (const line of lines) {
    if (Buffer.byteLength(line) > 8388608) { output.write(JSON.stringify({ jsonrpc: '2.0', id: null, error: { code: -32600, message: 'Request too large' } }) + '\n'); continue; }
    let message;
    try { message = JSON.parse(line); } catch { output.write(JSON.stringify({ jsonrpc: '2.0', id: null, error: { code: -32700, message: 'Parse error' } }) + '\n'); continue; }
    if (!message || message.jsonrpc !== '2.0' || typeof message.method !== 'string' || ('id' in message && !['number', 'string'].includes(typeof message.id))) { output.write(JSON.stringify({ jsonrpc: '2.0', id: null, error: { code: -32600, message: 'Invalid Request' } }) + '\n'); continue; }
    if (!('id' in message)) continue;
    try { const reply = await client.rpc(message); if (reply) output.write(JSON.stringify(reply) + '\n'); }
    catch (e) { output.write(JSON.stringify({ jsonrpc: '2.0', id: message.id, error: { code: -32000, message: e instanceof ClientError ? e.message : 'Client unavailable', data: { status: e.status || 'client_error', ...(e.extra || {}) } } }) + '\n'); }
  }
}
export async function main(argv = process.argv.slice(2)) {
  const { args, options } = argumentsFor(argv);
  if (!args.length || options.help) { process.stdout.write(help); return; }
  const client = new MoeVibeClient(new Vault(options['profile-dir']), options.site || 'default', options.client ?? (process.platform === 'linux' ? 'dot' : null));
  const command = args.slice(0, 2).join(' '); let result;
  if (command === 'mcp serve') { await serve(client); return; }
  if (command === 'auth login' || command === 'access request') {
    let scopes = options.scopes?.split(/[ ,]+/).filter(Boolean);
    if (options.profile && scopes) throw new ClientError('invalid_input', '用途分級與個別 scopes 請擇一。');
    if (command === 'access request' && !scopes && !options.profile) scopes = (await client.call('get_policy')).desired_scopes;
    result = await (options['device-code'] || process.platform === 'linux' ? deviceLogin : login)(client, { url: options.url, scopes, profile: options.profile, newConnection: !!options.new, openBrowser: !options['no-browser'] });
  } else if (command === 'auth logout' || command === 'auth forget-device') result = await client.logout(command.endsWith('forget-device'));
  else if (command === 'auth status') result = { status: 'authenticated', client: client.namespace || 'unspecified', site: client.alias, policy: await client.call('get_policy') };
  else if (command === 'tools list') result = (await client.rpc({ jsonrpc: '2.0', id: 1, method: 'tools/list', params: {} })).result;
  else if (command === 'media upload') {
    if (!options.file) throw new ClientError('invalid_input', '缺少 --file。');
    const id = options['request-id'] || randomUUID();
    process.stderr.write('上傳 request-id: ' + id + '\n');
    result = await uploadFile(client, options.file, id);
  }
  else if (args[0] === 'code') {
    const mapping = { pull: 'create_code_workspace', show: 'read_code_workspace', propose: 'patch_code_workspace', validate: 'validate_code', preview: 'preview_code', progress: 'read_code_preview', cancel: 'cancel_code_preview', deploy: 'deploy_code', rollback: 'rollback_code', package: 'package_code', scaffold: 'scaffold_code' };
    const tool = mapping[args[1]]; if (!tool) throw new ClientError('invalid_input', '未知程式工作區指令。');
    const input = options.input ? JSON.parse(await readFile(options.input, 'utf8')) : {};
    if (!input || Array.isArray(input) || typeof input !== 'object') throw new ClientError('invalid_input', '輸入檔必須是 JSON 物件。');
    if (args[1] === 'pull') input.target = options.target || input.target;
    else if (args[1] === 'cancel') {
      input.preview_id = options.preview || input.preview_id;
      if (!input.preview_id) throw new ClientError('invalid_input', '缺少 --preview。');
    } else if (args[1] === 'rollback') {
      input.deployment_id = options.deployment || input.deployment_id;
      if (!input.deployment_id) throw new ClientError('invalid_input', '缺少 --deployment。');
      input.revision = options.revision || input.revision || (await client.call('read_deployment', { deployment_id: input.deployment_id })).revision;
    } else if (args[1] !== 'scaffold') {
      input.workspace_id = options.workspace || options.change || input.workspace_id;
      if (!input.workspace_id) throw new ClientError('invalid_input', '缺少 --workspace。');
      if (args[1] === 'show') { if (options.file) input.file = options.file; }
      else if (args[1] === 'progress') { if (options.preview) input.preview_id = options.preview; }
      else input.revision = options.revision || input.revision || (await client.call('read_code_workspace', { workspace_id: input.workspace_id })).revision;
    }
    if (args[1] === 'deploy') {
      input.validation_id = options.validation || input.validation_id; input.preview_id = options.preview || input.preview_id;
      if (!input.validation_id || !input.preview_id) throw new ClientError('invalid_input', '部署需指定同一工作包的 --validation 與 --preview 收據。');
    }
    if (!['show', 'progress'].includes(args[1])) input.request_id = options['request-id'] || input.request_id || randomUUID();
    result = await client.call(tool, input);
    if (input.request_id) result = { ...result, request_id: input.request_id };
  }
  else {
    const mapping = { 'access list': 'access_catalog', 'plugins list': 'list_plugins', 'themes list': 'list_themes', 'site inspect': 'inspect_site', health: 'get_site_health', 'cron list': 'list_cron', 'integrations list': 'discover_integrations', 'operations status': 'get_operation' };
    const name = args[0] === 'call' ? args[1] : mapping[command] || mapping[args[0]];
    if (!name) throw new ClientError('invalid_input', '未知指令，請使用 --help。');
    let input = options.input ? JSON.parse(await readFile(options.input, 'utf8')) : {};
    if (command === 'operations status') input = { operation_id: args[2] };
    if (!input || Array.isArray(input) || typeof input !== 'object') throw new ClientError('invalid_input', '輸入檔必須是 JSON 物件。');
    result = await client.call(name, input);
  }
  process.stdout.write(JSON.stringify({ schema_version: 1, ...result }, null, 2) + '\n');
  process.exitCode = EXIT[result?.status] ?? (['executing', 'unknown'].includes(result?.status) ? 5 : 0);
}
if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
  main().catch(e => {
    process.stderr.write(JSON.stringify({ schema_version: 1, status: e.status || 'client_error', message: e instanceof ClientError ? e.message : '命令未完成；請檢查輸入、登入與本機環境。', ...(e.extra || {}) }) + '\n');
    process.exitCode = EXIT[e.status] ?? 1;
  });
}
