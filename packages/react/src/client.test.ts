import { describe, it, expect, vi } from 'vitest';
import { createSiteBridgeClient, SiteBridgeError } from './client.js';
const ok = (value: unknown) => new Response(JSON.stringify(value), { status: 200 });
describe('same-origin client', () => {
  it('sends cookie credentials and CSRF, never Authorization', async () => {
    const fetcher = vi.fn().mockResolvedValueOnce(ok({authenticated:true,csrfToken:'test-csrf'})).mockResolvedValueOnce(ok({id:1}));
    const client = createSiteBridgeClient({fetch:fetcher});
    await client.session(); await client.createDraft({type:'post',title:'草稿',content:'內容'});
    const init = fetcher.mock.calls[1][1];
    expect(init.credentials).toBe('same-origin'); expect(init.headers['X-CSRF-Token']).toBe('test-csrf'); expect(init.headers.Authorization).toBeUndefined(); expect(fetcher.mock.calls[1][0]).toBe('/api/drafts');
  });
  it('propagates cancellation', async () => {
    const fetcher = vi.fn((_url, init) => new Promise<Response>((_resolve, reject) => { init.signal.addEventListener('abort', () => reject(new DOMException('Aborted','AbortError'))); }));
    const controller = new AbortController(); const promise = createSiteBridgeClient({fetch:fetcher as typeof fetch}).media(controller.signal); controller.abort();
    await expect(promise).rejects.toHaveProperty('name','AbortError');
  });
  it('invalidates auth and preserves server error', async () => {
    const onUnauthorized = vi.fn(); const client = createSiteBridgeClient({fetch:vi.fn().mockResolvedValue(new Response(JSON.stringify({error:{code:'UNAUTHENTICATED',message:'Session expired'}}),{status:401})),onUnauthorized});
    await expect(client.site()).rejects.toEqual(new SiteBridgeError('UNAUTHENTICATED','Session expired',401)); expect(onUnauthorized).toHaveBeenCalledOnce();
  });
  it('rejects cross-origin and ambiguous base paths', () => {
    for (const basePath of ['https://evil.test','//evil.test','/\\evil.test','/api?x=']) expect(() => createSiteBridgeClient({basePath})).toThrow();
  });
});
