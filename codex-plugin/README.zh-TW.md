> **DOT / Linux 候選 alpha.17**：Linux 已新增加密憑證保管與 device-code。請先讀原始碼根目錄的 `README_DOT.zh-TW.md`；下文 Windows 安裝、DPAPI 與歷史版本敘述只適用原 Windows 流程。

# MoeVibe Codex 外掛

Windows、Node.js 24+ 與支援 `codex plugin add` 的 Codex。搭配同版 MoeVibe WordPress 外掛；免 npm install、免手寫 MCP 設定。此 ZIP 是本機外掛市集套件，不能上傳到 WordPress 的「安裝外掛」。

## 選擇安裝包

- `moevibe-codex-<版本>.zip` 是下方介紹的安裝器包，需完整解壓後執行 `Install-MoeVibe.cmd`，不能直接交給「新增外掛程式」的壓縮檔上傳欄位。
- `moevibe-codex-upload-<版本>.zip` 是另外提供的單一外掛匯入包。在「新增外掛程式 → 選擇檔案」選這份 ZIP，保持壓縮即可。它包含相同的外掛、技能、圖示及 CLI；只調整外層資料夾結構。仍須 Windows 與 Node.js 24+。
- WordPress 後台既有下載仍提供安裝器包；直接匯入包的交付與實測範圍以本次修正報告為準。匯入包不包含外層安裝器的完整性與空白憑證自動測試。

## 安裝與快速授權

1. 在 WordPress 更新／安裝 **moevibe-wordpress** ZIP，啟用 MoeVibe MCP。到「MoeVibe → AI 連線 → Codex 快速連線」下載本套件。
2. 將整份 ZIP 解壓到固定資料夾，例如 `C:\Tools\moevibe-codex`。執行 `Install-MoeVibe.cmd`；它透過 Codex 官方命令新增本機市集並安裝外掛。套件不含 Node.js，不自動下載軟體。也可以在 PowerShell 執行 `powershell.exe -NoProfile -ExecutionPolicy Bypass -File .\Install-MoeVibe.ps1`。
3. 安裝器會核對套件檔案，並以一次性的空白測試資料確認連線工具與 Windows 憑證功能正常。看到「Installed and verified」後重新啟動 Codex，開新聊天，**不必開啟專案或執行 CLI 登入**。在外掛清單確認 **MoeVibe WordPress** 已啟用，貼上 WP 後台提供的連線提示，或說：「用 MoeVibe 連接 https://example.com」。
4. 瀏覽器開啟網站授權頁。核對網站、Codex 客戶端名稱、模式與資料範圍，由本人同意。回到 Codex 說「授權好了」，它會查詢結果與兩端版本。

只要連線時預設唯讀；要管理網站可指定「網站管理模式」，要編輯程式則指定「進階模式」。實際權限仍由 WP 同意頁決定。下載與安裝本套件本身不授予網站存取權。

## 登入、更新與移除

- 本機憑證沿用 MoeVibe CLI 的 Windows CurrentUser DPAPI 與私有 ACL，命名空間是 `codex`。相同站台別名可沿用既有 CLI 登入；其他客戶端與未指定客戶端的登入不會自動搬移。
- 可同時連接多個網站；每次操作必須明確指定站台。沒有跨聊天共用的「目前網站」。
- 增加權限用相同站台重新授權，取消保留原有登入。外掛重啟後，已完成登入可繼續使用；尚未完成的瀏覽器回呼需查狀態後重新發起。
- 更新時把新版解壓到同一固定資料夾，重新執行安裝器，再重啟 Codex。請保留此資料夾，市集仍以它為來源；不要放在暫存解壓目錄。
- 要撤銷網站存取，先請 MoeVibe 中斷該站連線，或在 WordPress 後台撤銷；單純從 Codex 移除外掛不會撤銷遠端授權。
- 安裝器只管理 `moevibe@moevibe-local`。不改其他 MCP 連線、外掛權限或登入。公開上架是另一個發行流程，本套件用於本機安裝。

若安裝器顯示無法完成安裝，先關閉 Codex，再重新雙擊 `Install-MoeVibe.cmd`。若聊天顯示「外掛檔案不完整」，也是重新安裝同一套件；原本的網站授權會保留。這類安裝問題不需要刪除登入或操作命令列。不要以相近的外掛名稱推定可移除的項目。

程式、Skills、MCP 設定與隨附 CLI 都是公開可檢查的來源；沒有固定網站、正式帳密或 token。安裝格式依 [OpenAI 官方外掛文件](https://developers.openai.com/plugins/build/plugins)。本機測試範圍與限制見同版發行說明。
