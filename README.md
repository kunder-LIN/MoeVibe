# MoeVibe

WordPress 的 AI 管理與開發橋接外掛，提供 MCP、OAuth、依用途授權、操作收據、程式草稿與備份回復。WordPress 外掛、CLI 與 Codex 配套目前版本為 **0.4.0-alpha.20**。

## 安裝

在 WordPress 的外掛上傳頁安裝 `moevibe-wordpress-0.4.0-alpha.20.zip`。[下載 MoeVibe 發行套件](https://github.com/kunder-LIN/MoeVibe/releases)

- WordPress 外掛目錄及主檔維持 `moeart-site-bridge/moeart-site-bridge.php`，以保留既有資料及相容性識別。
- Codex 使用 `moevibe-codex-0.4.0-alpha.20.zip`，完整解壓後執行內附安裝器。
- CLI 使用 `moevibe-cli-0.4.0-alpha.20.zip`，需要 Node.js 24 或更新版本。
- 更新前先備份。舊連線不會自動取得新增權限；增加權限仍需站長本人同意。

## 批次刪除已封存的連線

在「AI 連線 → 已授權連線 → 已封存」勾選本頁的連線，或選擇全部分頁的封存連線。核對每筆名稱與帳號後，按「確認永久刪除」。可刪除的紀錄限於本人已封存且已到期或撤銷的連線。

刪除會取消這些連線待核准的操作，保留草稿、服務帳號與操作紀錄。如果核對期間有人還原了其中一筆，網站會要求重新核對整批清單。

## GitHub 自動更新

alpha.19 起，在 WordPress 的 **MoeVibe → 更多 → 設定與環境 → 外掛更新**，設定儲存庫 `kunder-LIN/MoeVibe`。alpha 版需選「包含測試版」；若需要背景安裝，再勾選自動安裝並儲存。

每 12 小時透過 WP-Cron 檢查新版，依網站流量或主機排程觸發。下載時核對版本、ZIP、SHA-256，安裝沿用獨立備份與失敗回復流程。本機 Codex／CLI 仍需另行更新。詳見 [自動更新指南](docs/AUTO-UPDATES.zh-TW.md)。

## 開發

主要程式在 `wordpress/`；客戶端在 `cli/` 及 `codex-plugin/`。`packages/` 與 `examples/` 保留早期 Node／React 方案，其 package.json 的 0.1.0 不是 WordPress 發行版本。

以既有 lockfile 還原依賴，不自動更新依賴：

```powershell
npm.cmd ci --ignore-scripts --no-audit --no-fund
npm.cmd run verify:local
python scripts/package.py
```

真實 WordPress 測試需要隔離的本機 runtime；請先閱讀 [本地隔離測試說明](docs/LOCAL-ISOLATED-TEST.zh-TW.md)。不可將測試 fixture、帳密或正式資料加入儲存庫。發布新的 Release 時，先建立 draft，上傳 WordPress ZIP 和版本專用 checksums JSON，確認齊全後才發布；已發布版本的資產不覆寫。

## alpha.19 驗證紀錄

alpha.19 完整本地驗證 10 個步驟通過，包含 908 項真實 WordPress 檢查。最後一項 UI 錯誤提示修正後，精確發行 ZIP 再通過 88 項專項檢查，其中 GitHub 更新器 55 項。這兩組不能相加當作不重複功能數量。CLI 90 項中 87 通過、3 項 Linux 專項在 Windows 跳過。

上述 GitHub API 測試使用合成回應；不代表所有正式環境或未來背景升級已實測。歷史套件內的 VERIFICATION 文件保留當時記錄，不代表現行部署狀態。

WordPress 部分採 GPL-2.0-or-later；其他部分與第三方相依套件依各自 LICENSE。
