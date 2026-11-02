<?php
if (!defined('ABSPATH')) { exit; }

/** Public desktop plugin bundle. Authorization still happens on the existing OAuth consent page. */
final class MoeVibe_Codex {
    public static function package() {
        $directory=dirname(__DIR__).'/downloads/';
        $file=$directory.'moevibe-codex.zip';$manifest=$directory.'codex-manifest.json';
        if(!is_readable($file)||!is_readable($manifest)||filesize($file)>2097152||filesize($manifest)>16384){return null;}
        $data=json_decode(file_get_contents($manifest),true);
        if(!is_array($data)||($data['schema_version']??null)!==1||($data['version']??null)!==MoeVibe_Store::VERSION||!is_string($data['sha256']??null)||!preg_match('/^[a-f0-9]{64}$/D',$data['sha256'])){return null;}
        if(($data['bytes']??0)!==filesize($file)||!hash_equals($data['sha256'],hash_file('sha256',$file))){return null;}
        return $data;
    }
    public static function prompts() {
        $commands=MoeVibe_CLI::commands('codex');
        if(!$commands){return null;}
        $url=MoeVibe_HTTP::endpoint();$result=array();
        foreach(array('read-only'=>'唯讀','management'=>'網站管理','developer'=>'進階開發')as $profile=>$label){
            $result[$profile]='請使用 MoeVibe WordPress 外掛連接 '.$url.'，站台別名 '.$commands['alias'].'，使用'.$label.'模式（'.$profile.'）。沿用這個站台的既有 Codex 連線；需要授權時提供瀏覽器連結，完成後檢查連線狀態與兩端版本。';
        }
        return $result;
    }
    public static function page() {
        $package=self::package();$prompts=self::prompts();
        echo '<section class="mv-card"><span class="mv-eyebrow">Codex + WordPress</span><h2>快速連接你的網站</h2><p>安裝 Codex 外掛後，貼上本站連線提示，在瀏覽器確認授權，即可回到 Codex 查看網站、準備草稿及追蹤核准。</p><div class="mv-callout">電腦需要 Windows、Node.js 24 以上與新版 Codex。WordPress 主機不需安裝 Node.js。</div></section>';
        echo '<div class="mv-grid"><section class="mv-card"><h2>1. 安裝 Codex 外掛</h2>';
        if($package){
            echo '<a class="button button-primary" download="moevibe-codex-'.esc_attr($package['version']).'.zip" href="'.esc_url(plugins_url('downloads/moevibe-codex.zip',dirname(__DIR__).'/moeart-site-bridge.php').'?ver='.$package['sha256']).'">下載 Codex 外掛 '.esc_html($package['version']).'</a><ol><li>將整份 ZIP 解壓到固定資料夾。</li><li>執行 <code>Install-MoeVibe.cmd</code>。</li><li>重新啟動 Codex，開新聊天並確認 MoeVibe WordPress 外掛已啟用。</li></ol><details><summary>套件驗證資訊</summary><p>SHA-256：<code>'.esc_html($package['sha256']).'</code></p><p>套件不包含網站帳密或登入資料。這是 Codex 安裝包，請在自己的電腦解壓執行。</p></details>';
        }else{echo '<p role="alert">Codex 安裝包缺少檔案或驗證不符。請重新安裝完整的 MoeVibe WordPress 發行 ZIP。</p>';}
        echo '</section><section class="mv-card"><h2>2. 貼到 Codex 並授權</h2>';
        if(!MoeVibe_Store::ready()){echo '<p>先到「設定與環境」啟用 MCP，完成環境檢查後再連接。</p>';}
        elseif(!$prompts){echo '<p role="alert">網站網址需為有效 HTTPS，請先確認 WordPress 網址設定。</p>';}
        else{
            foreach(array('management'=>'網站管理','developer'=>'進階開發','read-only'=>'只查看網站')as $profile=>$label){
                $id='mv-codex-'.$profile;
                echo '<details'.($profile==='management'?' open':'').'><summary>'.esc_html($label).'</summary><div class="mv-endpoint mv-command"><label for="'.esc_attr($id).'">複製後貼到 Codex</label><textarea id="'.esc_attr($id).'" rows="4" readonly spellcheck="false">'.esc_textarea($prompts[$profile]).'</textarea><div><button class="button" type="button" data-copy="'.esc_attr($id).'" data-copy-message="已複製本站連線提示">複製連線提示</button></div><span class="mv-copy-status" role="status" aria-live="polite"></span></div></details>';
            }
            echo '<p>瀏覽器會開啟本站授權頁。核對「Codex」客戶端、模式及資料範圍後，由你本人確認；回到 Codex 告知「授權好了」即可檢查結果。</p>';
        }
        echo '</section></div><section class="mv-card"><h2>連線後繼續使用</h2><p>已完成的登入會加密保存在這台 Windows 電腦，重新開啟 Codex 後仍可使用。增加權限時沿用原連線重新授權；重要變更仍由網站核准。要中斷存取，可請 Codex 中斷該站連線，或在「已授權連線」撤銷。</p><p class="mv-muted">可連接多個網站；每次操作明確指定網站。原有 CLI 使用相同 Codex 客戶端與站台別名時，可共用同一份登入。</p></section>';
    }
}
