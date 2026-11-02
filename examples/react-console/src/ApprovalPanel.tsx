import { useEffect, useMemo, useRef, useState, type FormEvent } from 'react';
import { createOwnerClient, type Operation, type Policy, type ApprovalMode } from '@moevibe/site-bridge-react';

const modes: [ApprovalMode, string, string][] = [
  ['ask', '要求核准', '每次新增、修改與刪除草稿前，都先由你確認。'],
  ['auto', '代理核准', '自動允許讀取及新增草稿；修改、刪除先由你確認。'],
  ['full', '完整存取', '允許授權範圍內的草稿編輯；刪除或移除既有內文仍須確認。'],
];
const status: Record<string, string> = { pending: '等待確認', executing: '執行中', succeeded: '已完成', denied: '已拒絕', expired: '已到期', failed: '未執行成功', unknown: '結果待查證，請勿重試' };
const action: Record<string, string> = { create_draft: '新增草稿', update_draft: '修改草稿', trash_draft: '移至垃圾桶' };
function ContentPreview({ value }: { value: Record<string, unknown> }) {
  return <dl>{([['title', '標題'], ['content', '內文'], ['excerpt', '摘要']] as const).filter(([field]) => field in value).map(([field, label]) => <div key={field}><dt>{label}</dt><dd><pre>{String(value[field] ?? '') || '（空白）'}</pre></dd></div>)}</dl>;
}

export function ApprovalPanel() {
  const client = useMemo(() => createOwnerClient(), []);
  const [authenticated, setAuthenticated] = useState(false), [configured, setConfigured] = useState(false);
  const [key, setKey] = useState(''), [error, setError] = useState(''), [busy, setBusy] = useState(false);
  const [policies, setPolicies] = useState<Policy[]>([]), [operations, setOperations] = useState<Operation[]>([]);
  const [review, setReview] = useState<Operation | null>(null), [confirmed, setConfirmed] = useState(false);
  const active = useRef(true), locked = useRef(false), refreshSequence = useRef(0);
  const refresh = async () => {
    const sequence = ++refreshSequence.current;
    const [p, o] = await Promise.all([client.policies(), client.operations()]);
    if (active.current && sequence === refreshSequence.current) { setPolicies(p.items); setOperations(o.items); }
  };
  useEffect(() => {
    active.current = true;
    void client.session().then((s) => { if (active.current) { setAuthenticated(s.authenticated); setConfigured(s.configured); } }).catch(() => {});
    return () => { active.current = false; };
  }, [client]);
  useEffect(() => {
    if (!authenticated) return;
    const load = () => { if (locked.current) return; void refresh().catch((e) => { if (active.current) { setError(e.message); if (e.status === 401) { setAuthenticated(false); setReview(null); } } }); };
    load(); const timer = setInterval(load, 10000); return () => clearInterval(timer);
  }, [authenticated, client]);
  const run = async (fn: () => Promise<void>) => {
    if (locked.current) return;
    locked.current = true; refreshSequence.current++; setBusy(true); setError('');
    try { await fn(); } catch (e) { if (active.current) setError(e instanceof Error ? e.message : '無法完成要求'); }
    finally { locked.current = false; if (active.current) setBusy(false); }
  };
  const login = (event: FormEvent) => { event.preventDefault(); void run(async () => {
    try { const s = await client.login(key); if (active.current) setAuthenticated(s.authenticated); }
    finally { if (active.current) setKey(''); }
  }); };
  const decide = (decision: 'approve' | 'deny') => { if (!review || (decision === 'approve' && !confirmed)) return; const op = review; void run(async () => {
    const result = await client.decide(op, decision); if (active.current) { setReview(result); setConfirmed(false); } await refresh();
  }); };
  return <section className="approval-panel panel" aria-label="代理人權限與核准">
    <h2>代理人權限與核准</h2><p>Codex 與 Claude Code 使用相同規則。重要刪除在所有模式下都需要你親自確認。</p>
    {!authenticated ? <form onSubmit={login} className="owner-login"><label>擁有者核准金鑰<input type="password" autoComplete="off" value={key} onChange={(e) => setKey(e.target.value)} disabled={busy || !configured} /></label><button disabled={busy || !configured || !key}>開啟核准管理</button><small>{configured ? '獨立擁有者登入；代理人的連線憑證不能用來核准。' : '尚未設定擁有者登入；需要核准的操作會維持待處理。'}</small></form> : <>
      <div className="actions"><button disabled={busy} onClick={() => void run(refresh)}>更新核准清單</button><button disabled={busy} onClick={() => void run(async () => { await client.logout(); if (active.current) { setAuthenticated(false); setReview(null); setPolicies([]); setOperations([]); } })}>關閉核准管理</button></div>
      {policies.map((p) => <fieldset key={`${p.siteId}/${p.subject}`} disabled={busy} className="permission-modes"><legend>{p.siteId} · {p.subject}</legend>{modes.map(([mode, label, description]) => <label className={p.mode === mode ? 'mode selected' : 'mode'} key={mode}><input type="radio" name={`${p.siteId}/${p.subject}`} checked={p.mode === mode} onChange={() => void run(async () => { const result = await client.setMode(p, mode); if (active.current) setPolicies(result.items); })} /><span><strong>{label}</strong><small>{description}</small></span></label>)}</fieldset>)}
      <small>模式調整於本次伺服器執行期間有效，重啟回到設定檔預設。完整存取仍受原有網站與功能權限限制。</small>
      <h3>操作申請</h3>{!operations.length && <p>目前沒有申請。</p>}<ul className="approval-list">{operations.map((op) => <li key={op.id}><span>{action[op.action] ?? op.action} · {op.target.title} {op.target.id ? `#${op.target.id}` : ''}<small>{op.siteId} · {op.subject} · {status[op.status] ?? op.status}</small></span><button disabled={busy} onClick={() => void run(async () => { const value = await client.operation(op.id); if (active.current) { setReview(value); setConfirmed(false); } })}>檢視變更</button></li>)}</ul>
      {review && <section className="approval-review" aria-label="核准預覽"><h3>{action[review.action] ?? review.action} · {review.target.title}</h3><p>網站：{review.siteId} · 申請者：{review.subject} · 目標：{review.target.id ?? '新草稿'}</p><p>{review.reason}</p>{review.action === 'trash_draft' && <p>影響：此草稿會從內容清單移除，內容保留於垃圾桶。WordPress 會依垃圾桶保留設定清理。</p>}<p>期限：{new Date(review.expiresAt).toLocaleString()} · {status[review.status] ?? review.status}</p>
        {review.before && <details open><summary>變更前</summary><ContentPreview value={{ title: review.before.title, content: review.before.content, excerpt: review.before.excerpt }} /></details>}{review.input && review.action !== 'trash_draft' && <details open><summary>本次申請內容</summary><ContentPreview value={review.input} /></details>}
        {review.error && <p role="alert">{review.error.message}。請先查證現況，不要直接重送。</p>}
        {review.status === 'pending' && <><label className="confirm-review"><input type="checkbox" checked={confirmed} onChange={(e) => setConfirmed(e.target.checked)} disabled={busy} />我已確認目標與變更內容</label><div className="actions"><button disabled={busy} onClick={() => decide('deny')}>拒絕這次操作</button><button className="primary" disabled={busy || !confirmed} onClick={() => decide('approve')}>確認並執行一次</button></div></>}
      </section>}
    </>}{error && <p role="alert" className="error">{error}</p>}
  </section>;
}
