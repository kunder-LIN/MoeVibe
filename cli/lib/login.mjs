import { createServer } from 'node:http';
import { randomBytes, createHash, timingSafeEqual } from 'node:crypto';
import { spawn } from 'node:child_process';
import { ClientError } from './vault.mjs';
import { endpoint, request, siteURL, tokensInto, confirm } from './client.mjs';

// A Map, not an object literal: inherited names such as toString must never match a reason.
const INACTIVE_REASONS = new Map([['connection_revoked', '原連線已撤銷'], ['connection_expired', '原連線已到期']]);

export async function login(client, { url, scopes = ['read'], profile, newConnection = false, openBrowser = true, signal, onURL = u => process.stderr.write('請在瀏覽器完成授權：\n' + u + '\n') } = {}) {
  if (signal?.aborted) throw new ClientError('cancelled', '已取消這次連線授權；原本的登入保留。');
  if (!Array.isArray(scopes) || !scopes.every(s => /^[a-z][a-z0-9:_-]{0,63}$/.test(s))) throw new ClientError('invalid_input', '權限名稱不符格式。');
  const blocked = record => newConnection && ['active', 'refresh_uncertain', 'revocation_unconfirmed'].includes(record?.status);
  const refusal = record => new ClientError('invalid_input', record?.status === 'active'
    ? '本機記錄這個客戶端與站台仍有有效登入；--new 不會覆蓋它。若網站已撤銷或到期，請先以相同 --client／--site 執行 auth status，狀態更新後再執行 auth login --new。'
    : '這個客戶端與站台已有尚待確認的登入。請先確認並撤銷舊連線，或使用另一個 --client／--site；--new 不會覆蓋它。若登出未確認撤銷，請到網站後台「連線與授權」確認該連線已失效，再執行 auth forget-device。');
  // Read a snapshot, then release the vault: waiting for browser consent must not lock out other clients.
  const saved = await client.vault.run(async state => {
    const record = client.sites(state)[client.alias];
    if (blocked(record)) throw refusal(record);
    return record ? structuredClone(record) : undefined;
  });
  const identity = record => JSON.stringify([record?.url, record?.client_id, record?.connection_id]);
  {
    const existing = newConnection ? null : saved;
    const resource = siteURL(url || saved?.url);
    if (saved?.url && saved.url !== resource) throw new ClientError('invalid_input', '這個別名已綁定其他站台；請選用另一別名。');
    const issuer = resource.slice(0, -4);
    const discovery = await request(issuer + '/.well-known/oauth-authorization-server');
    const metadata = discovery.data;
    if (discovery.status !== 200 || metadata?.issuer !== issuer || metadata.authorization_endpoint !== endpoint({ url: resource }, 'authorize') || metadata.token_endpoint !== endpoint({ url: resource }, 'token') || metadata.registration_endpoint !== endpoint({ url: resource }, 'register') || !metadata.code_challenge_methods_supported?.includes('S256')) throw new ClientError('invalid_response', '授權伺服器與這個 MoeVibe 網站不一致。');
    if (profile) {
      if (!['read-only', 'content', 'management', 'developer', 'full-access'].includes(profile)) throw new ClientError('invalid_input', '用途必須是 read-only、content、management、developer 或 full-access。');
      const selected = metadata.moevibe_permission_profiles?.find(p => p.id === profile);
      if (!selected || !Array.isArray(selected.scopes) || !selected.scopes.every(s => typeof s === 'string' && /^[a-z][a-z0-9:_-]{0,63}$/.test(s))) throw new ClientError('unsupported', '這個網站尚未提供該用途分級，請先更新網站端外掛。');
      scopes = selected.scopes;
    }
    scopes = [...new Set(['read', ...scopes])];
    if (scopes.some(s => !metadata.scopes_supported?.includes(s))) throw new ClientError('unsupported', '網站尚未支援其中一項要求的權限。');
    const verifier = randomBytes(48).toString('base64url'), oauthState = randomBytes(32).toString('base64url');
    const site = existing?.client_id ? { ...existing } : { url: resource };
    const callbackPath = '/moevibe/callback';
    let settle, rejectCallback, timer;
    const callback = new Promise((resolve, reject) => { settle = resolve; rejectCallback = reject; });
    // Handle rejection even if a callback arrives while setup is in progress.
    callback.catch(() => {});
    const cancel = () => rejectCallback(new ClientError('cancelled', '已取消這次連線授權；原本的登入保留。'));
    signal?.addEventListener('abort', cancel, { once: true });
    if (signal?.aborted) cancel();
    let expectedPort;
    const server = createServer((req, res) => {
      res.setHeader('Cache-Control', 'no-store'); res.setHeader('Content-Security-Policy', "default-src 'none'; frame-ancestors 'none'"); res.setHeader('Content-Type', 'text/plain; charset=utf-8');
      const incoming = new URL(req.url, 'http://127.0.0.1');
      const returned = incoming.searchParams.get('state') || '';
      if (req.method !== 'GET' || req.headers.host !== '127.0.0.1:' + expectedPort || incoming.pathname !== callbackPath || Buffer.byteLength(returned) !== Buffer.byteLength(oauthState) || !timingSafeEqual(Buffer.from(returned), Buffer.from(oauthState)) || incoming.searchParams.getAll('state').length !== 1) {
        res.writeHead(400); res.end('Callback rejected.'); return;
      }
      if (incoming.searchParams.get('error')) {
        // Only two fixed reasons are recognized; the site's text is never echoed and never changes local credentials.
        const reason = incoming.searchParams.get('error') === 'access_denied' ? INACTIVE_REASONS.get(incoming.searchParams.get('error_description')) : undefined;
        res.end('授權未完成。可以關閉此頁，回到剛才發起連線的應用程式查看結果。');
        rejectCallback(reason
          ? new ClientError('connection_inactive', reason + '。請先以相同 --client／--site 執行 auth status；確認已失效後再執行 auth login --new，並保留需要的 --profile。舊紀錄與草稿會保留在網站上。')
          : new ClientError('denied', '授權未完成（已取消或被網站拒絕）；本機登入未變更。'));
        return;
      }
      const code = incoming.searchParams.get('code');
      if (!code || code.length > 16384 || incoming.searchParams.getAll('code').length !== 1) { res.writeHead(400); res.end('Code missing.'); return; }
      res.end('授權已送回 MoeVibe。可以關閉此頁，回到 Codex 或剛才發起連線的應用程式確認結果。'); settle(code);
    });
    try {
      const port = site.redirect_uri ? Number(new URL(site.redirect_uri).port) : 0;
      await new Promise((resolve, reject) => { server.once('error', () => reject(new ClientError('callback_unavailable', '登入回傳埠無法開啟；請結束使用該埠的程序後再登入。'))); server.listen(port, '127.0.0.1', resolve); });
      expectedPort = server.address().port; site.redirect_uri = 'http://127.0.0.1:' + expectedPort + callbackPath;
      if (!site.client_id) {
        const registered = await request(metadata.registration_endpoint, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ client_name: client.clientName, redirect_uris: [site.redirect_uri], token_endpoint_auth_method: 'none', grant_types: ['authorization_code', 'refresh_token'], response_types: ['code'] }) });
        if (registered.status !== 201 || typeof registered.data?.client_id !== 'string') throw new ClientError('registration_failed', '網站無法註冊這個 CLI 客戶端。');
        site.client_id = registered.data.client_id;
      }
      const query = new URLSearchParams({ response_type: 'code', client_id: site.client_id, redirect_uri: site.redirect_uri, resource, scope: scopes.join(' '), state: oauthState, code_challenge_method: 'S256', code_challenge: createHash('sha256').update(verifier).digest('base64url') });
      if (site.connection_id) query.set('connection_id', site.connection_id);
      if (profile) query.set('moevibe_profile', profile);
      const authorizationURL = metadata.authorization_endpoint + '?' + query;
      timer = setTimeout(() => rejectCallback(new ClientError('login_timeout', '登入等待已逾時；原本的本機資料未變更。')), 300000);
      // The site refuses expired or revoked connection IDs before the consent page, so warn before the browser opens.
      if (site.connection_id && site.status === 'reauth_required') process.stderr.write('提示：沿用原連線重新授權。若原連線已過期或被撤銷，網站會拒絕此授權；請改用 auth login --new。\n');
      if (signal?.aborted) throw new ClientError('cancelled', '已取消這次連線授權；原本的登入保留。');
      await onURL(authorizationURL);
      if (openBrowser) {
        // URL contains no access/refresh credentials. Shell execution is never used for the URL.
        const browser = spawn('rundll32.exe', ['url.dll,FileProtocolHandler', authorizationURL], { windowsHide: true, stdio: 'ignore' }); browser.on('error', () => {});
      }
      const code = await callback;
      if (signal?.aborted) throw new ClientError('cancelled', '已取消這次連線授權；原本的登入保留。');
      return await client.session(async session => {
      const fresh = session.site, save = session.save;
      // Another process may have logged in or out meanwhile; never let this code overwrite that record.
      if (blocked(fresh)) throw refusal(fresh);
      if (identity(fresh) !== identity(saved)) throw new ClientError('login_conflict', '等待授權期間，這個客戶端與站台的本機登入已被其他程序變更；本次授權碼未使用，請重新登入。');
      // Rebase on the current record so tokens rotated by a concurrent refresh are kept.
      if (!newConnection && fresh) Object.assign(site, { ...fresh, client_id: site.client_id, redirect_uri: site.redirect_uri });
      // An authorization code is never resent. Previous tokens stay: a deferred upgrade keeps them valid until the
      // exchange succeeds, and the site rejects old-revision tokens without revoking the connection.
      session.site = { ...site, status: site.status || 'reauth_required' }; await save();
      const result = await request(metadata.token_endpoint, { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: new URLSearchParams({ grant_type: 'authorization_code', client_id: site.client_id, redirect_uri: site.redirect_uri, resource, code, code_verifier: verifier }) });
      if (result.status !== 200) throw new ClientError('reauth_required', '授權碼交換未成功；原本的本機登入未變更。請重新登入，勿重送同一授權碼。');
      tokensInto(site, result.data);
      // Save issued tokens before the first MCP call; losing them would strand the grant the owner just approved.
      site.unverified = true; session.site = site; await save();
      await confirm(site, save);
      return { status: 'authenticated', client: client.namespace || 'unspecified', site: client.alias, url: site.url, connection_id: site.connection_id, scopes: site.scopes, credential_storage: client.vault.storageDescription || 'injected test vault' };
      });
    } finally { clearTimeout(timer); signal?.removeEventListener('abort', cancel); server.closeAllConnections(); server.close(); }
  }
}
