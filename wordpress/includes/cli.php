<?php
if (!defined('ABSPATH')) { exit; }

/** Bundled public client files only. No connection credentials enter this package. */
final class MoeVibe_CLI {
    public static function package() {
        $directory=dirname(__DIR__).'/downloads/';
        $file=$directory.'moevibe-cli.zip';
        $manifest=$directory.'manifest.json';
        if (!is_readable($manifest) || !is_readable($file) || filesize($manifest)>4096 || filesize($file)>1048576) { return null; }
        $data=json_decode(file_get_contents($manifest),true);
        if (!is_array($data) || ($data['schema_version']??null)!==1 || ($data['version']??null)!==MoeVibe_Store::VERSION || !is_string($data['sha256']??null) || !preg_match('/^[a-f0-9]{64}$/D',$data['sha256'])) { return null; }
        if (($data['bytes']??0)!==filesize($file) || !hash_equals($data['sha256'],hash_file('sha256',$file))) { return null; }
        return $data;
    }
    public static function commands($namespace=null) {
        if($namespace!==null && !in_array($namespace,array('codex','claude','other'),true)){throw new InvalidArgumentException('Unsupported client.');}
        $url=MoeVibe_HTTP::endpoint(); $parts=wp_parse_url($url);
        if (!$parts || ($parts['scheme']??'')!=='https' || empty($parts['host']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment']) || preg_match('/[\x00-\x20\x7f]/',$url) || !str_ends_with($parts['path']??'','/mcp')) { return null; }
        // PowerShell single-quoted literals escape apostrophes by doubling them.
        $quoted="'".str_replace("'","''",$url)."'";
        $alias='site-'.substr(hash('sha256',$url),0,8);
        $base='node .\\moevibe.mjs'.($namespace!==null?' --client '.$namespace:'');
        $profiles=array();foreach(array('read-only','content','management','developer','full-access')as $profile){$profiles[$profile]=$base.' auth login --site '.$alias.' --url '.$quoted." --profile '".$profile."'";}
        return array(
            'profiles'=>$profiles,
            'alias'=>$alias,
            'login'=>$profiles['management'],
            'status'=>$base.' auth status --site '.$alias,
            'plugins'=>$base.' plugins list --site '.$alias,
            'access'=>$base.' access request --site '.$alias,
            'mcp'=>wp_json_encode(array('mcpServers'=>array('moevibe'=>array('command'=>'node','args'=>array_merge(array('C:/Tools/moevibe-cli/moevibe.mjs','mcp','serve','--site',$alias),$namespace!==null?array('--client',$namespace):array())))),JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)
        );
    }
    private static function copy($id,$label,$value,$rows=2) {
        echo '<div class="mv-endpoint mv-command"><label for="'.esc_attr($id).'">'.esc_html($label).'</label><textarea id="'.esc_attr($id).'" rows="'.(int)$rows.'" readonly spellcheck="false">'.esc_textarea($value).'</textarea><div><button class="button" type="button" data-copy="'.esc_attr($id).'" data-copy-message="已複製設定內容">複製</button></div><span class="mv-copy-status" role="status" aria-live="polite"></span></div>';
    }
    public static function page() {
        $package=self::package(); $commands=self::commands('codex');
        echo '<section class="mv-card"><h2>一個外掛，連接 MCP 與 CLI</h2><p>網站端服務與 CLI 套件都包含在 MoeVibe 外掛內。遠端 AI 透過 MCP 連線；你也可以下載 CLI，從自己的電腦下指令。兩種入口都由網站檢查權限與核准規則。</p><div class="mv-callout">CLI 支援 Windows 與 Linux，需要 Node.js 24 以上；Linux 另需 Python 3 及安全憑證保管設定。WordPress 主機只需此外掛，不需要安裝 Node.js 或另外啟動 CLI。</div></section>';
        echo '<section class="mv-card"><h2>Linux／ChatGPT DOT 裝置授權</h2><p>先閱讀 CLI 套件內的 <code>README_DOT.zh-TW.md</code>，設定持久私有目錄與密鑰。Linux 登入會顯示本站授權網址與短碼，由你在瀏覽器輸入並同意；不需要雲端程式的本機回呼。預設唯讀，更多權限另行確認。</p><p>下方 PowerShell 與 Codex 設定範例適用 Windows。</p></section>';
        echo '<div class="mv-grid"><section class="mv-card"><h2>1. 下載並解壓 CLI</h2><p>下載後解壓縮，開啟其中的 <code>moevibe-cli</code> 資料夾，在這個資料夾開啟 PowerShell。免安裝 npm 套件。</p>';
        if ($package) {
            echo '<a class="button button-primary" download="moevibe-cli-'.esc_attr($package['version']).'.zip" href="'.esc_url(plugins_url('../downloads/moevibe-cli.zip',__FILE__).'?ver='.$package['sha256']).'">下載內附 CLI '.esc_html($package['version']).'（Windows／Linux）</a><details><summary>套件驗證資訊</summary><p>SHA-256：<code>'.esc_html($package['sha256']).'</code></p><p>下載內容是通用程式，不包含網站憑證或你的登入資料。</p></details>';
        } else {
            echo '<p role="alert">內附 CLI 套件缺少檔案或驗證不符。請重新安裝完整的 MoeVibe 發行 ZIP；目前不提供下載。</p>';
        }
        echo '</section><aside class="mv-card"><h2>2. 登入這個網站</h2>';
        if (!MoeVibe_Store::ready()) {
            echo '<p>先到「設定與環境」啟用 MCP，完成環境檢查後再登入。下載 CLI 不會自動開啟網站存取權。</p>';
        } elseif (!$commands) {
            echo '<p role="alert">網站網址需為有效的 HTTPS MCP 網址，請先確認 WordPress 網站網址設定。</p>';
        } else {
            echo '<label for="mv-cli-client">這份授權要給誰使用？</label><select id="mv-cli-client">';
            foreach(array('codex'=>'Codex','claude'=>'Claude Code','other'=>'其他客戶端',''=>'舊版未指定客戶端')as $key=>$label){echo '<option value="'.esc_attr($key).'" data-commands="'.esc_attr(wp_json_encode(self::commands($key===''?null:$key))).'">'.esc_html($label).'</option>';}echo '</select><p class="mv-muted">各客戶端獨立登入、獨立撤銷。舊登入留在「舊版未指定」，不會自動搬移。</p>';
            echo '<label for="mv-cli-purpose">AI 模式</label><select id="mv-cli-purpose">';
            foreach(array('management'=>'網站管理','developer'=>'進階','full-access'=>'最高權限')as $id=>$label){echo '<option value="'.esc_attr($id).'" data-command="'.esc_attr($commands['profiles'][$id]).'">'.esc_html($label).'</option>';}echo '</select>';
            self::copy('mv-cli-login','在 PowerShell 執行',$commands['login'],3);
            echo '<p>選擇客戶端與用途後複製指令。授權頁會包含所選客戶端名稱，請核對用途與資料範圍後再同意。</p><p class="mv-muted">網站別名為 <code>'.esc_html($commands['alias']).'</code>。增加權限請沿用原 --client 與 --site，更新原連線。</p>';
        }
        echo '</aside></div>';
        if ($commands && MoeVibe_Store::ready()) {
            echo '<section class="mv-card"><h2>3. 確認登入與讀取外掛</h2><div class="mv-grid">';
            self::copy('mv-cli-status','確認登入狀態',$commands['status']);
            self::copy('mv-cli-plugins','讀取網站的外掛清單',$commands['plugins']);
            echo '</div><p>如果顯示權限不足，到「已授權連線」勾選想開放的功能並儲存，再執行下方指令；網站同意頁完成核准後才生效。</p>';
            self::copy('mv-cli-access','套用網站已選擇的功能',$commands['access']);
            echo '</section><details class="mv-card"><summary>4. 設定本機 MCP</summary><p>把程式路徑換成實際解壓位置，保留同一個 --client 與 --site，並以同一 Windows 帳號執行，即可使用這份登入。不要把 Codex 的設定直接複製給 Claude 使用。</p>';
            self::copy('mv-cli-mcp','本機 MCP 設定範例',$commands['mcp'],15);
            echo '<p>遠端連接器仍各自完成網站授權。本機命名空間用來區分憑證，不會隔離同一 Windows 帳號內的程序。</p></details>';
        }
    }
}
