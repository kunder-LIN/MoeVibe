# @moevibe/site-bridge-react

React 19 SDK for a same-origin Site Bridge BFF. WordPress credentials and MCP bearer tokens belong only on the server. This client has no token storage or management-secret input.

```tsx
import { SiteBridgeProvider, useSiteBridge } from '@moevibe/site-bridge-react';

function DraftCount() {
  const { client, session, loading, error } = useSiteBridge();
  // Pass an AbortSignal to every request owned by an effect or dismissible UI.
  // client.content('post', 'draft', signal) returns {items,total,page,per_page}.
  return <p>{loading ? 'Loading…' : session?.authenticated ? 'Connected' : error ?? 'Sign in'}</p>;
}

export function App() {
  return <SiteBridgeProvider><DraftCount /></SiteBridgeProvider>;
}
```

The provider loads `GET /api/session`. `useSiteBridge()` exposes `client`, `session`, `setSession`, `loading`, and `error`. A 401 invalidates the local session. The typed client can also be created independently with `createSiteBridgeClient()`.

All requests use `credentials: 'same-origin'`. Session/dev-session responses supply an in-memory CSRF token, sent as `X-CSRF-Token` for writes. Logout clears that token. `basePath` must be a same-origin absolute path (default `/api`). Error responses become `SiteBridgeError` with `code`, `message`, and HTTP `status`.

## Client methods

- `session(signal?)`, `devSession('demo', signal?)`, `logout(signal?)`
- `site(signal?)`, `content(type, status?, signal?)`, `getContent(id, signal?)`
- `createDraft(input, signal?)`, `updateDraft(id, input, signal?)`
- `media(signal?)`

`devSession` is only for an explicitly enabled loopback development server. Production must implement an authenticated session exchange; never expose a management bearer token as a frontend environment variable.

Cancellation aborts browser waiting and suppresses stale UI updates. It cannot undo a write already committed by the server. Reload after an interrupted write to establish the actual persisted state.
