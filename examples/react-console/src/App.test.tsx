// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { SiteBridgeProvider } from '@moevibe/site-bridge-react';
import { App } from './App';
const response = (data: unknown, status=200) => new Response(JSON.stringify(data),{status});
const session = {authenticated:true,csrfToken:'csrf',site:{id:'demo',name:'Demo',url:'https://example.test'}};
afterEach(() => { cleanup(); vi.unstubAllGlobals(); });
function setup(write?: (init: RequestInit) => Promise<Response>) {
  const fetcher = vi.fn(async (url: string, init: RequestInit) => {
    if (url === '/api/session') return response(session);
    if (url === '/api/drafts' && write) return write(init);
    return response({items:[],total:0,page:1,per_page:20});
  }); vi.stubGlobal('fetch',fetcher); render(<SiteBridgeProvider><App /></SiteBridgeProvider>); return fetcher;
}
async function openEditor() {
  await waitFor(() => expect((screen.getByText('＋ 新增草稿') as HTMLButtonElement).disabled).toBe(false));
  fireEvent.click(screen.getByText('＋ 新增草稿'));
  await waitFor(() => expect((screen.getByRole('button', {name:'儲存草稿'}) as HTMLButtonElement).disabled).toBe(false));
  fireEvent.change(screen.getByLabelText('標題'),{target:{value:'test'}});
  fireEvent.change(screen.getByLabelText('內容'),{target:{value:'body'}});
}
describe('console interrupted flows', () => {
  it('shows pending approval instead of claiming a draft was saved', async () => {
    setup(async () => response({approvalRequired:true,operation:{id:'synthetic-approval-id'}},202));
    await openEditor(); fireEvent.click(screen.getByText('儲存草稿'));
    await screen.findByText(/已提出申請 synthetic-approval-id，尚未變更資料/);
    expect(screen.queryByText('草稿已儲存，尚未發布。')).toBeNull(); expect(screen.queryByRole('dialog')).toBeNull();
  });
  it('locks repeated saves and aborts cancel without reopening on late completion', async () => {
    let finish!: (value:Response) => void; let signal: AbortSignal | undefined;
    const fetcher=setup(init => {signal=init.signal ?? undefined; return new Promise(resolve => {finish=resolve;});});
    await openEditor(); expect(screen.getAllByText('MoeVibe')).toHaveLength(2); const form=screen.getByText('儲存草稿').closest('form')!; fireEvent.submit(form); fireEvent.submit(form);
    expect(fetcher.mock.calls.filter(([url]) => url === '/api/drafts')).toHaveLength(1);
    fireEvent.click(screen.getByText('取消')); expect(signal?.aborted).toBe(true); expect(screen.queryByRole('dialog')).toBeNull(); finish(response({id:1}));
    await waitFor(() => expect(screen.queryByText('草稿已儲存，尚未發布。')).toBeNull()); expect(screen.queryByRole('dialog')).toBeNull();
  });
  it('handles authentication failure by returning to login', async () => {
    setup(async () => response({error:{code:'UNAUTHENTICATED',message:'工作階段已到期'}},401)); await openEditor(); fireEvent.click(screen.getByText('儲存草稿'));
    await screen.findByText('登入本機 Demo →');
    // Authentication and editor visibility must change in the same render, not a later effect.
    expect(screen.queryByRole('dialog')).toBeNull();
    expect(screen.queryByLabelText('標題')).toBeNull();
    expect((screen.getByRole('button', {name: /草稿工作室/}) as HTMLButtonElement).disabled).toBe(true);
  });
  it('keeps the newest navigation when an old read completes late', async () => {
    let finish!: (value: Response) => void;
    let oldSignal: AbortSignal | undefined;
    vi.stubGlobal('fetch', vi.fn(async (url: string, init: RequestInit) => {
      if (url === '/api/session') return response(session);
      if (url.includes('type=post&status=publish')) { oldSignal = init.signal ?? undefined; return new Promise<Response>(resolve => { finish = resolve; }); }
      if (url === '/api/media') return response({items:[{id:4,title:'最新媒體'}],total:1,page:1,per_page:20});
      return response({items:[],total:0,page:1,per_page:20});
    }));
    render(<SiteBridgeProvider><App /></SiteBridgeProvider>);
    await waitFor(() => expect((screen.getByText('＋ 新增草稿') as HTMLButtonElement).disabled).toBe(false));
    fireEvent.click(screen.getByRole('button', {name: /已發布文章/}));
    fireEvent.click(screen.getByRole('button', {name: /媒體資料庫/}));
    await screen.findByText('最新媒體'); expect(oldSignal?.aborted).toBe(true);
    finish(response({items:[{id:7,title:'過期內容',type:'post',status:'publish'}],total:1,page:1,per_page:20}));
    await waitFor(() => expect(screen.queryByText('過期內容')).toBeNull()); expect(screen.getByText('最新媒體')).toBeTruthy();
  });
  it('cancels editor without saving', async () => { const fetcher=setup(); await openEditor(); fireEvent.click(screen.getByLabelText('關閉草稿編輯器')); expect(screen.queryByRole('dialog')).toBeNull(); expect(fetcher.mock.calls.some(([url]) => url === '/api/drafts')).toBe(false); });
});
