# WordPress 外掛的 GitHub 自動更新

此功能從 0.4.0-alpha.19 開始提供，更新的是網站上的 MoeVibe WordPress 外掛。本機 Codex／CLI 配套仍需另外安裝。第一次從 alpha.17 升級，須先以外掛 ZIP 安裝含有更新器的版本。

## 網站設定

1. 在 WordPress 開啟 **MoeVibe → 更多 → 設定與環境 → 外掛更新**；原生「外掛」清單也有「更新設定」連結。
2. 填入公開 GitHub 儲存庫的 `owner/repository`。目前不接受私人儲存庫、GitHub Enterprise、自訂下載網址或 PAT。
3. 選擇「穩定版」或「包含測試版」。穩定版不會安裝 alpha／beta／rc；目前開發中的 alpha 發布須選測試版頻道。
4. 按「儲存更新設定」及「立即檢查新版」。需要手動安裝時，按「備份並更新外掛」。
5. 要背景安裝才勾選「自動安裝此頻道的新版」。預設關閉；儲存庫未設定時不排程、不連到 GitHub。

安裝前須在「設定與環境」備妥外掛目錄以外、不可從網頁讀取的獨立恢復目錄。更新只適用單一網站，需 ZipArchive、檔案寫入權限及可成功回應的 HTTPS 前台與 WordPress 健康檢查。MCP 可以保持暫停，更新不會自行啟用它。

已設定來源後，WP-Cron 每 12 小時檢查最近 20 個 Release；未開啟自動安裝時只檢查版本。手動檢查至少間隔 60 秒。WP-Cron 依網站流量或主機排程觸發，並非保證準點；若 `DISABLE_WP_CRON` 為真，需由主機排程執行 WordPress 的到期工作。

自動安裝遵守 WordPress 的 `AUTOMATIC_UPDATER_DISABLED`、`automatic_updater_disabled` 及檔案修改政策，也會重新核對儲存設定的管理員是否仍有 `manage_options` 與 `update_plugins`。管理員權限被撤銷、設定改變、網站網址改變或外掛停用時，不沿用過期的安裝授權。AI 受委派後台工作階段不能更改此設定。

原生外掛清單會連到 MoeVibe 的更新設定。MoeVibe 使用自己的 WP-Cron 安裝流程，以沿用既有的校驗與獨立恢復機制；其他外掛的 WordPress 自動更新設定不受影響。

## 發布來源的必要內容

建立公開儲存庫後，每次 Release 同時上傳這兩個**打包產物**：

| 資產 | 以 alpha.19 為例 |
| --- | --- |
| WordPress 安裝包 | `moevibe-wordpress-0.4.0-alpha.19.zip` |
| 校驗清單 | `checksums-0.4.0-alpha.19.json` |

GitHub 自動提供的「Source code.zip」不是 WordPress 安裝包，不可替代第一項。ZIP 根目錄必須維持 `moeart-site-bridge/`，入口是 `moeart-site-bridge.php`，外掛名稱為 `MoeVibe`，入口版本須與 Release 標籤相同。

標籤接受 `0.4.0-alpha.19` 或 `v0.4.0-alpha.19`。正式版本使用 `主版.次版.修訂版`；測試版本使用 `-alpha.N`、`-beta.N`、`-rc.N`，可有額外數字段。更新器略過 draft、無法辨識的標籤，以及小於或等於目前安裝的版本。測試版請在 GitHub 標記為 prerelease。

`scripts/package.py` 已生成版本專用的校驗清單。內容是陣列，外掛項目至少包含：

```json
[
  {
    "file": "moevibe-wordpress-0.4.0-alpha.19.zip",
    "bytes": 123456,
    "sha256": "填入實際的64位小寫SHA256"
  }
]
```

以上數值僅示意；使用打包器的實際輸出，不要手填或上傳示意內容。先完成本地驗證，再建立 draft Release 並上傳 ZIP 與清單，確認齊全後才發布。發布後不要覆寫同一版資產；修正應增加版本。若最新版本缺檔或校驗失敗，更新器會顯示錯誤，不會改用較舊套件。

官方發布來源為 `kunder-LIN/MoeVibe`；套件不包含發布帳號憑證。實際版本與資產以 GitHub Releases 為準。

## 安裝與回復

- API 僅連到 `api.github.com`；資產起點限制為已選儲存庫的 `github.com/.../releases/download/...`。只接受 HTTPS 及允許的 GitHub 資產 CDN 重新導向，不保存暫時簽名網址。
- 下載前核對資產大小、清單與 GitHub 提供的 digest（若有）；下載後再次核對實際 SHA-256。這是套件完整性驗證，不是獨立的發行者數位簽章。發布帳號的安全性仍由 GitHub 儲存庫管理負責。
- 安裝前檢查 ZIP 路徑、PHP 語法、最低 PHP／WordPress 版本、外掛識別及版本。套件上限 16 MiB，解壓總量上限 64 MiB。
- 與既有本機 ZIP 安裝共用同一把更新鎖、備份、維護模式、逐檔讀回及實際 HTTP 健康檢查。失敗時由獨立恢復程式嘗試回復原始檔案。
- 同一個失敗或結果未確認的套件不會反覆自動安裝。先核對「上次安裝」與恢復紀錄，再勾選手動重試。新版本仍可由後續排程檢查。
- 回復範圍是外掛檔案，不包含新版已造成的資料庫或外部服務變更；發布前仍須驗證資料遷移的相容性。

## 驗證

專項入口：`python scripts/verify-wordpress-native.py --updater-only`。

完整入口：`npm.cmd run verify:local -- --upgrade-from <先前版本的外掛ZIP完整路徑>`。

測試用暫時 WordPress／MariaDB 與 loopback HTTPS。GitHub API、下載與重新導向使用合成回應，禁止真正對外下載；安裝、權限、排程、檔案變更、網站啟動與失敗回復使用真實 WordPress。正式 GitHub 端到端檢查需在建立儲存庫及發布資產後另做。

參考：[GitHub Release 資產 API](https://docs.github.com/en/rest/releases/assets)、[WordPress 排程生命週期](https://developer.wordpress.org/plugins/cron/scheduling-wp-cron-events/)、[WordPress 背景更新停用政策](https://developer.wordpress.org/reference/classes/wp_automatic_updater/is_disabled/)。
