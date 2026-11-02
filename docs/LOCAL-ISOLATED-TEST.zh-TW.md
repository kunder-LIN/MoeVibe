# 本機隔離測試環境

這個環境由 MoeVibe 專案建立，位於 `.cache/isolated-runner/`。Windows 不必安裝 Docker Desktop、WSL、Hyper-V 或新服務；QEMU 使用軟體模擬，速度會比硬體虛擬化慢。正式網站、正式資料庫及正式憑證不會複製進來。

## 結構

- Windows：便攜 QEMU、原生 WordPress 測試站、綁定 `127.0.0.1` 的 SSH 通道。
- Debian 虛擬機：獨立虛擬磁碟；只有初始化下載套件時可以連外。正常啟動使用 QEMU `restrict=on`，只保留指定的本機 SSH 轉送。
- 每次預覽：新容器、無網路、唯讀根目錄／輸入、768 MiB 記憶體、最多兩個 CPU、最多 256 個程序／執行緒、512 MiB 暫存空間。
- 資料庫：映像建置時先建立乾淨的合成 WordPress 資料庫，每次預覽使用獨立副本，減少軟體模擬的初始化成本。
- 候選 PHP、JS、資料庫及 Chromium：非 root 使用者；Chromium 保留自身沙箱。外層服務保存簽章金鑰，金鑰不掛進容器。
- 原生 WordPress 站：合成帳號及資料，僅允許呼叫這次指定的本機 runner；部署／啟用／回復只發生在該測試站。

QEMU 來源為 [官方下載頁列出的 Windows 發行者](https://www.qemu.org/download/#windows)，映像來自 [Debian 官方](https://cloud.debian.org/images/cloud/bookworm/latest/)。下載來源與實際 SHA-512／SHA-256 保存在 `.cache/isolated-runner/downloads.json`。Chromium 的 syscall 規則採 [Playwright 官方建議](https://playwright.dev/docs/docker#crawling-and-scraping)，來源 commit、原文與授權檔保存在 `runner/policies/`；沒有使用無限制 seccomp 或關閉 Chromium 沙箱。

本機軟體模擬使用容器總時限 120 秒、瀏覽器最多 90 秒。0.4.0-alpha.2 採背景提交／進度查詢，每次 HTTP 等待上限 10 秒，不讓網站請求等待整個容器。一般服務預設容器 48 秒；舊同步端點的 55 秒／站長常數 150 秒只保留作相容驗證。設定值有明確上限，AI 工具參數不能延長時限。

## 初次建立

在專案根目錄依序執行，每個命令成功後才執行下一個。所有 Linux 套件安裝都在虛擬機內：

```powershell
python scripts/prepare-isolated-test.py
python scripts/prepare-build-compiler.py
python scripts/isolated-test-vm.py start --bootstrap
python scripts/isolated-test-vm.py push-runner
python scripts/isolated-test-vm.py run scripts/bootstrap-isolated-test.sh
python scripts/isolated-test-vm.py stop
python scripts/isolated-test-vm.py start
python scripts/isolated-test-vm.py run scripts/qualify-isolated-test.sh
```

`start` 使用固定的本機測試 SSH 主機金鑰查核，沒有關閉主機身分驗證。初始化種子及 SSH 金鑰都是本次合成測試專用，僅保留在 `.cache`，不得包進發行檔。`--bootstrap` 僅用於下載公開依賴，不能在該模式連接候選程式預覽。

## 開啟 runner 並測試完整流程

映像必須先通過 `qualify-isolated-test.sh`，才執行：

```powershell
python scripts/isolated-test-vm.py run scripts/start-isolated-runner.sh
python scripts/isolated-test-vm.py tunnel
python scripts/verify-wordpress-native.py --development-only --runner-config .cache/isolated-runner/vm/runner-config.json
python scripts/isolated-test-vm.py collect-evidence
python scripts/isolated-test-vm.py stop
```

通道工具把合成金鑰寫入排除封裝的本機設定，不在畫面顯示。驗收會經過真實工作區、語法檢查、簽章預覽、本人核准、檔案部署、WordPress 啟用、HTTPS 前台及 JS/CSS 讀回、衝突拒絕、回復與再次讀回。

## 續作

再次使用只需要 `start`，不加 `--bootstrap`。修改 runner 後可執行 `push-runner --code-only`，再以 `rebuild-isolated-test.sh` 使用已快取的依賴建置；修改後必須重新驗收，不可沿用舊映像的成功結果。

`stop` 會請虛擬機正常關機，保留磁碟供下次使用。資料夾內沒有正式資料；清除環境仍應先停止虛擬機並確認目標路徑。正式安裝包不包含任何虛擬磁碟、下載工具、測試帳號、資料庫或私鑰。

## 2026-10-16 實測結果

- [容器隔離](evidence/isolated-runner/qualification-isolation.json)：20 項通過；[虛擬機對外阻擋](evidence/isolated-runner/vm-network-proof.json)：2 項通過。
- [真實預覽](evidence/isolated-runner/qualification-smoke.json)：4 項通過，PHP 輸出、Chromium 中 JavaScript 執行與 CSS 引用均確認；耗時見收據 runtimes，不是正式主機效能指標。
- [失敗與清理](evidence/isolated-runner/qualification-negative.json)：3 項通過。故意產生 PHP 致命錯誤、無限迴圈都被拒絕，未留下測試容器。
- [WordPress 開發流程](evidence/development-runtime.json)：37 項通過，包含 5 項同步端點時限契約與實際簽章背景預覽→查詢→核准→部署健康檢查→HTTPS 讀回→衝突拒絕→回復。
- [協定與背景工作](evidence/isolated-runner/protocol.json)：10 項通過，與真實容器檢查分開記錄。
- [真實背景取消](evidence/isolated-runner/cancellation.json)：3 項通過；[完成後容器清理](evidence/isolated-runner/cleanup-idle.json)確認沒有殘留預覽容器。
- [環境及下載來源](evidence/isolated-runner/host-environment.json)、[實測映像](evidence/isolated-runner/built-image.json)記錄版本與摘要。測試結束後已正常關閉 VM，磁碟保留供續作；正式網站未變更。

本次修正包括低權限檔案與子程序管理、保留 Chromium 沙箱的 syscall 配方、256 個程序／執行緒上限、單次首頁請求及有界輸出收集。較早的失敗紀錄保留在 `evidence/isolated-runner/attempt-*`，不能當成目前結果；原始碼或映像改變後須重新驗證對應行為。

這些結果完成本機隔離開發流程驗收；Avada／Fusion 原生編輯與其他完整產品待辦仍見 [候選版範圍](RELEASE-0.4.0-alpha.2.zh-TW.md)。

重新封裝的 WordPress ZIP 以全部執行檔比對目前原生測試安裝；Composer 建置設定只留在原始碼包，執行期 autoloader、相依程式與授權文件保留。先前候選套件保留於 `artifacts/history/pre-local-isolated-runner/`，便於比對。
