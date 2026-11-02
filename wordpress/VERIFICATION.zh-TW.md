> **2026-11-03 alpha.19 候選**：GitHub 更新器、alpha.17／18 合併及本輪測試範圍見 [當前紀錄](../artifacts/auto-update-20261103/REPORT.zh-TW.md)。下方結果屬各次歷史驗證；本輪沒有正式 GitHub 發布或正式站部署。

> **2026-10-22 最新狀態：正式站已唯讀確認為 alpha.11；alpha.13 為長期授權與續期恢復候選，尚未安裝。** 新版保留有效連線的原身分與權限，取消日曆到期，並修正暫時錯誤造成的憑證遺失及重複同意。詳見 [本版說明](../docs/RELEASE-0.4.0-alpha.12.zh-TW.md)；當輪測試以 `artifacts/long-lived-auth-20261022/REPORT.zh-TW.md` 為準。下方各版狀態為歷史紀錄。

> **2026-10-22：0.4.0-alpha.10 核准標題修正候選。** alpha.9 已由使用者安裝並完成有範圍的正式站驗證；測試發現程式草稿垃圾桶／還原申請誤用共用權限名稱，alpha.10 修正新申請的標題與變更摘要。alpha.10 尚未安裝正式站。完整邊界與結果見 `docs/RELEASE-0.4.0-alpha.10.zh-TW.md` 及 `artifacts/production-verification-20261022/`。

> **2026-10-22：0.4.0-alpha.9 本地修正候選。** 當前驗證使用 `npm run verify:local`，包含七項架構問題的回歸與 ZIP 安裝內容比對。實際結果見工作目錄 `artifacts/architecture-fixes-20261022/VERIFICATION.json`，下方各版本均為歷史證據。本次不包含正式站、雲端 OAuth 或完整容器／瀏覽器驗收。

> **2026-10-16 alpha.8**：本次驗證與限制見 [本版說明](../docs/RELEASE-0.4.0-alpha.8.zh-TW.md) 與 [驗證紀錄](../artifacts/alpha8-20261016/verification.json)。未部署正式站；以下為歷史結果。

# 0.4.0-alpha.7 本機候選（2026-10-16）

CLI 憑證恢復與伺服器端 OAuth 診斷。測試數字與證據見原始碼包 `docs/RELEASE-0.4.0-alpha.7.zh-TW.md` 與 `artifacts/oauth-diagnostics-20261016/`。正式站目前為 alpha.6；alpha.7 尚未安裝。以下 alpha.5 段落中的「尚未安裝正式站」為當時狀態。

# 0.4.0-alpha.5 授權與後台介面驗證（2026-10-16）

本機候選，尚未安裝正式站。實際 Claude Code 四輪唯讀審查與 Codex 實測分開記錄，設計及已知限制見原始碼包 `docs/design/20261016-ui-ux/`。

- 原生 WordPress 6.8.3／PHP 8.5.11／MariaDB 11.4.8 來源安裝：380 項，內含換證接續 36 項、owner 列表與封存／證據狀態 33 項、原有草稿生命週期 30 項。
- 真正登入的 Chromium：56 項，含收合／未儲存輸入／名稱儲存／封存還原、CLI 客戶端切換、1440／390／320px，以及只請求 read 的客戶端經明確同意取得完整用途、交換憑證並讀取 MCP。
- 原生 CLI：46 項，含 Windows DPAPI、OAuth、stdio、兩程序共用一次 refresh、保留原連線升級、程式工作區、圖片上傳與登出。另有 CLI 單元 14 項、獨立命名空間 6 項及內附套件契約 22 項。
- 最後 ZIP 與測試安裝逐檔比對、alpha.4 → alpha.5 的原生升級結果另見 `artifacts/ui-ux-discussion-20261016/package-verification.json`，不將來源安裝誤稱直接安裝最終 ZIP。

沒有正式 ChatGPT 的新憑證使用證據，因此不宣稱正式站反覆過期已完全修復。新 client_id、7 天 refresh 期限、同版本重送撤銷與 commit 後回應遺失仍可能要求重新授權。本次未重跑所有外部 runner／整合／最低版本矩陣；npm audit、PHP WASM 未執行。

以下為歷史驗證，不是 alpha.5 的測試數量。

# 0.4.0-alpha.4 程式草稿驗證（2026-10-16）

本版延續 MCP＋CLI 與通用開發，增加草稿差異、可恢復垃圾桶及舊證據失效。正式站未安裝；最新套件與實測安裝內容的核對結果在 `artifacts/wordpress-package-verification-0.4.0-alpha.4.json`。

- 原生草稿 30 項：清單、差異、範圍、人工核准、垃圾桶／恢復、待核准操作取消、舊下載失效，以及正式套件目錄維持不變。
- 真實 Chromium 草稿 13 項：實際按鈕操作、保存與恢復內容、CSRF／跨來源拒絕、候選原始碼不執行、1440／390 像素版面。見 `workspace-drafts-browser-0.4.0-alpha.4.json`。
- 隔離開發生命週期另實測：真實通過的預覽在放棄／恢復後不能重用；取得新驗證及新預覽後，才核准部署、前台讀回及回復。見 `development-runtime.json`。
- 管理 115、核心更新 81、健康／大檔案與備份 28 項；原生編輯器 12 項與資料讀回 11 項。
- 新版 CLI 單元 14、下載契約 22、實際 CLI 46、後台 UI 23 項。Codex／Claude Code 實際工具呼叫與 SDK 連線使用合成站驗證，未更改持久 MCP 設定。
- 最低支援 WordPress 6.5／PHP 8.2 與 alpha.3 → alpha.4 的實際 ZIP 升級，包含舊連線、內容草稿、程式工作區及原始摘要保留。完整計數以 `minimum-wordpress-6.5-php-8.2.json` 及 `native-upgrade-0.4.0-alpha.4.json` 為準。

隔離執行器及編譯器來源未變，沿用逐檔雜湊一致的 22／4／3 項真實容器驗收；本版工作副本與該執行器的真實往返另有新測試。曾有一次預覽觸發 120 秒容器時限，結果拒絕部署；保留該失敗紀錄，沒有提高時限或將失敗當通過。預覽仍使用合成資料，不是自動複製正式整站。

以下 alpha.3 與更早內容保留為歷史紀錄。對應歷史原生收據另存於 `docs/evidence/0.4.0-alpha.3/`。

# MoeVibe 0.4.0-alpha.3 當前驗證

2026-10-16（Asia/Taipei）。核心是 AI 連接 WordPress 的通用管理與開發；選用外掛的專用整合不阻擋核心交付。本機實測與正式部署分開。各套有重複檢查，數量不能相加當成功能數。

- **實際 AI 客戶端**：Codex 原生 app-server 實際呼叫 inspect_site；Claude Code 經已登入帳號完成一次真正由模型發起的 inspect_site，讀回本版版本。只開合成站唯讀工具，未變更既有 MCP 設定。雲端連接器對正式新版網站的登入另驗。
- **最低版本**：WordPress 6.5、PHP 8.2.34、MariaDB 11.4.8；原生 OAuth、權限、核准及內附 CLI 下載套件已驗。最終 ZIP 的原生升級與精確檢查數以包裝收據為準。
- **開發完整流程 60 項**：真實隔離 TypeScript 型別錯誤／診斷／不改工作副本、JSX 編譯、產物竄改後失效、沒有主機 Node 仍可驗證；Chromium 實際執行產物，經本人確認部署 PHP／JS／CSS、健康讀回與回復。另完成自訂子佈景建立／啟用／回復，以及既有套件選檔補丁、基準比對與更新衝突拒絕。
- **編譯器 10 項**：相對匯入、型別與 JSX 語法、未被入口引用的來源、越界／主機模組／未提供套件拒絕、候選程式與 npm scripts 不執行。TypeScript 5.9.3／esbuild 0.28.2，鎖定檔未更新。
- **真實隔離**：22 項環境／編譯器摘要／非 root 不可改寫檢查、4 項 PHP／瀏覽器實際輸出、3 項致命錯誤／無限迴圈／回收、3 項簽章取消。協定 12 項使用明示替身，與真實容器證據分開。
- **管理回歸**：管理／表單／商店／備份還原 115 項、核心更新 81 項、容量與部署失敗回復 28 項；使用乾淨的合成 WordPress 與受測套件。未存取真實客戶或付款資料。
- **CLI 與後台**：CLI 單元／DPAPI 14 項、內附下載契約 22 項、原生 OAuth／stdio／工作副本／大圖上傳／撤銷 46 項；Chromium 桌面與手機後台操作 23 項。
- Gutenberg／CF7 原生編輯器 12 項與 PHP 回讀 11 項沿用 alpha.2 實測：相關執行程式逐檔對照相同，registry 只有快照版本常數不同；新版授權快照行為另由本版原生測試證明。

精確環境、SHA-256、原生安裝輸入與檢查結果在原始碼包 `docs/evidence/` 與 `artifacts/wordpress-package-verification-0.4.0-alpha.3.json`。相關 Node／React 來源未改，保留其歷史結果；npm audit／PHP WASM 未執行。

正式夢之繪尚未安裝本版，正式主機與雲端連接器 OAuth 尚待部署後驗收。Avada／Fusion 原生編輯器屬選配未驗收，不是核心開發能力的前提。通用來源讀取／修改不等於任意第三方業務操作都已有專用工具；AI 可在取得原始碼後分析，再透過通用開發流程處理。固定編譯配方範圍與部署邊界見原始碼包 `docs/RELEASE-0.4.0-alpha.3.zh-TW.md`。

以下保留歷史驗證，舊版的未完成清單不代表本版狀態。

# MoeVibe 0.4.0-alpha.2 歷史驗證

2026-10-16（Asia/Taipei）。本機候選版，正式網站未安裝。各套含重複的共通檢查，數量不能相加當成獨立功能數；時間、版本及來源雜湊以原始碼包 `docs/evidence/` 和 `artifacts/wordpress-package-verification-0.4.0-alpha.2.json` 為準。

- 原生 OAuth／核准／權限／CLI 內附下載回歸 270 項；以實際交付 ZIP 安裝，升級安裝結果另由最終包裝收據記錄。
- 管理、WooCommerce 11.2.1、CF7 6.1.7、套件備份還原等 115 項；WordPress 6.8.3→7.1.3 核心更新另有 81 項。PHP 8.5.11、MariaDB 11.4.8；只代表已測組合。
- 本版改善 28 項：實際 HTTPS 首頁與啟動證明、拒絕轉址與假成功、較大圖片分段／摘要／跨連線拒絕／重播、來源容量、站長上限、部署後實際 503 自動回復、超過 16 MiB／每表萬列的加密串流備份及竄改拒絕。
- WordPress 開發流程 37 項：背景工作、進度查詢、真實隔離 PHP／JS／CSS 執行、精確核准、部署健康接受、前台讀回、衝突拒絕及回復。含 5 項同步端點時限契約，未將它們冒充容器執行。
- 真實 QEMU／Debian／Docker：隔離 20 項、執行預覽 4 項、致命錯誤／無限迴圈／回收 3 項；真實簽章背景取消 3 項另驗。候選程式無外網、無主機目錄與服務金鑰，Chromium 保留沙箱。
- runner 協定及背景工作 10 項；此套使用明示容器替身，與上述實際容器分開記錄。服務以 Python `-I` 啟動的載入問題已修正，並重新完成實際隔離驗收。
- CLI 單元／原生 Windows DPAPI 14 項、下載與指令契約 22 項；原生 OAuth／stdio／並行更新憑證／程式工作區／大圖上傳與固定 request ID 重播 46 項。
- Chromium 後台 23 項：四種用途、自訂細項、命名組合、複製與下載，以及 1440px／390px 無整頁橫向溢出。這套使用去除 session／nonce／寫入目標的實際後台 HTML。
- 另一套真正登入原生後台：Gutenberg、CF7 修改／儲存／重開／前台預覽及容量設定 12 項，PHP 內容／權限與 CF7 郵件欄位回讀 11 項。CF7 合成模板以原生儲存使用的布林型別初始化；不把模板的整數 0 與瀏覽器 checkbox 序列化差異當成產品修改。

原生 HTTPS API 使用本機 CA 驗證；原生瀏覽器只在合成 loopback fixture 接受該自簽憑證，並阻擋外站請求。未修改正式網站或使用者的客戶端設定。既有 Node／React typecheck、測試及 build 為歷史結果，相關來源本輪未改；`npm audit`、PHP WASM 未執行。

**仍未完成**：Avada／Fusion 原生 Builder、Claude 實際工具呼叫與雲端連接器完整登入、正式主機／最低版本矩陣。JSX／TypeScript 編譯配方仍不支援。檔案回復不撤回資料庫、寄信或付款等外部副作用；詳細範圍見原始碼包 `docs/RELEASE-0.4.0-alpha.2.zh-TW.md`。

以下為保留的歷史版本紀錄，舊版「尚未完成」與測試數量不能當成本版狀態。

# MoeVibe 0.4.0-alpha.1 歷史驗證

日期：2026-10-16（Asia/Taipei）。本版為本機測試候選，尚未安裝正式網站，也未達成完整產品全部驗收。以下各套測試有重複的共通檢查，不將它們相加當成獨立功能數量。精確數量、來源摘要與測試時間以原始碼包 `docs/evidence/` 及 `artifacts/wordpress-package-verification-0.4.0-alpha.1.json` 為準。

- 原生 WordPress 6.8.3／PHP 8.5.11／MariaDB 11.4.8：目前來源安裝與啟用，270 項 OAuth／PKCE／CSRF、三種核准模式、用途與命名組合、舊授權不擴權、縮限、撤銷、精確內容衝突及 CLI 內附下載檢查。重新封裝後以全部執行檔逐位元比對本次實測安裝，不把來源安裝說成直接解壓本次 ZIP 的測試。
- 原生 WordPress 7.1.3：內容、排程日期、垃圾桶／修訂、Gutenberg 序列化、圖片、選單、留言、設定、個資、排程、工作區、語法、真實 ZIP、佇列與權限重查。
- WooCommerce 11.2.1：簡單商品、訂單、帳務退款與重播拒絕；CF7 6.1.7 原生屬性往返、官方 ZIP 6.1.6→6.1.7 更新及備份還原、刪除後復原目錄。沒有實際付款閘道交易。
- 核心 6.8.3→7.1.3 實際檔案更新、下一請求原生資料庫升級與首頁回應。獨立 PHP parse-fatal 回復、部分檔案與二進位回復、後續編輯衝突保護、加密核心／資料庫備份與本人 CLI 實際重建／換表已測。
- 自有 CLI：14 項單元／Windows DPAPI；原生 OAuth／stdio／用途升級／語法與 ZIP 工作區流程。Codex 完成實際 `inspect_site` 呼叫；Claude Code 健康狀態 Connected；SDK 實際呼叫通過。使用者既有客戶端設定未改。
- 瀏覽器：Chromium 點選四種用途、自訂取消、資料範圍、命名組合；1440px／390px 的總覽、連線、開發、環境、CLI 頁無整頁橫向溢出。指令複製／拒絕時全選／下載雜湊另驗。
- 本機隔離 runner：實際 QEMU／Debian／Docker，20 項隔離檢查、4 項 PHP 輸出／Chromium 中 JavaScript 執行／CSS 引用檢查、3 項致命錯誤／無限迴圈／容器回收檢查通過。非 root 候選程序不能改寫 supervisor、輸入或驗收結果，無主機目錄與服務金鑰掛載，無網路；Chromium 保留沙箱。
- WordPress 開發流程：32 項檢查通過，含 5 項攔截 HTTP 的預設／自訂／非法逾時參數契約，以及真實簽章預覽、精確核准、PHP／JS／CSS 部署、HTTPS 前台與靜態檔讀回、後續人工修改衝突保護、本人回復與再次讀回。此測試的前台健康讀回不代表產品已實作部署後 HTTP 健康決策功能。
- 專案：既有 typecheck、React 4／Server 18／Console 7 tests、build 結果沿用，這些來源本次未改；PHP 語法與內附 CLI 套件契約另驗。runner 目前 7 項協定與時限邊界測試通過，容器回應使用明示替身，與上述真實容器結果分開。

瀏覽器驗證使用真實本機 WordPress 渲染後、移除 session／nonce／寫入目標的 HTML，並非完整登入瀏覽器驗收。原生 HTTPS API 測試信任本機 fixture CA，沒有關閉 TLS 驗證。最初 Windows 沙箱的 loopback／檔案更名拒絕後，以已授權本機程序重跑通過；不將失敗啟動計入通過。

**仍未完成**：產品的部署後 HTTP 健康判斷、Avada／Fusion 原生 Builder 編修、原生視覺編輯器瀏覽器往返、Claude 實際工具操作與雲端連接器完整登入、正式主機／最低版本矩陣。Avada 7.15.6 主題來源已讀取，但所提供資料夾尚未找到 Fusion Core／Builder 實際外掛。npm audit／PHP WASM 未執行。

已修正測試發現的內容排程提前發佈風險（顯式 edit_date）、取消核准單讀回例外、單次大型核心備份記憶體用盡（改分塊加密）。所有網站寫入測試都在合成 fixture，發送結果未知時沒有自動重送到原站。

下面保留 0.3.1 及更早的歷史收據。其版本與數量不代表本版。

# MoeVibe 0.3.1 CLI＋MCP 整合版驗證

日期：2026-10-15（Asia/Taipei）。以下為本次新結果；正式網站未由本次安裝或修改。

- **264 項原生 WordPress 檢查通過**：實際整合 ZIP 在全新 WordPress 6.8.3／PHP 8.5.11／MariaDB 11.4.8 啟用，驗證 CLI 分頁、關閉 MCP 時不提供登入指令、本站網址與固定別名、下載 ZIP 與 SHA-256、七檔白名單及既有 OAuth／權限／核准回歸。
- **31 項下載版 CLI 整合檢查通過**：使用從該 WordPress 後台下載並解壓的 CLI，完成合成帳號登入、取消／成功升權、共用 DPAPI、官方 MCP SDK 透過 stdio 發現 16 工具、並行 refresh、寫入查回與登出撤銷。
- **14 項 CLI 單元／Windows DPAPI 檢查通過**，失敗與跳過均為 0。新增頁面與入口 PHP 語法、後台 JavaScript 語法通過。
- **20 項內附套件／登入指令邊界檢查通過**：錯誤版本、大小、雜湊、畸形 manifest、截斷 ZIP、HTTP／帶帳密／query／fragment 等網址會拒絕；子目錄與 PowerShell 引號正確處理。另以 PowerShell AST 實際解析本站指令，URL 與 scopes 兩項檢查通過。
- **Chrome 桌面 1440px／手機 390px 畫面檢查通過**：沒有整頁橫向溢出，指令複製內容一致；模擬剪貼簿拒絕時會聚焦並全選完整文字，顯示手動複製提示。瀏覽器下載與發行 CLI 的 SHA-256 一致，MCP 設定分頁連結可切換。

瀏覽器畫面檢查使用真實隔離 WordPress 產生的後台 HTML／CSS，在獨立 loopback HTTP 預覽呈現；沒有繞過 HTTPS 憑證警告，也沒有將它稱為完整後台 OAuth 瀏覽器驗收。登入與授權另在原生 HTTPS 測試中使用明確信任的合成站 CA 驗證。

原生測試最初在受限程序環境中被拒絕連線到本機 MariaDB，PHP `is_readable` 也回報不可讀；改以允許本機原生程序的隔離驗證後上述檢查通過。失敗啟動不計入通過數量。

收據位於原始碼包 `docs/evidence/` 的 `wordpress-native-0.3.1.json`、`cli-native-0.3.1.json`、`cli-unit-0.3.1.json`、`cli-bundle-0.3.1.json`、`cli-command-0.3.1.json`、`cli-browser-0.3.1.json`。最終包裝收據為 `artifacts/wordpress-package-verification-0.3.1.json`：檢查內附 CLI 與獨立 CLI 完全一致、各執行檔與實測安裝相同、原 lockfile 與原交接包保留。

本版新增整合下載與設定頁；10 scopes／16 工具、重要刪除核准及 legacy 限制沿用 0.3.0。正式主機、最低版本矩陣、第三方遠端用戶端完整登入介面尚未於本次驗收；npm audit／PHP WASM 未執行。

---

# 歷史：MoeVibe 0.3.0 驗證狀態

日期：2026-10-15。P1 staging 候選版本；正式網站沒有由本次開發安裝、升權或寫入資料。

## 當前實測

- 實際 `moevibe-wordpress-0.3.0.zip` 解壓、啟用於原生 WordPress 6.8.3／PHP 8.5.11／MariaDB 11.4.8 的隔離 HTTPS 站，**243 項檢查通過**。
- 新權限目錄、16 工具、外掛／MU／drop-in 與佈景盤點、更新快取新鮮度、限定欄位、pagination、現行 WP capability 檢查通過。
- 未授權呼叫回 403 insufficient_scope；儲存功能選擇不擴大舊 token。不同 client 不可接管連線；升級保留原草稿、取消舊待核准單、舊 access／refresh 失效。固定 action 清單在工具發現與執行兩處皆生效。
- 原有草稿限制、三種模式、刪除／覆寫核准、CSRF／Origin／PKCE、重放防護、撤銷與緊急暫停仍通過。舊版獨立 stub 安全測試 **69 項通過**；不把 stub 當作真實 WP 測試。
- 自有 CLI 本機單元／實體 DPAPI 測試 **14 項通過**，含程序崩潰釋放鎖、保留 refresh_uncertain、未知工具拒絕與寫入遺失不重送。
- 自有 CLI 真實整合 **31 項通過**：本人 HTTP 同意流程、PKCE callback state、取消升權保留登入、成功升權、共享 DPAPI、官方 SDK 經 stdio 發現 16 工具、兩程序只消耗一次 refresh、待核准 exit 2、重複意圖只查回、遠端撤銷與本機登出。
- Codex CLI 0.162.1 app-server 發現 16 工具；Claude Code 2.1.291 Connected；官方 MCP SDK HTTP 初始化／工具清單／讀取成功。原本用戶端設定雜湊未變，沒有啟動模型回合。

## 驗證範圍與限制

這是一次性合成站的 API／HTTP 及命令列測試。新版後台桌面／手機視覺驗收受瀏覽器本機自簽憑證限制，回報 `ERR_CERT_AUTHORITY_INVALID`；沒有繞過。下方 0.2.0 的舊瀏覽器驗收不代表新權限 UI 已驗收。

正式主機設定、第三方雲端連接器的完整 step-up、最低 WP 6.5／PHP 8.2 矩陣、網路多站台、長時間負載、外部獨立安全審查尚未驗收。健康摘要沒有 checksum／完整漏洞掃描；第三方外掛偵測不代表管理 adapter 可用。P2–P5 尚未實作。npm audit、PHP WASM 未執行。

## 收據與重現

原始碼 `docs/evidence/wordpress-native-0.3.0.json`、`cli-native-0.3.0.json`、`cli-unit-0.3.0.json`、`wordpress-clients-0.3.0.json` 保存這次結果；CLI 測試數量以 unit 收據為準。`artifacts/wordpress-package-verification-0.3.0.json` 保存最終與已測 ZIP 雜湊、逐檔內容對照、原 lockfile／原交接包保留結果。

使用 `python scripts/verify-wordpress-native.py --plugin-zip artifacts/moevibe-wordpress-0.3.0.zip --serve` 啟動隔離驗證，再執行 `python scripts/verify-cli-native.py` 與原生 client 腳本；全部使用 `.cache` 的合成資料。`npm run test:cli` 執行本機客戶端測試。測試環境不包含於發行 ZIP，也沒有全域安裝 CLI 或發布 npm。

最終打包後逐檔比較與已測安裝一致，唯一允許的差異是本驗證文件；不因補報告重複執行已通過且程式未變的整套測試。

---

# 歷史：MoeVibe 0.2.0 驗證狀態

日期：2026-10-15。這是可安裝的 staging 候選包，正式網站尚未安裝、修改或對外開放。

## 已完成的當前驗證

- 交付 ZIP 解壓並啟用於全新原生 WordPress 6.8.3、PHP 8.5.11、MariaDB 11.4.8，在隔離的本機 HTTPS 站執行 **175 項檢查通過**。沒有借用開發用 vendor 目錄。
- 舊版橋接安全測試 69 項通過。這是隔離 stub 測試，不能替代上述真實 WordPress 測試。
- Codex CLI 0.162.1 的 app-server 實際發現 9 個工具；Claude Code 2.1.291 連線狀態為 Connected；官方 MCP SDK 初始化、列工具與網站資訊讀取通過。
- 原生客戶端使用隔離站簽發的合成 OAuth token；登入、PKCE、管理員同意與 token 交換另以真實 WordPress HTTP 流程驗證。沒有發起模型回合，也未改動使用者原有 Codex／Claude 設定。
- 真實 Chrome／Playwright：複製網址有成功提示、設定分頁正常、1440px 桌面及 390px 手機版無整頁橫向溢出，核准頁的 HTML 預覽顯示為文字。未勾選確認時不能送出核准；拒絕後顯示已拒絕；勾選後核准成功，再透過 MCP 讀回確認文章仍為草稿。

測試涵蓋：初始關閉、HTTPS、瀏覽器登入／CSRF／Origin、禁止 iframe、S256、回呼網址與 resource 綁定、單次授權碼、短效 token、refresh 輪替及重放撤銷、獨立受限帳號、權限縮限、三種模式、重要刪除強制核准、參數重放保護、內容版本衝突、到期與撤銷、加密儲存、WordPress KSES、舊 REST 寫入不可繞過核准，以及緊急暫停。

同一個寫入編號只產生一筆操作。資料庫鎖與持久狀態用於防止重複執行；尚未以多 PHP worker 做負載或故障注入測試。

瀏覽器驗證曾發現 `no-referrer` 讓表單 POST 的 Origin 變成 null，導致正常管理操作被擋。已改為 `same-origin`，維持跨站不送 referrer，並保留拒絕 null／跨站 Origin 的檢查；修正版已經真實瀏覽器重新核准與拒絕驗證。此行為亦見 [MDN Origin 說明](https://developer.mozilla.org/en-US/docs/Web/HTTP/Reference/Headers/Origin#description)。早期 168／172 項結果是修正前的中間證據，當前整合結果為 175 項。

## 尚未驗收

- CGArt 正式主機的 PHP／資料庫版本、網址重寫、反向代理、CDN／WAF／快取與第三方外掛互動。
- Codex 桌面設定 UI 的完整 OAuth 登入，以及 Claude 桌面版／雲端自訂連接器的完整登入與寫入。原生 CLI 測試不等於桌面 OAuth 已全部驗收。
- WordPress 6.5／PHP 8.2 最低宣告版本的各版本矩陣、多站台網路啟用、長時間／併發壓力、外部獨立安全審查。
- npm audit、PHP WASM 未執行，沒有把既有歷史結果當成這次新測結果。

## 重現與證據

開發原始碼包包含 `scripts/verify-wordpress-native.py`、`scripts/verify-wordpress-clients.mjs` 與 `wordpress/tests/`。外掛 ZIP 不含測試工具、資料庫、密碼、node_modules 或開發用的未隔離 vendor；執行依賴已置於 `lib/`，命名空間隔離為 `MoeVibeVendor`。

原生測試僅在 `.cache/wordpress-native/` 建立可丟棄 WordPress、資料庫與合成帳號，所有服務只綁定 loopback，不會登入正式站。PHP、Composer 與 MariaDB 的準備腳本不屬於網站執行需求。

最終 ZIP 的雜湊與包裝驗證位於同次交付的 `artifacts/`；當前原生與客戶端報告位於原始碼包的 `docs/evidence/`。任何重新打包都必須再次核對實際執行檔案與已測版本一致。

本次在實測後補充這份驗證文件，最終 ZIP 與已測安裝的所有 PHP／JS／CSS 及其他執行依賴須逐檔相同；允許的唯一差異是本文件。`scripts/verify-wordpress-package.py` 將這項比較及已測／最終 ZIP 雜湊寫入交付收據。原生整合報告為 `wordpress-native-20261015.json`，客戶端報告為 `wordpress-clients-20261015.json`，瀏覽器核准讀回為 `wordpress-browser-readback-20261015.json`。
