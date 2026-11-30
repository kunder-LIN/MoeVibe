# MoeVibe Claude Code 外掛

Windows、Node.js 24+ 與支援 `claude plugin` 的 Claude Code。搭配同版 MoeVibe WordPress 外掛；免 npm install、免手寫 MCP 設定。此套件是 Claude Code 本機外掛市集，不能上傳到 WordPress 的「安裝外掛」。

程式沿用 Codex 外掛的同一套本機 MCP（`cli/lib/codex-plugin.mjs`），只換成獨立的 `claude` 客戶端命名空間。網站上會顯示為「Claude Code · MoeVibe CLI + local MCP」，與 Codex 的連線分別授權、分別撤銷，不會沿用 Codex 或未指定客戶端的登入。

## 安裝

1. 在 WordPress 更新／安裝同版 **moevibe-wordpress** ZIP，啟用 MoeVibe MCP。
2. 將套件資料夾放在固定位置（例如 `C:\Tools\moevibe-claude`），執行 `Install-MoeVibe-Claude.cmd`。它會核對檔案雜湊，再以 Claude Code 官方命令新增 `moevibe-local` 市集並安裝 `moevibe@moevibe-local`。套件不含 Node.js，不自動下載軟體。
3. 重新啟動 Claude Code，開新對話，說：「用 MoeVibe 連接 https://example.com」。
4. 瀏覽器開啟網站授權頁。核對網站、客戶端名稱「Claude Code」、模式與資料範圍，由本人同意。回到 Claude Code 說「授權好了」，它會查詢結果與兩端版本。

只要連線時預設唯讀；網站管理用「網站管理模式」，程式編輯用「進階模式」。實際權限仍由 WP 同意頁決定。安裝本套件本身不授予網站存取權。

## 從原始碼建置

```powershell
node claude-plugin/build.mjs
```

輸出 `.cache/claude-package/<版本>/`，結構為 `.claude-plugin/marketplace.json` 與 `plugins/moevibe/`。執行時檔案來自 `cli/` 的公開清單，與 Codex 套件相同，另加 `claude-mcp.mjs` 入口。本機憑證沿用 MoeVibe CLI 的 Windows CurrentUser DPAPI，預設 `%LOCALAPPDATA%/MoeVibe/auth`。

## 更新與移除

- 更新時以新版覆蓋同一固定資料夾，重新執行安裝器，再重啟 Claude Code。
- 要撤銷網站存取，先請 MoeVibe 中斷該站連線（`disconnect_site`），或在 WordPress 後台撤銷；單純移除外掛不會撤銷遠端授權。
- 安裝器只管理 `moevibe@moevibe-local`，不改其他 MCP 連線、外掛或登入。

## 目前範圍

本套件尚未納入 `scripts/package.py` 的正式發行與 WP 後台下載；版本號跟隨 `cli/lib/codex-plugin.mjs`。升版時同步 `.claude-plugin/plugin.json` 的 `version`，並讓 `build.mjs` 的 `cliFiles` 對齊 `package.py` 的 `cli_files`。
