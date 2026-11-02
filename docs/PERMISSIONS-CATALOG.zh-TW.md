> **目前實作請見 [0.4.0-alpha.1](RELEASE-0.4.0-alpha.1.zh-TW.md)**。本表保留產品目標；執行範圍、支援版本、檔案上限及環境限制以 runtime catalog 和候選版說明為準，並非每列所有語意都已驗收。

> **2026-10-15 用途分級更新**：主要入口改為「查看與診斷 → 內容經營 → 網站管理 → 完整開發」，最高層級包含前面所有已支援功能；逐項選擇只作進階自訂。新增 G11–G20 完整程式開發能力，見 [完整產品規格](COMPLETE-PLUGIN-PLAN.zh-TW.md)。本表 P1–P5 保留為舊規劃追蹤碼，實作順序以新規格 W1–W5 為準；程式開發已提前列為核心。

> **既有實作基底**：0.3.1 沿用 0.3.0 的 10 種權限；A01–A04、I02、J01 有有限唯讀實作，A04 尚不含 checksum。以下新增能力沒有因規劃而實作或開放。精確交付範圍見 [0.3.1](RELEASE-0.3.1.zh-TW.md)。

# MoeVibe 逐項權限目錄（提案）

日期：2026-10-15。狀態：待實作，不是目前正式站已開放的權限。

配合 [完整規劃](WEBSITE-MANAGEMENT-PLAN.zh-TW.md) 使用。每列對應可獨立勾選的產品能力；scope 名稱是提案識別碼，實作時需經相容性審查。每一列還要有目標／欄位範圍，不能因 scope 名稱廣泛就取得所有資料。

核准類型：

- **讀取**：完成相應資料授權後可直接讀，仍有限量與欄位過濾。
- **依模式**：僅非重要、符合範圍的操作可按模式自動執行；偵測到覆寫／刪除／對外副作用便提高要求。
- **本人核准**：即使選「全部」仍核准這次精確操作；批次可核准固定目標清單。
- **本人介面**：AI 不能執行最終步驟，只能引導本人到原生安全介面。

WordPress 檢查欄為實作方向，不是已完成的完整 capability 對照。物件型操作必須用 meta capability 加目標 ID，CPT／taxonomy／外掛使用其註冊的能力，不能只檢查角色名稱。

## A. 網站與套件盤點

| ID／提案 scope | 可勾選功能 | 核准 | WordPress／輸出邊界 | 階段 |
|---|---|---|---|---|
| A01 `site:inspect` | 網站、核心、PHP 與資料庫版本摘要 | 讀取 | 管理用途的能力檢查；不含主機密碼、連線字串 | P1 |
| A02 `plugins:read` | 外掛清單、版本、啟用狀態、更新、來源 | 讀取 | 對應核心 plugin 讀取檢查；標記 MU／drop-in 與資料新鮮度 | P1 |
| A03 `themes:read` | 佈景、父子佈景、版本、更新與啟用狀態 | 讀取 | 核心 theme 讀取檢查；不可讀 license key | P1 |
| A04 `health:read` | 健康、checksum 與錯誤摘要 | 讀取 | site health 能力＋輸出去識別；原始 log 不整包回傳 | P1 |

## B. 文章、頁面與其他內容

| ID／提案 scope | 可勾選功能 | 核准 | WordPress／資料邊界 | 階段 |
|---|---|---|---|---|
| B01 `content:read:public` | 公開內容列表、搜尋、閱讀 | 讀取 | 公開欄位；密碼保護與私密內容不包含 | P2 |
| B02 `content:read:drafts` | 指定作者／範圍的草稿、待審與修訂 | 讀取 | 目標 `read_post`／編修權限；不等同私人內容 | P2 |
| B03 `content:read:private` | 私人及受限內容 | 讀取 | `read_private_*`／物件權限；明示資料將提供 AI | P2 |
| B04 `content:create` | 新增文章／頁面／核准 CPT 草稿 | 依模式 | 對應 post type 的 create／edit 能力；預設 draft | P2 |
| B05 `content:write:drafts` | 修改授權範圍內的既有草稿 | 依模式 | `edit_post`＋作者／狀態／欄位／revision；移除原文必核准 | P2 |
| B06 `content:write:published` | 修改已發布內容 | 本人核准 | `edit_post` 與 published／others 能力；先差異預覽 | P2 |
| B07 `content:publish` | 發佈與排程 | 本人核准 | 對應 `publish_*`；明示時區、公開對象與排程副作用 | P2 |
| B08 `content:unpublish` | 已發布內容下架／轉草稿／變更公開範圍 | 本人核准 | 目標編修權；列公開網址影響 | P2 |
| B09 `content:restore` | 從修訂或垃圾桶還原 | 本人核准 | 目標／修訂權限；還原可能覆寫現況 | P2 |
| B10 `content:trash:site` | 授權內容移至垃圾桶 | 本人核准 | `delete_post`＋狀態／作者；無垃圾桶時不降級永久刪除 | P2 |
| B11 `content:delete:permanent` | 永久刪除指定內容／修訂 | 本人核准 | 明示不可逆、精確 IDs 與可用備份；不准隱藏 force | P3 |

## C. 媒體

| ID／提案 scope | 可勾選功能 | 核准 | WordPress／資料邊界 | 階段 |
|---|---|---|---|---|
| C01 `media:read:library` | 授權圖庫、尺寸、metadata 與引用 | 讀取 | 分離私人附件與公開媒體；不自動取得檔案原始位置 | P2 |
| C02 `media:upload` | 從使用者指定來源新增媒體 | 依模式 | `upload_files`；URL／MIME／大小／SSRF 檢查 | P2 |
| C03 `media:metadata` | 修改 alt、圖說、標題與指定特色圖片 | 依模式 | 附件與關聯文章的 `edit_post`；替換既有關聯需核准 | P2 |
| C04 `media:transform` | 產生尺寸／裁切副本 | 依模式 | 保留原檔；覆寫原圖改走 C05 | P2 |
| C05 `media:replace` | 替換檔案、重新關聯既有媒體 | 本人核准 | 顯示所有引用與原檔回復方式 | P3 |
| C06 `media:delete` | 刪除附件與檔案 | 本人核准 | `delete_post`；不可假設可還原，逐一列出實體檔影響 | P3 |

## D. 分類、導覽與留言

| ID／提案 scope | 可勾選功能 | 核准 | WordPress／資料邊界 | 階段 |
|---|---|---|---|---|
| D01 `taxonomy:read` | 分類／標籤／自訂分類與關聯 | 讀取 | taxonomy 權限與內容可見性 | P2 |
| D02 `taxonomy:write` | 新增、改名、調整分類關聯 | 依模式 | 註冊的 manage／edit／assign terms 能力；移除關聯需核准 | P2 |
| D03 `taxonomy:delete` | 刪分類／標籤或合併 | 本人核准 | 列受影響內容、預設分類與轉址 | P3 |
| D04 `menus:read` | 導覽選單、位置與項目 | 讀取 | 核心選單／navigation 物件權限 | P2 |
| D05 `menus:write` | 建立／調整／移除導覽項目 | 本人核准 | `edit_theme_options` 或對應控制器能力；前台預覽 | P2 |
| D06 `comments:read` | 留言及審核清單 | 讀取 | `moderate_comments`；email／IP 預設遮罩 | P2 |
| D07 `comments:moderate` | 核准、取消核准、標記垃圾訊息 | 依模式 | `edit_comment`／審核能力；可能通知／隱藏內容時核准 | P2 |
| D08 `comments:delete` | 留言垃圾桶或永久刪除 | 本人核准 | 兩種結果分開列示，不准自行從軟刪改成永久刪 | P3 |

## E. SEO 與網站設定

| ID／提案 scope | 可勾選功能 | 核准 | WordPress／資料邊界 | 階段 |
|---|---|---|---|---|
| E01 `seo:read` | SEO／分享／索引／網站地圖盤點 | 讀取 | 已驗證 SEO adapter；缺失資料標示未知 | P2 |
| E02 `seo:write` | 指定頁面的 SEO 文字與分享圖 | 依模式 | 文章及外掛欄位能力；覆寫原值需核准 | P2 |
| E03 `seo:indexing` | noindex、canonical、轉址、虛擬 robots 規則 | 本人核准 | 列收錄及流量影響；不修改主機實體檔 | P3 |
| E04 `settings:read` | 指定非秘密設定 | 讀取 | `manage_options`／adapter；逐 key 白名單與遮罩 | P2 |
| E05 `settings:write:basic` | 標題、時區、語言等一般設定 | 依模式 | 強型別 key 白名單；覆寫／影響公開內容時核准 | P2 |
| E06 `settings:write:structural` | 首頁、固定網址、註冊與討論策略 | 本人核准 | 防鎖站、登入與 SEO 預檢；權限角色欄位不借道通過 | P3 |
| E07 `settings:secrets`（不可授予） | 設定／輪替金鑰、密碼與憑證 | 本人介面 | 工具僅回報已設定／未設定；不交出秘密 | 不納入全選 |

## F. 外掛維護

| ID／提案 scope | 可勾選功能 | 核准 | WordPress／操作邊界 | 階段 |
|---|---|---|---|---|
| F01 `plugins:update` | 更新指定外掛 | 本人核准 | `update_plugins`、來源／版本／套件身分、備份與讀回 | P3 |
| F02 `plugins:install` | 安裝指定來源外掛 | 本人核准 | `install_plugins`、站台檔案限制、套件來源；不隱含啟用 | P3 |
| F03 `plugins:activate` | 啟用指定外掛 | 本人核准 | 目標 activation 權限、依賴與外部副作用 | P3 |
| F04 `plugins:deactivate` | 停用指定外掛 | 本人核准 | 保護登入／安全／備份／MoeVibe；必要時交本人原生後台 | P3 |
| F05 `plugins:delete` | 移除指定外掛與卸載流程 | 本人核准 | `delete_plugins`；揭露 uninstall hooks 可能刪資料 | P3 |
| F06 `plugins:settings` | 修改已支援外掛的指定設定 | 本人核准 | adapter 名稱＋版本＋欄位白名單，不開放任意 option | P4 |

## G. 佈景、版型與開發

| ID／提案 scope | 可勾選功能 | 核准 | WordPress／操作邊界 | 階段 |
|---|---|---|---|---|
| G01 `themes:update` | 更新指定佈景 | 本人核准 | `update_themes`；子佈景與自訂檔差異預檢 | P3 |
| G02 `themes:install` | 安裝指定佈景 | 本人核准 | `install_themes`；來源與套件身分 | P3 |
| G03 `themes:switch` | 切換作用中佈景 | 本人核准 | `switch_themes`；選單、小工具、模板預覽與回復 | P3 |
| G04 `themes:delete` | 刪除指定非作用中佈景 | 本人核准 | `delete_themes`；父子依賴與備份檢查 | P3 |
| G05 `theme-draft:write` | 建立／修改隔離佈景草稿與版型 | 依模式 | 共用 G12／G13 工作區流程；保護他人草稿，正式站不變；工具擁有的未部署工作副本可依模式修改 | W2 |
| G06 `theme-draft:preview` | 查看受限預覽 | 依模式 | 共用 G16；查看既有結果為讀取，新 PHP 執行只在隔離 staging；不提供長效公開私密網址 | W2–W3 |
| G07 `theme-draft:publish` | 將確認的佈景草稿上線 | 本人核准 | 共用 G17；綁定檔案摘要、模板／客製設定、備份與部署救援 | W3 |
| G08 `builder:write` | 已支援 builder 的頁面／模板編輯 | 本人核准 | adapter round-trip；已發布物件另需 B06，發佈另需 B07 | P4 |
| G09 `source:read` | 來源目錄、指定原始碼與版本摘要 | 讀取 | 一般外掛／佈景的核准路徑；排除秘密設定、token、私人上傳與原始 log | W2 |
| G10 `snippets:stage` | 建立未部署的 JS／CSS／PHP 程式片段 | 依模式 | 存在不執行的開發工作區；精確差異、來源與依賴；上線經 G17 或本人原生介面 | W2 |
| G11 `source:search` | 搜尋核准來源的文字／符號／引用 | 讀取 | 與 G09 相同的路徑、輸出與秘密邊界；不能用搜尋偷讀排除檔案 | W2 |
| G12 `code:workspace` | 建立／同步／查看隔離開發工作副本 | 依模式 | 固定基準摘要；不覆蓋別人的未完成修改；同步封包不得含秘密 | W2 |
| G13 `code:patch` | JS／CSS／PHP 等跨檔新增、修改、搬移與刪除 | 依模式 | 只改授權工作副本；比對基準、處理衝突、防 traversal／symlink／ZIP slip；正式變更另核准 | W2 |
| G14 `code:scaffold` | 建立自訂外掛與子佈景骨架 | 依模式 | 只在工作區建立；名稱／路徑不衝突，驗證入口與依賴；不隱含啟用 | W2 |
| G15 `code:validate` | 語法、結構及預定測試 | 依模式 | 檢查綁定工作包摘要與版本；需執行的程式只在隔離 runner，不接受任意主機命令 | W2–W3 |
| G16 `code:preview` | 產生／查看指定工作包的測試預覽 | 依模式 | 隔離程序／資料庫／憑證；限制對外副作用；查看既有預覽為讀取 | W2–W3 |
| G17 `code:deploy` | 套用已驗證並核准的跨檔工作包 | 本人核准 | 整包差異與來源摘要、備份、原站衝突重查、鎖、部署日誌與獨立救援；遵守 WP 檔案政策 | W3 |
| G18 `code:rollback` | 從已驗證版本回復指定程式部署 | 本人核准 | 精確回復檔案集合；資料庫／寄信／交易不因檔案回復而還原；核准可含明確失敗復原條件 | W3 |
| G19 `code:vendor-patch` | 為既有第三方外掛／佈景準備來源補丁 | 依模式 | 固定套件版本與補丁；只準備工作副本；套用經 G17，更新前檢查補丁衝突 | W2–W3 |
| G20 `code:package` | 匯出候選外掛／佈景 ZIP 與變更清單 | 依模式 | 固定檔案白名單、來源摘要；排除秘密、log、測試資料與憑證；打包不代表已驗證／部署 | W2 |

## H. 帳號與隱私

| ID／提案 scope | 可勾選功能 | 核准 | WordPress／資料邊界 | 階段 |
|---|---|---|---|---|
| H01 `users:read` | 使用者名稱／角色摘要 | 讀取 | `list_users`；預設無 email、地址等個資 | P3 |
| H02 `users:personal` | 必要的聯絡及個人資料欄位 | 讀取 | 逐欄授權與數量限制，禁止 hash／密碼／token | P3 |
| H03 `users:manage` | 建立與編修非管理帳號 | 本人核准 | `create_users`／`edit_user`；通知信與邀請另列副作用 | P3 |
| H04 `users:roles` | 指定角色或 capability 變更申請 | 本人核准 | `promote_user` 等目標檢查；保護最後管理員與內部帳號 | P3 |
| H05 `users:delete` | 刪除／移除帳號與內容重新歸屬 | 本人核准 | `delete_user`；原生後台顯示受影響文章與資料 | P3 |
| H06 `privacy:export` | 申請匯出指定對象資料 | 本人核准 | 原生隱私流程與對象驗證；檔案交本人，非整包交給模型 | P4 |
| H07 `privacy:erase` | 申請指定個資抹除 | 本人核准 | 原生 exporter／eraser 流程、留存限制與結果讀回 | P4 |

## I. 維運與回復

| ID／提案 scope | 可勾選功能 | 核准 | WordPress／操作邊界 | 階段 |
|---|---|---|---|---|
| I01 `cache:purge` | 清除指定快取 | 依模式 | 已驗證 cache adapter；不可改成停用安全防護 | P3 |
| I02 `cron:read` | 排程清單與健康 | 讀取 | 不回傳含秘密參數 | P1 |
| I03 `cron:run` | 執行選定排程 | 本人核准 | 固定 hook／參數／預期效果；禁止任意 hook 直通 | P3 |
| I04 `cron:manage` | 調整／取消排程 | 本人核准 | 列出漏寄、漏執行與資料影響 | P3 |
| I05 `core:update` | 更新 WordPress 核心 | 本人核准 | `update_core`、可回復備份、相容性與更新後檢查 | P3 |
| I06 `backup:create` | 建立指定備份 | 依模式 | 已存在且授權的備份 adapter；外部儲存目的地另授權 | P3 |
| I07 `backup:restore` | 從指定備份還原 | 本人核准 | 顯示覆蓋範圍、維護時段、救援入口與驗證方式 | P3 |
| I08 `maintenance:toggle` | 開關維護模式 | 本人核准 | 有到期與獨立復原路徑，避免把自己鎖在站外 | P3 |

## J. 第三方、資料與批次

| ID／提案 scope | 可勾選功能 | 核准 | WordPress／操作邊界 | 階段 |
|---|---|---|---|---|
| J01 `integrations:discover` | 查看可支援的 REST／Abilities／adapter 清單 | 讀取 | 只列中介資料，不自動給 execution 權限 | P1 |
| J02 `integration:<id>:read` | 已支援外掛的指定資料 | 讀取 | 按 adapter、版本、目標及欄位授權；私人資料另加 scope | P4 |
| J03 `integration:<id>:write` | 已支援外掛的指定操作 | 依模式 | 每項另分類；財務、會員權益、通知與刪除固定核准 | P4 |
| J04 `commerce:catalog` | 商品、分類、價格與庫存操作 | 本人核准 | 商店 adapter 與原生 API；列表更新保留未變欄位 | P4 |
| J05 `commerce:orders` | 授權訂單讀取與狀態操作 | 本人核准 | 個資欄位、出貨／通知副作用、原生業務驗證 | P4 |
| J06 `commerce:refund` | 指定退款申請 | 本人核准 | 金額／訂單／支付通路與交易政策；MCP 不收支付秘密 | P4 |
| J07 `data:reports` | 預先定義的唯讀資料報表 | 讀取 | 固定查詢、欄位／列數／個資限制；無任意 SQL | P4 |
| J08 `data:migrate` | 已登錄的資料遷移／批次取代方案 | 本人核准 | dry-run、完整目標快照、原生 hooks、回復限制 | P5 |
| J09 `jobs:batch` | 授權範圍內批次與背景工作 | 依子項 | 不增加子操作權限；批次核准固定清單與每項收據 | P3 |
| J10 `sites:coordinate` | 彙整多個已授權站與跨站工作 | 依子項 | 每站獨立授權；沒有新連線或 Multisite super admin 權限 | P5 |

## K. 不可用一般全選取得的能力

| 項目 | 規劃決定 |
|---|---|
| WordPress／資料庫／雲端密碼、cookie、API key、OAuth token 原值 | 不提供讀取工具；由本人安全設定。 |
| AI 核准自己的操作、擴大自己的 grant、修改核准與稽核資料 | 不提供任何可呼叫路徑。 |
| 任意 shell／SSH、GCP、DNS、主機防火牆／檔案系統 | 屬於獨立主機管理授權與工具，不包含在 WordPress 全選。 |
| 無限制 SQL、任意即時 PHP／eval、任意遠端 REST proxy | 一般管理版本不開放；受控遷移與停用程式片段不等於這些能力。 |
| Multisite 網路設定與 super admin 管理 | 另設網路管理模組與驗收；單站全選不包含。 |
| 未支援的 builder／商店／課程外掛 | 顯示未支援；不能以通用 meta／SQL 寫入冒充完整支援。 |

## 相依、合併與全選規則

- 修改已發布 builder 頁面同時需要 G08、B06 及相關資料範圍；新增發佈需 B07。以操作語意取所有必要權限的交集。
- 權限相依在 UI 明示，不能暗中勾選敏感 scope；缺少必要讀取能力可提示一併選取，仍由本人確認。
- J02／J03 是模板，授權前展開成已登錄 adapter 的明確 IDs。不得把字面 `<id>` 或 wildcard 存進 token。
- 全選只展開本版本「已實作且網站與授權人支援」的可授予列；E07 與 K 區不在全選內。
- 選了 F01 只表示可提出更新，不代表已核准某次套件變更。功能授權、操作核准、工具／服務確認各自檢查。
- 每項 scope 可再限制 post type、作者、內容 ID、私人資料、設定 key、外掛 slug、站台、檔案根目錄與輸出上限。
- 現有 legacy `read`、`content:draft`、`media:read`、`content:trash` 保留原本連線所有權邊界；不自動映射成表內整站權限。
- 用途層級依 [分級資料規格](permission-profiles.plan.json) 展開；升級／新增工具不自動擴張原先存下的清單。完整開發包含所有單站可授權列，E07 與 J10 除外。
- G05–G07 是佈景工作流程的用途介面，與 G12／G13／G16／G17 共用實作及最低政策；registry 記錄對應 action，不要求使用者重複勾選兩組別名，也不藉別名繞過正式部署核准。
- G13／G19 的寫入限工具擁有的未部署工作副本；正式檔案的刪除／覆寫仍屬重要變更。G17／G18 核准以整包精確變更為單位，不逐檔重複核准。

## 參考

能力名稱與 API 設計參考 [WordPress 權限](https://wordpress.org/documentation/article/roles-and-capabilities/)、[物件權限檢查](https://developer.wordpress.org/reference/functions/current_user_can/)、[REST API](https://developer.wordpress.org/rest-api/reference/) 與 [Abilities API](https://developer.wordpress.org/apis/abilities-api/)。scope、分組、核准與階段為 MoeVibe 的設計提案。
