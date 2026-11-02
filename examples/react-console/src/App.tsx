import { useCallback, useEffect, useRef, useState, type FormEvent } from 'react';
import { useSiteBridge, isApprovalPending, type Content, type Media } from '@moevibe/site-bridge-react';
import { ApprovalPanel } from './ApprovalPanel';
type View = 'draft' | 'post' | 'page' | 'media';
const views: [View, string][] = [['draft', '草稿工作室'], ['post', '已發布文章'], ['page', '網站頁面'], ['media', '媒體資料庫']];
export function App() {
  const { client, session, setSession, loading, error: sessionError } = useSiteBridge();
  const [view, setView] = useState<View>('draft');
  const [items, setItems] = useState<(Content | Media)[]>([]);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [editor, setEditor] = useState<{ id?: number; type: 'post' | 'page'; title: string; content: string } | null>(null);
  const dialog = useRef<HTMLElement | null>(null);
  const request = useRef<AbortController | null>(null);
  const serial = useRef(0);
  const writing = useRef(false);
  const cancel = useCallback(() => { serial.current++; request.current?.abort(); request.current = null; writing.current = false; setBusy(false); setEditor(null); setError(''); }, []);
  useEffect(() => () => { serial.current++; request.current?.abort(); }, []);
  useEffect(() => {
    if (!editor || !session?.authenticated) return;
    const previous = document.activeElement as HTMLElement | null;
    const onKey = (event: KeyboardEvent) => {
      if (event.key === 'Escape') { event.preventDefault(); cancel(); }
      if (event.key !== 'Tab') return;
      const focusable = Array.from(dialog.current?.querySelectorAll<HTMLElement>('button:not(:disabled),input:not(:disabled),textarea:not(:disabled),select:not(:disabled)') ?? []);
      const first = focusable[0], last = focusable[focusable.length - 1];
      if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last?.focus(); }
      else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first?.focus(); }
    };
    document.addEventListener('keydown', onKey);
    return () => { document.removeEventListener('keydown', onKey); previous?.focus(); };
  }, [!!editor, session?.authenticated, cancel]);
  const run = useCallback(async (task: (signal: AbortSignal) => Promise<void>, write = false) => {
    // The synchronous ref closes the gap before React paints a disabled button.
    if (writing.current) return;
    request.current?.abort();
    const controller = new AbortController(); request.current = controller;
    const generation = ++serial.current; writing.current = write; setBusy(true); setError(''); setNotice('');
    try { await task(controller.signal); } catch (e) { if (generation === serial.current && !controller.signal.aborted) setError(e instanceof Error ? e.message : '無法完成要求'); }
    finally { if (generation === serial.current) { writing.current = false; setBusy(false); } }
  }, []);
  const load = useCallback((next: View) => run(async signal => {
    const result = next === 'media' ? await client.media(signal) : next === 'draft' ? { items: (await Promise.all([client.content('post', 'draft', signal), client.content('page', 'draft', signal)])).flatMap(value => value.items) } : await client.content(next === 'page' ? 'page' : 'post', 'publish', signal);
    if (!signal.aborted) setItems(result.items);
  }), [client, run]);
  useEffect(() => { if (session?.authenticated) { setItems([]); void load(view); } else { cancel(); setItems([]); } }, [session?.authenticated, view, load, cancel]);
  const navigate = (next: View) => { cancel(); setNotice(''); setView(next); };
  const edit = (id: number) => run(async signal => { const value = await client.getContent(id, signal); if (!signal.aborted) setEditor({ id: value.id, type: value.type, title: value.title, content: value.content ?? '' }); });
  const save = (event: FormEvent) => {
    event.preventDefault(); if (!editor || !session?.authenticated) return;
    const input = { ...editor };
    void run(async signal => {
      const resultOfWrite = input.id ? await client.updateDraft(input.id, { title: input.title, content: input.content }, signal)
        : await client.createDraft({ type: input.type, title: input.title, content: input.content }, signal);
      if (signal.aborted) return;
      if (isApprovalPending(resultOfWrite)) { setEditor(null); setNotice(`已提出申請 ${resultOfWrite.operation.id}，尚未變更資料。請由擁有者在核准管理確認。`); return; }
      setEditor(null); setNotice('草稿已儲存，尚未發布。');
      const result = { items: (await Promise.all([client.content('post', 'draft', signal), client.content('page', 'draft', signal)])).flatMap(value => value.items) };
      if (!signal.aborted) { setView('draft'); setItems(result.items); }
    }, true);
  };
  return <div className="shell"><aside className="sidebar"><a className="brand" href="#"><span className="brand-icon">m.</span><span>MoeVibe<small>SITE BRIDGE</small></span></a><div className="workspace-label">創作空間</div><nav aria-label="主要導覽">{views.map(([key, label], index) => <button key={key} className={view === key ? 'nav active' : 'nav'} disabled={!session?.authenticated} onClick={() => navigate(key)}><span className="nav-index">0{index + 1}</span>{label}<span className="arrow">↗</span></button>)}</nav><div className="sidebar-bottom"><span className="status-dot" />{session?.authenticated ? '安全工作階段已連線' : '尚未連線'}<p>WordPress × React<br />為你的下一個作品搭起橋樑。</p><span className="version">DEVELOPER PREVIEW / 0.1</span></div></aside><main><header><span>工作台 / {views.find(([key]) => key === view)?.[1]}</span><span className="pill">{session?.site?.name ?? '本機示範環境'}</span></header><section className="hero"><div><div className="eyebrow">YOUR IDEAS, CONNECTED.</div><h1>{session?.authenticated ? views.find(([key]) => key === view)?.[1] : '從想法，到網站。'}</h1><p>在清楚、安全的工作流程裡，讓創作繼續前進。</p></div><span className="hero-symbol" aria-hidden="true">✳</span></section><ApprovalPanel />{loading ? <p role="status">正在確認工作階段…</p> : !session?.authenticated ? <section className="welcome panel"><span className="tag">LOCAL DEVELOPMENT ONLY</span><h2>先連接你的創作空間</h2><p>本機示範登入使用伺服器管理的工作階段 Cookie。瀏覽器不儲存 WordPress 密碼或 MCP 管理金鑰。</p><button className="primary" disabled={busy} onClick={() => void run(async signal => { const value = await client.devSession('demo', signal); if (!signal.aborted) setSession(value); }, true)}>{busy ? '連線中…' : '登入本機 Demo →'}</button><small>僅限開發模式與 loopback；正式環境需串接登入提供者。</small></section> : <><div className="toolbar"><div><strong>{items.length.toString().padStart(2, '0')}</strong><span> 個項目 · {busy ? '更新中…' : '準備就緒'}</span></div><div className="actions"><button disabled={busy} onClick={() => void load(view)}>重新整理</button><button className="primary" disabled={busy} onClick={() => { cancel(); setEditor({ type: 'post', title: '', content: '' }); }}>＋ 新增草稿</button><button disabled={busy} onClick={() => void run(async signal => { await client.logout(signal); if (!signal.aborted) setSession({ authenticated: false }); }, true)}>登出</button></div></div><section aria-label="內容列表" className="content-grid">{items.map(item => <article className="content-card" key={item.id}><div className="card-meta"><span>{view === 'media' ? 'MEDIA' : 'status' in item && item.status === 'draft' ? 'DRAFT' : 'PUBLISHED'}</span><span>#{item.id}</span></div><h2>{item.title || '未命名內容'}</h2>{'excerpt' in item && <p>{item.excerpt || '等待你為這個想法補上故事。'}</p>}<div className="card-footer"><span>{'type' in item ? item.type === 'page' ? '頁面' : '文章' : '媒體資產'}</span>{'status' in item && item.status === 'draft' && <><button disabled={busy} onClick={() => void edit(item.id)}>編輯草稿 ↗</button>{session?.scopes?.includes('content:trash') && <button disabled={busy} onClick={() => void run(async signal => { const result = await client.trashDraft(item.id, signal); if (!signal.aborted) setNotice(`已申請移至垃圾桶 ${result.operation.id}，尚未刪除；請由擁有者確認。`); }, true)}>申請移至垃圾桶</button>}</>}</div></article>)}{!busy && !items.length && <div className="empty panel"><span>＋</span><h2>留白，也是起點。</h2><p>這裡還沒有內容。建立第一份草稿，慢慢把想法變成作品。</p></div>}</section></>}{(error || sessionError) && <div className="error" role="alert">{error || sessionError}</div>}{notice && <div className="notice" role="status">{notice}</div>}<footer>MoeVibe<span>慢慢創作，穩穩連接。</span></footer></main>{session?.authenticated && editor && <div className="modal-backdrop"><section ref={dialog} role="dialog" aria-modal="true" aria-labelledby="editor-title" className="editor panel"><div className="editor-heading"><h2 id="editor-title">{editor.id ? '編輯草稿' : '新增草稿'}</h2><button onClick={cancel} aria-label="關閉草稿編輯器">×</button></div><form onSubmit={save}><label>內容類型<select disabled={busy || !!editor.id} value={editor.type} onChange={e => setEditor({ ...editor, type: e.target.value as 'post' | 'page' })}><option value="post">文章</option><option value="page">頁面</option></select></label><label>標題<input autoFocus required maxLength={300} disabled={busy} value={editor.title} onChange={e => setEditor({ ...editor, title: e.target.value })} /></label><label>內容<textarea required rows={10} disabled={busy} value={editor.content} onChange={e => setEditor({ ...editor, content: e.target.value })} /></label><p className="editor-help">僅儲存為草稿，不會發布。HTML 以純文字編輯，不會在此執行。</p><div className="actions"><button type="button" onClick={cancel}>取消</button><button className="primary" disabled={busy} type="submit">{busy ? '儲存中…' : '儲存草稿'}</button></div>{busy && <small>取消會停止等待；若伺服器已完成儲存，變更仍可能保留。請重新整理確認。</small>}</form></section></div>}</div>;
}
