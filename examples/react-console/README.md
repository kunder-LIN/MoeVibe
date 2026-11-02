# MoeVibe console

A responsive Traditional Chinese React 19/Vite example using the same-origin BFF. From the repository root:

```sh
npm install
npm run build --workspace @moevibe/site-bridge-react
npm run dev:server
# In another terminal:
npm run dev:console
```

Open `http://127.0.0.1:5173`. The Vite proxy forwards `/api` to `http://127.0.0.1:3333` and preserves Origin. Configure and run the server's loopback development mode as described in the root README, then explicitly choose “登入本機 Demo”. This button is not a production login system.

The console lists article and page drafts together, published articles, published pages, and media metadata. It creates/edits drafts only. It never publishes, deletes content, uploads media, or renders CMS HTML. The draft editor treats HTML as text, with a focus trap and Escape/Cancel dismissal.

A synchronous in-flight guard prevents repeat submits. Navigation and dismissal abort outstanding requests, and completion handlers ignore aborted responses. Aborting a write does not promise rollback; the UI explains that already-saved changes may remain.

No WordPress application passwords, MCP tokens, or local/session-storage credentials are used. The browser receives only a session cookie and an in-memory CSRF value. Keep frontend variables free of server secrets.

```sh
npm run build --workspace @moevibe/site-bridge-console
npm run test --workspace @moevibe/site-bridge-console
```

Tests cover duplicate saves, cancellation, late results, newer navigation, expired authentication, and dismissal without writes.
