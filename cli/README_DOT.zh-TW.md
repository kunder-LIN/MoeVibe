# MoeVibe 0.4.0-alpha.17 — DOT / Linux 審查候選

日期：2026-10-29（Asia/Taipei）。這是供 DOT 檢查與測試的完整相關原始碼，包含 CLI、本機 MCP 外掛、配套 WordPress 外掛與測試。尚未安裝正式站、尚未在實際 ChatGPT DOT 連線，也未建立任何正式授權。原 Windows 主線與已發行 alpha.16 套件保留不變。

## 本版解決的問題

- Linux 使用 AES-256-GCM 加密憑證與寫入 journal；密鑰由外部私有檔案提供。目錄 0700、資料／鎖檔 0600，拒絕符號連結、不安全權限與錯誤金鑰。Python 3 的 flock 提供跨程序鎖；原子取代與 fsync 保存狀態。
- Linux 預設 device-code 登入、不開瀏覽器、不監聽 CLI 的 127.0.0.1。Windows 保留原回呼流程，亦可加 `--device-code` 測試新流程。
- CLI 顯示同站驗證網址及短碼；本人在另一台電腦登入 WordPress、輸入短碼，再於原有同意頁選擇權限。雲端 CLI 只向網站發出 HTTPS 輪詢。
- 顯示輸出不含 access token、refresh token、device secret 或 PKCE verifier。裝置碼只保存雜湊，網站端的 PKCE／授權碼加密保存，十分鐘到期；完成後 browser redirect 不帶授權碼。
- DOT 使用獨立 `dot` 命名空間；不讀取、搬移或解密 Windows／Codex 既有登入。預設 read-only；增加權限仍須本人另行同意。

## DOT 先檢查

需要 Linux、Node.js 24+、Python 3、可持續保存的私有目錄，以及可注入私密檔案的機制；CLI 不需要 npm install。若環境會重置檔案或不能注入秘密，請先解決持久化及秘密管理，不要把 token 或密鑰貼到聊天中。

`MOEVIBE_VAULT_KEY_FILE` 指向**絕對路徑的原始 32-byte 金鑰檔**（不是 hex/base64 文字），必須由目前 Linux UID 擁有，權限 0400／0600，不能位於 vault 內。建議由執行平台的 secret manager 掛入。此設計保護金鑰與加密檔分開保管的情境，無法防止同一 OS 使用者或 root 讀取兩者；不宣稱等同硬體或系統鑰匙圈。

沒有既有秘密管理時，可在自己的持久私有位置產生一次金鑰。以下指令不印出金鑰、不覆蓋既有檔案；請另外安全備份，不要和憑證一起打包：

```sh
umask 077
mkdir -p "$HOME/.config/moevibe"
chmod 700 "$HOME/.config/moevibe"
python3 -c 'import os; p=os.path.expanduser("~/.config/moevibe/vault.key"); f=os.open(p,os.O_WRONLY|os.O_CREAT|os.O_EXCL|os.O_NOFOLLOW,0o600); os.write(f,os.urandom(32)); os.fsync(f); os.close(f)'
export MOEVIBE_VAULT_KEY_FILE="$HOME/.config/moevibe/vault.key"
```

不要把密鑰文字放在指令參數、環境變數、MCP JSON 或日誌中；環境變數只放檔案路徑。不要自動產生新的密鑰覆蓋舊檔，否則原憑證將無法解密。

## 登入與 MCP

下方指令以原始碼根目錄為工作目錄；若使用獨立 CLI ZIP，請在解壓後的 `moevibe-cli` 目錄執行，並移除命令裡的 `cli/` 前綴。

必須先由站長另外核准，在隔離 WordPress 安裝本版配套，才能測試完整流程。舊 alpha.16 沒有 device endpoint，CLI 會明確停止，不退回雲端無法使用的 loopback 登入。

```sh
node cli/moevibe.mjs --client dot auth login --site mysite --url https://example.com/mcp --profile read-only --device-code --no-browser
node cli/moevibe.mjs --client dot auth status --site mysite
node cli/moevibe.mjs --client dot tools list --site mysite
```

將顯示的網址與短碼交給本人；本人核對自己發起的要求後完成網站同意，CLI 會結束等待。不要代替本人核准。沒有 full-access 授權時，維持 read-only。

需要可探索多站連線工具的 stdio MCP：`node /absolute/path/cli/codex-mcp.mjs --no-browser`。Linux 自動使用 `dot`。客戶端須提供相同金鑰環境與持久目錄；若用 `--profile-dir`，CLI/MCP 必須完全一致。預設資料目錄是 `$XDG_STATE_HOME/moevibe/auth`，或 `$HOME/.local/state/moevibe/auth`。

`connect_site` 立即回傳 `authorization_url`、`user_code` 與到期時間；之後呼叫 `connection_status`。`cancel_connection` 停止本程序等待；未完成短碼在網站到期，不撤銷既有登入。

MCP 外掛 ZIP 使用原 Codex 單外掛格式；ChatGPT DOT 是否接受本機 stdio、`cwd` 和 ZIP 匯入格式，仍須 DOT 實測。即使不能匯入，原始碼 CLI 不依賴外掛安裝器。不要在 Linux 執行 Windows `.cmd`／`.ps1` 安裝器。

## 失敗與恢復

- 權限／金鑰不符：停止、不降級明文、不刪除原憑證。
- `authorization_pending` 按網站 interval 等候；`slow_down` 每次延長 5 秒；拒絕或到期停止。
- 網路可能已成功換證但回覆遺失：保留 `device_pending.uncertain` 並停止，不重試、不自動另建授權。請本人到 WordPress 查看／撤銷該次連線，確認後才用 `auth forget-device` 清除這個客戶端的本機紀錄，再明確登入。`forget-device` 本身不撤銷網站授權。
- 程序在等待期間關閉：未完成登入不會自動恢復；保留待確認紀錄，等原短碼到期。已完成登入可由新程序讀回，沿用既有 refresh 機制。
- 新命名空間或 `--new` 可能建立新的服務帳號，不能接管舊草稿；不將此功能當作一般擴權捷徑。

## 設計與審查重點

主要差異：`cli/lib/linux-vault.mjs`、`linux-lock.py`、`device-login.mjs`，以及 `wordpress/includes/oauth-device.php`。`oauth.php`、`http.php`、`bootstrap.php` 接入新流程，`store.php` 清理到期裝置紀錄。

裝置流程依 [RFC 8628](https://www.rfc-editor.org/info/rfc8628/) 的端點、短碼及輪詢語義設計。內部重用既有 League OAuth authorization-code／PKCE 引擎、同意頁、owner session、CSRF、scopes、資料範圍與撤銷機制；device client 註冊要求本站驗證頁作為內部返回位址。程式直接攔截 consent 的授權碼回應並密封保存，不讓瀏覽器或 CLI 接收回呼碼。這是本專案的配套實作，未做其他 OAuth 客戶端互通認證。對結果不明的網路失敗採停止處理，沒有一般裝置客戶端可能採用的自動 timeout 重試。

請優先審查密鑰持久化、部署平台檔案權限、同意／換證狀態轉換，以及 DOT 是否能持續執行等待輪詢。不要將合成測試通過視為正式 DOT 連線通過。

## 測試與打包

```sh
node --test cli/test/*.test.mjs
python3 scripts/package.py
```

CLI 測試只用合成資料；Linux 測試會在暫存目錄自行產生測試金鑰。PHP 原生整合測試在 `wordpress/tests/oauth-device.php`，必須使用另建的隔離 WordPress fixture，切勿指向正式資料庫。目前實測與未驗項目見本包的 `VERIFICATION_DOT.zh-TW.md`。

`scripts/package.py` 僅在這份候選來源內產生 `artifacts/`，包含 source、CLI、WordPress、Codex 安裝器與單外掛匯入 ZIP；不部署、不全域安裝、不發布 npm。Windows 安裝器仍僅供 Windows。原始碼內保留第三方授權及既有 `moeart` 相容識別。
