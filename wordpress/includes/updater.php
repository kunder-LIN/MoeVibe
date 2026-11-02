<?php
if (!defined('ABSPATH')) { exit; }

/** Opt-in WordPress-only updater, independent of MCP grants and client credentials. */
final class MoeVibe_Updater {
    const OPTION = 'moevibe_github_update_policy_v1';
    const STATE = 'moevibe_github_update_state_v1';
    const HOOK = 'moevibe_check_github_release';
    const INTERVAL = 12 * HOUR_IN_SECONDS;

    public static function boot() {
        add_action('init',array(__CLASS__,'schedule'));
        add_action(self::HOOK,array(__CLASS__,'cron'));
        $plugin=plugin_basename(dirname(__DIR__).'/moeart-site-bridge.php');
        add_filter('plugin_action_links_'.$plugin,function($links){
            $links[]='<a href="'.esc_url(self::url()).'">更新設定</a>'; return $links;
        });
        // All MoeVibe release installs use the same checksum/recovery pipeline.
        add_filter('auto_update_plugin',fn($update,$item)=>($item->plugin??'')===$plugin?false:$update,100,2);
        add_filter('plugin_auto_update_setting_html',function($html,$file)use($plugin){
            if ($file!==$plugin) { return $html; }
            return '<a href="'.esc_url(self::url()).'">'.(self::policy()['automatic']?'MoeVibe 自動更新已開啟':'在 MoeVibe 設定自動更新').'</a>';
        },10,2);
    }
    public static function url() { return admin_url('admin.php?page=moeart-site-bridge&tab=updates'); }
    private static function site() { return hash('sha256',home_url('/').'|'.site_url('/')); }
    public static function policy($fresh=false) {
        if ($fresh) { wp_cache_delete(self::OPTION,'options'); wp_cache_delete('notoptions','options'); }
        return array_merge(array('repository'=>'','channel'=>'stable','automatic'=>false,'owner_id'=>0,'revision'=>'','site'=>''),(array)get_option(self::OPTION,array()));
    }
    public static function state() {
        wp_cache_delete(self::STATE,'options'); wp_cache_delete('notoptions','options');
        $state=(array)get_option(self::STATE,array());
        if (($state['revision']??'')!==self::policy()['revision']) { return array(); }
        return $state;
    }
    private static function owner() {
        MoeVibe_Native_Admin::assert_owner_session();
        if (!current_user_can('manage_options') || !current_user_can('update_plugins') || get_user_meta(get_current_user_id(),'moevibe_internal_account',true)) {
            throw new MoeVibe_Update_Exception('只有具備外掛更新權限的網站管理員可以執行這項操作。');
        }
    }
    public static function save($repository,$channel,$automatic) {
        self::owner();
        if (is_multisite()) { throw new MoeVibe_Update_Exception('此更新功能目前支援單一網站。'); }
        if (!is_string($repository) || !in_array($channel,array('stable','prerelease'),true) || !is_bool($automatic)) { throw new MoeVibe_Update_Exception('更新設定格式無效。'); }
        $repository=trim($repository)===''?'':MoeVibe_GitHub_Releases::repository($repository);
        if ($automatic && $repository==='') { throw new MoeVibe_Update_Exception('請先設定公開的 GitHub 儲存庫，再開啟自動更新。'); }
        return MoeVibe_Store::lock(function()use($repository,$channel,$automatic){
            $policy=array('repository'=>$repository,'channel'=>$channel,'automatic'=>$automatic,'owner_id'=>get_current_user_id(),'revision'=>bin2hex(random_bytes(16)),'site'=>self::site());
            update_option(self::OPTION,$policy,false);
            delete_option(self::STATE);
            wp_clear_scheduled_hook(self::HOOK);
            self::schedule();
            MoeVibe_Store::audit('updater.settings_saved');
            return $policy;
        },'github-update-policy');
    }
    public static function schedule() {
        $p=self::policy();
        if ($p['repository']==='' || is_multisite() || $p['site']!==self::site()) {
            if (wp_next_scheduled(self::HOOK)) { wp_clear_scheduled_hook(self::HOOK); }
            return;
        }
        if (!wp_next_scheduled(self::HOOK)) { wp_schedule_event(time()+60,'twicedaily',self::HOOK); }
    }
    public static function deactivate() { wp_clear_scheduled_hook(self::HOOK); }
    private static function installed_version() {
        $data=get_file_data(dirname(__DIR__).'/moeart-site-bridge.php',array('version'=>'Version'));
        return $data['version'];
    }
    private static function same_policy($policy) {
        if ($policy!==self::policy(true) || $policy['site']!==self::site() || $policy['repository']==='') {
            throw new MoeVibe_Update_Exception('更新設定或網站網址已變更，請重新檢查新版。');
        }
    }
    public static function assert_policy($policy,$automatic) {
        self::same_policy($policy);
        self::owner();
        clean_user_cache((int)$policy['owner_id']);
        $owner=get_user_by('id',(int)$policy['owner_id']);
        if (!$owner || get_current_user_id()!==(int)$policy['owner_id'] || !user_can($owner,'manage_options') || !user_can($owner,'update_plugins') || get_user_meta($owner->ID,'moevibe_internal_account',true)) {
            throw new MoeVibe_Update_Exception('儲存者已無更新權限，請由管理員重新儲存更新設定。');
        }
        require_once ABSPATH.'wp-admin/includes/plugin.php';
        if (is_multisite() || !is_plugin_active(plugin_basename(dirname(__DIR__).'/moeart-site-bridge.php')) || !wp_is_file_mod_allowed($automatic?'automatic_updater':'moevibe_update') || wp_installing()) {
            throw new MoeVibe_Update_Exception('網站目前不允許執行外掛更新。');
        }
        if ($automatic && (!$policy['automatic'] || apply_filters('automatic_updater_disabled',defined('AUTOMATIC_UPDATER_DISABLED')&&AUTOMATIC_UPDATER_DISABLED))) {
            throw new MoeVibe_Update_Exception('自動更新已由網站設定或管理員關閉。');
        }
    }
    private static function message($error) {
        return $error instanceof MoeVibe_Update_Exception?$error->getMessage():'更新未完成。請檢查備份、檔案權限與網站健康狀態；如有安裝紀錄，先核對紀錄後再重試。';
    }
    public static function check($force=false) {
        return MoeVibe_Store::lock(function()use($force){
            $policy=self::policy(true); $state=self::state();
            if ($policy['repository']==='') { throw new MoeVibe_Update_Exception('尚未設定 GitHub 儲存庫。'); }
            self::same_policy($policy);
            if (time()-($state['checked_at']??0)<($force?60:self::INTERVAL)) { return $state; }
            $state['checked_at']=time(); $state['revision']=$policy['revision']; $state['candidate']=null; $state['error']='';
            try { $state['candidate']=MoeVibe_GitHub_Releases::latest($policy['repository'],$policy['channel'],self::installed_version()); }
            catch (Throwable $error) { $state['error']=self::message($error); }
            self::same_policy($policy);
            update_option(self::STATE,$state,false);
            return $state;
        },'github-update-check');
    }
    public static function install($key,$automatic=false,$retry=false) {
        return MoeVibe_Store::lock(function()use($key,$automatic,$retry){
            $policy=self::policy(true); self::assert_policy($policy,$automatic); $state=self::state();
            $release=$state['candidate']??null;
            if (!is_string($key) || !$release || !hash_equals($release['key'],$key) || time()-($state['checked_at']??0)>self::INTERVAL || $release['repository']!==$policy['repository']) {
                throw new MoeVibe_Update_Exception('待更新版本已變更或檢查已過期，請重新檢查新版。');
            }
            if (version_compare($release['version'],self::installed_version(),'<=') || ($policy['channel']==='stable' && str_contains($release['version'],'-'))) {
                throw new MoeVibe_Update_Exception('這個版本不符合目前的更新頻道，或已經安裝。');
            }
            $previous=$state['last_attempt']??array();
            if (($previous['key']??'')===$key && !($retry && !$automatic)) {
                throw new MoeVibe_Update_Exception('這個套件已有安裝嘗試紀錄。請先核對結果，再勾選手動重試。');
            }
            $attempt=array('key'=>$key,'version'=>$release['version'],'started_at'=>time(),'status'=>'installing','automatic'=>$automatic);
            $state['last_attempt']=$attempt; update_option(self::STATE,$state,false);
            try {
                MoeVibe_Limits::memory($release['bytes']*4+33554432);
                $bytes=MoeVibe_GitHub_Releases::download($release);
                self::assert_policy($policy,$automatic);
                $receipt=MoeVibe_Plugin_Update::install_release($bytes,$release,$policy,$automatic);
                $attempt['status']=$receipt['status']; $attempt['receipt']=$receipt;
                if ($receipt['status']!=='updated') { $attempt['error']=$receipt['status']==='rolled-back'?'新版未通過健康檢查，已還原舊版檔案。':'更新及自動還原尚未確認完成，請先檢查網站與獨立恢復紀錄。'; }
            } catch (Throwable $error) { $attempt['status']='failed'; $attempt['error']=self::message($error); }
            $attempt['finished_at']=time();
            // A concurrent owner setting change must not resurrect a stale candidate.
            if ($policy===self::policy(true)) {
                $state=self::state(); $state['last_attempt']=$attempt;
                if ($attempt['status']==='updated') { $state['candidate']=null; $state['error']=''; }
                update_option(self::STATE,$state,false);
            }
            MoeVibe_Store::audit('updater.'.$attempt['status'],'',$attempt['receipt']['update_id']??'');
            return $attempt;
        },'github-update-attempt');
    }
    public static function cron() {
        $user=get_current_user_id(); $policy=self::policy(true);
        if ($policy['repository']==='' || $policy['site']!==self::site() || is_multisite()) { return; }
        try {
            $state=self::check();
            if (!$policy['automatic'] || empty($state['candidate'])) { return; }
            wp_set_current_user((int)$policy['owner_id']);
            self::install($state['candidate']['key'],true);
        } catch (Throwable $error) {
            if ($policy===self::policy(true)) {
                $state=self::state(); $state['error']=self::message($error); $state['revision']=$policy['revision'];
                update_option(self::STATE,$state,false);
            }
        } finally { wp_set_current_user($user); }
    }
    public static function control($command) {
        self::owner();
        if ($command==='updates_save') {
            self::save(is_string($_POST['repository']??null)?wp_unslash($_POST['repository']):'',is_string($_POST['channel']??null)?$_POST['channel']:'',($_POST['automatic']??'')==='1');
        } elseif ($command==='updates_check') { self::check(true); }
        elseif ($command==='updates_install') { self::install(is_string($_POST['release_key']??null)?$_POST['release_key']:'',false,($_POST['retry']??'')==='1'); }
        else { throw new MoeVibe_Update_Exception('不支援的更新操作。'); }
    }
    private static function form($command) {
        echo '<form class="mv-form" method="post" action="'.esc_url(admin_url('admin-post.php')).'">';
        wp_nonce_field('moevibe_control');
        echo '<input type="hidden" name="action" value="moevibe_control"><input type="hidden" name="command" value="'.esc_attr($command).'">';
    }
    private static function date($time) { return $time?wp_date('Y-m-d H:i',(int)$time):'尚無紀錄'; }
    public static function page() {
        $p=self::policy(); $s=self::state(); $candidate=$s['candidate']??null; $last=$s['last_attempt']??null;
        echo '<section class="mv-card"><h2>WordPress 外掛更新</h2><p>目前版本：<strong>'.esc_html(self::installed_version()).'</strong></p>';
        echo '<p>從你指定的公開 GitHub Releases 取得新版。安裝前會核對 SHA-256 並備份檔案；新版未通過網站健康檢查時，會嘗試還原舊版。</p>';
        if (is_multisite()) { echo '<p>此功能目前支援單一網站。</p></section>'; return; }
        self::form('updates_save');
        echo '<label>GitHub 儲存庫（擁有者／名稱）<input type="text" name="repository" maxlength="140" value="'.esc_attr($p['repository']).'" placeholder="owner/moevibe" autocomplete="off"></label>';
        echo '<label>更新頻道<select name="channel"><option value="stable"'.selected($p['channel'],'stable',false).'>穩定版</option><option value="prerelease"'.selected($p['channel'],'prerelease',false).'>包含測試版（alpha／beta／rc）</option></select></label>';
        echo '<label><input type="checkbox" name="automatic" value="1"'.checked($p['automatic'],true,false).'> 自動安裝此頻道的新版</label><p>預設關閉。選擇穩定版時不會安裝 alpha 版；自動更新需儲存者持續具備外掛更新權限。</p><button class="button button-primary">儲存更新設定</button></form></section>';
        echo '<section class="mv-card"><h2>更新狀態</h2>';
        if ($p['repository']==='') { echo '<p>未設定更新來源。建立公開儲存庫並發布安裝包後，再填入上方設定。</p></section>'; return; }
        echo '<p>自動安裝：'.($p['automatic']?'已開啟':'已關閉').'。每 12 小時檢查最近 20 個 Release；網站排程觸發時才會執行。</p>';
        echo '<p>上次檢查：'.esc_html(self::date($s['checked_at']??0)).' · 下次排程：'.esc_html(self::date(wp_next_scheduled(self::HOOK))).'</p>';
        if (defined('DISABLE_WP_CRON')&&DISABLE_WP_CRON) { echo '<p>主機已停用訪客觸發的 WP-Cron；需由主機排程執行 WordPress 排程工作。</p>'; }
        if (!empty($s['error'])) { echo '<p role="status">'.esc_html($s['error']).'</p>'; }
        self::form('updates_check'); echo '<button class="button">立即檢查新版</button><span> 手動檢查至少間隔 60 秒。</span></form>';
        if ($candidate) {
            echo '<h3>可更新至 '.esc_html($candidate['version']).'</h3><p><a href="'.esc_url($candidate['release_url']).'" target="_blank" rel="noopener noreferrer">查看 GitHub 發布說明</a> · '.esc_html(size_format($candidate['bytes'])).'</p>';
            self::form('updates_install'); echo '<input type="hidden" name="release_key" value="'.esc_attr($candidate['key']).'">';
            if (($last['key']??'')===$candidate['key']) { echo '<label><input type="checkbox" name="retry" value="1" required> 已核對上次安裝結果，手動重試這個套件</label>'; }
            echo '<button class="button button-primary">備份並更新外掛</button></form>';
        } elseif (!empty($s['checked_at']) && empty($s['error'])) { echo '<p>目前未找到符合頻道且較新的版本。</p>'; }
        if ($last) {
            $labels=array('installing'=>'執行結果待確認','updated'=>'更新成功','rolled-back'=>'已還原舊版','recovery-required'=>'需要檢查恢復狀態','failed'=>'更新未完成');
            echo '<h3>上次安裝</h3><p>'.esc_html($last['version'].' · '.($labels[$last['status']]??'待確認').' · '.self::date($last['finished_at']??$last['started_at'])).'</p>';
            if (!empty($last['error'])) { echo '<p role="status">'.esc_html($last['error']).'</p>'; }
            if (!empty($last['receipt']['recovery_id'])) { echo '<p>恢復紀錄：<code>'.esc_html($last['receipt']['recovery_id']).'</code></p>'; }
        }
        echo '<p>檔案備份與獨立恢復需先在<a href="'.esc_url(admin_url('admin.php?page=moeart-site-bridge&tab=environment')).'">設定與環境</a>完成。檔案回復不會撤回資料庫或外部服務的變更。</p></section>';
    }
}
