<?php
if (!defined('ABSPATH')) { exit; }

final class MoeVibe_Development_UI {
    private static function form($command,$id='') {
        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'" class="mv-form">';wp_nonce_field('moevibe_control');
        echo '<input type="hidden" name="action" value="moevibe_control"><input type="hidden" name="command" value="'.esc_attr($command).'"><input type="hidden" name="id" value="'.esc_attr($id).'">';
    }
    public static function control($command,$id) {
        MoeVibe_Management::cap('manage_options');MoeVibe_Management::cap('install_plugins');
        if(in_array($command,array('workspace_trash','workspace_restore'),true)){
            MoeVibe_Management::cap('edit_plugins');
            $revision=is_string($_POST['revision']??null)?wp_unslash($_POST['revision']):'';
            MoeVibe_Store::lock(function()use($command,$id,$revision){
                $r=MoeVibe_Store::get('workspace',$id);if(!$r||(int)$r['owner_id']!==get_current_user_id()){throw new RuntimeException('Workspace unavailable.');}
                $connection=MoeVibe_Store::get('connection',$r['connection_id']);
                if($r['connection_id']===''||($connection&&(int)$connection['owner_id']!==get_current_user_id())){throw new RuntimeException('Workspace connection unavailable.');}
                // The owner can trash or restore this single retained workspace after deleting its grant.
                $w=MoeVibe_Store::open($r['data']['sealed']);
                $c=array('id'=>$r['connection_id'],'owner_id'=>$r['owner_id'],'subject_id'=>$r['subject_id'],'data'=>array('data_limits'=>array('source_targets'=>array($w['target']))));
                MoeVibe_Development::transition($c,$id,$revision,$command==='workspace_restore');
            },'workspace:'.$id);return;
        }
        if($command==='capacity_setup'){
            $values=array();foreach(MoeVibe_Limits::specification()as $name=>$spec){$v=$_POST[$name]??'';if(!is_string($v)||!preg_match('/^[0-9]{1,10}(?:\.[0-9]{1,4})?$/D',$v)){throw new InvalidArgumentException('Capacity must be an integer.');}$factor=$name==='database_rows'?1:1048576;$scaled=(float)$v*$factor;if(floor($scaled)!==$scaled){throw new InvalidArgumentException('Capacity must be an exact byte count.');}$values[$name]=(int)$scaled;}
            MoeVibe_Limits::save($values);MoeVibe_Store::audit('capacity.updated');return;
        }
        if($command==='runner_check'){MoeVibe_Runner::diagnose();MoeVibe_Store::audit('runner.connection-checked');return;}
        if(in_array($command,array('preview_refresh','preview_cancel'),true)){
            $r=MoeVibe_Store::get('preview',$id);if(!$r||(int)$r['owner_id']!==get_current_user_id()){throw new RuntimeException('Preview unavailable.');}
            MoeVibe_Development::refresh_preview($r,$command==='preview_cancel');return;
        }
        if($command==='recovery_setup'){
            $path=is_string($_POST['recovery_path']??null)?wp_unslash($_POST['recovery_path']):'';MoeVibe_Recovery::setup($path);MoeVibe_Store::audit('recovery.configured');return;
        }
        if($command==='runner_setup'){
            if(defined('MOEVIBE_RUNNER_URL')||defined('MOEVIBE_RUNNER_KEY')){throw new RuntimeException('Runner is managed by server configuration.');}
            $url=is_string($_POST['runner_url']??null)?trim(wp_unslash($_POST['runner_url'])):'';$key=is_string($_POST['runner_key']??null)?wp_unslash($_POST['runner_key']):'';
            if($url===''){delete_option('moevibe_runner_v1');MoeVibe_Store::audit('runner.disabled');return;}
            $old=MoeVibe_Runner::configuration();if($key===''&&$url===($old['url']??'')){$key=$old['key']??'';}
            MoeVibe_Runner::validate_configuration(array('url'=>$url,'key'=>$key));
            update_option('moevibe_runner_v1',MoeVibe_Store::seal(array('url'=>$url,'key'=>$key)),false);MoeVibe_Store::audit('runner.configured');return;
        }
        if($command==='protected_packages'){
            $raw=is_string($_POST['protected']??null)?wp_unslash($_POST['protected']):'';if(strlen($raw)>4000){throw new InvalidArgumentException('Too many protected packages.');}
            $slugs=array_values(array_unique(array_filter(array_map('trim',explode(',',$raw)))));foreach($slugs as $slug){if(!preg_match('/^[a-zA-Z0-9_-]{1,100}$/D',$slug)){throw new InvalidArgumentException('Invalid package slug.');}}
            update_option('moevibe_protected_plugins',$slugs,false);MoeVibe_Store::audit('protected-packages.updated');return;
        }
        if($command==='download_code_package'){
            $r=MoeVibe_Store::get('code-package',$id);if(!$r||(int)$r['owner_id']!==get_current_user_id()||!MoeVibe_Store::active($r)){throw new RuntimeException('Package expired or belongs to another owner.');}
            $d=MoeVibe_Store::open($r['data']['sealed']);$bytes=base64_decode($d['zip_base64']??'',true);
            if(!MoeVibe_Development::package_current($d['manifest']??array())){throw new RuntimeException('Draft was discarded or restored. Create a new export from the current draft.');}
            if($bytes===false||!hash_equals($d['manifest']['zip_sha256']??'',hash('sha256',$bytes))){throw new RuntimeException('Package integrity failed.');}
            nocache_headers();header('Content-Type: application/zip');header('Content-Disposition: attachment; filename="moevibe-code-'.preg_replace('/[^a-f0-9-]/','',$id).'.zip"');header('Content-Length: '.strlen($bytes));header('X-Content-Type-Options: nosniff');echo $bytes;exit;
        }
        throw new InvalidArgumentException('Unknown owner environment control.');
    }
    public static function environment() {
        $runner=MoeVibe_Runner::status();$recovery=false;try{MoeVibe_Recovery::ready();$recovery=true;}catch(Throwable $e){}
        echo '<section class="mv-card"><h2>設定引導</h2><ol><li>啟用 MCP，選擇連線用途與允許存取的內容。</li><li>需要備份或部署：設定下方的私有復原目錄。</li><li>需要 PHP／JS 執行預覽：設定隔離服務，按「檢查服務連線」。</li><li>在開發工作區提交一次預覽，確認實際執行結果後再部署。</li></ol><p>一般內容管理可直接使用。新增權限仍需該連線重新同意。</p><ul><li>MCP：'.(MoeVibe_Store::ready()?'已啟用':'尚未啟用或環境不符').'</li><li>獨立復原：'.($recovery?'已就緒':'待設定').'</li><li>預覽服務：'.($runner['service_verified']?'最近 15 分鐘連線檢查通過':($runner['configured']?'已填設定，尚需檢查連線':'待設定')).'</li><li>程式實際執行：'.($runner['runtime_tested']?'目前服務最近 24 小時有通過的預覽':'尚無目前服務的近期通過紀錄').'</li></ul></section>';
        echo '<details class="mv-card"><summary>整合與執行環境</summary><p>功能實作、本站環境與連線授權分別檢查。新增程式的隔離測試服務由網站擁有者設定。</p><div class="mv-table-wrap"><table class="widefat"><thead><tr><th>整合</th><th>已載入版本</th><th>本站狀態</th><th>支援範圍</th></tr></thead><tbody>';
        foreach(MoeVibe_Integrations::inventory()as $item){echo '<tr><td>'.esc_html($item['id']).'</td><td>'.esc_html($item['version']??'未載入').'</td><td>'.($item['available']?'環境符合':'缺少套件或版本不符').'</td><td>'.esc_html($item['supported_range']).'<br>'.esc_html($item['fields']).'</td></tr>';}
        echo '</tbody></table></div></details><div class="mv-grid"><details class="mv-card"><summary>獨立復原</summary><p>'.($recovery?'復原引擎與 MU guard 已就緒。':'尚未設定。建立私有目錄後，備份及部署才可使用。').'</p><p>目錄須位於網站公開根目錄之外，並只允許網站服務帳號與主機管理員存取。復原入口不依賴 MoeVibe 或一般外掛載入。</p>';
        self::form('recovery_setup');echo '<label>伺服器私有目錄的絕對路徑<input type="text" name="recovery_path" required maxlength="1000" autocomplete="off"></label><button class="button button-primary">建立／更新復原引擎</button></form></details><details class="mv-card"><summary>隔離預覽服務</summary><p>'.($runner['configured']?'已設定連線；實際通過狀態以每個工作包的驗證收據為準。':'尚未設定，程式預覽及部署會被阻止。').'</p><p>服務必須隔離程序、檔案與測試資料庫，禁止對外連線。一般網站管理不需要這個服務。</p>';
        self::form('runner_setup');echo '<label>服務網址<input type="url" name="runner_url" autocomplete="off" value="'.esc_attr(MoeVibe_Runner::configuration()['url']??'').'" placeholder="https://runner.example.invalid"></label><label>獨立服務金鑰（至少 32 字元）<input type="password" name="runner_key" autocomplete="new-password"></label><p class="mv-muted">同網址且金鑰留空會保留原金鑰；網址清空會停用預覽。金鑰只儲存在伺服器。</p><button class="button button-primary">儲存預覽服務</button></form>';
        if($runner['configured']){self::form('runner_check');echo '<button class="button button-secondary">檢查服務連線</button><p>連線檢查不執行候選程式；實際驗收以工作區預覽為準。</p></form>';}
        echo '</details></div><details class="mv-card"><summary>容量設定</summary><p>圖片使用分段傳輸；資料庫使用分段加密備份。實際執行仍會檢查主機記憶體與時間限制。</p>';
        self::form('capacity_setup');foreach(MoeVibe_Limits::specification()as $name=>$spec){$v=MoeVibe_Limits::get($name);$factor=$name==='database_rows'?1:1048576;$unit=$name==='database_rows'?'列':'MiB';echo '<label>'.esc_html($spec[3].' · '.$unit).'<input type="number" name="'.esc_attr($name).'" value="'.esc_attr($v/$factor).'" min="'.esc_attr($spec[1]/$factor).'" max="'.esc_attr($spec[2]/$factor).'" step="'.($name==='database_rows'?'1':'0.0625').'" required></label>';}
        echo '<button class="button button-primary">儲存容量設定</button></form></details><details class="mv-card"><summary>保護重要套件</summary><p>MoeVibe、登入、安全與備份外掛已有基本保護。可再加入本站的重要套件，避免 AI 停用、更新或刪除。</p>';
        self::form('protected_packages');echo '<label>外掛／佈景目錄名稱，以逗號分隔<input type="text" name="protected" maxlength="4000" value="'.esc_attr(implode(',',(array)get_option('moevibe_protected_plugins',array()))).'"></label><button class="button button-secondary">儲存保護清單</button></form></details>';
    }
    public static function development() {
        $selected=is_string($_GET['workspace']??null)?wp_unslash($_GET['workspace']):'';
        $owner=get_current_user_id();$sections=array('workspaces'=>'程式草稿','preview'=>'預覽進度','validation'=>'驗證紀錄','deployment'=>'部署紀錄','code-package'=>'候選套件');
        $section=is_string($_GET['section']??null)&&isset($sections[$_GET['section']])?$_GET['section']:'workspaces';
        $base=admin_url('admin.php?page=moeart-site-bridge&tab=development');
        echo '<section class="mv-card"><h2>開發工作區</h2><p>草稿 → 驗證 → 隔離預覽 → 核准部署。每個階段都以實際紀錄為準。</p><nav class="mv-filters" aria-label="開發階段">';
        foreach($sections as $key=>$label){echo '<a href="'.esc_url(add_query_arg('section',$key,$base)).'"'.($section===$key?' aria-current="page"':'').'>'.esc_html($label).'</a>';}echo '</nav>';
        $recoveries=MoeVibe_Store::count_for('deployment',$owner,'recovery-required');
        if($recoveries){echo '<div class="mv-callout is-warning"><b>'.(int)$recoveries.' 筆部署需要復原</b><p>請先確認網站現況。一般回復操作需要原授權；緊急復原入口位於伺服器的私有目錄 recover.php。</p><a href="'.esc_url(add_query_arg(array('section'=>'deployment','record_status'=>'recovery-required'),$base)).'">查看需要復原的部署</a></div>';}
        if($section!=='workspaces'){self::records($section,$base);echo '</section>';return;}
        $state=($_GET['draft_status']??'')==='trashed'?'trashed':'active';$total=MoeVibe_Store::count_for('workspace',$owner,$state);$pages=max(1,(int)ceil($total/12));$page=min($pages,max(1,(int)($_GET['list_page']??1)));
        $rows=MoeVibe_Store::rows_for('workspace',$owner,12,($page-1)*12,array('status'=>$state));
        if($selected!==''){$row=MoeVibe_Store::get('workspace',$selected);$rows=$row&&(int)$row['owner_id']===$owner&&in_array($row['status'],array('active','trashed'),true)?array($row):array();echo '<p><a href="'.esc_url($base).'">← 回到草稿列表</a></p>';}
        else{echo '<nav class="mv-subnav" aria-label="草稿狀態">';foreach(array('active'=>'編輯中','trashed'=>'垃圾桶')as $key=>$label){echo '<a href="'.esc_url(add_query_arg('draft_status',$key,$base)).'"'.($state===$key?' aria-current="page"':'').'>'.esc_html($label).'</a>';}echo '</nav>';}
        echo '<p class="mv-muted">移到垃圾桶只放棄草稿，已上線檔案不變。恢復後須重新驗證與預覽。</p>';
        foreach($rows as $r){$w=MoeVibe_Store::open($r['data']['sealed']);$w['state']=$r['status'];$m=MoeVibe_Development::model($w);$trashed=$r['status']==='trashed';
            $url=add_query_arg(array('page'=>'moeart-site-bridge','tab'=>'development','workspace'=>$r['id']),admin_url('admin.php'));
            echo '<details class="mv-workspace" data-workspace="'.esc_attr($r['id']).'"'.($selected===$r['id']?' open':'').'><summary><strong>'.esc_html($m['target']).'</strong><span>'.count($m['changes']).' 個檔案變更</span><span class="mv-pill">'.($trashed?'垃圾桶':'編輯中').'</span></summary><p class="mv-muted">草稿版本 '.(int)$m['generation'].' · 更新 '.esc_html(wp_date('Y-m-d H:i',(int)$r['updated_at'])).'</p><a class="button" href="'.esc_url($url).'">查看草稿差異</a>';
            if(current_user_can('edit_plugins')){self::form($trashed?'workspace_restore':'workspace_trash',$r['id']);echo '<input type="hidden" name="revision" value="'.esc_attr(MoeVibe_Management::revision($m)).'"><button class="button">'.($trashed?'恢復草稿':'移到垃圾桶').'</button></form>';}
            if($selected===$r['id']){
                self::evidence_summary($r,$w);
                if(!$m['changes']){echo '<p>尚未修改任何檔案。</p>';}
                foreach($m['changes']as $change){$path=$change['path'];$link=add_query_arg('file',$path,$url);echo '<p><a href="'.esc_url($link).'">'.esc_html($path).'</a> · '.esc_html(array('add'=>'新增','replace'=>'修改','delete'=>'刪除')[$change['operation']]).'</p>';}
                $file=is_string($_GET['file']??null)?wp_unslash($_GET['file']):($m['changes'][0]['path']??'');
                if(in_array($file,array_column($m['changes'],'path'),true)){
                    echo '<h4>'.esc_html($file).'</h4><div class="mv-diff">';
                    foreach(array('原始內容'=>$w['original'][$file]??null,'草稿內容'=>$w['files'][$file]??null)as $label=>$source){echo '<div><h4>'.esc_html($label).'</h4><pre>'.esc_html($source===null?'（沒有此檔案）':mb_substr($source,0,12000)).'</pre>';if($source!==null&&mb_strlen($source)>12000){echo '<p>內容較長，此處顯示前 12,000 字。完整內容可由已授權連線逐檔讀取。</p>';}echo '</div>';}echo '</div>';
                }
            }
            echo '</details>';
        }
        if(!$rows){echo '<p class="mv-empty">此分類尚無程式草稿。已授權的 AI 建立工作副本後，便會顯示在這裡。</p>';}
        if($selected===''){MoeVibe_Admin::pagination('development',$page,$pages,array('draft_status'=>$state));}echo '</section>';
    }
    private static function evidence_summary($workspace,$w) {
        echo '<div class="mv-evidence"><h4>目前草稿的最新測試紀錄</h4>';
        foreach(array('validation'=>'驗證','preview'=>'預覽')as $kind=>$label){
            $latest=null;$data=null;
            // Older validation receipts keep the workspace id only inside the encrypted payload.
            foreach(MoeVibe_Store::find($kind,array('connection_id'=>$workspace['connection_id']),0)as $row){$d=MoeVibe_Store::open($row['data']['sealed']);if(($d['workspace_id']??'')===$w['id']){$latest=$row;$data=$d;break;}}
            $valid=$latest&&$workspace['status']==='active'&&MoeVibe_Development::evidence_current($w,$kind,$latest,$data);
            echo '<p><b>'.esc_html($kind==='validation'?'驗證':'預覽').'：</b>'.($valid?'通過，證據仍有效':($latest?'最新紀錄未符合目前版本或有效期限':'尚未執行')).'</p>';
        }echo '<p class="mv-muted">部署時仍會核對原連線權限、復原環境與網站檔案版本。</p></div>';
    }
    private static function records($kind,$base) {
        $owner=get_current_user_id();$status=$kind==='deployment'&&($_GET['record_status']??'')==='recovery-required'?'recovery-required':null;
        $pages=max(1,(int)ceil(MoeVibe_Store::count_for($kind,$owner,$status)/12));$page=min($pages,max(1,(int)($_GET['list_page']??1)));
        $rows=MoeVibe_Store::rows_for($kind,$owner,12,($page-1)*12,$status?array('status'=>$status):array());
        if($status){echo '<p>目前只顯示需要復原的部署。<a href="'.esc_url(add_query_arg('section','deployment',$base)).'">查看全部部署</a></p>';}
        if(!$rows){echo '<p class="mv-empty">此階段尚無紀錄。</p>';}
        if($kind==='preview'){echo '<p class="mv-muted">查詢進度只讀取原工作，不會重新執行程式。</p>';}
        foreach($rows as $r){$d=MoeVibe_Store::open($r['data']['sealed']);
            $names=array('passed'=>'通過','failed'=>'失敗','submitting'=>'提交中','queued'=>'排隊中','running'=>'執行中','cancelled'=>'已取消','interrupted'=>'已中斷','unknown'=>'結果待確認','active'=>'已建立','deployed'=>'已部署','deploying'=>'部署中','rolled-back'=>'已回復','rolling-back'=>'回復中','recovery-required'=>'需要復原');
            echo '<details class="mv-workspace"><summary><strong>'.esc_html($d['target']??$d['manifest']['target']??substr($r['id'],0,12)).'</strong><span class="mv-pill">'.esc_html($names[$r['status']]??$r['status']).'</span><small>'.esc_html(wp_date('Y-m-d H:i',(int)$r['created_at'])).'</small></summary>';
            if($kind==='code-package'){
                $m=$d['manifest'];$current=MoeVibe_Store::active($r)&&MoeVibe_Development::package_current($m);
                echo '<p>'.($current?(($m['installable']??false)?'新套件 ZIP；尚未部署或啟用。':'檔案補丁 ZIP，不能當完整外掛覆蓋安裝。'):'套件已到期或草稿版本已改變，請重新打包。').'</p><code>'.esc_html($m['zip_sha256']??'舊格式：請重新打包').'</code>';
                if($current&&isset($d['zip_base64'])){self::form('download_code_package',$r['id']);echo '<button class="button">下載 ZIP</button></form>';}
            }else{
                if($kind==='preview'){echo '<div class="mv-preview-progress" data-preview="'.esc_attr($r['id']).'" data-nonce="'.esc_attr(wp_create_nonce('moevibe_preview_progress')).'"><p>工作狀態：<strong class="mv-preview-state">'.esc_html($r['status']).'</strong></p>';self::form('preview_refresh',$r['id']);echo '<button class="button">查詢進度</button></form>';if(in_array($r['status'],array('submitting','queued','running','unknown'),true)){self::form('preview_cancel',$r['id']);echo '<button class="button">取消這次預覽</button></form>';}echo '</div>';}
                echo '<details class="mv-custom"><summary>技術收據</summary><pre class="mv-effect-preview">'.esc_html(wp_json_encode($kind==='deployment'?MoeVibe_Development::deployment_model($r,$d):array_diff_key($d,array('preview_html'=>true)),JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE)).'</pre></details>';
            }echo '</details>';
        }MoeVibe_Admin::pagination('development',$page,$pages,array('section'=>$kind,'record_status'=>$status));
    }
    public static function progress() {
        check_ajax_referer('moevibe_preview_progress');
        if(!current_user_can('manage_options')||!current_user_can('install_plugins')){wp_send_json_error(null,403);}
        $id=is_string($_POST['preview_id']??null)?sanitize_text_field(wp_unslash($_POST['preview_id'])):'';$r=MoeVibe_Store::get('preview',$id);
        if(!$r||(int)$r['owner_id']!==get_current_user_id()){wp_send_json_error(null,404);}
        try{$d=MoeVibe_Development::refresh_preview($r);wp_send_json_success(array('status'=>$d['status'],'elapsed_seconds'=>$d['elapsed_seconds']??0));}catch(Throwable $e){wp_send_json_error(null,409);}
    }
}
