# 架構與第一版界線

這是原創實作 MoeVibe，不是 WPVibe 原始碼、商標或相容性認證。

## 三個可分開使用的部分

1. `wordpress/`：WordPress 外掛，將受限文章、頁面、媒體資料提供給 Node bridge。
2. `packages/server/`：共用 MCP server、WordPress adapter、參考 CMS，以及 React 管理介面的同源 BFF。
3. `packages/react/`、`examples/react-console/`：可安裝的 React SDK 和示範管理畫面。

AI client → HTTP MCP → 權限檢查 → 指定站台 adapter → WordPress 或參考 CMS。

React browser → 同源 session cookie + CSRF → BFF → 同一站台 adapter。

管理憑證只在 server；React bundle、localStorage 與一般前台頁面不應包含 WordPress Application Password 或 MCP bearer token。既有 React 網站必須有後端／CMS adapter 才能持久化編輯；只插入元件不能控制任何任意 React 程式或修改部署中的原始碼。

## 範圍

- 讀取站台資訊、文章與頁面、媒體 metadata
- 建立草稿與修改既有草稿
- WordPress 草稿與文章擁有者限制由外掛再次檢查
- 不提供發布、刪除、安裝其他外掛、管理帳號、修改權限、任意 SQL、shell 或任意 URL 存取
- 媒體第一版只有 metadata，沒有上傳、替換或刪除
- React console 是操作資料的範例，不是視覺化 Avada / Gutenberg 編輯器

## 身分驗證方向

WordPress Application Password 用於「Node bridge → WordPress」。

正式遠端 MCP 用外部 OAuth 授權供應商簽發的 access token 驗證「AI client → bridge」。Bridge 是 resource server，不負責自製帳密、OAuth 登入頁或正式 token 簽發。使用者在自己的授權供應商授權 AI 存取自己的站台；這不是網站直接取得 ChatGPT 密碼，也不等於已整合 Sign in with ChatGPT。

本機開發登入與合成 bearer 僅用於隔離測試。正式環境須完成外部 provider、HTTPS、issuer/audience、site binding、scopes、撤銷和部署檢查。沒有配置與驗證之前，不應把開發伺服器公開。

## 參考官方文件

核對日期：2026-10-09。部署時仍需檢查帳號與產品當時支援情況。

- [MCP TypeScript SDK](https://ts.sdk.modelcontextprotocol.io/)
- [MCP server 與 transport](https://ts.sdk.modelcontextprotocol.io/server)
- [MCP authorization specification](https://modelcontextprotocol.io/specification/latest/basic/authorization)
- [OpenAI：MCP authentication](https://developers.openai.com/plugins/build/auth)
- [OpenAI：Developer mode and MCP apps](https://help.openai.com/en/articles/12584461-developer-mode-and-mcp-apps-in-chatgpt)
- [WordPress REST authentication](https://developer.wordpress.org/rest-api/using-the-rest-api/authentication/)
- [WordPress REST custom endpoints](https://developer.wordpress.org/rest-api/extending-the-rest-api/adding-custom-endpoints/)

OpenAI 的正式 OAuth 連接需要 resource metadata、供應商 discovery、authorization-code + PKCE，以及正確 audience/scopes。實際 callback URI 應從連接設定頁複製，不能猜測。ChatGPT 不能直接連到此測試用 localhost；遠端連線或官方支援的通道需另外設定，本次不部署。
