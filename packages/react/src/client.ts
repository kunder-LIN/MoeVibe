/** A same-origin BFF client. Never pass WordPress application passwords or MCP bearer tokens to a browser. */
export interface Site { id: string; name: string; url: string }
export interface Session { authenticated: boolean; csrfToken?: string; site?: Site; scopes?: string[] }
export interface Content { id: number; type: 'post' | 'page'; status: string; title: string; content?: string; excerpt?: string; url?: string; modified_gmt?: string }
export interface ListResult<T> { items: T[]; total: number; page: number; per_page: number }
export interface Media { id: number; title: string; url?: string; mimeType?: string; alt?: string }
export interface DraftInput { type: 'post' | 'page'; title: string; content: string; excerpt?: string }
export type ApprovalMode = 'ask' | 'auto' | 'full';
export interface Policy { subject: string; siteId: string; scopes: string[]; mode: ApprovalMode; importantDeletionRequiresApproval: true }
export interface Operation { id: string; subject: string; siteId: string; action: string; status: string; fingerprint: string; reason: string; target: { id?: number; title: string; type: string }; createdAt: string; expiresAt: string; input?: Record<string, unknown>; before?: Content; result?: unknown; error?: { code: string; message: string } }
export interface ApprovalPending { approvalRequired: true; reviewUrl?: string; operation: Operation }
export function isApprovalPending(value: unknown): value is ApprovalPending { return !!value && typeof value === 'object' && 'approvalRequired' in value && value.approvalRequired === true; }
export class SiteBridgeError extends Error {
  constructor(public code: string, message: string, public status: number) { super(message); this.name = 'SiteBridgeError'; }
}
export interface ClientOptions { basePath?: string; fetch?: typeof fetch; onUnauthorized?: () => void }
export function createSiteBridgeClient(options: ClientOptions = {}) {
  const base = options.basePath ?? '/api';
  if (!base.startsWith('/') || base.startsWith('//') || /[?#\\]/.test(base)) throw new Error('basePath must be a same-origin absolute path');
  let csrfToken: string | undefined;
  const fetcher = options.fetch ?? globalThis.fetch.bind(globalThis);
  async function request<T>(path: string, method = 'GET', body?: unknown, signal?: AbortSignal): Promise<T> {
    const headers: Record<string, string> = { Accept: 'application/json' };
    if (body !== undefined) headers['Content-Type'] = 'application/json';
    if (method !== 'GET' && csrfToken) headers['X-CSRF-Token'] = csrfToken;
    const response = await fetcher(`${base.replace(/\/$/, '')}${path}`, { method, credentials: 'same-origin', redirect: 'error', cache: 'no-store', headers, signal, ...(body === undefined ? {} : { body: JSON.stringify(body) }) });
    const data = response.status === 204 ? undefined : await response.json().catch(() => undefined);
    signal?.throwIfAborted();
    if (!response.ok) {
      if (response.status === 401) { csrfToken = undefined; options.onUnauthorized?.(); }
      throw new SiteBridgeError(data?.error?.code ?? 'REQUEST_FAILED', data?.error?.message ?? `Request failed (${response.status})`, response.status);
    }
    return data as T;
  }
  return {
    async session(signal?: AbortSignal) { const session = await request<Session>('/session', 'GET', undefined, signal); csrfToken = session.csrfToken; return session; },
    async devSession(siteId = 'demo', signal?: AbortSignal) { const session = await request<Session>('/dev-session', 'POST', { siteId }, signal); csrfToken = session.csrfToken; return session; },
    async logout(signal?: AbortSignal) { await request<void>('/session', 'DELETE', undefined, signal); csrfToken = undefined; },
    site: (signal?: AbortSignal) => request<Site>('/site', 'GET', undefined, signal),
    content: (type: 'post' | 'page', status: 'draft' | 'publish' = 'draft', signal?: AbortSignal) => request<ListResult<Content>>(`/content?${new URLSearchParams({ type, status })}`, 'GET', undefined, signal),
    getContent: (id: number, signal?: AbortSignal) => request<Content>(`/content/${encodeURIComponent(id)}`, 'GET', undefined, signal),
    createDraft: (input: DraftInput, signal?: AbortSignal) => request<Content | ApprovalPending>('/drafts', 'POST', input, signal),
    updateDraft: (id: number, input: Partial<Omit<DraftInput, 'type'>>, signal?: AbortSignal) => request<Content | ApprovalPending>(`/drafts/${encodeURIComponent(id)}`, 'PATCH', input, signal),
    trashDraft: (id: number, signal?: AbortSignal) => request<ApprovalPending>(`/drafts/${encodeURIComponent(id)}/trash`, 'POST', {}, signal),
    policy: (signal?: AbortSignal) => request<Policy>('/policy', 'GET', undefined, signal),
    operation: (id: string, signal?: AbortSignal) => request<Operation>(`/operations/${encodeURIComponent(id)}`, 'GET', undefined, signal),
    media: (signal?: AbortSignal) => request<ListResult<Media>>('/media', 'GET', undefined, signal),
  };
}
export type SiteBridgeClient = ReturnType<typeof createSiteBridgeClient>;

/** Independent local owner session; never shares MCP credentials or agent session CSRF. */
export function createOwnerClient(fetcher: typeof fetch = globalThis.fetch.bind(globalThis)) {
  let csrf: string | undefined;
  async function request<T>(path: string, method = 'GET', body?: unknown): Promise<T> {
    const res = await fetcher(`/api/owner${path}`, { method, credentials: 'same-origin', redirect: 'error', cache: 'no-store',
      headers: { Accept: 'application/json', ...(body === undefined ? {} : { 'Content-Type': 'application/json' }), ...(method !== 'GET' && csrf ? { 'X-CSRF-Token': csrf } : {}) },
      ...(body === undefined ? {} : { body: JSON.stringify(body) }) });
    const data = await res.json();
    if (!res.ok) { if (res.status === 401) csrf = undefined; throw new SiteBridgeError(data?.error?.code ?? 'REQUEST_FAILED', data?.error?.message ?? 'Owner request failed', res.status); }
    return data;
  }
  type OwnerSession = { authenticated: boolean; configured: boolean; csrfToken?: string };
  return {
    async session() { const s = await request<OwnerSession>('/session'); csrf = s.csrfToken; return s; },
    async login(key: string) { const s = await request<OwnerSession>('/session', 'POST', { key }); csrf = s.csrfToken; return s; },
    async logout() { await request('/session', 'DELETE'); csrf = undefined; },
    policies: () => request<{ items: Policy[] }>('/policies'),
    setMode: (p: Policy, mode: ApprovalMode) => request<{ items: Policy[] }>('/policies', 'PATCH', { subject: p.subject, siteId: p.siteId, mode }),
    operations: () => request<{ items: Operation[] }>('/operations'),
    operation: (id: string) => request<Operation>(`/operations/${encodeURIComponent(id)}`),
    decide: (op: Operation, decision: 'approve' | 'deny') => request<Operation>(`/operations/${encodeURIComponent(op.id)}/decision`, 'POST', { decision, fingerprint: op.fingerprint }),
  };
}
