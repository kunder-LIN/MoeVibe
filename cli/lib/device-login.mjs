import { randomUUID } from 'node:crypto';
import { setTimeout as delay } from 'node:timers/promises';
import { ClientError } from './vault.mjs';
import { endpoint, request, siteURL, tokensInto, confirm } from './client.mjs';

export const DEVICE_GRANT = 'urn:ietf:params:oauth:grant-type:device_code';
export async function deviceLogin(client, { url, scopes = ['read'], profile, newConnection = false, signal,
  onURL = () => {}, onDevice = value => process.stderr.write('請本人開啟 ' + value.verification_uri + '\n輸入短碼：' + value.user_code + '\n'),
  pause = ms => delay(ms, undefined, { signal }) } = {}) {
  const cancelled = () => { if (signal?.aborted) throw new ClientError('cancelled', '已取消裝置授權；網站短碼會到期，原登入保留。'); };
  cancelled();
  if (!Array.isArray(scopes) || !scopes.every(s => /^[a-z][a-z0-9:_-]{0,63}$/.test(s))) throw new ClientError('invalid_input', '權限名稱不符格式。');
  const saved = await client.vault.run(state => structuredClone(client.sites(state)[client.alias]));
  const resource = siteURL(url || saved?.url);
  if (saved?.url && saved.url !== resource) throw new ClientError('invalid_input', '別名已綁定其他網站。');
  if (newConnection && ['active', 'refresh_uncertain', 'revocation_unconfirmed'].includes(saved?.status)) throw new ClientError('login_conflict', '舊連線仍有效或結果待確認；不覆蓋登入。');
  if (saved?.device_pending?.uncertain || saved?.device_pending?.expires_at > Date.now()) throw new ClientError('login_conflict', '已有裝置授權待確認。請先查看原程序；換證結果不明時須到網站確認／撤銷，再明確清除本機紀錄。不要建立重複授權。');
  if (saved?.client_id && !saved.device_client && !newConnection) throw new ClientError('unsupported', '此登入使用回呼式客戶端。請用獨立的 dot 命名空間與站台別名建立裝置授權；不自動搬移舊連線。');
  const issuer = resource.slice(0, -4), discovery = await request(issuer + '/.well-known/oauth-authorization-server');
  const metadata = discovery.data;
  if (discovery.status !== 200 || metadata?.issuer !== issuer || metadata.device_authorization_endpoint !== endpoint({ url: resource }, 'device-authorization') || metadata.token_endpoint !== endpoint({ url: resource }, 'token') || metadata.registration_endpoint !== endpoint({ url: resource }, 'register') || !metadata.grant_types_supported?.includes(DEVICE_GRANT)) throw new ClientError('unsupported', '網站尚未提供相符的 device-code 授權。請先由站長審查並安裝配套候選版；不退回 127.0.0.1 登入。');
  if (profile) {
    if (!['read-only', 'content', 'management', 'developer', 'full-access'].includes(profile)) throw new ClientError('invalid_input', '用途分級不符。');
    scopes = metadata.moevibe_permission_profiles?.find(p => p.id === profile)?.scopes;
    if (!Array.isArray(scopes) || !scopes.every(s => typeof s === 'string' && /^[a-z][a-z0-9:_-]{0,63}$/.test(s))) throw new ClientError('unsupported', '網站用途分級格式不符。');
  }
  scopes = [...new Set(['read', ...scopes])];
  if (scopes.some(s => !metadata.scopes_supported?.includes(s))) throw new ClientError('unsupported', '網站不支援要求的權限。');
  const identity = record => JSON.stringify([record?.url, record?.client_id, record?.connection_id, record?.device_pending?.id]);
  const attempt = randomUUID();
  let polling = false;
  let site = newConnection ? { url: resource } : { ...saved, url: resource };
  if (!site.client_id) {
    const result = await request(metadata.registration_endpoint, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ client_name: client.clientName, redirect_uris: [endpoint(site, 'device')], token_endpoint_auth_method: 'none', grant_types: ['authorization_code', 'refresh_token'], response_types: ['code'], moevibe_device_flow: true }) });
    if (result.status !== 201 || typeof result.data?.client_id !== 'string' || result.data.moevibe_device_flow !== true) throw new ClientError('registration_failed', '網站無法註冊裝置客戶端。');
    site.client_id = result.data.client_id;
  }
  site.device_client = true;
  // Persist an attempt marker before starting the request; an uncertain reply must not cause duplicate grants.
  await client.session(async session => {
    if (identity(session.site) !== identity(saved)) throw new ClientError('login_conflict', '登入已被其他程序變更。');
    if (newConnection && ['active', 'refresh_uncertain', 'revocation_unconfirmed'].includes(session.site?.status)) throw new ClientError('login_conflict', '舊連線狀態已變更；不覆蓋登入。');
    site = { ...(newConnection ? site : { ...site, ...session.site, client_id: site.client_id }), device_client: true, status: (newConnection ? null : session.site?.status) || 'reauth_required', device_pending: { id: attempt, expires_at: Date.now() + 625000 } };
    session.site = site; await session.save();
  });
  try {
    cancelled();
    const body = { client_id: site.client_id, resource, scope: scopes.join(' ') };
    if (profile) body.moevibe_profile = profile;
    if (site.connection_id) body.connection_id = site.connection_id;
    const started = await request(metadata.device_authorization_endpoint, { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: new URLSearchParams(body) });
    const device = started.data;
    if (started.status !== 200 || typeof device?.device_code !== 'string' || !/^[A-Za-z0-9_-]{43}$/.test(device.device_code) || typeof device.user_code !== 'string' || !/^[BCDFGHJKLMNPQRSTVWXYZ23456789]{5}-[BCDFGHJKLMNPQRSTVWXYZ23456789]{5}$/.test(device.user_code) || device.verification_uri !== endpoint(site, 'device') || !Number.isInteger(device.expires_in) || device.expires_in <= 0 || device.expires_in > 600 || (device.interval !== undefined && (!Number.isInteger(device.interval) || device.interval < 1 || device.interval > 60))) throw new ClientError('invalid_response', '裝置授權回應無法確認；請保留原登入，等短碼到期再查。');
    const deadline = Date.now() + device.expires_in * 1000;
    await client.session(async session => {
      if (session.site?.device_pending?.id !== attempt) throw new ClientError('login_conflict', '登入已被其他程序變更。');
      session.site.device_pending.expires_at = deadline; await session.save();
    });
    let interval = device.interval ?? 5;
    const display = { verification_uri: device.verification_uri, user_code: device.user_code, expires_at: new Date(deadline).toISOString() };
    cancelled(); await onDevice(display); await onURL(device.verification_uri);
    polling = true;
    for (;;) {
      cancelled();
      if (Date.now() + interval * 1000 >= deadline) throw new ClientError('login_timeout', '裝置授權已到期；原登入保留。');
      try { await pause(interval * 1000); } catch (e) { cancelled(); throw e; }
      cancelled();
      // Network failure has an unknown issuance result. Stop rather than replay a possibly successful exchange.
      const result = await request(metadata.token_endpoint, { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: new URLSearchParams({ grant_type: DEVICE_GRANT, client_id: site.client_id, device_code: device.device_code, resource }) });
      if (result.status === 200) {
        return await client.session(async session => {
          if (session.site?.device_pending?.id !== attempt || session.site.client_id !== site.client_id) throw new ClientError('login_conflict', '授權期間登入已變更；不覆蓋其他連線。');
          const fresh = session.site; tokensInto(fresh, result.data); delete fresh.device_pending; fresh.unverified = true;
          await session.save(); await confirm(fresh, session.save);
          return { status: 'authenticated', client: client.namespace || 'unspecified', site: client.alias, url: resource, connection_id: fresh.connection_id, scopes: fresh.scopes, credential_storage: client.vault.storageDescription || 'injected test vault' };
        });
      }
      if (result.status === 400 && result.data?.error === 'authorization_pending') continue;
      if ([400, 429].includes(result.status) && result.data?.error === 'slow_down') { interval += 5; continue; }
      if (result.data?.error === 'access_denied') throw new ClientError('denied', '本人已拒絕裝置授權；原登入保留。');
      if (result.data?.error === 'expired_token') throw new ClientError('login_timeout', '裝置授權已到期；原登入保留。');
      throw new ClientError('login_uncertain', '裝置換證未能確認；不重送。請在網站檢查連線，保留原登入。');
    }
  } catch (error) {
    if (polling && ['network_error', 'invalid_response', 'login_uncertain'].includes(error.status)) {
      await client.session(async session => { if (session.site?.device_pending?.id === attempt) { session.site.device_pending.uncertain = true; await session.save(); } });
      throw new ClientError('login_uncertain', '裝置換證結果不明，已停止重試。請到網站確認／撤銷這次連線，再明確清除本機紀錄；不會自動另建授權。');
    }
    if (['denied', 'login_timeout', 'cancelled'].includes(error.status)) await client.session(async session => { if (session.site?.device_pending?.id === attempt) { delete session.site.device_pending; await session.save(); } });
    throw error;
  }
}
