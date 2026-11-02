# MoeVibe server

> 2026-10-15 local update: nine scoped tools, ask/auto/full modes and independent owner approval are now implemented. Read [client setup and migration](../../docs/CLIENTS-AND-APPROVALS.zh-TW.md) and [current verification](../../docs/CURRENT-VERIFICATION.zh-TW.md) first. Production owner login and live WordPress validation remain pending; descriptions below are from the original release.

Reference implementation: Node 24, Express 5, TypeScript, Zod, official `@modelcontextprotocol/sdk` **1.32.1**. This package is the maintained v1 SDK (protocol through 2025-11-25), not the new split v2 SDK. Version verified against npm on 2026-10-09. Streamable HTTP uses the SDK's stateless transport; it is not a hand-written JSON-RPC imitation.

## Local use

From repository root, `npm run dev --workspace @moevibe/site-bridge-server` starts on `127.0.0.1:3333`. The Vite console on `http://127.0.0.1:5173` proxies `/api` to this server. After the console build, the server also serves `examples/react-console/dist` from port 3333. Default CMS data persists in `packages/server/data/demo.json` when started using the workspace script. Run only one server process per local JSON data file. Cross-process/distributed writes are not supported.

Development MCP endpoint: `http://127.0.0.1:3333/mcp`; synthetic bearer: `moeart-local-demo-token`. This is a public demo constant, not a production secret. Accepted only in development on a loopback peer. Never expose dev mode via a reverse proxy or tunnel. Development startup rejects non-loopback bind hosts. The browser does not receive or use this token.

Six tools: `site_info`, `list_content`, `get_content`, `create_draft`, `update_draft`, `list_media`. Schemas reject unknown fields, including site URLs, site IDs, status changes and publish controls. The authenticated principal determines the site. Create and update work only on drafts. No publish, delete, install, upload, SQL, shell or file-management tool is implemented.

Browser API: `/api/session`, `/api/dev-session`, `/api/site`, `/api/content`, `/api/content/:id`, `/api/drafts`, `/api/drafts/:id`, `/api/media`. Create a local browser session with POST `/api/dev-session`, JSON `{"siteId":"demo"}`, an allowed `Origin`, then use its HttpOnly SameSite=Strict session cookie and `X-CSRF-Token` for writes/logout. Sessions last one hour; a maximum 100 sessions exists per process. Development Origin allowlist: configured origin and `http://127.0.0.1:5173`, `http://localhost:5173`. Host validation prevents arbitrary DNS-rebinding hosts. JSON body limit is 128 KiB. Single-process rate limit is 240 requests per minute per direct peer IP. Trust-proxy is deliberately off.

## Production integration, not production deployment

Set `MOEART_CONFIG` to an absolute path of a private JSON config based on `config.example.json`. Restart after configuration changes. **This repository does not implement an OAuth authorization server, issue production tokens, create identity-provider clients, or provide production browser login.** The development React BFF login is disabled in production. Integrate a reviewed server-side browser login separately; do not store bearer tokens or WordPress credentials in React.

An external OAuth 2.1 authorization provider must issue RS256 or ES256 JWT access tokens with exact configured issuer and audience, `sub`, `iat`, `exp`, `jti`, and space-separated `scope`. Maximum token age is one hour; clock tolerance is five seconds. Use the MCP URL as audience/resource. Provider must support MCP-compatible authorization and metadata discovery; supplying arbitrary OIDC ID tokens is not a supported substitute. Provider enrollment and client registration remain administrator work.

The server validates signatures with HTTPS JWKS, `iss`, `aud`, expiry and age; the configured subject binding selects exactly one site and intersects granted scopes with token scopes. Effective scopes: `read`, `content:draft`, `media:read`. Remove a subject binding or add its token JTI to `revokedJtis`, then **restart all server instances** to revoke. Provider-side application/password revocation is separate. JWKS is cached for five minutes; a newly rotated key may not work until cache refresh/restart. Use overlapping provider rotation.

Production serves RFC 9728 protected-resource metadata at `/.well-known/oauth-protected-resource/mcp` and the root well-known path, and includes its location in 401 challenges. Your external provider must serve its own RFC 8414/OIDC metadata. Provider client registration, consent, PKCE, grant issuance and browser callback validation are intentionally outside this resource server.

Put TLS termination, perimeter rate limits, reviewable audit retention, secret management and provider configuration in place before deployment. Reverse proxy must preserve the configured public Host. Set `origin` to the one trusted public HTTPS origin. The process may remain bound to loopback behind that proxy. In-memory sessions and rate limits do not coordinate multiple instances. Production deployment and external accounts were not created or tested.

## WordPress connector

Site URL and credential environment-variable names are configured server-side. Install the included WordPress connector and use its least-privileged bridge user and an Application Password. Username/password never appear in API responses, MCP results, browser bundles, logs or configuration examples. Scope and draft-ownership enforcement is repeated at WordPress.

Outbound URLs are constructed exclusively from the configured site base and fixed `/wp-json/moeart/v1` routes. Require HTTPS, reject URL credentials, reject private/non-unicast DNS addresses, pin the approved DNS result to the connection while preserving HTTPS certificate/hostname validation, and reject all redirects. Response size is limited to 2 MB and requests time out after ten seconds. This also protects external JWKS retrieval. Explicit `allowLocalDevelopment: true` permits HTTP to localhost/127.0.0.1/::1 **only in development**, with every resolution required to remain loopback. Do not use arbitrary private-network exceptions.

Audit logs contain action, timestamp, subject, site ID and outcome; they exclude request content, authorization headers, cookies and WordPress credentials. Site/content/media metadata is untrusted data: clients must render as text or sanitize before displaying HTML and never follow instructions embedded in content.

## Retry and concurrency limits

There is **no distributed idempotency store**. Repeating a successful `create_draft` or POST `/api/drafts` creates another draft; after an ambiguous network failure, check existing drafts before retrying. Do not auto-retry writes. Update is last-write-wins, without ETags or optimistic concurrency; use one editor at a time. CSRF protects browser session writes; bearer tokens remain replayable if stolen. TLS, short token lifetime and revocation are required, not a claimed anti-replay guarantee.

## Verify

`npm run typecheck --workspace @moevibe/site-bridge-server`

`npm test --workspace @moevibe/site-bridge-server`

Tests use a real loopback HTTP server and official SDK client for initialize/list/call; test BFF CSRF/session enforcement, scope intersection, site bindings, revocation, unknown input, draft boundaries, SSRF address checks and durable local writes. Live WordPress/provider integrations require staging validation by the operator.

Primary references: https://ts.sdk.modelcontextprotocol.io/ ; https://www.npmjs.com/package/@modelcontextprotocol/sdk?activeTab=versions ; https://modelcontextprotocol.io/specification/2025-11-25/basic/authorization ; https://github.com/modelcontextprotocol/typescript-sdk/blob/v1.x/src/examples/server/simpleStatelessStreamableHttp.ts .
# Current local development update — 2026-10-15

Nine scoped MCP tools now include `get_policy`, `get_operation` and owner-approved `trash_draft`. Bindings default to `approvalMode: "ask"`; the separate loopback owner UI can select ask/auto/full, and all modes require important-deletion approval. See [client setup, limits and migration](../../docs/CLIENTS-AND-APPROVALS.zh-TW.md) and [current verification](../../docs/CURRENT-VERIFICATION.zh-TW.md). Production owner authentication and live WordPress validation are pending. Original documentation below predates these changes.

