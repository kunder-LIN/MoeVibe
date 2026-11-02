> **DOT / Linux 候選 alpha.17**：Linux 已新增加密憑證保管與 device-code。請先讀原始碼根目錄的 `README_DOT.zh-TW.md`；下文 Windows 安裝、DPAPI 與歷史版本敘述只適用原 Windows 流程。

> alpha.16：新增 `full-access` 用途。Codex 外掛提供 `upload_plugin_package`，直接傳送本機 ZIP 並由網站更新；一般使用者不需操作 CLI。網站須先明確授權對應 scope 及 autonomous 模式，且獨立復原就緒。現有連線仍沿用原權限，新增功能需重新同意。

> **0.4.0-alpha.9：** 與本版 WordPress 外掛搭配更新。部分完成的操作回傳 `partial`，CLI exit code 為 5；請逐項查結果，不要重送整批。網路等待不再占用共用憑證庫；同一客戶端／站台的登入與更新權杖仍會協調，避免重複交換憑證。

> **0.4.0-alpha.10：** 配合 WordPress 核准摘要修正發行；CLI 行為與 alpha.9 相同。

> **0.4.0-alpha.11：** 配合 WordPress 核准清單標題修正發行；CLI 行為與 alpha.10 相同。

> **0.4.0-alpha.13：** 配合長期授權與自動續期。暫時連線失敗會保留登入；網站支援安全恢復時，遺失的續期回覆可在短時間內取回。請一起更新網站外掛與本機 CLI。

# MoeVibe CLI 0.4.0-alpha.15

Windows、Node.js 24+，不需要 npm install 或全域安裝。這個 CLI 與本機 MCP stdio 橋接使用同一個 MoeVibe OAuth 連線；相容 MoeVibe 0.3.0 以上網站端。

MoeVibe 0.4.0-alpha.8 的 WordPress 外掛已內附本 CLI。到網站後台「MoeVibe → CLI 與本機 MCP」下載，解壓後在 `moevibe-cli` 資料夾開啟 PowerShell，複製頁面中已填好網站網址及站台別名的登入指令。內附 ZIP 與獨立 CLI ZIP 內容完全相同，不包含任何登入資料；下載不會自動授權。

## 客戶端獨立授權

登入、呼叫、stdio MCP 與登出都使用相同 `--client` 與 `--site`。Codex 用 `--client codex`，Claude Code 用 `--client claude`；其他客戶端可取小寫英數代號。各自註冊獨立 OAuth client 與連線，可以分別撤銷，並各自保留寫入 journal。

未指定 `--client` 時沿用舊版登入，不會自動遷移，也不推測它屬於誰。要保留原有草稿請繼續使用原登入；另建命名空間會建立新連線與服務帳號。這不是同一 Windows 帳號內的程序隔離。

`--new` 會拒絕覆蓋有效或結果待確認的登入；先查看狀態或於網站確認撤銷。登出會保留公開的 client 註冊資訊，不會保留 token。

網站端 alpha.5 的同意頁會保留同一客戶端原連線的已選功能。單純擴權且資料範圍不變時，成功換證才啟用新授權；縮權、降低模式或改資料範圍仍立即停用舊憑證。後台區分等待換證、已核發但尚未使用，以及有效。

網站端 alpha.13 的授權與更新憑證持續有效，直到本人撤銷；存取憑證仍為 15 分鐘，由客戶端背景更新。更新外掛時，原本仍有效的連線與更新憑證會保留原身分、草稿與權限，自動改為長期有效；已過期或撤銷的資料不會復活。擴大權限仍須本人同意；安全偵測、帳號停用或失去管理資格也會阻止存取。

alpha.13 服務端提供最長 120 秒的相同續期回覆恢復，資料加密儲存；CLI 在這個期限內最多立即重試一次，並保留程序重啟後的恢復資訊。後繼更新憑證一旦已使用，或超過恢復期限，舊憑證重送仍受重放防護。一般斷線、代理錯誤與 5xx 不會刪除登入。寫入只有在網站明確回覆尚未執行時才可換證後重送原請求；未知結果仍先查操作紀錄。正式 ChatGPT／Claude 的自動換證須由各原客戶端另外驗證。

## 登入與讀取

在本目錄執行（原始碼根目錄則使用 `node cli/moevibe.mjs`）：

```powershell
node moevibe.mjs --client codex auth login --site mysite --url https://example.com/mcp --profile management
node moevibe.mjs --client codex auth status --site mysite
node moevibe.mjs --client codex plugins list --site mysite
node moevibe.mjs --client codex access list --site mysite
```

登入會開啟網站同意頁。確認客戶端包含「Codex」及「MoeVibe CLI + local MCP」、回呼是 127.0.0.1，勾選要開放的功能，再完成網站授權。`--no-browser` 只輸出同意頁網址供手動開啟；等待上限五分鐘。不在聊天或命令列參數輸入 token。

## 兩種 AI 模式與開發工作區

後台提供「網站管理」（`management`）與「進階」（`developer`）；預設登入指令為網站管理。舊的 `read-only` 與 `content` profile 保留相容性。權限與資料範圍仍以網站同意頁確認為準。

新增 `node moevibe.mjs --client codex call inspect_frontend --site mysite --input frontend.json`，讀取本站公開頁面的伺服器輸出摘要；輸入檔例如 `{"id":123}`。新工具需要網站同意，不能用此結果宣稱瀏覽器畫面或互動已通過。

```powershell
node moevibe.mjs --client codex auth login --site mysite --url https://example.com/mcp --profile developer
node moevibe.mjs --client codex access request --site mysite --profile developer
node moevibe.mjs --client codex code pull --site mysite --target plugin:your-plugin --input selected-files.json --request-id task-pull-001
node moevibe.mjs --client codex code show --site mysite --workspace <workspace_id>
node moevibe.mjs --client codex code propose --site mysite --workspace <workspace_id> --input changes.json --request-id task-patch-001
node moevibe.mjs --client codex code validate --site mysite --workspace <workspace_id> --request-id task-validate-001
node moevibe.mjs --client codex code package --site mysite --workspace <workspace_id> --request-id task-package-001
```

用途為 `read-only`、`content`、`management`、`developer`，最高層包含低層。不可同時傳 `--profile` 和 `--scopes`。本功能需網站端 0.4.0-alpha.1；0.3.x 僅支援原有工具。`selected-files.json` 可為 `{"paths":["plugin.php","assets/app.js"]}`；來源套件必須先由本人納入範圍。依 `tools list` 的 schema 製作 changes JSON，舊檔需附 SHA-256。

`code preview` 需要隔離 runner；`code deploy` 還需要同一摘要的驗證／預覽收據與本人核准。本機合成環境已通過實際容器、部署健康檢查及回復驗收，正式主機與任意第三方套件仍需各自驗證。`code package` 可匯出 ZIP，但不部署。已存在套件只匯出補丁 ZIP。PHP、JS 語法驗證也不代表執行通過。

0.4.0-alpha.2 的預覽立即回傳背景工作，再查詢原工作或取消；不必讓同一 HTTP 請求等候整個容器完成：

```powershell
node moevibe.mjs --client codex code preview --site mysite --workspace <workspace_id> --request-id preview-001
node moevibe.mjs --client codex code progress --site mysite --workspace <workspace_id> --preview <preview_id>
node moevibe.mjs --client codex code cancel --site mysite --preview <preview_id> --request-id cancel-001
node moevibe.mjs --client codex media upload --site mysite --file picture.png --request-id picture-001
```

圖片指令自動分段、校驗與送入原生圖片處理，預設上限 16 MiB，仍依站長設定及目前授權決定。舊連線需重新同意新增動作。保留原 `request-id` 查回操作；待核准或結果未知時會停止，不會以新編號重送。

寫入建議每次明確保存 `--request-id`。結果未知時先查原操作，不改用新編號重送。工作區指令省略編號會生成 UUID；它不是跨次重新執行的固定鍵。

## 新增權限

```powershell
node moevibe.mjs --client codex access request --site mysite --scopes read,site:inspect,plugins:read,themes:read,health:read,cron:read,integrations:discover,content:draft,media:read,content:trash
```

列出的範圍是這次授權的完整集合，要保留的舊權限也須包含。省略 `--scopes` 時使用 WordPress 後台儲存的功能選擇。只有本人在網站完成同意才生效，取消不影響原有效登入。變更授權時保留相同服務帳號與草稿，舊憑證及舊待核准操作失效；alpha.13 在權限、模式與資料範圍完全相同時保留原授權版本，不因重複同意使其他有效憑證失效。

連線已過期／撤銷時，用 `auth login --new --url ...` 建立新連線。這會產生新服務帳號，不自動接管舊連線草稿。不要把 `--new` 用作一般增加權限的捷徑。

## 本機 MCP

在支援本機 stdio 的客戶端設定這個命令，路徑改為自己的解壓位置：

```json
{
  "command": "node",
  "args": ["C:/Tools/moevibe-cli/moevibe.mjs", "mcp", "serve", "--site", "mysite", "--client", "codex"]
}
```

兩個入口須使用相同 Windows 帳號、站台別名及登入目錄。預設為 `%LOCALAPPDATA%/MoeVibe/auth`；如指定 `--profile-dir`，兩邊都要指定相同路徑。程式只在 stdio 輸出 MCP JSON，不開公開 HTTP 服務。

這不會讀取、複製或修改 Codex／Claude／ChatGPT 自己的憑證。雲端遠端連接器仍各自授權，無法連到這個本機 stdio。

## 命令與結果

`--help` 列出全部指令。`call <工具> --input <JSON 檔>` 可使用本版已分類的服務端工具；其他未分類工具一律拒絕，需更新相符版本。固定 schema 由 `tools list` 提供。不能任意執行 WP-CLI、PHP、SQL 或 REST route。

輸出為 JSON，含 `schema_version: 1`。成功操作結果與待核准收據寫 stdout；無法執行的錯誤寫 stderr。exit 0＝成功，2＝待核准，3＝未登入／需重新登入，4＝權限不足／拒絕，5＝操作失敗／結果未知／遠端撤銷未確認，6＝不支援，64＝輸入錯誤，其他錯誤＝1。`--json` 可明示意圖，輸出格式本來就是 JSON。

寫入檔必須提供固定 `request_id`。本機保存加密的請求雜湊與操作 ID；同一編號再次呼叫只查原操作，不重新提交。回應遺失時用 `operations status <operation_id>` 查狀態。待核准時到收據的 WordPress 網址確認，CLI 沒有自核准／`--force`／`--yes`。

```powershell
node moevibe.mjs --client codex auth logout --site mysite
node moevibe.mjs --client codex auth forget-device --site mysite
```

`logout` 撤銷服務端連線並移除本機憑證；網路中斷時先停用本機登入，回報遠端撤銷尚未確認及後台入口。`forget-device` 只清除本機，不會撤銷遠端權限。

## 保管與支援邊界

- Windows CurrentUser DPAPI 加密，登入資料夾 ACL 只允許目前 Windows 使用者。加密檔不是可攜式明文設定，另一帳號／電腦不能直接解密。
- CLI 與橋接共用同一個登入管理模組，透過 Windows 核心檔案鎖序列化存取。這版採同一模組加跨程序鎖，沒有常駐 named-pipe broker；減少額外 IPC 服務，但不隔離相同 OS 使用者下的其他程式。
- 憑證更新前先原子保存 `refresh_uncertain` 及開始時間。只在網站宣告的安全恢復期限內重送相同 refresh；舊版網站或超過期限時停止重送，保留資料並提示查網站診斷。不能把結果不明當成已撤銷，也不能無限重試。
- 程序中斷時系統釋放檔案鎖。正常互斥等待十秒；若另一個入口正在等網站同意，先完成登入再重試讀取。
- macOS／Linux 的憑證保管尚未實作。Windows 系統 DPAPI 無法解鎖時會停止，不降級明文儲存。
- 外掛管理、內容、批次及工作區可透過 `call` 使用；`tools list` 只列出目前網站環境與授權真正可用的工具。`updates plan`、`jobs status` 不是本版捷徑，請使用具名工具與 `read_job`。

實作參考：[Microsoft CurrentUser ProtectedData](https://learn.microsoft.com/en-us/dotnet/api/system.security.cryptography.protecteddata)。正式網站的新 OAuth 授權由使用者執行；開發測試只使用隔離站的合成資料。
