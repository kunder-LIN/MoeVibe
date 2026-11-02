import { createHash } from 'node:crypto';
import { ClientError } from './vault.mjs';

export const WRITES = new Set(["create_draft", "update_draft", "trash_draft", "create_admin_session", "revoke_admin_session", "create_content", "update_content_draft", "update_published_content", "publish_content", "unpublish_content", "restore_content", "delete_content_revision", "trash_content", "delete_content", "begin_media_upload", "append_media_upload", "cancel_media_upload", "upload_media", "update_media_metadata", "transform_media", "replace_media", "delete_media", "write_term", "assign_terms", "delete_term", "write_menu", "write_menu_item", "set_menu_location", "moderate_comment", "delete_comment", "write_seo", "set_indexing", "write_basic_settings", "write_structural_settings", "install_plugin", "update_plugin", "delete_plugin", "install_theme", "update_theme", "delete_theme", "activate_plugin", "deactivate_plugin", "switch_theme", "write_plugin_settings", "write_theme_draft", "preview_theme_draft", "publish_theme_draft", "write_builder_content", "create_code_workspace", "trash_code_workspace", "restore_code_workspace", "patch_code_workspace", "scaffold_code", "prepare_vendor_patch", "validate_code", "build_code", "preview_code", "cancel_code_preview", "deploy_code", "archive_plugin", "restore_archived_plugin", "reconcile_plugin_archive", "begin_plugin_package_upload", "append_plugin_package_upload", "cancel_plugin_package_upload", "finish_plugin_package_upload", "update_plugin_from_package", "update_bridge_from_package", "purge_plugin_archive", "rollback_code", "package_code", "stage_snippet", "create_user", "update_user", "change_user_role", "delete_user", "request_privacy_export", "request_privacy_erase", "purge_cache", "run_cron_event", "manage_cron_event", "update_core", "finish_core_update", "create_backup", "restore_backup", "toggle_maintenance", "write_contact_form", "write_avada_content", "write_integration", "write_product", "update_order_status", "request_refund", "apply_migration", "create_batch", "cancel_job"]);
const READS = new Set(["site_info", "get_policy", "get_operation", "list_content", "get_content", "list_media", "access_catalog", "inspect_site", "list_plugins", "list_themes", "get_site_health", "list_cron", "discover_integrations", "read_admin_session", "inspect_frontend", "search_public_content", "read_public_content", "search_drafts_content", "read_drafts_content", "search_private_content", "read_private_content", "list_content_revisions", "list_library", "read_media", "read_media_upload", "list_terms", "read_term", "list_menus", "read_menu", "list_comments", "read_comment", "read_seo", "read_settings", "prepare_plugin_package", "prepare_theme_package", "read_package_state", "list_source", "read_source", "search_source", "read_code_workspace", "list_code_workspaces", "read_code_diff", "read_code_preview", "read_plugin_archive_target", "list_plugin_archives", "read_plugin_archive", "read_plugin_package_upload", "read_uploaded_plugin_package", "read_plugin_update", "read_deployment", "list_users", "read_user", "read_user_personal", "read_cron_event", "prepare_core_package", "read_core_update", "read_backup", "read_integration", "read_contact_forms", "read_avada_content", "read_products", "read_orders", "read_report", "preview_migration", "read_job"]);
export function siteURL(value) {
  let url; try { url = new URL(value); } catch { throw new ClientError('invalid_input', '請提供完整的 HTTPS /mcp 網址。'); }
  if (url.protocol !== 'https:' || url.username || url.password || url.search || url.hash || !url.pathname.endsWith('/mcp')) throw new ClientError('invalid_input', '網址須為 HTTPS /mcp，不能含帳密、查詢或片段。');
  return url.href;
}
export function endpoint(site, action) { return siteURL(site.url).slice(0, -4) + '/moevibe/oauth/' + action; }
export async function request(url, options = {}) {
  let response;
  try { response = await fetch(url, { ...options, redirect: 'error', signal: AbortSignal.timeout(25000) }); }
  catch { throw new ClientError('network_error', '連線未能確認完成；寫入請先查操作狀態。'); }
  const reader = response.body?.getReader(); let size = 0, chunks = [];
  if (reader) {
    try {
      for (;;) {
        const { value, done } = await reader.read(); if (done) break;
        size += value.length;
        if (size > 2 * 1024 * 1024) { await reader.cancel(); throw new Error(); }
        chunks.push(value);
      }
    } catch { throw new ClientError('network_error', '回應中斷或超過大小限制。'); }
  }
  let data;
  try { data = size ? JSON.parse(Buffer.concat(chunks).toString('utf8')) : null; }
  catch { throw new ClientError('invalid_response', '伺服器未返回有效的 JSON。'); }
  return { status: response.status, data };
}
export function tokensInto(site, token) {
  if (!token || token.token_type?.toLowerCase() !== 'bearer' || typeof token.access_token !== 'string' || typeof token.refresh_token !== 'string' || !Number.isFinite(token.expires_in) || token.expires_in <= 0 || token.expires_in > 86400) throw new ClientError('invalid_response', '登入回應不完整。');
  site.access_token = token.access_token; site.refresh_token = token.refresh_token;
  site.expires_at = Date.now() + token.expires_in * 1000; site.status = 'active';
  site.refresh_retry_window = Number.isInteger(token.moevibe_refresh_retry_window) ? Math.max(0, Math.min(120, token.moevibe_refresh_retry_window)) : 0;
  delete site.refresh_started_at;
}
export async function rawRPC(site, message) {
  return request(site.url, { method: 'POST', headers: { Authorization: 'Bearer ' + site.access_token, 'Content-Type': 'application/json', Accept: 'application/json, text/event-stream', 'MCP-Protocol-Version': '2025-11-25' }, body: JSON.stringify(message) });
}
export function toolValue(result) {
  if (!result?.result || result.result.isError) throw new ClientError('denied', '伺服器拒絕操作或結果待確認。');
  try { return JSON.parse(result.result.content[0].text); } catch { throw new ClientError('invalid_response', '工具回應格式不符。'); }
}
// Binds newly issued credentials to their connection. Tokens are already saved, so a transient failure only defers this.
export async function confirm(site, save) {
  try {
    const response = await rawRPC(site, { jsonrpc: '2.0', id: 1, method: 'tools/call', params: { name: 'get_policy', arguments: {} } });
    if (response.status === 401) throw new ClientError('temporarily_unavailable', '新憑證已保存，但網站尚未接受；請稍後再試或查看連線診斷。');
    if (response.status !== 200) throw new ClientError('server_error', '新憑證已保存，但尚未完成驗證；請稍後再試。');
    const policy = toolValue(response.data);
    if (site.connection_id && site.connection_id !== policy.connection_id) throw new ClientError('connection_mismatch', '重新授權的連線識別不一致。');
    site.connection_id = policy.connection_id; site.scopes = policy.scopes; site.journal ??= {}; delete site.unverified;
  } catch (error) {
    // Only a foreign connection discards tokens here; HTTP rejection alone does not prove grant revocation.
    if (error.status === 'connection_mismatch') { site.status = 'reauth_required'; delete site.access_token; delete site.refresh_token; }
    await save(); throw error;
  }
  await save();
}
export class MoeVibeClient {
  constructor(vault, alias, namespace = null) {
    if (!/^[a-zA-Z0-9_-]{1,64}$/.test(alias) || Object.hasOwn(Object.prototype, alias)) throw new ClientError('invalid_input', '站台別名限英數字、底線及連字號，不能使用系統保留名稱。');
    if (namespace !== null && (!/^[a-z][a-z0-9_-]{0,31}$/.test(namespace) || namespace === 'default' || Object.hasOwn(Object.prototype, namespace))) throw new ClientError('invalid_input', '客戶端代號限小寫英數字、底線及連字號，最長 32 字，不能使用 default 或系統保留名稱。');
    this.vault = vault; this.alias = alias; this.namespace = namespace;
    this.clientName = namespace === null ? 'MoeVibe CLI + local MCP' : ({ codex: 'Codex', claude: 'Claude Code', dot: 'ChatGPT DOT' }[namespace] || namespace) + ' · MoeVibe CLI + local MCP';
  }
  sites(state) {
    if (this.namespace === null) return state.sites;
    state.clients ??= {};
    if (typeof state.clients !== 'object' || Array.isArray(state.clients)) throw new ClientError('vault_unavailable', '客戶端憑證格式無法辨識。');
    if (!Object.hasOwn(state.clients, this.namespace)) state.clients[this.namespace] = { sites: {} };
    const sites = state.clients[this.namespace]?.sites;
    if (!sites || typeof sites !== 'object' || Array.isArray(sites)) throw new ClientError('vault_unavailable', '客戶端憑證格式無法辨識。');
    return sites;
  }
  async withConnection(callback) {
    return this.vault.connection ? this.vault.connection((this.namespace || 'default') + ':' + this.alias, callback) : callback();
  }
  async session(callback) {
    const execute = async () => {
      const identity = value => JSON.stringify(value && Object.fromEntries(Object.entries(value).filter(([key]) => key !== 'journal').sort(([a], [b]) => a.localeCompare(b))));
      const initial = await this.vault.run(async state => structuredClone(this.sites(state)[this.alias]));
      let expected = identity(initial);
      const session = { site: initial, save: async () => this.vault.run(async (state, persist) => {
        const sites = this.sites(state), fresh = sites[this.alias];
        if (identity(fresh) !== expected) throw new ClientError('login_conflict', '這個登入已由另一個程序變更；沒有覆蓋較新的憑證。');
        if (session.site == null) delete sites[this.alias];
        else {
          const next = structuredClone(session.site);
          if (fresh?.connection_id === next.connection_id && next.access_token && fresh?.journal) next.journal = fresh.journal;
          sites[this.alias] = next;
        }
        await persist(); expected = identity(sites[this.alias]);
      }) };
      return callback(session);
    };
    // Native vaults coordinate only this client/site across processes. Test
    // adapters may omit connection(); durable CAS still prevents stale saves.
    return this.withConnection(execute);
  }
  async refresh(site, save, force = false) {
    if (site.status === 'logged_out') throw new ClientError('not_authenticated', '此站台已登出。');
    if (!['active', 'refresh_uncertain'].includes(site.status)) throw new ClientError(site.status || 'not_authenticated', '這個登入目前停用，請檢查授權狀態。');
    siteURL(site.url);
    if (site.status === 'active' && !force && site.expires_at > Date.now() + 30000) return;
    const wasUncertain = site.status === 'refresh_uncertain';
    if (!wasUncertain && site.refresh_retry_window === undefined) {
      const issuer = site.url.slice(0, -4);
      const discovered = await request(issuer + '/.well-known/oauth-authorization-server');
      if (discovered.status !== 200 || discovered.data?.issuer !== issuer || discovered.data.token_endpoint !== endpoint(site, 'token')) throw new ClientError('temporarily_unavailable', '無法確認續期服務；登入仍保留，請稍後再試。');
      site.refresh_retry_window = Number.isInteger(discovered.data.moevibe_refresh_retry_window) ? Math.max(0, Math.min(120, discovered.data.moevibe_refresh_retry_window)) : 0;
    }
    const recoverable = () => site.refresh_retry_window > 10 && Number.isFinite(site.refresh_started_at) && Date.now() < site.refresh_started_at + (site.refresh_retry_window - 10) * 1000;
    if (wasUncertain && !recoverable()) throw new ClientError('refresh_uncertain', '上次續期結果不明且已超過安全恢復時間；登入資料已保留，請查網站連線診斷後再重新授權。');
    if (!wasUncertain) { site.status = 'refresh_uncertain'; site.refresh_started_at = Date.now(); await save(); }
    const body = new URLSearchParams({ grant_type: 'refresh_token', client_id: site.client_id, resource: site.url, refresh_token: site.refresh_token });
    for (let attempt = 0; attempt < 2; attempt++) {
      let result;
      try {
        result = await request(endpoint(site, 'token'), { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body });
        if (result.status === 200) { tokensInto(site, result.data); await save(); return; }
      } catch (error) {
        // Never resend after successful token replacement or a local persistence failure.
        if (site.status === 'active' || !['network_error', 'invalid_response'].includes(error.status)) throw error;
        if (attempt === 0 && recoverable()) continue;
        throw new ClientError('temporarily_unavailable', '續期回應暫時無法確認；憑證已保留，請稍後再試。');
      }
      // Only an explicit OAuth rejection invalidates local credentials. Proxy/5xx failures do not.
      if ([400, 401].includes(result.status) && ['invalid_grant', 'invalid_client', 'access_denied'].includes(result.data?.error)) {
        site.status = 'reauth_required'; delete site.access_token; delete site.refresh_token; delete site.refresh_started_at;
        await save(); throw new ClientError('reauth_required', '網站已確認原授權無法使用；請重新授權。');
      }
      if ([429, 503].includes(result.status) && result.data?.executed === false && ['temporarily_unavailable', 'mcp_unavailable'].includes(result.data?.error)) {
        if (!wasUncertain && attempt === 0) { site.status = 'active'; delete site.refresh_started_at; await save(); }
        throw new ClientError('temporarily_unavailable', '網站暫時忙碌；登入仍保留，請稍後再試。');
      }
      if (attempt === 0 && result.status >= 500 && recoverable()) continue;
      throw new ClientError('temporarily_unavailable', '續期服務暫時失敗；憑證已保留，請稍後再試。');
    }
  }
  async rpc(message) {
    if (message.method === 'tools/call' && !WRITES.has(message.params?.name) && !READS.has(message.params?.name)) {
      throw new ClientError('unsupported', '這個 CLI 版本尚未支援該工具；請更新對應版本，不能使用未分類的操作。');
    }
    const prepared = await this.session(async session => {
      const site = session.site, save = session.save;
      if (!site) throw new ClientError('not_authenticated', '尚未登入此客戶端與站台；請核對 --client 與 --site。');
      await this.refresh(site, save);
      // Write journal IDs depend on connection_id, so finish a deferred verification first.
      if (site.unverified) await confirm(site, save);
      const tool = message.method === 'tools/call' ? message.params?.name : null;
      const args = message.params?.arguments || {}; const write = WRITES.has(tool);
      let requestId, operationId, readback = false;
      if (write) {
        requestId = args.request_id;
        if (typeof requestId !== 'string' || !/^[A-Za-z0-9._:-]{8,80}$/.test(requestId)) throw new ClientError('invalid_input', '寫入必須提供固定且有效的 request_id。');
        operationId = 'op_' + createHash('sha256').update(site.connection_id + '\\0' + requestId).digest('hex');
        const sorted = Object.fromEntries(Object.entries(args).sort(([a], [b]) => a.localeCompare(b)));
        const hash = createHash('sha256').update(JSON.stringify([tool, sorted])).digest('hex');
        await this.vault.run(async (state, persist) => {
          const fresh = this.sites(state)[this.alias];
          if (!fresh || fresh.connection_id !== site.connection_id || fresh.access_token !== site.access_token || fresh.status !== 'active') throw new ClientError('login_conflict', '登入已變更；尚未送出寫入。');
          fresh.journal ??= {};
          const old = Object.hasOwn(fresh.journal, requestId) ? fresh.journal[requestId] : null;
          if (old && old.hash !== hash) throw new ClientError('invalid_input', '這個 request_id 已用於不同內容。');
          if (old) { operationId = old.operation_id; readback = true; return; }
          if (Object.keys(fresh.journal).length >= 10000) throw new ClientError('journal_full', '本機寫入紀錄已達上限，請保留紀錄並聯絡維護者。');
          Object.defineProperty(fresh.journal, requestId, { value: { hash, operation_id: operationId, status: 'unknown', created_at: new Date().toISOString() }, enumerable: true, writable: true, configurable: true }); await persist();
        });
      }
      return { site: structuredClone(site), write, requestId, operationId, readback };
    });
    const { site, write, requestId, operationId, readback } = prepared;
    if (readback) {
      const result = await rawRPC(site, { jsonrpc: '2.0', id: message.id, method: 'tools/call', params: { name: 'get_operation', arguments: { operation_id: operationId } } });
      if (result.status === 200 && !result.data?.result?.isError) return result.data;
      throw new ClientError('unknown', '原操作尚無可確認結果；沒有重新提交寫入。', { operation_id: operationId });
    }
      let result;
      try { result = await rawRPC(site, message); }
      catch (error) { if (write) throw new ClientError('unknown', '寫入結果未知；下次同一 request_id 只會讀回操作狀態。', { operation_id: operationId }); throw error; }
      if (result.status === 401 && result.data?.error === 'invalid_token' && (!write || result.data.executed === false)) {
        const refreshed = await this.session(async session => {
          const fresh = session.site;
          if (!fresh || fresh.connection_id !== site.connection_id) throw new ClientError('login_conflict', '連線已變更；本次操作未重送。');
          // A concurrent login/refresh may already have replaced the rejected token.
          await this.refresh(fresh, session.save, fresh.access_token === site.access_token);
          return structuredClone(fresh);
        });
        try { result = await rawRPC(refreshed, message); }
        catch (error) { if (write) throw new ClientError('unknown', '寫入結果未知；請用原 request_id 查回操作。', { operation_id: operationId }); throw error; }
      }
      if ([401, 403].includes(result.status)) {
        await this.withConnection(() => this.vault.run(async (state, save) => {
          const fresh = this.sites(state)[this.alias];
          // An old in-flight rejection must never invalidate a newer login.
          if (!fresh || fresh.status !== 'active' || fresh.access_token !== site.access_token || fresh.connection_id !== site.connection_id) return;
          if (write && (result.status === 403 || result.data?.executed === false) && fresh.journal?.[requestId]?.operation_id === operationId) delete fresh.journal[requestId];
          await save();
        }));
        throw new ClientError(result.status === 401 ? (write ? 'unknown' : 'temporarily_unavailable') : 'insufficient_scope', result.status === 401 ? '網站暫時拒絕存取；登入資料已保留，請查看連線診斷。' : '需要本人增加授權；請使用 access request。', { required_scope: result.data?.required_scope, ...(write ? { operation_id: operationId } : {}) });
      }
      if (result.status >= 400) throw new ClientError(write ? 'unknown' : 'server_error', '伺服器未確認完成。', write ? { operation_id: operationId } : {});
      if (write && result.data?.result?.isError) {
        throw new ClientError('unknown', '伺服器未確認寫入；請先查詢操作狀態。', { operation_id: operationId });
      }
      return result.data;
  }
  async call(name, args = {}) { return toolValue(await this.rpc({ jsonrpc: '2.0', id: 1, method: 'tools/call', params: { name, arguments: args } })); }
  async logout(forget = false) {
    return this.session(async session => {
      const site = session.site, save = session.save; if (!site) return { status: 'not_authenticated' };
      if (forget) { session.site = null; await save(); return { status: 'device_forgotten', remote_revoked: false }; }
      let confirmed = false;
      try {
        await this.refresh(site, save);
        site.status = 'revocation_unconfirmed'; await save();
        confirmed = (await request(endpoint(site, 'revoke'), { method: 'POST', headers: { Authorization: 'Bearer ' + site.access_token, 'Content-Type': 'application/json' }, body: '{}' })).data?.status === 'revoked';
      } catch { /* Local logout always completes, remote state is reported honestly. */ }
      const adminURL = site.url.slice(0, -4) + '/wp-admin/admin.php?page=moeart-site-bridge&tab=connections';
      session.site = { url: site.url, client_id: site.client_id, redirect_uri: site.redirect_uri, ...(site.device_client ? { device_client: true } : {}), ...(!confirmed && site.connection_id ? { connection_id: site.connection_id } : {}), status: confirmed ? 'logged_out' : 'revocation_unconfirmed' }; await save();
      return { status: confirmed ? 'logged_out' : 'revocation_unconfirmed', remote_revoked: confirmed, ...(confirmed ? {} : { admin_url: adminURL }) };
    });
  }
}
