---
name: connect-wordpress
description: Connect, inspect, reauthorize or disconnect the user's own MoeVibe WordPress website in Claude Code using browser authorization. Use for MoeVibe connection setup and troubleshooting.
---

# MoeVibe 快速連線

使用此外掛的 `moevibe` MCP 工具。支援 Windows 與 Node.js 24+；WordPress 端需安裝並啟用 MoeVibe MCP。工具未出現時，請使用者重新啟動 Claude Code／開新對話，並以 `/plugin` 確認 `moevibe@moevibe-local` 已啟用；不要重寫 Claude 設定或索取憑證。

這是一般使用者的連線流程，不需要開啟 MoeVibe 原始碼專案、安裝開發依賴或執行 CLI 登入。只用下列外掛工具完成連線；不要因一般連線需求開始掃描專案、跨對話查找或改裝外掛。使用者明確要求故障調查時，才另行進入開發排錯。

1. 先用 `list_sites` 找使用者指定網站的既有別名；只在缺少目標網站時詢問網址。接受 HTTPS 網址或完整 `/mcp`，子目錄網站保留子目錄。
2. 用 `connect_site`。只有連線／查看需求時採 `read-only`；明確網站管理需求用 `management`；程式編輯開發需求用 `developer`；使用者明確要求最高權限或更新 MoeVibe 本身才使用 `full-access`。權限與自動執行方式最終由本人在 WP 同意頁確認。沿用既有 `site`，不任意改別名建立新連線。
3. 若回傳 `awaiting_authorization`，顯示可點擊的 `authorization_url`，請本人在瀏覽器登入與授權。不得代按同意、填入正式帳密、讀取憑證庫，或要求貼上 code、token、cookie。連結只供這次授權，勿寫入專案文件。
4. 用 `connection_status` 查結果。等待使用者操作時避免忙碌輪詢；收到已完成訊息後立即查一次。只有 `authenticated` 才能說連線完成，並說明實際授權範圍及版本差異。
5. 同意取消或失敗不等於舊登入失效。回應的 `last_login` 與目前連線狀態分開解讀；先查現況，不重複建立授權。

這個外掛使用獨立的 `claude` 客戶端命名空間，網站上會顯示為「Claude Code · MoeVibe CLI + local MCP」。它不會沿用 Codex 或未指定客戶端的登入；各 AI 的授權分別稽核、分別撤銷，不要建議合併或共用。

增加權限使用相同 `site`、`url` 和 `reauthorize: true`，保留原連線與草稿。`new_connection: true` 僅在原連線已確認失效且使用者明確要求另建時使用；它不接管舊草稿。`cancel_connection` 只取消本次等待；`disconnect_site` 用於使用者要求撤銷連線。

若 MCP 程序在授權中重啟，原回呼失效；先查 `connection_status`，沒有完成的登入才重新連接。勿把暫時網路錯誤當成必須清除登入。

`installation_incomplete`／`installation_unreadable` 是本機程式檔案問題：請使用者重新執行同一套件的 `Install-MoeVibe-Claude.cmd`，再重新啟動 Claude Code。`vault_unavailable` 是 Windows 憑證保管暫時不可用，先保留原連線；不要推定帳密失效、清空憑證或要求 CLI 登入。連線工作不得以名稱相近為由移除其他外掛。
