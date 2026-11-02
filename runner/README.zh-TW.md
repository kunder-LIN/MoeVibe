# MoeVibe 隔離預覽服務

此元件提供隔離預覽服務及容器建置配方。本機已建立專案專用的 QEMU／Debian 測試環境，操作方法見 [本機隔離環境](../docs/LOCAL-ISOLATED-TEST.zh-TW.md)。當前驗收以該文件連結的實測紀錄為準；協定測試不能替代實際容器驗收。網站上的一般內容管理不依賴此服務。

服務預設只監聽 `127.0.0.1:8768`。遠端使用必須由擁有者在既有測試主機配置 HTTPS 反向代理。MCP 呼叫不能指定 URL、金鑰、容器映像或 shell 命令。

## 準備與信任邊界

1. 在既有隔離測試主機準備乾淨 WordPress 程式於 `fixture/wordpress`，不放 `wp-config.php`、正式資料庫、uploads、金鑰或正式資料。以外掛或主題為目標時，測試副本必須與工作區的來源雜湊一致；不能以不同版本冒充原站。
   0.4.0-alpha.3 建置前先從原始碼包執行 `python scripts/prepare-build-compiler.py`；它只取得 package-lock 鎖定的三個編譯套件並校驗 SHA-512，不執行安裝腳本、不更新版本。將 `.cache/isolated-runner/compiler/node_modules` 放到 Docker 建置目錄的 `compiler/node_modules`；本機 VM 的 `push-runner` 會依 `compiler-lock.json` 再逐檔校驗並複製。
2. `Dockerfile` 的 `BASE_IMAGE`（Debian bookworm 系列）與 `NODE_IMAGE`（Node 24）由擁有者以確定的 `@sha256` 指定。初次建置需要網路取得系統套件；執行候選程式時完全禁止網路。`prepare_fixture.py` 在尚未加入候選程式前建立合成 WordPress 資料庫；每次測試複製全新的資料庫副本，沒有共用執行中的資料庫。
3. 將建置及驗收過的映像固定為不可變內容 ID，例如 `sha256:…`，或登錄檔摘要 `名稱@sha256:…`。服務不會拉取新映像或跟隨可變標籤。
4. 在服務主機建立獨立的 32 字元以上金鑰檔，只允許服務帳號存取。不要把金鑰放入 repository、命令列、容器、日誌或 AI 對話。
5. 執行 `python3 service.py --key-file 私有金鑰檔 --image 已驗收的映像摘要 --jobs 私有暫存目錄`，並由本人在 MoeVibe「整合與環境」填入服務網址與同一金鑰。

容器不掛載 Docker socket、主機 home、服務金鑰或真實網站目錄；只讀掛載這次簽署的候選資料。每次建立獨立程序、暫存檔案與合成 MariaDB；禁止網路、唯讀根目錄、限制 CPU／記憶體／程序數。受信任的 supervisor 與不受信任的 PHP／JS／瀏覽器使用不同 UID，簽署金鑰留在容器之外。

Chromium 保留自身沙箱。`policies/playwright-seccomp.json` 保留上游原文；另外的 `moevibe-seccomp.json` 是專案衍生規則，原因與來源見 [規則說明](policies/README.md)。沒有授予 `SYS_ADMIN`、`DAC_OVERRIDE` 或 `KILL`；子程序回收使用子程序自身的 UID。

服務預設容器總時限 48 秒，站長可用 `--timeout-seconds` 指定 30–120 秒。0.4.0-alpha.2 使用簽章 `/v1/jobs`、`/v1/status`、`/v1/cancel`，每次 HTTP 等待 10 秒，容器執行在背景完成。本機軟體模擬使用容器 120 秒、瀏覽器最多 90 秒；MCP 不能延長時限。舊 `/v1/run` 同步端點保留，僅該端點使用預設 55 秒與站長常數 `MOEVIBE_RUNNER_TIMEOUT`（10–180 秒）。

`jobs.py` 必須和 `service.py` 一起安裝在僅管理者可修改的目錄，服務支援 `python3 -I` 隔離啟動。每個服務一次執行一個容器，最多四個進行中／排隊工作及 100 份收據；提交新工作時清理超過一小時的已終止收據。工作摘要不可替換，取消不會留下可部署的通過證據；重啟時未完成工作標示 interrupted，不重播程式。`/v1/health` 只證明服務連線，實際執行驗證另由成功預覽提供。

檢查包括來源基準、PHP／JS 語法、原生套件啟用、HTTP 與 Chromium 首頁渲染。這是 smoke test；不能推論所有業務功能、付款、寄信或不同瀏覽器都正確。新增 PHP 部署到正式 WordPress 後具有該 WordPress 程序的存取能力，執行前隔離並不會保留到正式站。

## 本機驗收與範圍

- 已真正建置映像並核對程序／檔案／網路隔離、超時與資源限制。
- 已完成合成 JS＋CSS＋PHP 工作包的真實預覽、核准、部署、前台讀回及回復；成功結果綁定目前映像與來源摘要。
- 已確認候選程式不能改寫驗收結果、探查主機檔案或對外連線；致命錯誤與無限迴圈沒有取得通過收據，容器均被回收。
- Avada／Fusion 要放入具備授權的測試副本；本 repository 與發行套件不包含供應商程式。

`python scripts/verify-runner-protocol.py` 的 12 項檢查涵蓋摘要、路徑、合成資料限制、HMAC、nonce、時限、背景工作、固定編譯配方與來源綁定；其中容器回應是明確標示的測試替身。真實容器另由 `qualify_runtime.py` 驗證，真實簽章取消由 `scripts/verify-runner-cancel.py` 驗證。

## 固定瀏覽器編譯

`/v1/build` 使用相同 HMAC、來源摘要及容器限制，和預覽共用單一容器執行鎖。TypeScript 5.9.3 先檢查所有工作副本中的 TS／TSX／JSX／JS，再以 esbuild 0.28.2 打包一個入口；不執行候選模組、專案設定、套件 scripts 或使用者提供的編譯器插件。編譯器只讀固定標準型別庫與記憶體中的來源；相對匯入不能逃離工作副本。

輸出上限 256 KiB，工作程序時限 40 秒，外層容器時限另有上限。同步編譯使用站長設定的 HTTP 等待時限；逾時或回應不確定時不自動重送。編譯成功不會記為 WordPress 執行成功，也不部署；產物先回寫工作副本，之後走獨立的預覽與本人核准。
