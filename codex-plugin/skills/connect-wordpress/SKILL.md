---
name: connect-wordpress
description: Connect, inspect, reauthorize or disconnect the user's own MoeVibe WordPress website in Codex using browser authorization. Use for MoeVibe connection setup and troubleshooting.
---

## DOT / Linux 候選補充

Linux 使用 device-code，不開啟瀏覽器，也不接收 CLI 的 127.0.0.1 回呼。將 `authorization_url` 與 `user_code` 一起顯示給本人，提醒核對自己發起的短碼，再以 `connection_status` 查結果。缺少網站 device endpoint 時先停下，不能自動安裝正式站。`vault_unavailable` 在 Linux 代表金鑰／權限／Python 3 不符；檢查 `MOEVIBE_VAULT_KEY_FILE` 的私有檔案，不能印出內容。不要執行 Windows 安裝器修復 Linux。`login_uncertain` 先到網站查證，不重送或另建授權。預設 read-only；full-access 必須另取得本人明確指示。


# MoeVibe 快速連線

使用此外掛的 `moevibe-local` MCP 工具。支援 Windows 與 Node.js 24+；WordPress 端需安裝並啟用 MoeVibe MCP。工具未出現時，請使用者重新啟動 Codex／開新聊天，並檢查外掛已啟用；不要重寫 Codex 設定或索取憑證。

這是一般使用者的連線流程，不需要開啟 MoeVibe 原始碼專案、安裝開發依賴或執行 CLI 登入。只用下列外掛工具完成連線；不要因一般連線需求開始掃描專案、跨聊天查找或改裝外掛。使用者明確要求故障調查時，才另行進入開發排錯。

1. 先用 `list_sites` 找使用者指定網站的既有別名；只在缺少目標網站時詢問網址。接受 HTTPS 網址或完整 `/mcp`，子目錄網站保留子目錄。
2. 用 `connect_site`。只有連線／查看需求時採 `read-only`；明確網站管理需求用 `management`；程式編輯開發需求用 `developer`；使用者明確要求最高權限或更新 MoeVibe 本身才使用 `full-access`。權限與自動執行方式最終由本人在 WP 同意頁確認。沿用既有 `site`，不任意改別名建立新連線。
   最高權限的新版本包含 `site:admin` 原生後台，代表授權管理員的單一網站管理範圍；不是 Multisite 網路超級管理員。舊 full-access 不會自動取得新增權限，須依同一連線重新授權。依實際 scope 與工具清單區分已支援、環境未就緒及尚未授權。
3. 若回傳 `awaiting_authorization`，顯示可點擊的 `authorization_url`，請本人在瀏覽器登入與授權。不得代按同意、填入正式帳密、讀取憑證庫，或要求貼上 code、token、cookie。連結只供這次授權，勿寫入專案文件。
4. 用 `connection_status` 查結果。等待使用者操作時避免忙碌輪詢；收到已完成訊息後立即查一次。只有 `authenticated` 才能說連線完成，並說明實際授權範圍及版本差異。
5. 同意取消或失敗不等於舊登入失效。回應的 `last_login` 與目前連線狀態分開解讀；先查現況，不重複建立授權。

增加權限使用相同 `site`、`url` 和 `reauthorize: true`，保留原連線與草稿。`new_connection: true` 僅在原連線已確認失效且使用者明確要求另建時使用；它不接管舊草稿。`cancel_connection` 只取消本次等待；`disconnect_site` 用於使用者要求撤銷連線。其他 AI 客戶端的登入仍獨立。

若 MCP 程序在授權中重啟，原回呼失效；先查 `connection_status`，沒有完成的登入才重新連接。勿把暫時網路錯誤當成必須清除登入。

`installation_incomplete`／`installation_unreadable` 是本機程式檔案問題：請使用者關閉 Codex，重新雙擊原下載套件的 `Install-MoeVibe.cmd`，再開新聊天。`vault_unavailable` 是 Windows 憑證保管暫時不可用，先保留原連線；不要推定帳密失效、清空憑證或要求 CLI 登入。連線工作不得以名稱相近為由移除其他外掛。
