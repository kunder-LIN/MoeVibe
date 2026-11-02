import { createHash, randomUUID } from "node:crypto";
import { resolvePrincipal } from "./auth.js";
import { Adapter, ApprovalMode, BridgeError, Config, Content, Principal, Scope, requireScope } from "./model.js";

export type WriteAction = "create_draft" | "update_draft" | "trash_draft";
type State = "pending" | "executing" | "succeeded" | "denied" | "expired" | "failed" | "unknown";
interface Operation {
  id: string;
  principal: Principal;
  action: WriteAction;
  input: Record<string, any>;
  scope: Scope;
  before?: Content;
  fingerprint: string;
  reason: string;
  status: State;
  createdAt: number;
  expiresAt: number;
  result?: unknown;
  error?: { code: string; message: string };
}
const digest = (value: unknown) => createHash("sha256").update(JSON.stringify(value)).digest("hex");
export class Approvals {
  private operations = new Map<string, Operation>();
  private modes = new Map<string, ApprovalMode>();
  constructor(private config: Config, private adapter: (p: Principal) => Adapter,
    private audit: (p: Principal, action: string, outcome: string) => void,
    private now: () => number = Date.now) {}

  policy(p: Principal) {
    const binding = this.config.bindings.find((b) => b.subject === p.subject && b.siteId === p.siteId);
    if (!binding) throw new BridgeError(403, "invalid_binding", "Binding is unavailable");
    return { mode: this.modes.get(JSON.stringify([p.subject, p.siteId])) ?? binding.approvalMode ?? "ask",
      importantDeletionRequiresApproval: true, scopes: p.scopes, subject: p.subject, siteId: p.siteId };
  }
  policies() {
    return this.config.bindings.map((b) => this.policy(resolvePrincipal(this.config, b.subject, b.scopes)));
  }
  setMode(subject: string, siteId: string, mode: ApprovalMode) {
    const p = resolvePrincipal(this.config, subject, []);
    if (p.siteId !== siteId) throw new BridgeError(403, "invalid_site", "Site binding does not match");
    this.modes.set(JSON.stringify([subject, siteId]), mode);
    this.audit(p, "policy.change", mode);
    return this.policies();
  }
  private fresh(p: Principal, scope: Scope) {
    if (p.expiresAt && p.expiresAt <= this.now()) throw new BridgeError(401, "expired_request", "Requesting credential expired; submit a new request");
    const fresh = resolvePrincipal(this.config, p.subject, p.scopes, p.tokenId);
    if (fresh.siteId !== p.siteId) throw new BridgeError(403, "binding_changed", "Site binding changed after the request");
    requireScope(fresh, scope);
    return fresh;
  }
  private sweep() {
    for (const [id, op] of this.operations) {
      if (op.status === "pending" && op.expiresAt <= this.now()) op.status = "expired";
      if (op.status !== "executing" && op.createdAt + 3600000 <= this.now()) this.operations.delete(id);
    }
  }
  view(op: Operation, detail = false) {
    return { id: op.id, subject: op.principal.subject, siteId: op.principal.siteId, action: op.action,
      status: op.status, reason: op.reason, fingerprint: op.fingerprint,
      target: op.before ? { id: op.before.id, title: op.before.title, type: op.before.type } : { title: op.input.title, type: op.input.type },
      createdAt: new Date(op.createdAt).toISOString(), expiresAt: new Date(op.expiresAt).toISOString(),
      ...(detail ? { input: structuredClone(op.input), before: op.before && structuredClone(op.before) } : {}),
      ...(op.result === undefined ? {} : { result: structuredClone(op.result) }), ...(op.error ? { error: op.error } : {}) };
  }
  list() { this.sweep(); return [...this.operations.values()].map((op) => this.view(op)); }
  get(id: string, p?: Principal, detail = false) {
    this.sweep();
    const op = this.operations.get(id);
    if (!op || (p && (op.principal.subject !== p.subject || op.principal.siteId !== p.siteId)))
      throw new BridgeError(404, "operation_not_found", "Operation is unavailable");
    return this.view(op, detail);
  }
  private async execute(op: Operation) {
    const p = this.fresh(op.principal, op.scope);
    const cms = this.adapter(p);
    if (op.action === "create_draft") return cms.create(op.input as any);
    // The adapter must compare this revision inside the same write transaction.
    if (op.action === "trash_draft") return cms.trash(op.input.id, op.before!.revision!);
    const { id, ...patch } = op.input;
    return cms.update(id, patch, op.before!.revision!);
  }
  async submit(p: Principal, action: WriteAction, input: Record<string, any>, scope: Scope) {
    this.fresh(p, scope);
    this.sweep();
    const before = action === "create_draft" ? undefined : await this.adapter(p).get(input.id);
    if (before && before.status !== "draft") throw new BridgeError(409, "draft_only", "Only owned drafts may be changed");
    if (before && (!before.revision || !/^[a-f0-9]{64}$/.test(before.revision))) throw new BridgeError(503, "revision_required", "Upgrade the WordPress connector before enabling reviewed writes");
    // HTML substring/prefix preservation cannot prove that original text stays visible.
    // Existing body/excerpt changes always require review, even in full mode.
    const destructive = action === "trash_draft" || (!!before && ["content", "excerpt"].some((field) => {
      const old = before[field as "content" | "excerpt"];
      return old.length > 0 && typeof input[field] === "string" && input[field] !== old;
    }));
    const mode = this.policy(p).mode;
    const needed = destructive || mode === "ask" || (mode === "auto" && action === "update_draft");
    const fingerprint = digest([p.subject, p.siteId, action, input, before?.revision ?? null]);
    const op: Operation = { id: randomUUID(), principal: structuredClone(p), action, input: structuredClone(input), scope,
      before: before && structuredClone(before), fingerprint,
      reason: destructive ? "重要刪除或覆寫：所有模式都需要你親自確認。" : "目前模式要求先確認這次草稿變更。",
      status: "pending", createdAt: this.now(), expiresAt: this.now() + 600000 };
    if (!needed) return this.execute(op);
    // Only pending, identical proposals are deduplicated. Uncertain writes are never retried.
    const existing = [...this.operations.values()].find((x) => x.status === "pending" && x.fingerprint === fingerprint
      && x.principal.tokenId === p.tokenId && x.principal.expiresAt === p.expiresAt);
    if (existing) return { approvalRequired: true, reviewUrl: this.config.origin + "/", operation: this.view(existing) };
    if (this.operations.size >= 100 || [...this.operations.values()].filter((x) => x.principal.subject === p.subject && x.status === "pending").length >= 25)
      throw new BridgeError(429, "approval_capacity", "Approval queue is full");
    this.operations.set(op.id, op);
    this.audit(p, action, "pending_approval");
    return { approvalRequired: true, reviewUrl: this.config.origin + "/", operation: this.view(op) };
  }
  async decide(id: string, decision: "approve" | "deny", fingerprint: string) {
    this.get(id);
    const op = this.operations.get(id)!;
    if (op.status !== "pending") throw new BridgeError(409, "already_decided", "Operation is no longer pending; do not retry the write");
    if (op.fingerprint !== fingerprint) throw new BridgeError(409, "review_mismatch", "Review does not match this operation");
    // Mark consumed before awaiting anything so duplicate clicks cannot execute twice.
    op.status = decision === "deny" ? "denied" : "executing";
    this.audit(op.principal, op.action, decision === "deny" ? "owner_denied" : "owner_approved");
    if (decision === "approve") {
      try { op.result = await this.execute(op); op.status = "succeeded"; }
      catch (error) {
        const e = error instanceof BridgeError ? error : new BridgeError(500, "write_uncertain", "Check site state before requesting another write");
        op.status = e.status >= 500 ? "unknown" : "failed";
        op.error = { code: e.code, message: e.message };
      }
      this.audit(op.principal, op.action, op.status);
    }
    return this.view(op);
  }
}
