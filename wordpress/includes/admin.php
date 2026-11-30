<?php
if (!defined('ABSPATH')) { exit; }

final class MoeVibe_Admin {
    public static function boot() {
        add_action('admin_menu',array(__CLASS__,'menu'));
        add_action('admin_enqueue_scripts',array(__CLASS__,'assets'));
        add_action('admin_post_moevibe_control',array(__CLASS__,'control'));
        add_action('admin_init',function(){
            if (($_GET['page'] ?? '')==='moeart-site-bridge' || ($_POST['action'] ?? '')==='moevibe_control') { MoeVibe_HTTP::headers(); }
        },100);
    }
    public static function menu() {
        add_menu_page('MoeVibe','MoeVibe','manage_options','moeart-site-bridge',array(__CLASS__,'page'),plugins_url('../assets/moevibe-icon.png',__FILE__),65);
        add_options_page('MoeVibe','MoeVibe','manage_options','moeart-site-bridge',array(__CLASS__,'page'));
    }
    public static function assets($hook) {
        // Keep the menu icon the same size on every WordPress admin screen.
        wp_enqueue_style('moevibe-brand',plugins_url('../assets/brand.css',__FILE__),array(),MoeVibe_Store::VERSION);
        if (!str_contains($hook,'moeart-site-bridge')) { return; }
        wp_enqueue_style('moevibe-admin',plugins_url('../assets/admin.css',__FILE__),array(),MoeVibe_Store::VERSION);
        wp_enqueue_style('moevibe-admin-compact',plugins_url('../assets/admin-compact.css',__FILE__),array('moevibe-admin'),MoeVibe_Store::VERSION.'.'.filemtime(dirname(__DIR__).'/assets/admin-compact.css'));
        wp_enqueue_script('moevibe-admin',plugins_url('../assets/admin.js',__FILE__),array(),MoeVibe_Store::VERSION,true);
    }
    private static function url($tab='overview') { return admin_url('admin.php?page=moeart-site-bridge&tab='.$tab); }
    private static function form($command,$fields=array()) {
        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'" class="mv-form">';
        wp_nonce_field('moevibe_control');
        echo '<input type="hidden" name="action" value="moevibe_control"><input type="hidden" name="command" value="'.esc_attr($command).'">';
        foreach($fields as $key=>$value){echo '<input type="hidden" name="'.esc_attr($key).'" value="'.esc_attr($value).'">';}
    }
    private static function button($text,$class='primary',$extra='') { echo '<button class="button button-'.esc_attr($class).'" '.$extra.'>'.esc_html($text).'</button>'; }
    private static function preset($scopes,$profile,$limits,$mode) {
        $name=is_string($_POST['preset_name']??null)?sanitize_text_field(wp_unslash($_POST['preset_name'])):'';
        if($name===''){return null;}
        $presets=(array)get_user_meta(get_current_user_id(),'moevibe_permission_presets',true);
        if(mb_strlen($name)>60||(count($presets)>=20&&!isset($presets[$name]))){throw new RuntimeException('最多保存 20 組自訂用途，名稱最長 60 字。');}
        $presets[$name]=array('scopes'=>$scopes,'profile'=>$profile,'limits'=>$limits,'mode'=>$mode);return $presets;
    }
    public static function control() {
        MoeVibe_HTTP::require_owner(); check_admin_referer('moevibe_control');
        $origin=$_SERVER['HTTP_ORIGIN'] ?? '';
        $u=wp_parse_url(admin_url()); $expected=$u['scheme'].'://'.$u['host'].(isset($u['port'])?':'.$u['port']:'');
        if ($origin!=='' && $origin!==$expected) { wp_die('來源不符。','MoeVibe',array('response'=>403)); }
        $command=is_string($_POST['command'] ?? null)?wp_unslash($_POST['command']):'';
        $id=is_string($_POST['id'] ?? null)?wp_unslash($_POST['id']):'';
        $tab='overview';$deleted_count=0;
        try {
            if ($command==='consent') {
                if (!MoeVibe_Store::ready()) { throw new RuntimeException('MCP 尚未啟用。'); }
                $allow=($_POST['decision'] ?? '')==='approve';
                $scopes=isset($_POST['scopes'])&&is_array($_POST['scopes'])?array_filter(wp_unslash($_POST['scopes']),'is_string'):array();
                $mode=is_string($_POST['mode'] ?? null)?$_POST['mode']:'ask';
                $existing=is_string($_POST['connection_id']??null)?wp_unslash($_POST['connection_id']):'';
                $profile=is_string($_POST['profile']??null)?sanitize_key($_POST['profile']):'custom';
                $limits=isset($_POST['limits'])&&is_array($_POST['limits'])?wp_unslash($_POST['limits']):null;
                $preset=$allow?self::preset($scopes,MoeVibe_Profiles::selection($scopes,$profile),MoeVibe_Profiles::limits($limits,$scopes),$mode):null;
                $response=MoeVibe_OAuth::complete($id,$allow,$scopes,$mode,$existing,$profile,$limits,($_POST['approve_expanded_scopes']??'')==='1',($_POST['confirm_autonomous']??'')==='1');
                if($preset!==null){update_user_meta(get_current_user_id(),'moevibe_permission_presets',$preset);}
                // The library has validated this exact registered redirect URI.
                MoeVibe_HTTP::psr($response);
            } elseif (in_array($command,array('updates_save','updates_check','updates_install'),true)) {
                MoeVibe_Updater::control($command);$tab='updates';
            } elseif ($command==='delete_archived_connections') {
                if(($_POST['confirm_removal']??'')!=='1'){throw new MoeVibe_Archive_Exception('請先核對連線清單，再按確認刪除。');}
                $scope=is_string($_POST['removal_scope']??null)?wp_unslash($_POST['removal_scope']):'';
                $nonce=is_string($_POST['archive_selection_nonce']??null)?wp_unslash($_POST['archive_selection_nonce']):'';
                $deleted_count=MoeVibe_Store::delete_archived_connections(get_current_user_id(),$scope,wp_unslash($_POST['connection_ids']??array()),$nonce);
                $tab='connections';
            } elseif(in_array($command,array('archive_restore','archive_purge','archive_reconcile'),true)) {
                if($command==='archive_purge'&&($_POST['confirm_purge']??'')!=='1'){throw new RuntimeException('請確認永久刪除封存檔案。');}
                $revision=is_string($_POST['revision']??null)?$_POST['revision']:'';
                if($command==='archive_reconcile'){MoeVibe_Plugin_Archive::owner_reconcile($id,$revision);}
                else{MoeVibe_Plugin_Archive::owner_action($id,$revision,$command==='archive_purge');}$tab='archives';
            } elseif (in_array($command,array('recovery_setup','runner_setup','runner_check','capacity_setup','preview_refresh','preview_cancel','protected_packages','download_code_package','workspace_trash','workspace_restore'),true)) {
                MoeVibe_Development_UI::control($command,$id);$tab=in_array($command,array('workspace_trash','workspace_restore','preview_refresh','preview_cancel'),true)?'development':'environment';
            } elseif ($command==='review') {
                $operation=MoeVibe_Store::get('operation',$id);
                if(!$operation||(int)$operation['owner_id']!==get_current_user_id()){throw new RuntimeException('Only this connection owner may approve its operation.');}
                $allow=($_POST['decision'] ?? '')==='approve';
                if ($allow && empty($_POST['reviewed'])) { throw new RuntimeException('請先核對操作內容並勾選確認。'); }
                $fingerprint=is_string($_POST['fingerprint'] ?? null)?$_POST['fingerprint']:'';
                MoeVibe_Operations::review($id,$fingerprint,$allow); $tab='approvals';
            } else {
                MoeVibe_Store::lock(function() use($command,$id,&$tab){
                    $settings=MoeVibe_Store::settings();
                    if ($command==='enable') {
                        if (!is_ssl() || wp_parse_url(home_url('/'),PHP_URL_SCHEME)!=='https' || !MoeVibe_Store::transactional() || !function_exists('openssl_encrypt')) { throw new RuntimeException('請先完成 HTTPS、OpenSSL 與 InnoDB 環境設定。'); }
                        if (get_page_by_path('mcp')) { throw new RuntimeException('網站已有 /mcp 頁面，請先調整該頁面的網址再啟用。'); }
                        MoeVibe_OAuth::setup_keys(); $settings['enabled']=true; update_option(MoeVibe_Store::SETTINGS,$settings,false);
                        MoeVibe_HTTP::rules(); flush_rewrite_rules(false); MoeVibe_Store::audit('mcp.enabled');
                    } elseif ($command==='disable') {
                        $settings['enabled']=false; update_option(MoeVibe_Store::SETTINGS,$settings,false); MoeVibe_Store::audit('mcp.disabled');
                    } elseif ($command==='registration') {
                        $settings['registration']=!empty($_POST['registration']); update_option(MoeVibe_Store::SETTINGS,$settings,false);
                        MoeVibe_Store::audit('registration.updated');
                    } elseif ($command==='archive_inactive') {
                        foreach(MoeVibe_Store::rows_for('connection',get_current_user_id(),0,0,array('archived'=>false))as $row){
                            if(in_array(MoeVibe_Store::connection_state($row),array('revoked','expired'),true)){MoeVibe_Store::archive_connection($row['id'],get_current_user_id());}
                        }$tab='connections';
                    } elseif (in_array($command,array('revoke','policy','rename_connection','archive_connection','unarchive_connection'),true)) {
                        $connection=MoeVibe_Store::get('connection',$id);
                        if (!$connection||(int)$connection['owner_id']!==get_current_user_id()) { throw new RuntimeException('找不到屬於目前管理員的連線。'); }
                        if ($command==='revoke') { MoeVibe_Store::update('connection',$id,array('status'=>'revoked')); MoeVibe_Store::cancel_pending($id); MoeVibe_Store::audit('connection.revoked',$id); }
                        elseif(in_array($command,array('archive_connection','unarchive_connection'),true)){MoeVibe_Store::archive_connection($id,get_current_user_id(),$command==='archive_connection');}
                        elseif($command==='rename_connection'){
                            $label=is_string($_POST['owner_label']??null)?sanitize_text_field(wp_unslash($_POST['owner_label'])):'';
                            if(mb_strlen($label)>80){throw new RuntimeException('Connection label is too long.');}
                            $data=$connection['data'];$data['owner_label']=$label;MoeVibe_Store::update('connection',$id,array('data'=>$data));MoeVibe_Store::audit('connection.renamed',$id);
                        }
                        else {
                            $data=$connection['data']; $mode=is_string($_POST['mode'] ?? null)?$_POST['mode']:'';
                            if (!in_array($mode,array('ask','auto','full','autonomous'),true)) { throw new RuntimeException('模式不符。'); }
                            $scopes=isset($_POST['scopes'])&&is_array($_POST['scopes'])?array_filter(wp_unslash($_POST['scopes']),'is_string'):array();
                            if (array_diff($scopes,MoeVibe_Registry::scopes())) { throw new RuntimeException('包含未支援的權限。'); }
                            $desired=array_values(array_intersect($scopes,MoeVibe_Registry::consentable($connection['owner_id'])));
                            if (!in_array('read',$desired,true)) { throw new RuntimeException('請保留基本讀取權限。'); }
                            if($mode==='autonomous'&&$data['mode']!=='autonomous'&&($_POST['confirm_autonomous']??'')!=='1'){throw new RuntimeException('請先確認一次授權自動執行。');}
                            $data['mode']=$mode; $data['desired_scopes']=$desired;
                            $data['scopes']=array_values(array_intersect($desired,$data['max_scopes']??$data['scopes']));
                            $data['policy_revision']=($data['policy_revision']??1)+1;
                            $data['max_permission_snapshot']=$data['max_permission_snapshot']??array('registry_version'=>$data['permission_snapshot']['registry_version']??1,'actions'=>MoeVibe_Registry::approved_actions($connection));
                            $data['permission_snapshot']=MoeVibe_Registry::snapshot($data['scopes']);
                            $data['permission_snapshot']['actions']=array_values(array_intersect($data['permission_snapshot']['actions'],$data['max_permission_snapshot']['actions']));
                            $data['profile']=MoeVibe_Profiles::selection($desired,is_string($_POST['profile']??null)?sanitize_key($_POST['profile']):'custom');
                            if(isset($_POST['limits'])){$data['data_limits']=MoeVibe_Profiles::limits(wp_unslash($_POST['limits']),$desired);}
                            $presets=self::preset($desired,$data['profile'],$data['data_limits']??array(),$mode);
                            if($presets!==null){update_user_meta(get_current_user_id(),'moevibe_permission_presets',$presets);}
                            MoeVibe_Store::update('connection',$id,array('data'=>$data)); MoeVibe_Store::audit('policy.updated',$id);
                            MoeVibe_Store::cancel_pending($id);
                        }
                        $tab='connections';
                    } else { throw new RuntimeException('不支援的管理操作。'); }
                });
            }
            if(in_array($command,array('enable','disable','registration'),true)){$tab='environment';}
            $return=self::url($tab).'&saved=1';
            if($tab==='connections'){
                $view=is_string($_POST['view']??null)&&in_array($_POST['view'],array('active','inactive','archived'),true)?$_POST['view']:'active';
                if($command==='revoke'){$view='inactive';}
                if($command==='archive_inactive'||$command==='archive_connection'){$view='archived';}
                if($command==='delete_archived_connections'){$view='archived';$return.='&deleted_connections='.$deleted_count;}
                if($command==='unarchive_connection'){$view='inactive';}
                $return.='&view='.$view.'&list_page='.max(1,(int)($_POST['list_page']??1));
                if(in_array($command,array('policy','rename_connection'),true)){$return.='#connection-'.rawurlencode($id);}
            }
            wp_safe_redirect($return); exit;
        } catch (MoeVibeVendor\League\OAuth2\Server\Exception\OAuthServerException $error) { MoeVibe_HTTP::psr($error->generateHttpResponse(new MoeVibeVendor\Nyholm\Psr7\Response())); }
        catch(Throwable $error) { wp_die(($error instanceof MoeVibe_Connection_Exception||$error instanceof MoeVibe_Archive_Exception||$error instanceof MoeVibe_Update_Exception)?esc_html($error->getMessage()):'未完成這項操作。請確認服務狀態、權限、申請期限與內容版本後返回 MoeVibe；若是寫入，請先確認現況。','MoeVibe',array('response'=>400,'back_link'=>true)); }
    }
    public static function page() {
        if (!current_user_can('manage_options')) { return; }
        $tab=isset($_GET['tab'])&&is_string($_GET['tab'])?sanitize_key($_GET['tab']):'overview';
        $tabs=array('overview'=>'總覽','connect'=>'連接 AI','codex'=>'Codex 快速連線','cli'=>'CLI 與本機 MCP','connections'=>'已授權連線','approvals'=>'待處理','development'=>'開發工作區','archives'=>'外掛封存','environment'=>'設定與環境','updates'=>'外掛更新','activity'=>'操作紀錄','legacy'=>'舊版橋接');
        if (!isset($tabs[$tab])) { $tab='overview'; }
        $enabled=MoeVibe_Store::settings()['enabled'];
        echo '<div class="wrap mv-app"><header class="mv-hero"><div><span class="mv-eyebrow">YOUR WORDPRESS · YOUR CONTROL</span><div class="mv-brand"><img src="'.esc_url(plugins_url('../assets/moevibe-icon.png',__FILE__)).'" width="48" height="48" alt="" aria-hidden="true"><h1>MoeVibe <span>AI 工作空間</span></h1></div><p>讓 AI 協助整理內容，每一份授權都由你決定。</p></div><span class="mv-badge '.($enabled?'is-on':'').'">'.($enabled?'MCP 已啟用':'MCP 尚未啟用').'</span></header>';
        echo '<nav class="mv-tabs" aria-label="MoeVibe 管理頁面">';
        $main=in_array($tab,array('connect','codex','cli'),true)?'connections':(in_array($tab,array('legacy','updates'),true)?'environment':$tab);
        foreach(array('overview'=>'總覽','connections'=>'AI 連線','approvals'=>'待處理','development'=>'開發工作區','archives'=>'外掛封存')as $key=>$label){echo '<a class="'.($main===$key?'is-active':'').'" href="'.esc_url(self::url($key)).'"'.($main===$key?' aria-current="'.($tab===$key?'page':'location').'"':'').'>'.esc_html($label).'</a>';}
        echo '<details class="mv-more"'.(in_array($main,array('activity','environment'),true)?' open':'').'><summary>更多</summary><div>';foreach(array('activity'=>'操作紀錄','environment'=>'設定與環境')as $key=>$label){echo '<a href="'.esc_url(self::url($key)).'"'.($main===$key?' aria-current="page"':'').'>'.esc_html($label).'</a>';}echo '</div></details>';
        echo '</nav>';
        $sub=$main==='connections'?array('connections'=>'已授權連線','codex'=>'Codex 快速連線','connect'=>'新增遠端連線','cli'=>'CLI 與本機 MCP'):($main==='environment'?array('environment'=>'環境與控制','updates'=>'外掛更新','legacy'=>'舊版橋接'):array());
        if($sub){echo '<nav class="mv-subnav" aria-label="'.esc_attr($main==='connections'?'連線管理':'設定').'">';foreach($sub as $key=>$label){echo '<a href="'.esc_url(self::url($key)).'"'.($tab===$key?' aria-current="page"':'').'>'.esc_html($label).'</a>';}echo '</nav>';}
        if(isset($_GET['saved'])){
            $count=$tab==='connections'?absint($_GET['deleted_connections']??0):0;
            echo '<div class="notice notice-success inline"><p>'.($count?'已刪除 '.$count.' 筆封存連線。':'設定已儲存／操作已處理。請依下方狀態確認執行結果。').'</p></div>';
        }
        if(in_array($tab,array('overview','environment'),true)&&($notice=MoeVibe_Site::seo_notice())){echo '<div class="mv-callout is-warning" role="status">'.esc_html($notice).'</div>';}
        try {
            match($tab){'overview'=>self::overview(),'connect'=>self::connect(),'codex'=>MoeVibe_Codex::page(),'cli'=>MoeVibe_CLI::page(),'connections'=>self::connections(),'approvals'=>self::approvals(),'development'=>MoeVibe_Development_UI::development(),'archives'=>self::archives(),'environment'=>self::settings(),'updates'=>MoeVibe_Updater::page(),'activity'=>self::activity(),'legacy'=>self::legacy()};
        } catch(Throwable $error){echo '<section class="mv-card"><h2>這項內容目前無法顯示</h2><p>'.($error instanceof MoeVibe_Connection_Exception?esc_html($error->getMessage()):'申請可能已到期，或主機的資料庫、加密設定尚未就緒。請回到總覽檢查，或從 AI 客戶端重新發起連線。').'</p></section>';}
        echo '<footer class="mv-footer">MoeVibe '.esc_html(MoeVibe_Store::VERSION).' · 自架 MCP · MCP 重要刪除由你確認</footer></div>';
    }
    private static function overview() {
        $owner=get_current_user_id();$connections=MoeVibe_Store::rows_for('connection',$owner,0);
        $pending=array_filter(MoeVibe_Store::rows_for('operation',$owner,0,0,array('status'=>'pending','live'=>true)),fn($r)=>MoeVibe_Operations::receipt($r)['status']==='pending');
        $active=array_filter($connections,fn($r)=>MoeVibe_Store::connection_state($r)==='active');
        echo '<div class="mv-stats"><a href="'.esc_url(self::url('connections')).'"><strong>'.count($active).'</strong><span>你的有效連線 →</span></a><a href="'.esc_url(self::url('approvals')).'"><strong>'.count($pending).'</strong><span>等待你的核准 →</span></a><a href="'.esc_url(self::url('environment')).'"><strong>'.(MoeVibe_Store::ready()?'已就緒':'待設定').'</strong><span>網站 MCP 服務 →</span></a></div>';
        echo '<section class="mv-card"><span class="mv-eyebrow">下一步</span><h2>'.($pending?'有操作等你確認':($active?'從目前的工作繼續':'開始連接你的 AI 助手')).'</h2><p>'.($pending?'查看目標、差異與影響後，核准本次操作。':($active?'在連線摘要檢查權限，或到工作區查看程式草稿與測試結果。':'先確認服務環境，再為每個客戶端建立獨立授權。')).'</p><div class="mv-actions"><a class="button button-primary" href="'.esc_url(self::url($pending?'approvals':($active?'connections':'connect'))).'">'.($pending?'查看待處理操作':($active?'管理已授權連線':'新增連線')).'</a><a class="button" href="'.esc_url(self::url('development')).'">開發工作區</a></div></section>';
        echo '<details class="mv-card"><summary>連線網址與開始使用指南</summary><ol class="mv-steps"><li><b>到設定與環境啟用 MCP</b></li><li><b>在連線與授權選擇遠端 MCP 或本機 CLI</b></li><li><b>核對名稱、用途與資料範圍後授權</b></li></ol>';self::endpoint_card();echo '</details>';
    }
    private static function settings() {
        echo '<details class="mv-card"'.(!MoeVibe_Store::ready()?' open':'').'><summary>網站存取與環境檢查</summary><ul class="mv-checks">';
        foreach(array('HTTPS 安全連線與網站網址'=>is_ssl()&&wp_parse_url(home_url('/'),PHP_URL_SCHEME)==='https','PHP OpenSSL 加密'=>function_exists('openssl_encrypt'),'InnoDB 資料表'=>MoeVibe_Store::transactional(),'/mcp 網址沒有同名頁面'=>!get_page_by_path('mcp')) as $label=>$ok){echo '<li><span class="'.($ok?'mv-ok':'mv-warn').'">'.($ok?'✓':'!').'</span>'.esc_html($label).'</li>';}
        echo '</ul>';self::form(MoeVibe_Store::settings()['enabled']?'disable':'enable');self::button(MoeVibe_Store::settings()['enabled']?'暫停所有 MCP 存取':'啟用 MoeVibe MCP');echo '</form><h3>新連線註冊</h3>';
        self::form('registration'); echo '<label><input type="checkbox" name="registration" value="1" '.checked(MoeVibe_Store::settings()['registration'],true,false).'> 接受新的連線註冊</label><p class="mv-muted">註冊不會取得網站權限，仍須由你登入後逐一核准。</p>'; self::button('儲存','secondary');echo '</form><p class="mv-muted">執行方式不會擴大已授權範圍。「直接執行」可自動發布與部署；刪除資料及永久刪除外掛仍須核准。</p>';
        echo '</details>';MoeVibe_Development_UI::environment();
    }
    private static function endpoint_card() {
        echo '<div class="mv-endpoint"><label for="mv-url">你的 MCP 連線網址</label><div><input id="mv-url" readonly value="'.esc_attr(MoeVibe_HTTP::endpoint()).'"><button class="button" type="button" data-copy="mv-url">複製網址</button></div><span class="mv-copy-status" role="status" aria-live="polite"></span></div>';
    }
    private static function modes($selected='ask') {
        echo '<details class="mv-custom mv-approval-options"><summary>自訂核准方式</summary><fieldset class="mv-modes"><legend>MCP 工具核准方式</legend>';
        foreach(array('ask'=>array('要求核准','每筆新增、修改及刪除都先經你核准。'),'auto'=>array('協助準備','可建立草稿、工作副本與備份；重要網站變更仍需核准。'),'full'=>array('自動準備（舊模式）','草稿附加與工作副本可自動執行；正式修改、發布、刪除及部署仍需核准。'),'autonomous'=>array('直接執行（刪除仍確認）','一次授權後可直接修改、發布、安裝、更新、部署與封存外掛；刪除資料、永久刪除外掛及退款仍需逐次核准。')) as $key=>$text){echo '<label><input type="radio" name="mode" value="'.$key.'" '.checked($selected,$key,false).'><span><b>'.esc_html($text[0]).'</b><small>'.esc_html($text[1]).'</small></span></label>';}
        echo '</fieldset><label class="mv-confirm mv-callout" data-autonomous-consent data-existing="'.($selected==='autonomous'?'true':'false').'" hidden><input type="checkbox" name="confirm_autonomous" value="1"> 我同意這個連線在已授權範圍內直接修改正式網站、發布、更新外掛及部署程式，不再逐次核准；刪除仍須確認。</label></details>';
    }
    private static function scopes($allowed,$selected,$effective=null,$selection=array(),$limits=array(),$requested=null,$new_connection=false) {
        if($new_connection){$limits['personal_fields']=array('email','first_name','last_name','url');}
        echo '<fieldset class="mv-scopes"'.($new_connection?' data-new-connection="true"':'').($requested!==null?' data-requested="'.esc_attr(wp_json_encode($requested)).'"':'').'><legend>AI 模式</legend><input type="hidden" name="profile" value="'.esc_attr($selection['id']??'custom').'"><div class="mv-profile-grid">';
        $descriptions=array('read-only'=>'查看網站、內容與健康狀態','content'=>'經營內容、圖庫、導覽與 SEO','management'=>'管理文章、頁面、圖片、選單、SEO、外掛與網站設定','developer'=>'包含網站管理，再加上程式編輯、驗證、部署與回復','full-access'=>'完整管理單一網站：全部工具及授權管理員的原生後台，涵蓋佈景與外掛介面');
        foreach(MoeVibe_Profiles::primary(get_current_user_id())as $p){$scopes=array_values(array_intersect($p[$p['id']==='full-access'?'selectable_scopes':'available_scopes'],$allowed));echo '<button type="button" class="mv-profile '.(($selection['id']??'')===$p['id']?'is-selected':'').'" data-profile="'.esc_attr($p['id']).'" data-scopes="'.esc_attr(wp_json_encode($scopes)).'" aria-pressed="'.(($selection['id']??'')===$p['id']?'true':'false').'"><b>'.esc_html($p['label']).'</b><span>'.esc_html($descriptions[$p['id']]).'</span><small>整組包含 '.count($scopes).' 種權限</small></button>';}
        echo '</div><p class="mv-muted">選擇功能範圍，再選執行方式。最高權限包含完整網站後台；原生後台依授權管理員權限操作，包含私人資料與刪除，不經 MCP 逐筆核准或資料範圍限制。MCP 工具仍依下方執行方式與環境條件運作，新增版本不會自動擴權。</p><p class="mv-muted" data-code-scope-summary hidden></p><details class="mv-custom"><summary>自訂設定與授權明細</summary><div class="mv-callout" data-sensitive-summary>MCP 工具依下方資料範圍提供內容。完整原生後台則沿用授權管理員權限。進階模式部署的 PHP 具有 WordPress 執行環境的權限。</div><p data-selection-status role="status">目前選取 '.count($selected).' 種權限。</p>';
        $presets=(array)get_user_meta(get_current_user_id(),'moevibe_permission_presets',true);
        if($presets){echo '<label>已儲存的自訂用途 <select data-named-preset><option value="">選擇自訂用途</option>';foreach($presets as $name=>$preset){echo '<option data-preset-value="'.esc_attr(wp_json_encode($preset)).'">'.esc_html($name).'</option>';}echo '</select></label>';}
        echo '<div class="mv-presets"><button type="button" class="button" data-preset="read">僅基本讀取</button> <button type="button" class="button" data-preset="inventory">唯讀功能</button> <button type="button" class="button" data-preset="all">全選本次可用功能</button></div>';
        $group='';
        foreach(MoeVibe_Registry::features() as $scope=>$f){
            if($group!==$f[1]){$group=$f[1];echo '<h4>'.esc_html($group).'</h4>';}
            $available=in_array($scope,$allowed,true);
            $reason=MoeVibe_Management::unavailable_reason($scope);
            $status=!$available?'目前 WordPress 管理員缺少這項權限':($reason!==''?'可授權，待設定：'.$reason:($effective===null?'':(in_array($scope,$effective,true)?'已同意授權；憑證仍受原 scope 限制':'需重新授權後生效')));
            echo '<label><input type="checkbox" name="scopes[]" value="'.esc_attr($scope).'" data-readonly="'.($f[4]?'1':'0').'" '.checked(in_array($scope,$selected,true)&&$available,true,false).' '.disabled(!$available,true,false).'>'.esc_html($f[0]).($status?'<small class="mv-scope-status">'.esc_html($status).'</small>':'').'</label>';
        }
        echo '<h4>資料範圍</h4><p class="mv-muted">以逗號分隔。作者及物件 ID 留空表示所選內容類型內的全部對象；個資欄位及程式套件留空表示不開放。</p>';
        $fields=array('post_types'=>array('內容類型','post,page'),'authors'=>array('作者 IDs',''),'post_ids'=>array('文章／頁面 IDs',''),'media_ids'=>array('媒體 IDs',''),'user_ids'=>array('使用者 IDs',''),'product_ids'=>array('商品 IDs',''),'order_ids'=>array('訂單 IDs',''),'form_ids'=>array('Contact Form 7 表單 IDs',''),'personal_fields'=>array('個資欄位：email, first_name, last_name, url',''),'source_targets'=>array('程式套件：plugin:slug, theme:slug',''));
        foreach($fields as $key=>$field){$value=isset($limits[$key])?implode(',',$limits[$key]):$field[1];echo '<label class="mv-data-range">'.esc_html($field[0]).'<input type="text" name="limits['.esc_attr($key).']" value="'.esc_attr($value).'" maxlength="4000"></label>';}
        require_once ABSPATH.'wp-admin/includes/plugin.php';$targets=array();foreach(array_keys(get_plugins())as $file){$slug=dirname($file);if($slug!=='.'&&!in_array($slug,array('moevibe','moeart-site-bridge',basename(dirname(__DIR__))),true)){$targets[]='plugin:'.$slug;}}foreach(array_keys(wp_get_themes())as $slug){$targets[]='theme:'.$slug;}
        echo '<button type="button" class="button" data-source-targets="'.esc_attr(implode(',',array_unique($targets))).'">加入目前安裝的一般外掛與佈景</button><p class="mv-muted">排除 MoeVibe 本身、秘密設定、上傳資料與原始 log。新安裝的套件不會自動取得存取權。</p><label class="mv-data-range">將這組設定另存為自訂用途（選填）<input type="text" name="preset_name" maxlength="60"></label><p class="mv-muted">只包含本版已實作功能；新增版本不會自動取得新權限。取消的項目不會因相依性被偷偷加回。</p></details></fieldset>';
    }
    private static function roadmap() {
        echo '<details class="mv-roadmap"><summary>查看不開放的範圍</summary><p>秘密設定由網站本人管理；本版範圍是單一網站。已實作的整合仍須符合本站版本與環境條件。</p><ul>';
        foreach(MoeVibe_Registry::planned() as $row){echo '<li>'.esc_html($row['id'].' · '.$row['label']).' <span class="mv-muted">'.esc_html($row['phase'].' · '.($row['scope']==='settings:secrets'?'僅本人介面':'尚未實作')).'</span></li>';}
        echo '</ul></details>';
    }
    private static function connect() {
        if(isset($_GET['consent'])&&is_string($_GET['consent'])) {
            list($record,$query)=MoeVibe_OAuth::consent(wp_unslash($_GET['consent']));
            $client=MoeVibe_Store::get('client',$query['client_id']); $scopes=explode(' ',$query['scope'] ?? 'read');
            echo '<section class="mv-card"><span class="mv-eyebrow">新的連線要求</span><h2>允許「'.esc_html($client['data']['client_name']).'」連接網站？</h2><p>請確認這是你剛才在 AI 客戶端發起的連線。名稱由客戶端提供，不能只靠名稱判斷身分。</p><dl class="mv-detail"><dt>客戶端識別碼</dt><dd><code>'.esc_html($client['id']).'</code></dd><dt>授權完成後返回</dt><dd><code>'.esc_html($query['redirect_uri']).'</code></dd><dt>客戶端請求範圍</dt><dd><code>'.esc_html(implode(' ',$scopes)).'</code></dd><dt>期限</dt><dd>長期有效，直到你撤銷。存取憑證由客戶端自動續期；新增權限仍需另外同意。</dd></dl>';
            self::form('consent',array('id'=>$record['id']));
            $existing=null;
            if(isset($query['connection_id'])){
                $existing=MoeVibe_OAuth::upgrade_target($query['connection_id'],$client['id'],true);
                $state=MoeVibe_Store::connection_state($existing);
                if(in_array($state,array('revoked','expired'),true)){
                    $notice=new MoeVibe_Connection_Exception('connection_'.$state);
                    echo '<div class="mv-callout" role="alert">'.esc_html($notice->getMessage()).'</div><div class="mv-actions">';
                    self::button('返回客戶端','secondary','name="decision" value="deny" formnovalidate');echo '</div></form></section>';return;
                }
                echo '<div class="mv-callout">更新原連線帳號 #'.(int)$existing['subject_id'].' 的授權，保留原有草稿。</div>';
                $selected=$existing['data']['desired_scopes']??$existing['data']['scopes'];
            } else {
                $candidates=array_values(array_filter(MoeVibe_Store::rows_for('connection',get_current_user_id(),0),fn($r)=>MoeVibe_Store::connection_state($r)==='active'&&$r['data']['client_id']===$client['id']));
                if(count($candidates)===1){$existing=$candidates[0];}
                $selected=$existing['data']['desired_scopes']??$existing['data']['scopes']??array_values(array_intersect(MoeVibe_Profiles::scopes('management'),MoeVibe_Registry::consentable(get_current_user_id())));
                $initial_profile=$query['moevibe_profile']??'management';if(!in_array($initial_profile,array_column(MoeVibe_Profiles::catalog(),'id'),true)){$initial_profile='management';}
                $initial_scopes=array_values(array_intersect(MoeVibe_Profiles::scopes($initial_profile),MoeVibe_Registry::consentable(get_current_user_id())));
                if(isset($query['moevibe_profile'])){$initial_scopes=array_values(array_intersect($initial_scopes,$scopes));}
                $initial=array('scopes'=>$initial_scopes,'mode'=>$initial_profile==='read-only'?'ask':'full','profile'=>MoeVibe_Profiles::selection($initial_scopes,$initial_profile),'limits'=>MoeVibe_Profiles::limits(array('personal_fields'=>'email,first_name,last_name,url'),$initial_scopes));
                echo '<label>授權對象 <select name="connection_id" data-consent-target><option value="" data-config="'.esc_attr(wp_json_encode($initial)).'">建立獨立連線</option>';
                foreach($candidates as $candidate){$config=array('scopes'=>array_values(array_intersect($candidate['data']['desired_scopes']??$candidate['data']['scopes'],MoeVibe_Registry::consentable(get_current_user_id()))),'mode'=>$candidate['data']['mode'],'profile'=>$candidate['data']['profile']??array(),'limits'=>$candidate['data']['data_limits']??MoeVibe_Profiles::limits(array(),array('read')));echo '<option value="'.esc_attr($candidate['id']).'" data-config="'.esc_attr(wp_json_encode($config)).'" '.selected($existing['id']??'',$candidate['id'],false).'>更新原連線帳號 #'.(int)$candidate['subject_id'].'（保留草稿）</option>';}
                echo '</select></label>';
            }
            $selection=$existing['data']['profile']??MoeVibe_Profiles::selection($selected,'management');$requested_profile=$query['moevibe_profile']??null;
            if(is_string($requested_profile)&&in_array($requested_profile,array_column(MoeVibe_Profiles::catalog(),'id'),true)){
                $selected=array_values(array_intersect($scopes,MoeVibe_Profiles::scopes($requested_profile),MoeVibe_Registry::consentable(get_current_user_id())));
                $selection=MoeVibe_Profiles::selection($selected,$requested_profile);
            }
            $selected=array_values(array_intersect($selected,MoeVibe_Registry::consentable(get_current_user_id())));
            self::scopes(MoeVibe_Registry::consentable(get_current_user_id()),$selected,null,$selection,$existing['data']['data_limits']??array(),$scopes,!$existing);self::modes($existing['data']['mode']??($requested_profile==='read-only'?'ask':'full'));
            $expanded=(bool)array_diff($selected,$scopes);
            echo '<label class="mv-confirm mv-callout" data-expanded-consent'.(!$expanded?' hidden':'').'><input type="checkbox" name="approve_expanded_scopes" value="1"'.($expanded?' required':'').'> 我同意依上述選擇授權，包含超出客戶端原始請求的功能。</label><p class="mv-muted">增加權限時，原登入可用到客戶端成功換證；縮減權限、降低模式或變更資料範圍會立即停用舊憑證。核准後可在連線摘要確認換證進度。</p><div class="mv-callout">功能範圍與執行方式分開設定；刪除資料及永久刪除外掛仍需你確認。AI 不會取得你的 WordPress 密碼。</div><div class="mv-actions">';
            self::button('核准這個連線','primary','name="decision" value="approve"'); self::button('拒絕','secondary','name="decision" value="deny" formnovalidate'); echo '</div></form></section>'; return;
        }
        echo '<section class="mv-card"><h2>連接你的 AI 助手</h2><p>此頁設定遠端 MCP。要從電腦使用命令列或本機 MCP，可前往 <a href="'.esc_url(self::url('cli')).'">CLI 與本機 MCP</a>，下載此外掛內附的 CLI。</p>';self::endpoint_card();
        echo '<div class="mv-grid"><article><h3>Codex 桌面版</h3><ol><li>打開「設定 → MCP 伺服器 → 新增伺服器」。</li><li>選擇 HTTP／Streamable HTTP，名稱填 MoeVibe，貼上上方網址。</li><li>儲存後啟動登入授權，在網站確認本次連線。</li></ol></article><article><h3>Claude 桌面版</h3><ol><li>打開「自訂 → 連接器 → 新增自訂連接器」。</li><li>選擇網頁／遠端連線，名稱填 MoeVibe，貼上上方網址。</li><li>完成登入，回到 WordPress 核准權限。</li></ol></article></div><p class="mv-muted">客戶端版本可能使用不同的選單名稱。Claude 遠端連接器由雲端連入，網站必須有外部可達的 HTTPS 網址。不要填 127.0.0.1。</p><div class="mv-callout">連好後可以先問：「請讀取 MoeVibe 的網站資訊與目前權限。」授權時選擇工作用途，即可一次套用該站可用的整組權限。</div><details><summary>進階：標準授權資訊</summary><p>授權伺服器：<code>'.esc_html(MoeVibe_HTTP::issuer()).'</code></p><p>使用 OAuth Authorization Code + PKCE（S256）；不需要手動輸入網站帳號密碼或共用 API Key。</p></details></section>';
    }
    private static function connection_label($row) {
        $label=$row['data']['owner_label']??'';
        return $label!==''?$label:($row['data']['label']??'未命名客戶端');
    }
    private static function review_archived_removal($page) {
        $back=add_query_arg(array('view'=>'archived','list_page'=>$page),self::url('connections'));
        $scope=is_string($_GET['review_removal']??null)?wp_unslash($_GET['review_removal']):'';
        echo '<section class="mv-card"><h2>核對要刪除的封存連線</h2>';
        try{
            $rows=MoeVibe_Store::archived_removal_selection(get_current_user_id(),$scope,wp_unslash($_GET['connection_ids']??array()));
        }catch(MoeVibe_Archive_Exception $error){
            echo '<p>'.esc_html($error->getMessage()).'</p><a class="button" href="'.esc_url($back).'">返回已封存</a></section>';return;
        }
        echo '<p>以下 '.count($rows).' 筆連線將從已授權連線清單永久刪除。草稿、服務帳號與操作紀錄會保留，這些連線待核准的操作會取消。</p><ul class="ul-disc">';
        foreach($rows as $row){
            echo '<li><strong>'.esc_html(self::connection_label($row)).'</strong> · 帳號 #'.(int)$row['subject_id'].' · '.(MoeVibe_Store::connection_state($row)==='revoked'?'已撤銷':'已到期').'</li>';
        }
        echo '</ul>';
        self::form('delete_archived_connections',array('removal_scope'=>$scope,'view'=>'archived','list_page'=>$page));
        if($scope==='selected'){
            foreach($rows as $row){echo '<input type="hidden" name="connection_ids[]" value="'.esc_attr($row['id']).'">';}
        }
        wp_nonce_field(MoeVibe_Store::archived_removal_action($scope,$rows),'archive_selection_nonce',false);
        echo '<div class="mv-actions"><a class="button" href="'.esc_url($back).'">取消</a>';
        self::button('確認永久刪除 '.count($rows).' 筆','secondary','name="confirm_removal" value="1"');
        echo '</div></form></section>';
    }
    private static function connections() {
        $view=is_string($_GET['view']??null)&&in_array($_GET['view'],array('active','inactive','archived'),true)?$_GET['view']:'active';
        $groups=array('active'=>array(),'inactive'=>array(),'archived'=>array());
        foreach(MoeVibe_Store::rows_for('connection',get_current_user_id(),0)as $row){
            $row['display_state']=MoeVibe_Store::connection_state($row);
            $key=$row['display_state']==='active'?'active':(!empty($row['data']['archived_at'])?'archived':'inactive');$groups[$key][]=$row;
        }
        $total=count($groups[$view]);$pages=max(1,(int)ceil($total/12));$page=min($pages,max(1,(int)($_GET['list_page']??1)));$rows=array_slice($groups[$view],($page-1)*12,12);
        if($view==='archived'&&isset($_GET['review_removal'])){self::review_archived_removal($page);return;}
        echo '<section class="mv-card"><div class="mv-row"><div><h2>已授權連線</h2><p class="mv-muted">每個連線獨立授權。展開一筆，即可檢查與調整設定。</p></div><a class="button button-primary" href="'.esc_url(self::url('connect')).'">新增連線</a></div><div class="mv-toolbar"><nav class="mv-filters" aria-label="連線狀態">';
        foreach(array('active'=>'有效','inactive'=>'已失效','archived'=>'已封存')as $key=>$label){echo '<a href="'.esc_url(add_query_arg('view',$key,self::url('connections'))).'"'.($view===$key?' aria-current="page"':'').'>'.esc_html($label).' <span>'.count($groups[$key]).'</span></a>';}
        echo '</nav><button class="button" type="button" data-collapse="connections">全部收合</button></div>';
        if($view==='inactive'){echo '<p class="mv-muted">已撤銷或到期的連線可封存。草稿、服務帳號與操作紀錄會保留。</p>';if($rows){self::form('archive_inactive');echo '<button class="button">封存所有已撤銷／到期連線</button></form>';}}
        if($view==='archived'){
            if($total){echo '<p class="mv-muted">展開連線可選「還原顯示」，將紀錄移回「已失效」。</p>';}
            $removable=count(array_filter($groups['archived'],fn($row)=>in_array($row['display_state'],array('revoked','expired'),true)));
            if($removable){
                echo '<form id="mv-archive-selection" method="get" action="'.esc_url(admin_url('admin.php')).'"><input type="hidden" name="page" value="moeart-site-bridge"><input type="hidden" name="tab" value="connections"><input type="hidden" name="view" value="archived"><input type="hidden" name="list_page" value="'.$page.'">';
                echo '<p class="mv-muted">勾選本頁的連線，或選擇全部封存連線。下一步會列出要刪除的帳號供你確認。</p><div class="mv-actions">';
                self::button('刪除勾選的連線…','secondary','name="review_removal" value="selected"');
                self::button('刪除全部 '.$removable.' 筆封存連線…','secondary','name="review_removal" value="all"');
                echo '</div></form>';
            }
        }
        if(!$rows){echo '<div class="mv-empty"><h3>'.($view==='active'?'目前沒有有效連線':($view==='inactive'?'沒有待整理的失效連線':'尚無封存紀錄')).'</h3><p>'.($view==='active'?'選擇新增連線，或查看其他狀態。':'連線紀錄會依狀態保留在各分頁。').'</p></div>';}
        $state_names=array('active'=>'有效','revoked'=>'已撤銷','expired'=>'已到期','owner_unavailable'=>'站長權限失效','account_unavailable'=>'服務帳號失效','unavailable'=>'無法使用');
        $purpose_names=array('read-only'=>'查看與診斷','content'=>'內容經營','management'=>'網站管理','developer'=>'進階','full-access'=>'最高權限','custom'=>'自訂用途');
        $mode_names=array('ask'=>'要求核准','auto'=>'協助準備','full'=>'自動準備（舊模式）','autonomous'=>'直接執行（刪除仍確認）');
        foreach($rows as $row){
            $data=$row['data'];$state=$row['display_state'];$active=$state==='active';$fields=array('id'=>$row['id'],'view'=>$view,'list_page'=>$page);
            $label=self::connection_label($row);
            $generic=($data['label']??'')==='MoeVibe CLI + local MCP';
            $handoff=$data['handoff']??array();$state_label=$state_names[$state];$handoff_message='';
            if($active&&($handoff['status']??'')==='awaiting_exchange'){
                $continuing=($handoff['expected_revision']??0)>($data['grant_revision']??1);
                $waiting=(int)($handoff['expires_at']??0)>time();
                $state_label=$continuing?($waiting?'有效・等待升級':'有效・升級未接續'):($waiting?'等待換證':'換證未完成');
                $handoff_message=($continuing?'原憑證仍依原權限運作。':'').'網站已收到你的同意，尚未成功核發這次的新憑證。'.($waiting?'請回到發起連線的客戶端完成流程。':'本次換證期限已過；需要由原客戶端重新發起授權。');
            }elseif($active&&($handoff['status']??'')==='issued'){
                $state_label='待首次使用';$handoff_message='網站已核發新憑證，尚未觀察到客戶端使用它。請回到客戶端讀取網站資訊；若仍失敗，先查看操作紀錄，勿反覆勾選權限。';
            }
            $desired=$data['desired_scopes']??$data['scopes'];
            $missing=$active?array_merge(array_diff($desired,$data['max_scopes']??$data['scopes']),array_diff(MoeVibe_Registry::snapshot($desired)['actions'],$data['max_permission_snapshot']['actions']??MoeVibe_Registry::approved_actions($row))):array();
            $selectable=$view==='archived'&&in_array($state,array('expired','revoked'),true);
            if($selectable){
                echo '<div class="mv-archived-row"><label><input type="checkbox" form="mv-archive-selection" name="connection_ids[]" value="'.esc_attr($row['id']).'"><span class="screen-reader-text">選取 '.esc_html($label).' 帳號 #'.(int)$row['subject_id'].'</span></label>';
            }
            echo '<details class="mv-connection" id="connection-'.esc_attr($row['id']).'" data-connection><summary><span class="mv-identity"><span class="mv-avatar" aria-hidden="true">AI</span><span><strong>'.esc_html($label).'</strong><small>帳號 #'.(int)$row['subject_id'].($generic?' · 舊版未指定客戶端':'').'</small></span></span><span class="mv-summary-purpose">'.esc_html($purpose_names[$data['profile']['id']??'custom']??'自訂用途').'<small>'.esc_html($mode_names[$data['mode']]??'要求核准').' · '.count($data['scopes']).' 種權限</small></span><span class="mv-summary-expiry">'.esc_html($row['expires_at']?'到期 '.wp_date('Y-m-d',(int)$row['expires_at']):'長期有效・直到撤銷').'</span><span class="mv-pill '.($active?($handoff_message?'is-warning':'is-active-state'):'').'">'.esc_html($state_label).'</span>'.($missing?'<span class="mv-pill is-warning">有新功能可授權</span>':'').'<span class="mv-dirty" hidden>尚未儲存</span><span class="mv-chevron" aria-hidden="true">⌄</span></summary><div class="mv-connection-body">';
            if($handoff_message){echo '<div class="mv-callout is-warning">'.esc_html($handoff_message).'</div>';}
            echo '<details class="mv-custom"><summary>連線資訊與期限</summary><dl class="mv-detail"><dt>客戶端自報名稱</dt><dd>'.esc_html($data['label']??'未提供').'</dd><dt>連線識別碼</dt><dd><code>'.esc_html($row['id']).'</code></dd><dt>OAuth 客戶端識別碼</dt><dd><code>'.esc_html($data['client_id']).'</code></dd><dt>連線有效期限</dt><dd>'.esc_html($row['expires_at']?wp_date('Y-m-d H:i',(int)$row['expires_at']):'長期有效，直到你撤銷').'</dd></dl><p class="mv-muted">長期授權不會因閒置自動到期。存取憑證為 15 分鐘，由客戶端在背景自動續期。撤銷、帳號停用或安全檢查失敗會停止存取。</p></details>';
            self::form('rename_connection',$fields);echo '<div class="mv-inline-field"><label>你的連線名稱<input name="owner_label" maxlength="80" value="'.esc_attr($data['owner_label']??'').'" placeholder="例如：Codex・工作電腦"></label>';self::button('儲存名稱','secondary');echo '</div><p class="mv-muted">名稱供辨識使用，不會改變權限或證明客戶端身分。</p></form>';
            if($active){
                if($missing){echo '<div class="mv-callout"><b>有新功能可授權</b><p>現有授權與功能繼續有效。只有要使用新增功能時才需要同意；儲存選擇後，從原客戶端發起權限升級，CLI 可執行 access request，並沿用原 --client 與 --site。</p></div>';}
                self::form('policy',$fields);self::scopes(MoeVibe_Registry::consentable($row['owner_id']),$desired,$data['max_scopes']??$data['scopes'],$data['profile']??array(),$data['data_limits']??array());self::modes($data['mode']);echo '<div class="mv-save-bar">';self::button('儲存功能選擇');echo '<span class="mv-muted">新增權限需再次同意；縮減立即生效。</span></div></form>';
            }else{echo '<div class="mv-callout">這份授權目前無法操作網站。重新連線需由原客戶端發起；已到期或撤銷的授權需建立新連線。原草稿仍可由你在工作區管理。</div>';}
            echo '<div class="mv-connection-actions">';
            if($row['status']==='active'){self::form('revoke',$fields);self::button('撤銷這個連線','secondary');echo '<span class="mv-muted">舊憑證與待核准申請立即失效。</span></form>';}
            if(!empty($data['archived_at'])){self::form('unarchive_connection',$fields);self::button('還原顯示','secondary');echo '</form>';}
            elseif(in_array($state,array('expired','revoked'),true)){self::form('archive_connection',$fields);self::button('封存紀錄','secondary');echo '</form>';}
            echo '</div></div></details>';
            if($selectable){echo '</div>';}
        }
        self::pagination('connections',$page,$pages,array('view'=>$view));self::roadmap();echo '</section>';
    }
    public static function pagination($tab,$page,$pages,$query=array(),$parameter='list_page') {
        if($pages<=1){return;}echo '<nav class="mv-pagination" aria-label="分頁">';
        if($page>1){echo '<a class="button" href="'.esc_url(add_query_arg(array_merge($query,array($parameter=>$page-1)),self::url($tab))).'">上一頁</a>';}
        echo '<span>第 '.(int)$page.' / '.(int)$pages.' 頁</span>';
        if($page<$pages){echo '<a class="button" href="'.esc_url(add_query_arg(array_merge($query,array($parameter=>$page+1)),self::url($tab))).'">下一頁</a>';}echo '</nav>';
    }
    private static function archives() {
        $owner=get_current_user_id();$page=max(1,(int)($_GET['list_page']??1));$total=MoeVibe_Store::count_for('plugin-archive',$owner);
        $rows=MoeVibe_Store::rows_for('plugin-archive',$owner,20,($page-1)*20);
        echo '<section class="mv-card"><h2>外掛封存</h2><p>AI 封存的外掛會保留在這裡，直到你明確永久刪除。還原會取回原版本的檔案，預設不啟用；同名外掛存在時不會覆蓋。</p><p class="mv-muted">封存不執行解除安裝的資料清除程序。外掛停用時自行改動的資料，不會由檔案還原復原。原 AI 連線撤銷後，建立該連線的管理員仍可在此還原。</p>';
        $reason=MoeVibe_Management::unavailable_reason('plugins:archive');if($reason!==''){echo '<p class="mv-callout">'.esc_html($reason).'。<a href="'.esc_url(self::url('environment')).'">前往環境設定</a></p>';}
        if(!$rows){echo '<p>目前沒有外掛封存。</p>';}
        $names=array('archived'=>'已封存，可還原','archiving'=>'封存中或結果待確認','restoring'=>'還原中或結果待確認','restore-failed'=>'還原失敗，檔案仍保留','restored'=>'已還原，請到外掛頁確認','not-archived'=>'封存未完成，原檔仍在外掛目錄','purging'=>'永久清除尚未完成','purged'=>'封存檔案已永久刪除');
        foreach($rows as $row){$m=MoeVibe_Plugin_Archive::model($row);$entry=$m['entries'][0];
            echo '<details class="mv-workspace"><summary><strong>'.esc_html($entry['name']).'</strong><span class="mv-pill">'.esc_html($names[$m['status']]??$m['status']).'</span><small>'.esc_html($entry['version'].' · '.wp_date('Y-m-d H:i',(int)$row['created_at'])).'</small></summary>';
            echo '<p>外掛目錄：<code>'.esc_html($m['slug']).'</code> · '.(int)$m['file_count'].' 個檔案 · '.esc_html(size_format($m['bytes'])).'</p><p>原啟用狀態：'.(array_filter($m['entries'],fn($v)=>$v['active'])?'已啟用':'未啟用').' · 來源連線：<code>'.esc_html($m['source_connection']?:'管理員').'</code></p>';
            $fields=array('id'=>$row['id'],'revision'=>MoeVibe_Management::revision($m));
            if(in_array($row['status'],array('archiving','restoring','purging'),true)&&current_user_can('install_plugins')){self::form('archive_reconcile',$fields);self::button('確認中斷結果','secondary');echo '</form>';}
            if(in_array($row['status'],array('archived','archiving','restore-failed'),true)&&current_user_can('install_plugins')){self::form('archive_restore',$fields);self::button('還原外掛（先不啟用）');echo '</form>';}
            if(in_array($row['status'],array('archived','restore-failed','purging'),true)&&current_user_can('delete_plugins')){echo '<details class="mv-custom"><summary>永久刪除這份封存</summary><p>只清除封存檔案，之後無法從這裡還原。網站資料庫不會執行外掛解除安裝。</p>';self::form('archive_purge',$fields);echo '<label><input type="checkbox" name="confirm_purge" value="1" required> 我確認永久刪除這份封存檔案</label>';self::button('永久刪除封存檔案','secondary');echo '</form></details>';}
            if($row['status']==='restored'){echo '<p><a class="button" href="'.esc_url(admin_url('plugins.php')).'">前往已安裝外掛</a></p>';}
            echo '</details>';
        }
        self::pagination('archives',$page,max(1,(int)ceil($total/20)));echo '</section>';
    }
    private static function approvals() {
        $view=($_GET['view']??'')==='history'?'history':'pending';$single_view=isset($_GET['operation'])&&is_string($_GET['operation']);
        $rows=MoeVibe_Store::rows_for('operation',get_current_user_id(),0,0,$view==='pending'?array('status'=>'pending','live'=>true):array());
        $rows=array_values(array_filter($rows,fn($r)=>$view==='pending'?MoeVibe_Operations::receipt($r)['status']==='pending':MoeVibe_Operations::receipt($r)['status']!=='pending'));
        $pages=max(1,(int)ceil(count($rows)/12));$page=min($pages,max(1,(int)($_GET['list_page']??1)));$rows=array_slice($rows,($page-1)*12,12);
        if($single_view){$single=MoeVibe_Store::get('operation',wp_unslash($_GET['operation']));$rows=$single&&(int)$single['owner_id']===get_current_user_id()?array($single):array();}
        echo '<section class="mv-card"><h2>待處理操作</h2><p>先展開核對目標與修改內容。核准只適用本次操作與目前版本。</p><nav class="mv-filters" aria-label="操作狀態">';
        foreach(array('pending'=>'等待核准','history'=>'已處理與失效')as $key=>$label){echo '<a href="'.esc_url(add_query_arg('view',$key,self::url('approvals'))).'"'.($view===$key&&!$single_view?' aria-current="page"':'').'>'.esc_html($label).'</a>';}echo '</nav>';
        if(!$rows){echo '<div class="mv-empty"><span class="dashicons dashicons-shield-alt"></span><h3>目前沒有操作申請</h3><p>當 AI 提出需要核准的修改，會在這裡列出完整內容。</p></div>';}
        foreach($rows as $row){
            if((int)$row['owner_id']!==get_current_user_id()){continue;}
            $receipt=MoeVibe_Operations::receipt($row);$tool=$row['data']['tool']??'';
            $management=MoeVibe_Management::action($tool);
            echo '<details class="mv-operation"'.($single_view?' open':'').'><summary><span>'.esc_html(MoeVibe_Operation_Summary::label($tool)).'</span><span class="mv-pill">'.esc_html(self::status($receipt['status'])).'</span><small>'.esc_html(wp_date('m-d H:i',(int)$row['created_at'])).'</small></summary><p class="mv-muted">'.esc_html(wp_date('Y-m-d H:i:s',(int)$row['created_at'])).' · 申請 '.esc_html(substr($row['id'],0,15)).'…</p>';
            if(isset($receipt['summary'])){echo '<div class="mv-operation-summary"><p><b>變更：</b>'.esc_html(implode('、',$receipt['summary']['changes'])).'</p><p><b>影響：</b>'.esc_html($receipt['summary']['impact']).'</p><p>'.esc_html($receipt['next_step']).'</p></div>';}
            if($receipt['status']==='pending' && isset($row['data']['sealed'])){
                $p=MoeVibe_Store::open($row['data']['sealed']);$a=$p['arguments'];$before=$p['before'];
                if($management){
                    echo '<div class="mv-callout">'.esc_html($management['description']).'</div><p><b>操作：</b><code>'.esc_html($tool).'</code></p>';
                    $proposal=$a;if(isset($proposal['data_base64'])){$proposal['data_base64']='（圖片內容不在文字預覽顯示；以 SHA-256 與大小核對）';}
                    echo '<div class="mv-diff"><div><h4>目前目標與版本</h4><pre>'.esc_html(wp_json_encode($before['state'],JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)).'</pre></div><div><h4>這次精確變更</h4><pre>'.esc_html(wp_json_encode($proposal,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)).'</pre></div></div>';
                    if($before['effects']!==null){echo '<h4>受影響目標與檔案差異</h4><pre class="mv-effect-preview">'.esc_html(wp_json_encode($before['effects'],JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)).'</pre>';}
                }else{
                echo '<div class="mv-callout">'.($tool==='trash_draft'?'將草稿移到 WordPress 垃圾桶，可在垃圾桶保留期限內還原。':'只會更新這個連線的草稿，不會發布網站內容。').'</div>';
                if($before){echo '<p><b>目標：'.esc_html($before['title']).'</b>（ID '.(int)$before['id'].'）</p>';}
                echo '<div class="mv-diff">';
                foreach(array('title'=>'標題','content'=>'內文','excerpt'=>'摘要') as $key=>$label){if(!array_key_exists($key,$a)&&$tool!=='trash_draft'){continue;}echo '<div><h4>'.esc_html($label).' · 修改前</h4><pre>'.esc_html($before[$key]??'（尚未建立）').'</pre></div><div><h4>'.esc_html($label).' · 修改後</h4><pre>'.esc_html($tool==='trash_draft'?'（移到垃圾桶）':($a[$key]??$before[$key]??'')).'</pre></div>';}
                echo '</div>';
                }
                echo '<p class="mv-muted">核准期限：'.esc_html(wp_date('Y-m-d H:i:s',(int)$row['expires_at'])).'</p>';
                self::form('review',array('id'=>$row['id'],'fingerprint'=>$row['data']['fingerprint']));echo '<label class="mv-confirm"><input type="checkbox" name="reviewed" value="1" required> 我已核對這次操作的目標與修改內容</label><div class="mv-actions">';self::button('核准並執行這一次','primary','name="decision" value="approve"');self::button('拒絕','secondary','name="decision" value="deny" formnovalidate');echo '</div></form>';
            } else {echo '<p>'.esc_html($receipt['status']==='succeeded'?'操作已完成。':(in_array($receipt['status'],array('unknown','executing','partial'),true)?'結果未全部確認，請逐項檢查 WordPress 現況，避免重複操作。':'這筆申請不會再執行。')).'</p>';}
            echo '</details>';
        }
        if(!$single_view){self::pagination('approvals',$page,$pages,array('view'=>$view));}echo '</section>';
    }
    private static function status($s){return array('pending'=>'等待核准','succeeded'=>'已完成','failed'=>'操作失敗','partial'=>'部分完成，需核對','denied'=>'已拒絕','expired'=>'已到期','cancelled'=>'連線已失效或授權已變更','executing'=>'執行中／待確認','unknown'=>'結果待確認')[$s]??$s;}
    private static function activity() {
        $oauth=($_GET['activity_kind']??'')==='oauth';
        echo '<section class="mv-card"><h2>操作紀錄</h2><p>保留最近 90 天的操作摘要；不記錄密碼、憑證、Cookie 或文章內文。此頁顯示所選類別最近 200 筆。失敗診斷會限流；資料庫無法寫入時可能無紀錄，沒有紀錄不代表沒有請求。</p><nav class="mv-filters" aria-label="紀錄類別">';
        foreach(array('all'=>'全部操作','oauth'=>'連線診斷')as $kind=>$label){echo '<a href="'.esc_url(add_query_arg('activity_kind',$kind,self::url('activity'))).'"'.(($oauth? 'oauth':'all')===$kind?' aria-current="page"':'').'>'.esc_html($label).'</a>';}
        echo '</nav><div class="mv-table"><table class="widefat striped"><thead><tr><th>時間</th><th>操作／診斷</th><th>操作者</th><th>連線</th></tr></thead><tbody>';
        foreach(MoeVibe_Store::audit_rows($oauth) as $row){
            echo '<tr><td>'.esc_html(wp_date('Y-m-d H:i:s',(int)$row['created_at'])).'</td><td>'.esc_html($row['data']['action']);
            if(str_starts_with($row['data']['action'],'oauth.')){
                $detail=json_decode($row['data']['object']??'',true);
                if(is_array($detail)){
                    foreach(array('route'=>'階段','grant_type'=>'授權類型','reason'=>'原因','error_type'=>'錯誤類型')as $key=>$label){if(is_string($detail[$key]??null)){echo '<div>'.esc_html($label.'：'.$detail[$key]).'</div>';}}
                    if(is_string($detail['client_id']??null)){$source=array('claimed'=>'請求申告，尚未驗證','credential_record'=>'憑證紀錄關聯','signed_token'=>'簽章憑證關聯')[$detail['client_source']??'']??'未確認';echo '<div>'.esc_html('客戶端（'.$source.'）：'.$detail['client_id']).'</div>';}
                }
            }
            echo '</td><td>#'.(int)$row['owner_id'].'</td><td>'.esc_html(substr($row['connection_id'],0,12)).'</td></tr>';
        }
        echo '</tbody></table></div></section>';
    }
    private static function legacy() {
        echo '<section class="mv-card"><h2>舊版 Node 橋接設定</h2><p>新連線請使用「連接 AI」。舊版 /moeart/v1 讀取介面保留；新增、修改與刪除改走網站端 MCP 及本後台核准，避免繞過保護。</p></section>';
        MoeArt_Site_Bridge::admin_page();
    }
}
