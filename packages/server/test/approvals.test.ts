import { test } from "node:test";
import assert from "node:assert/strict";
import { mkdtemp, rm, readFile } from "node:fs/promises";
import { tmpdir } from "node:os";
import { join } from "node:path";
import { once } from "node:events";
import { createServer } from "node:http";
import { Client } from "@modelcontextprotocol/sdk/client/index.js";
import { StreamableHTTPClientTransport } from "@modelcontextprotocol/sdk/client/streamableHttp.js";
import { Approvals } from "../src/approvals.js";
import { devConfig } from "../src/config.js";
import { LocalAdapter } from "../src/local.js";
import { resolvePrincipal } from "../src/auth.js";
import { createApp } from "../src/app.js";
import { BridgeError, type ApprovalMode, type Adapter } from "../src/model.js";

const draft = { type: "post" as const, title: "Synthetic draft", content: "Keep this content" };
const list = { type: "post" as const, page: 1, per_page: 20 };
async function fixture(mode: ApprovalMode = "ask") {
  const dir = await mkdtemp(join(tmpdir(), "moevibe-approval-"));
  const config = devConfig(); config.uiDist = undefined;
  config.bindings[0].approvalMode = mode;
  config.sites[0].dataFile = join(dir, "synthetic.json");
  const cms = new LocalAdapter(config.sites[0]);
  const p = resolvePrincipal(config, "dev-user", config.bindings[0].scopes);
  let now = Date.now();
  const events: string[] = [];
  const approvals = new Approvals(config, () => cms, (_p, action, outcome) => events.push(`${action}:${outcome}`), () => now);
  return { config, cms, p, approvals, events, advance: (ms = 600001) => { now += ms; }, close: () => rm(dir, { recursive: true, force: true }) };
}
test("ask mode queues exact immutable proposals, deduplicates pending requests and consumes approval once", async () => {
  const f = await fixture();
  try {
    const input = { ...draft };
    const pending: any = await f.approvals.submit(f.p, "create_draft", input, "content:draft");
    input.title = "Changed by caller after request";
    const same: any = await f.approvals.submit(f.p, "create_draft", draft, "content:draft");
    assert.equal(same.operation.id, pending.operation.id);
    assert.equal((await f.cms.list(list)).total, 0);
    const results = await Promise.allSettled([1, 2].map(() => f.approvals.decide(pending.operation.id, "approve", pending.operation.fingerprint)));
    assert.equal(results.filter((x) => x.status === "fulfilled").length, 1);
    const saved = await f.cms.list(list); assert.equal(saved.total, 1); assert.equal(saved.items[0].title, draft.title);
    assert.equal(f.approvals.get(pending.operation.id, f.p).status, "succeeded");
  } finally { await f.close(); }
});
for (const mode of ["ask", "auto", "full"] as const) test(`${mode}: trash always waits for owner and preserves recoverable data`, async () => {
  const f = await fixture(mode);
  try {
    const item = await f.cms.create(draft);
    const proposed: any = await f.approvals.submit(f.p, "trash_draft", { id: item.id }, "content:trash");
    assert.equal(proposed.approvalRequired, true);
    assert.equal((await f.cms.get(item.id)).status, "draft");
    await f.approvals.decide(proposed.operation.id, "approve", proposed.operation.fingerprint);
    assert.equal((await f.cms.list(list)).total, 0);
    const data = JSON.parse(await readFile(f.config.sites[0].dataFile!, "utf8"));
    assert.equal(data.find((x: any) => x.id === item.id).content, draft.content);
    assert.equal(data.find((x: any) => x.id === item.id).status, "trash");
    await assert.rejects(f.approvals.submit(f.p, "trash_draft", { id: 1 }, "content:trash"), /draft/i);
  } finally { await f.close(); }
});
test("auto permits creation but reviews edits; full permits title edits but always reviews removal of existing text", async () => {
  const f = await fixture("auto");
  try {
    const created: any = await f.approvals.submit(f.p, "create_draft", draft, "content:draft");
    assert.equal(created.status, "draft");
    const edit: any = await f.approvals.submit(f.p, "update_draft", { id: created.id, title: "New" }, "content:draft");
    assert.equal(edit.approvalRequired, true);
    f.approvals.setMode(f.p.subject, f.p.siteId, "full");
    const title: any = await f.approvals.submit(f.p, "update_draft", { id: created.id, title: "New" }, "content:draft");
    assert.equal(title.title, "New");
    for (const content of ["", "Different content", "Keep this"]) {
      const removal: any = await f.approvals.submit(f.p, "update_draft", { id: created.id, content }, "content:draft");
      assert.equal(removal.approvalRequired, true);
    }
    assert.equal((await f.cms.get(created.id)).content, draft.content);
  } finally { await f.close(); }
});
test("denied, expired, mismatched review and stale target cannot write", async () => {
  const f = await fixture();
  try {
    const create: any = await f.approvals.submit(f.p, "create_draft", draft, "content:draft");
    await assert.rejects(f.approvals.decide(create.operation.id, "approve", "0".repeat(64)), /match/);
    await f.approvals.decide(create.operation.id, "deny", create.operation.fingerprint);
    await assert.rejects(f.approvals.decide(create.operation.id, "approve", create.operation.fingerprint));
    const pending: any = await f.approvals.submit(f.p, "create_draft", draft, "content:draft");
    f.advance(); await assert.rejects(f.approvals.decide(pending.operation.id, "approve", pending.operation.fingerprint));
    assert.equal(f.approvals.get(pending.operation.id, f.p).status, "expired");
    const item = await f.cms.create(draft);
    const trash: any = await f.approvals.submit(f.p, "trash_draft", { id: item.id }, "content:trash");
    await f.cms.update(item.id, { title: "Human changed target" });
    const result = await f.approvals.decide(trash.operation.id, "approve", trash.operation.fingerprint);
    assert.equal(result.status, "failed"); assert.equal(result.error?.code, "content_changed");
    assert.equal((await f.cms.get(item.id)).title, "Human changed target");
  } finally { await f.close(); }
});

test("full mode reviews HTML comments, hidden wrappers and markup appended to existing body", async () => {
  const f = await fixture("full");
  try {
    const item = await f.cms.create(draft);
    for (const content of [`<!-- ${draft.content} -->Replacement`, `<div hidden>${draft.content}</div>Replacement`, `${draft.content}<style>body{display:none}</style>`]) {
      const result: any = await f.approvals.submit(f.p, "update_draft", { id: item.id, content }, "content:draft");
      assert.equal(result.approvalRequired, true);
      assert.equal((await f.cms.get(item.id)).content, draft.content);
    }
    const unchanged: any = await f.approvals.submit(f.p, "update_draft", { id: item.id, content: draft.content }, "content:draft");
    assert.equal(unchanged.content, draft.content);
  } finally { await f.close(); }
});
test("approval rechecks subject/site/scopes, JWT expiry and revocation; full mode never grants scopes", async () => {
  for (const change of ["scope", "site", "revoked", "expired"] as const) {
    const f = await fixture("full");
    try {
      const item = await f.cms.create(draft);
      const p = { ...f.p, tokenId: "fixture-jti", expiresAt: Date.now() + 1000 };
      const pending: any = await f.approvals.submit(p, "trash_draft", { id: item.id }, "content:trash");
      assert.throws(() => f.approvals.get(pending.operation.id, { ...p, subject: "different-agent" }));
      if (change === "scope") f.config.bindings[0].scopes = ["read"];
      if (change === "site") { f.config.sites.push({ ...f.config.sites[0], id: "other" }); f.config.bindings[0].siteId = "other"; }
      if (change === "revoked") f.config.revokedJtis.push("fixture-jti");
      if (change === "expired") f.advance(2000);
      const outcome = await f.approvals.decide(pending.operation.id, "approve", pending.operation.fingerprint);
      assert.equal(outcome.status, "failed"); assert.equal((await f.cms.get(item.id)).status, "draft");
    } finally { await f.close(); }
  }
  const f = await fixture("full");
  try { await assert.rejects(f.approvals.submit({ ...f.p, scopes: ["read"] }, "create_draft", draft, "content:draft"), /scope/); }
  finally { await f.close(); }
});
test("uncertain writes are consumed and never retried by approval replay", async () => {
  const f = await fixture();
  try {
    let calls = 0;
    const cms: Adapter = { siteInfo: () => f.cms.siteInfo(), list: (x) => f.cms.list(x), get: (id) => f.cms.get(id),
      update: (id, x, v) => f.cms.update(id, x, v), trash: (id, v) => f.cms.trash(id, v), media: () => f.cms.media(),
      create: async (x) => { calls++; await f.cms.create(x); throw new BridgeError(502, "upstream_error", "Synthetic ambiguous response"); } };
    const service = new Approvals(f.config, () => cms, () => {});
    const op: any = await service.submit(f.p, "create_draft", draft, "content:draft");
    const result = await service.decide(op.operation.id, "approve", op.operation.fingerprint);
    assert.equal(result.status, "unknown");
    await assert.rejects(service.decide(op.operation.id, "approve", op.operation.fingerprint));
    assert.equal(calls, 1); assert.equal((await f.cms.list(list)).total, 1);
  } finally { await f.close(); }
});
test("HTTP owner boundary: MCP/demo sessions cannot approve or change modes, CSRF and key rotation enforced", async () => {
  const f = await fixture();
  const keyName = "MOEVIBE_SYNTHETIC_OWNER_TEST_KEY";
  const key = "public-synthetic-owner-fixture-key-not-a-real-secret";
  process.env[keyName] = key; f.config.ownerKeyEnv = keyName;
  const server = createServer().listen(0, "127.0.0.1"); await once(server, "listening");
  f.config.origin = `http://127.0.0.1:${(server.address() as any).port}`;
  server.on("request", createApp(f.config));
  const base = f.config.origin;
  const headers = { Origin: base, "Content-Type": "application/json" };
  const post = (path: string, body: unknown, extra = {}, method = "POST") => fetch(base + path, { method, headers: { ...headers, ...extra }, body: JSON.stringify(body) });
  const client = new Client({ name: "owner-boundary-test", version: "1" });
  try {
    await client.connect(new StreamableHTTPClientTransport(new URL(base + "/mcp"), { requestInit: { headers: { Authorization: `Bearer ${f.config.devToken}` } } }));
    const tools = await client.listTools(); assert.ok(!tools.tools.some((x) => /approve|set_mode|policy_change/.test(x.name)));
    assert.equal(tools.tools.find((x) => x.name === "trash_draft")!.annotations!.destructiveHint, true);
    const forged: any = await client.callTool({ name: "create_draft", arguments: { ...draft, approved: true, mode: "full" } });
    assert.equal(forged.isError, true);
    const response: any = await client.callTool({ name: "create_draft", arguments: draft });
    const proposal = JSON.parse(response.content[0].text).operation;
    const decision = { decision: "approve", fingerprint: proposal.fingerprint };
    const path = `/api/owner/operations/${proposal.id}/decision`;
    assert.equal((await post(path, decision, { Authorization: `Bearer ${f.config.devToken}` })).status, 401);
    const demo = await post("/api/dev-session", { siteId: "demo" }); const ds: any = await demo.json();
    const demoCookie = demo.headers.get("set-cookie")!.split(";")[0];
    assert.equal((await post(path, decision, { Cookie: demoCookie, "X-CSRF-Token": ds.csrfToken })).status, 401);
    assert.equal((await post("/api/owner/policies", { subject: "dev-user", siteId: "demo", mode: "full" }, { Cookie: demoCookie, "X-CSRF-Token": ds.csrfToken }, "PATCH")).status, 401);
    const login = await post("/api/owner/session", { key }); assert.equal(login.status, 200);
    const owner: any = await login.json(); const ownerCookie = login.headers.get("set-cookie")!.split(";")[0];
    assert.equal((await post(path, decision, { Cookie: ownerCookie })).status, 403);
    assert.equal((await post(path, decision, { Cookie: ownerCookie, "X-CSRF-Token": owner.csrfToken, Origin: "https://evil.example" })).status, 403);
    const valid = { Cookie: ownerCookie, "X-CSRF-Token": owner.csrfToken };
    const approved = await post(path, decision, valid); const completed: any = await approved.json(); assert.equal(completed.status, "succeeded");
    assert.equal((await post(path, decision, valid)).status, 409);
    const changed = await post("/api/owner/policies", { subject: "dev-user", siteId: "demo", mode: "full" }, valid, "PATCH");
    assert.equal(changed.status, 200);
    const policy: any = await client.callTool({ name: "get_policy", arguments: {} });
    assert.equal(JSON.parse(policy.content[0].text).mode, "full");
    const call = async (name: string, args: Record<string, unknown>) => {
      const response: any = await client.callTool({ name, arguments: args });
      assert.notEqual(response.isError, true, JSON.stringify(response.content));
      return JSON.parse(response.content[0].text);
    };
    const id = completed.result.id;
    assert.equal((await call("site_info", {})).id, "demo");
    assert.equal((await call("get_content", { id })).title, draft.title);
    assert.equal((await call("list_content", { type: "post", status: "draft" })).total, 1);
    assert.equal((await call("list_media", {})).total, 0);
    assert.equal((await call("get_operation", { id: proposal.id })).status, "succeeded");
    assert.equal((await call("update_draft", { id, title: "HTTP verified" })).title, "HTTP verified");
    const trash = await call("trash_draft", { id });
    assert.equal(trash.approvalRequired, true);
    assert.equal((await call("get_content", { id })).status, "draft");
    const denied = await post(`/api/owner/operations/${trash.operation.id}/decision`, { decision: "deny", fingerprint: trash.operation.fingerprint }, valid);
    assert.equal((await denied.json() as any).status, "denied");
    assert.equal((await call("get_content", { id })).status, "draft");
    const nextTrash = await call("trash_draft", { id });
    assert.notEqual(nextTrash.operation.id, trash.operation.id);
    const trashed = await post(`/api/owner/operations/${nextTrash.operation.id}/decision`, { decision: "approve", fingerprint: nextTrash.operation.fingerprint }, valid);
    assert.equal((await trashed.json() as any).result.status, "trash");
    assert.equal((await call("get_operation", { id: nextTrash.operation.id })).status, "succeeded");
    assert.equal((await call("list_content", { type: "post", status: "draft" })).total, 0);
    process.env[keyName] += "-rotated";
    assert.equal((await fetch(base + "/api/owner/policies", { headers: valid })).status, 401);
  } finally { await client.close(); server.closeAllConnections(); await new Promise<void>((r) => server.close(() => r())); delete process.env[keyName]; await f.close(); }
});
