> **0.3.1 CLI＋MCP 整合版**：新增後台 CLI 下載與本站登入指令，詳 [安裝說明](INSTALL.zh-TW.md)。原權限與草稿限制沿用。

# MoeVibe standalone WordPress MCP · 0.2.0

See [繁體中文安裝與升級說明](INSTALL.zh-TW.md) and [verification boundaries](VERIFICATION.zh-TW.md).

This plugin contains stateless Streamable HTTP MCP, an OAuth authorization server and a WordPress administrator dashboard. No Node process or third-party relay is required. It is not affiliated with WPVibe. Requires WordPress 6.5+, PHP 8.2+, OpenSSL, HTTPS and InnoDB.

## Endpoints

- `/mcp`: OAuth bearer-authenticated JSON-RPC POST with JSON responses; notifications return 202; authenticated GET/DELETE return 405. Protocols 2025-03-26, 2025-06-18 and 2025-11-25.
- `/.well-known/oauth-protected-resource[/mcp]`: protected resource metadata.
- `/.well-known/oauth-authorization-server`: authorization server discovery.
- `/moevibe/oauth/register`: bounded dynamic public-client registration; grants no access.
- `/moevibe/oauth/authorize`: WordPress browser login and explicit administrator consent.
- `/moevibe/oauth/token`: authorization-code and rotating-refresh grants; exact resource required.
- Existing `/wp-json/moeart/v1` reads remain compatible; legacy writes fail closed with `moeart_mcp_approval_required` to prevent approval bypass.

## Tools and policy

Tools: site_info, get_policy, get_operation, list_content, get_content, list_media, create_draft, update_draft, trash_draft.

All writes require a stable request_id (8–80 ASCII letters/digits/._:-). Reuse returns the existing operation; reusing it for different arguments is rejected. After uncertain delivery read get_operation; never automatically retry with a new ID. Updates/trash also require the 64-character revision from get_content.

Scopes: read, media:read, content:draft, content:trash. Scope ceilings are enforced on every call and at execution. Ask reviews every write; auto permits creation but reviews updates; full permits ordinary scoped changes. Trash and removal/replacement of body/excerpt always require human approval. Only owned, unprotected drafts are writable. No publishing, permanent deletion or privileged administration tools exist.

Pending receipts contain operation_id, approvalRequired, executed, status, expires_at and approval_url. Approval binds the connection, encrypted snapshot, exact arguments, fingerprint and revision. No MCP approval/policy tool exists. Administration requires an HTTPS WordPress login cookie, administrator capability, nonce, origin checks and anti-framing headers.

## Storage and concurrency

The per-site moevibe_records table stores registrations, connections, hashed token identifiers, encrypted consent/operation payloads and metadata-only audit rows. A site-level database advisory lock serializes token consumption, policy/revocation and operation claims across PHP workers. Draft updates/trash additionally compare revisions under InnoDB row locks. A durable executing claim precedes WordPress hooks; interrupted writes never auto-retry.

Access tokens last 15 minutes, rotating refresh tokens 7 days, connection grants 30 days. Consumed code/refresh replay revokes its connection. Keys are generated only when an administrator enables MCP, encrypted using WordPress salts and never sent to clients. Host URL or salt/key changes invalidate access.

Approval payloads expire in 10 minutes, receipts are retained up to 30 days and audit events up to 90 days. Hourly WP-Cron cleanup depends on site traffic. Deactivation stops MCP and retains data; no automatic uninstall deletion is included.

## Dependencies and build

composer.lock pins League OAuth2 Server 9.3.0, Nyholm PSR-7 and dependencies. Original vendor sources are installed into wordpress/vendor, then PHP-Scoper 0.18.20 generates the MoeVibeVendor namespace in lib/. The installable ZIP includes the isolated runtime, licenses and dependency inventory. Users do not run Composer.

From source, with PHP 8.2+ and Composer:

    composer install --working-dir=wordpress --no-dev --no-scripts --no-plugins --no-audit
    composer install --working-dir=scripts/php-scoper --no-dev --no-scripts --no-plugins --no-audit
    cd wordpress
    php ../.cache/php-scoper-vendor/bin/php-scoper add-prefix --config=../scripts/scoper.inc.php --output-dir=../.cache/moevibe-scoped-0.2.0
    cd ..
    python scripts/build-wordpress-lib.py
    python scripts/package.py

Retain existing generated output before rebuilding. Do not update dependencies implicitly. Prefixing does not edit original vendor sources.

Tests are in the source package: wordpress/tests/security.php covers legacy adapter helpers with stubs. scripts/prepare-native-test.py prepares pinned tooling without system installation; scripts/verify-wordpress-native.py uses disposable real WordPress, MariaDB and HTTPS. scripts/verify-wordpress-clients.mjs checks native clients and the official SDK against that fixture. Synthetic credentials stay in excluded .cache.

## Deployment boundaries

Hosting must route MCP/OAuth discovery paths to WordPress, preserve Authorization, correctly recognize HTTPS and bypass caches. The plugin cannot configure Nginx, issue public TLS certificates or bypass WAF challenges. Do not manufacture HTTPS by trusting arbitrary forwarded headers. An existing /mcp page blocks enabling. Multisite and third-party plugin interactions require staging validation.

Client names are self-reported; consent shows the registered identifier and callback. Humans must inspect proposed changes. WordPress/host administrators and trusted plugin PHP code remain outside the MCP boundary. Other AI plugins keep independent permissions.

References: [MCP authorization](https://modelcontextprotocol.io/specification/2025-11-25/basic/authorization), [Streamable HTTP](https://modelcontextprotocol.io/specification/2025-11-25/basic/transports), [League OAuth](https://oauth2.thephpleague.com/authorization-server/auth-code-grant/), [WordPress REST permissions](https://developer.wordpress.org/rest-api/extending-the-rest-api/routes-and-endpoints/).
