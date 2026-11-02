// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { ApprovalPanel } from './ApprovalPanel';
const json = (value: unknown, status = 200) => new Response(JSON.stringify(value), { status });
const op = { id: 'test-operation', subject: 'agent', siteId: 'demo', action: 'trash_draft', status: 'pending', fingerprint: 'a'.repeat(64), reason: '重要刪除需要確認', target: { id: 2, title: 'Synthetic', type: 'post' }, expiresAt: '2099-01-01T00:00:00Z', input: { id: 2 }, before: { id: 2, title: 'Synthetic', content: '<script>never execute this</script>', excerpt: '' } };
afterEach(() => { cleanup(); vi.unstubAllGlobals(); });
describe('owner approval UI', () => {
  it('requires reading the request and explicit checkbox, sends one exact decision and renders content as text', async () => {
    let finish!: (r: Response) => void;
    const fetcher = vi.fn(async (url: string, init: RequestInit) => {
      if (url === '/api/owner/session') return json({ authenticated: true, configured: true, csrfToken: 'owner-csrf' });
      if (url === '/api/owner/policies') return json({ items: [{ subject: 'agent', siteId: 'demo', mode: 'full', scopes: ['read', 'content:trash'] }] });
      if (url === '/api/owner/operations') return json({ items: [op] });
      if (url.endsWith('/decision')) return new Promise<Response>((r) => { finish = r; });
      return json(op);
    });
    vi.stubGlobal('fetch', fetcher); const { container } = render(<ApprovalPanel />);
    fireEvent.click(await screen.findByText('檢視變更'));
    const approve = await screen.findByText('確認並執行一次') as HTMLButtonElement;
    expect(approve.disabled).toBe(true);
    expect(container.querySelector('script')).toBeNull(); expect(screen.getByText('<script>never execute this</script>')).toBeTruthy();
    fireEvent.click(screen.getByLabelText('我已確認目標與變更內容')); fireEvent.click(approve); fireEvent.click(approve);
    const calls = fetcher.mock.calls.filter(([url]) => url.endsWith('/decision')); expect(calls).toHaveLength(1);
    expect(JSON.parse(calls[0][1].body as string)).toEqual({ decision: 'approve', fingerprint: op.fingerprint });
    expect((calls[0][1].headers as Record<string, string>)['X-CSRF-Token']).toBe('owner-csrf');
    finish(json({ ...op, status: 'succeeded' })); await waitFor(() => expect(screen.queryByText('確認並執行一次')).toBeNull());
  });
  it('owner logout removes approvals and permission controls', async () => {
    vi.stubGlobal('fetch', vi.fn(async (url: string, init: RequestInit) => {
      if (url === '/api/owner/session') return json({ authenticated: init.method !== 'DELETE', configured: true, csrfToken: 'owner-csrf' });
      return json({ items: url.endsWith('/policies') ? [{ subject: 'agent', siteId: 'demo', mode: 'ask', scopes: ['read'] }] : [op] });
    }));
    render(<ApprovalPanel />); fireEvent.click(await screen.findByText('關閉核准管理'));
    await screen.findByText('開啟核准管理'); expect(screen.queryByRole('radio')).toBeNull(); expect(screen.queryByText('檢視變更')).toBeNull();
  });
});
