import { test } from "node:test";
import assert from "node:assert/strict";
import { mkdtemp, rm } from "node:fs/promises";
import { tmpdir } from "node:os";
import { join } from "node:path";
import { once } from "node:events";
import { createServer } from "node:http";
import { generateKeyPair, exportJWK, SignJWT } from "jose";
import { Client } from "@modelcontextprotocol/sdk/client/index.js";
import { StreamableHTTPClientTransport } from "@modelcontextprotocol/sdk/client/streamableHttp.js";
import { createApp } from "../src/app.js";
import { devConfig } from "../src/config.js";
import { resolvePrincipal, makeAuthenticator } from "../src/auth.js";
import {
  WordPressAdapter,
  isPublicAddress,
  safeJson,
} from "../src/wordpress.js";
import { LocalAdapter } from "../src/local.js";
import { draftSchema, patchSchema } from "../src/model.js";
async function fixture() {
  const dir = await mkdtemp(join(tmpdir(), "moeart-test-"));
  const config = devConfig();
  config.bindings[0].approvalMode = "full";
  config.sites[0].dataFile = join(dir, "demo.json");
  config.uiDist = undefined;
  const server = createServer().listen(0, "127.0.0.1");
  await once(server, "listening");
  config.origin = `http://127.0.0.1:${(server.address() as any).port}`;
  server.on("request", createApp(config));
  const base = config.origin;
  const request = (path: string, init: RequestInit = {}) =>
    fetch(base + path, init);
  return {
    config,
    base,
    request,
    close: async () => {
      server.closeAllConnections();
      await new Promise<void>((r) => server.close(() => r()));
      await rm(dir, { recursive: true, force: true });
    },
  };
}
test("real HTTP MCP initialize, list, call, strict validation and draft-only boundary", async () => {
  const f = await fixture();
  const client = new Client({ name: "integration-test", version: "1.0.0" });
  try {
    const transport = new StreamableHTTPClientTransport(
      new URL(f.base + "/mcp"),
      {
        requestInit: {
          headers: { Authorization: `Bearer ${f.config.devToken}` },
        },
      },
    );
    await client.connect(transport);
    assert.equal(client.getServerVersion()?.name, "moevibe");
    const result = await client.listTools();
    assert.equal(result.tools.length, 9);
    assert.ok(result.tools.every((x) => !x.name.includes("publish")));
    const site: any = await client.callTool({
      name: "site_info",
      arguments: {},
    });
    assert.equal(JSON.parse(site.content[0].text).id, "demo");
    const created: any = await client.callTool({
      name: "create_draft",
      arguments: { type: "post", title: "Hello", content: "Body" },
    });
    const item = JSON.parse(created.content[0].text);
    assert.equal(item.status, "draft");
    const changed: any = await client.callTool({
      name: "update_draft",
      arguments: { id: item.id, title: "Changed" },
    });
    assert.equal(JSON.parse(changed.content[0].text).title, "Changed");
    const invalid: any = await client.callTool({
      name: "create_draft",
      arguments: { type: "post", title: "No", content: "", status: "publish" },
    });
    assert.equal(invalid.isError, true);
    const published: any = await client.callTool({
      name: "update_draft",
      arguments: { id: 1, title: "Forbidden" },
    });
    assert.equal(published.isError, true);
    const unknown: any = await client.callTool({
      name: "site_info",
      arguments: { siteId: "other" },
    });
    assert.equal(unknown.isError, true);
  } finally {
    await client.close();
    await f.close();
  }
});
test("BFF session, CSRF, origin, logout, unauthenticated requests", async () => {
  const f = await fixture();
  try {
    assert.equal((await f.request("/api/site")).status, 401);
    const headers = {
      "Content-Type": "application/json",
      Origin: "http://127.0.0.1:5173",
    };
    assert.equal(
      (
        await f.request("/api/dev-session", {
          method: "POST",
          headers: {
            "Content-Type": "application/json",
            Origin: "https://evil.example",
          },
          body: '{"siteId":"demo"}',
        })
      ).status,
      403,
    );
    const login = await f.request("/api/dev-session", {
      method: "POST",
      headers,
      body: '{"siteId":"demo"}',
    });
    assert.equal(login.status, 200);
    const cookie = login.headers.get("set-cookie")!;
    assert.match(cookie, /HttpOnly/);
    assert.match(cookie, /SameSite=Strict/);
    const session: any = await login.json();
    const auth = { ...headers, Cookie: cookie.split(";")[0] };
    assert.equal(
      (
        await f.request("/api/drafts", {
          method: "POST",
          headers: auth,
          body: '{"type":"post","title":"BFF","content":"ok"}',
        })
      ).status,
      403,
    );
    const valid = { ...auth, "X-CSRF-Token": session.csrfToken };
    assert.equal(
      (
        await f.request("/api/drafts", {
          method: "POST",
          headers: valid,
          body: '{"type":"post","title":"BFF","content":"ok","status":"publish"}',
        })
      ).status,
      400,
    );
    assert.equal(
      (
        await f.request("/api/drafts", {
          method: "POST",
          headers: valid,
          body: '{"type":"post","title":"BFF","content":"ok"}',
        })
      ).status,
      201,
    );
    assert.equal(
      (await f.request("/api/session", { method: "DELETE", headers: valid }))
        .status,
      200,
    );
    assert.equal((await f.request("/api/site", { headers: auth })).status, 401);
  } finally {
    await f.close();
  }
});
test("site binding, scopes intersection, revocation and dev loopback isolation", async () => {
  const c = devConfig();
  assert.deepEqual(resolvePrincipal(c, "dev-user", ["read"]).scopes, ["read"]);
  assert.throws(() => resolvePrincipal(c, "other", ["read"]));
  c.revokedJtis.push("revoked");
  assert.throws(() => resolvePrincipal(c, "dev-user", ["read"], "revoked"));
  c.bindings.push({ subject: "dev-user", siteId: "other", scopes: ["read"] });
  assert.throws(() => resolvePrincipal(c, "dev-user", ["read"]));
  c.bindings.pop();
  const auth = makeAuthenticator(c);
  await assert.rejects(auth(c.devToken, "192.0.2.1"));
  c.mode = "production";
  await assert.rejects(auth(c.devToken, "127.0.0.1"));
});
test("draft input bounds and SSRF addresses", async () => {
  assert.throws(() =>
    draftSchema.parse({
      type: "post",
      title: "x",
      content: "x".repeat(100001),
    }),
  );
  assert.throws(() => patchSchema.parse({}));
  for (const value of [
    "127.0.0.1",
    "10.0.0.1",
    "169.254.169.254",
    "::1",
    "::ffff:127.0.0.1",
    "fc00::1",
    "192.168.0.1",
  ])
    assert.equal(isPublicAddress(value), false, value);
  assert.equal(isPublicAddress("8.8.8.8"), true);
  await assert.rejects(safeJson(new URL("http://127.0.0.1")));
  await assert.rejects(safeJson(new URL("https://127.0.0.1")));
});
test("local write survives adapter recreation and cannot mutate published content", async () => {
  const dir = await mkdtemp(join(tmpdir(), "moeart-store-"));
  try {
    const site = { ...devConfig().sites[0], dataFile: join(dir, "data.json") };
    const first = new LocalAdapter(site);
    await Promise.all(
      Array.from({ length: 5 }, (_, n) =>
        first.create({ type: "post", title: `Draft ${n}`, content: "" }),
      ),
    );
    const second = new LocalAdapter(site);
    const listing: any = await second.list({
      type: "post",
      page: 1,
      per_page: 20,
    });
    assert.equal(listing.total, 5);
    assert.equal(new Set(listing.items.map((x: any) => x.id)).size, 5);
    await assert.rejects(second.update(1, { title: "No" }));
  } finally {
    await rm(dir, { recursive: true, force: true });
  }
});
test("read-only MCP cannot write, removed binding invalidates next request, unknown site cannot be selected", async () => {
  const f = await fixture();
  f.config.bindings[0].scopes = ["read"];
  const client = new Client({ name: "readonly-test", version: "1" });
  try {
    await client.connect(
      new StreamableHTTPClientTransport(new URL(f.base + "/mcp"), {
        requestInit: {
          headers: { Authorization: `Bearer ${f.config.devToken}` },
        },
      }),
    );
    const listed = await client.listTools();
    assert.deepEqual(
      listed.tools.map((x) => x.name),
      ["site_info", "list_content", "get_content", "get_policy", "get_operation"],
    );
    const denied: any = await client.callTool({
      name: "create_draft",
      arguments: { type: "post", title: "No", content: "" },
    });
    assert.equal(denied.isError, true);
    assert.equal(
      JSON.parse(denied.content[0].text).error.code,
      "insufficient_scope",
    );
    f.config.bindings.splice(0);
    await assert.rejects(client.listTools());
  } finally {
    await client.close();
    await f.close();
  }
});
test("MCP missing auth rejected; unexpected Origin and malformed JSON rejected", async () => {
  const f = await fixture();
  try {
    const anonymous = await f.request("/mcp", {
      method: "POST",
      headers: { "Content-Type": "application/json" },
      body: "{}",
    });
    assert.equal(anonymous.status, 401);
    assert.match(anonymous.headers.get("www-authenticate")!, /^Bearer/);
    assert.equal(
      (
        await f.request("/api/session", {
          headers: { Origin: "https://evil.example" },
        })
      ).status,
      403,
    );
    assert.equal(
      (
        await f.request("/api/dev-session", {
          method: "POST",
          headers: {
            "Content-Type": "application/json",
            Origin: "http://127.0.0.1:5173",
          },
          body: "{oops",
        })
      ).status,
      400,
    );
    assert.equal(
      (
        await f.request("/api/dev-session", {
          method: "POST",
          headers: {
            "Content-Type": "application/json",
            Origin: "http://127.0.0.1:5173",
          },
          body: '{"siteId":"other"}',
        })
      ).status,
      400,
    );
  } finally {
    await f.close();
  }
});
test("external provider JWT signature, audience, issuer, expiry, age, scopes, site and JTI verification", async () => {
  const c = devConfig();
  c.mode = "production";
  c.devToken = undefined;
  c.issuer = "https://identity.example.com/";
  c.audience = "https://bridge.example.com/mcp";
  c.jwksUrl = "https://identity.example.com/jwks";
  for (const alg of ["RS256", "ES256"]) {
    const key = await generateKeyPair(alg);
    const other = await generateKeyPair(alg);
    const jwk = await exportJWK(key.publicKey);
    jwk.kid = "test-key";
    jwk.alg = alg;
    const auth = makeAuthenticator(c, async () => ({ keys: [jwk] }));
    const now = Math.floor(Date.now() / 1000);
    const token = (claims: Record<string, unknown> = {}, wrongKey = false) =>
      new SignJWT({
        sub: "dev-user",
        iss: c.issuer,
        aud: c.audience,
        iat: now,
        exp: now + 300,
        jti: "valid-jti",
        scope: "read content:draft media:read",
        ...claims,
      })
        .setProtectedHeader({ alg, kid: "test-key" })
        .sign(wrongKey ? other.privateKey : key.privateKey);
    const valid = await auth(await token(), "127.0.0.1");
    assert.equal(valid.siteId, "demo");
    assert.deepEqual(valid.scopes, ["read", "content:draft", "media:read"]);
    assert.deepEqual((await auth(await token({ scope: "read" }))).scopes, [
      "read",
    ]);
    for (const claims of [
      { iss: "https://evil.example/" },
      { aud: "https://other.example/mcp" },
      { exp: now - 60 },
      { iat: now - 7200 },
      { iat: now + 60 },
      { sub: "unbound-user" },
      { jti: undefined },
      { exp: undefined },
    ])
      await assert.rejects(auth(await token(claims)));
    await assert.rejects(auth(await token({}, true)));
    c.revokedJtis.push("valid-jti");
    await assert.rejects(auth(await token()));
    c.revokedJtis.length = 0;
  }
});

test("WordPress adapter fixed paths, bounded local exception, redirect rejection and draft-only scope", async () => {
  const requests: Array<{ method?: string; url?: string }> = [];
  const upstream = createServer((req, res) => {
    requests.push({ method: req.method, url: req.url });
    assert.match(req.headers.authorization ?? "", /^Basic /);
    res.setHeader("Content-Type", "application/json");
    if (req.url === "/redirect") {
      res.writeHead(302, { Location: "http://169.254.169.254/" });
      res.end();
      return;
    }
    if (req.url?.startsWith("/wp-json/moeart/v1/content?")) {
      res.end(JSON.stringify({ items: [], total: 0, page: 2, per_page: 5 }));
      return;
    }
    if (req.method === "PATCH" && req.url === "/wp-json/moeart/v1/drafts/2") {
      res.end(JSON.stringify({ id: 2, status: "draft", title: "Changed" }));
      return;
    }
    res.end(JSON.stringify({ id: "test-wordpress" }));
  }).listen(0, "127.0.0.1");
  await once(upstream, "listening");
  const url = `http://127.0.0.1:${(upstream.address() as any).port}`;
  process.env.MOEART_TEST_USER = "synthetic-fixture-user";
  process.env.MOEART_TEST_PASSWORD = "synthetic-fixture-password";
  try {
    const site = {
      id: "test",
      name: "WP fixture",
      url,
      adapter: "wordpress" as const,
      allowLocalDevelopment: true,
      usernameEnv: "MOEART_TEST_USER",
      passwordEnv: "MOEART_TEST_PASSWORD",
    };
    const wp = new WordPressAdapter(site, "development");
    await wp.siteInfo();
    await wp.list({ type: "post", status: "draft", page: 2, per_page: 5 });
    await wp.update(2, { title: "Changed" });
    assert.deepEqual(requests, [
      { method: "GET", url: "/wp-json/moeart/v1/site" },
      {
        method: "GET",
        url: "/wp-json/moeart/v1/content?type=post&status=draft&page=2&per_page=5",
      },
      { method: "PATCH", url: "/wp-json/moeart/v1/drafts/2" },
    ]);
    await assert.rejects(new WordPressAdapter(site, "production").siteInfo());
    await assert.rejects(
      safeJson(new URL(url + "/redirect"), {
        allowLocal: true,
        authorization: "Basic synthetic",
      }),
      /redirect/i,
    );
  } finally {
    upstream.closeAllConnections();
    await new Promise<void>((r) => upstream.close(() => r()));
    delete process.env.MOEART_TEST_USER;
    delete process.env.MOEART_TEST_PASSWORD;
  }
});

