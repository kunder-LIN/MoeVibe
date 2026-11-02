> **0.3.0 遷移**：保留既有 moeart 入口／role／路由與草稿所有權；新權限採 registry 與 grant revision，原連線不自動擴張。降版前先撤銷新版連線，詳 [0.3.0](RELEASE-0.3.0.zh-TW.md)。

# MoeVibe 品牌更名（0.1.0 開發預覽）
> WordPress 0.2.0 延續相容識別，新增 `/mcp`、`/moevibe/oauth/*`、`moevibe_records` 與 OAuth／核准設定。舊 `moeart/v1` 讀取仍相容；寫入刻意拒絕以避免繞過核准，遷移見 [安裝說明](../wordpress/INSTALL.zh-TW.md)。角色、舊帳號、舊 option 與既有內容不自動改名或清除。

日期：2026-10-10。這次只更名，不新增功能、不部署、不發布 npm。

## 已更新

- WordPress 外掛顯示名稱、設定頁、角色顯示名稱與使用者提示：MoeVibe。
- React console 品牌、網頁 title、頁尾、預設 demo 站台及新建資料的歡迎文字：MoeVibe。
- MCP initialize 的 serverInfo.name：moevibe。
- npm 根專案：moevibe；三個 workspace 改為 @moevibe/site-bridge-server、@moevibe/site-bridge-react、@moevibe/site-bridge-console。相關 import、指令、lockfile 一起更新；依賴版本不變。SDK 的 SiteBridgeProvider、useSiteBridge 等匯出不變。
- 新交件：moevibe-wordpress-0.1.0.zip、moevibe-source-0.1.0.zip、moevibe-site-bridge-react-0.1.0.tgz。

## 刻意保留的相容性識別字

這些是程式介面與已存設定的識別字，不是產品顯示名稱；直接替換會破壞已有整合或遺失設定：

- WordPress ZIP 內的 moeart-site-bridge/ 目錄、moeart-site-bridge.php 入口、Text Domain、設定頁 slug 與 MoeArt_Site_Bridge 類別。
- WordPress /wp-json/moeart/v1 REST namespace、moeart_bridge 角色、能力、ACCESS／AUDIT option keys、admin action／nonce 及錯誤碼。
- Server 的 MOEART_CONFIG 與範例中的 MOEART_WP_USERNAME／MOEART_WP_APPLICATION_PASSWORD 環境變數；既有 JSON 設定讀取方式不變。
- moeart_session cookie 與 moeart-local-demo-token 公開合成測試值；它們的安全限制不變，不能用於正式遠端連線。
- SiteBridgeProvider／useSiteBridge 與其餘 SDK 公開 API。

已有 demo.json 屬於使用者資料，不改寫其中的舊標題。新建立的 demo 資料才使用新品牌。

## 使用與回復

React 專案請改用新 TGZ，並把 @moeart/site-bridge-react 的 import 改成 @moevibe/site-bridge-react。不要同時混用兩份 SDK provider。

WordPress 更新仍應先備份並使用 staging；ZIP 內保留相同的外掛路徑，目的在於延續同一外掛識別，但此次沒有驗證真實 WordPress 更新流程。不要將它另外放入不同目錄後同時啟用。

原 MoeArt 專案及其交件完整保留；MoeVibe 是獨立工作副本。回復時停用／停止新版、改回原交件；沒有資料 schema 遷移。

## 驗證邊界

詳見 VERIFICATION.zh-TW.md。PHP runtime／PHP mock、真實 WordPress、Chromium 真瀏覽器、正式 OAuth／ChatGPT 連線與 npm audit 的既有未驗項目不因這次更名而消失。
