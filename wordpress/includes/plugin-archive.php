<?php
if (!defined('ABSPATH')) { exit; }
final class MoeVibe_Archive_Exception extends RuntimeException {}

/** Retained, private plugin folders. Never calls uninstall_plugin/delete_plugins. */
final class MoeVibe_Plugin_Archive {
    public static function available($scope) { return !is_multisite(); }
    public static function action_available($tool) {
        if(in_array($tool,array('list_plugin_archives','read_plugin_archive','read_plugin_archive_target'),true)){return true;}
        if(defined('DISALLOW_FILE_MODS')&&DISALLOW_FILE_MODS){return false;}
        try{MoeVibe_Recovery::ready();return true;}catch(Throwable $e){return false;}
    }
    private static function api() { require_once ABSPATH.'wp-admin/includes/plugin.php'; }
    private static function folder($id,$create=false) {
        if(!preg_match('/^[a-f0-9-]{36}$/D',$id)){throw new RuntimeException('Invalid archive identifier.');}
        $base=MoeVibe_Recovery::ready().'/plugin-archives';$slot=$base.'/'.$id;
        foreach(array($base,$slot,$slot.'/files')as $path){if(is_link($path)){throw new RuntimeException('Linked archive directories are forbidden.');}}
        if($create){foreach(array($base,$slot)as $path){if(!is_dir($path)&&!wp_mkdir_p($path)){throw new RuntimeException('Could not create private archive storage.');}@chmod($path,0700);}}
        return $slot.'/files';
    }
    private static function hashes($root) { return MoeVibe_Backup::file_manifest($root); }
    public static function installed($slug) {
        self::api();MoeVibe_Packages::protect($slug);$root=MoeVibe_Backup::package_root('plugin',$slug);
        $entries=array();foreach(get_plugins()as $file=>$p){if(dirname($file)===$slug){$entries[]=array('plugin'=>$file,'name'=>wp_strip_all_tags($p['Name']),'version'=>$p['Version'],'active'=>is_plugin_active($file));}}
        if(!$entries){throw new RuntimeException('Choose an installed plugin directory.');}
        foreach($entries as $entry){if($entry['active']&&class_exists('WP_Plugin_Dependencies')&&WP_Plugin_Dependencies::has_active_dependents($entry['plugin'])){throw new RuntimeException('Other active plugins depend on this plugin.');}}
        return array('slug'=>$slug,'entries'=>$entries,'files'=>self::hashes($root));
    }
    public static function record($owner,$id,$connection=null) {
        $r=MoeVibe_Store::get('plugin-archive',$id);
        if(!$r||(int)$r['owner_id']!==(int)$owner||($connection!==null&&$r['connection_id']!==$connection)){throw new RuntimeException('Archive is unavailable for this owner or connection.');}
        return $r;
    }
    public static function model($r) {
        $d=$r['data'];return array('archive_id'=>$r['id'],'status'=>$r['status'],'slug'=>$d['slug'],'entries'=>$d['entries'],'created_at'=>gmdate('c',(int)$r['created_at']),
            'file_count'=>count($d['files']),'bytes'=>array_sum(array_column($d['files'],'bytes')),'source_connection'=>$r['connection_id'],'retention'=>'until_owner_permanently_deletes','database_removed'=>false,
            'note'=>'封存不執行解除安裝；還原預設不啟用。外掛停用鉤子的資料變更不會由檔案還原復原。');
    }
    public static function prepare($c,$tool,$a) {
        if(!self::action_available($tool)){throw new RuntimeException('Private recovery must be ready and file changes allowed.');}
        if($tool==='archive_plugin'){
            MoeVibe_Management::cap('delete_plugins');MoeVibe_Management::cap('activate_plugins');return self::installed($a['slug']);
        }
        $r=self::record($c['owner_id'],$a['archive_id'],$c['id']??null);
        if($tool==='reconcile_plugin_archive'){
            MoeVibe_Management::cap('install_plugins');
            if(!in_array($r['status'],array('archiving','restoring','purging'),true)){throw new MoeVibe_Archive_Exception('只有中斷或結果待確認的封存需要重新檢查。');}
            return self::model($r);
        }
        if(!in_array($r['status'],array('archived','archiving','restore-failed','purging'),true)){throw new MoeVibe_Archive_Exception('這份封存目前無法執行此操作；請先確認中斷結果。');}
        MoeVibe_Packages::protect($r['data']['slug']);$path=self::folder($r['id']);
        if(!is_dir($path)){throw new MoeVibe_Archive_Exception('找不到封存檔案，請先使用「確認中斷結果」，不要重新移除外掛。');}
        $files=self::hashes($path);$expected=$r['data']['files'];
        if($tool==='purge_plugin_archive'){
            MoeVibe_Management::cap('delete_plugins');
            if(array_diff_key($files,$expected)){throw new RuntimeException('Unexpected archive files; permanent deletion stopped.');}
            foreach($files as $name=>$info){if($expected[$name]!==$info){throw new RuntimeException('Archive changed; permanent deletion stopped.');}}
        }elseif($tool==='restore_archived_plugin'){
            MoeVibe_Management::cap('install_plugins');
            if($files!==$expected){throw new MoeVibe_Archive_Exception('封存檔案與原始雜湊不符，已停止還原並保留檔案。');}
            $target=MoeVibe_Backup::package_root('plugin',$r['data']['slug'],true);
            if(file_exists($target)){throw new MoeVibe_Archive_Exception('同名外掛已存在，未覆蓋任何檔案。請先確認目前安裝的版本，再決定是否移除它。');}
        }else{throw new InvalidArgumentException('Unknown archive operation.');}
        return self::model($r);
    }
    public static function run($c,$tool,$a) {
        if($tool==='read_plugin_archive_target'){return MoeVibe_Management::versioned(self::installed($a['slug']));}
        if($tool==='list_plugin_archives'){
            $page=MoeVibe_Management::page($a);$rows=MoeVibe_Store::rows_for('plugin-archive',$c['owner_id'],$page['number']+1,$page['offset'],array('connection_id'=>$c['id']));
            return array('items'=>array_map(array(__CLASS__,'model'),array_slice($rows,0,$page['number'])),'page'=>$a['page']??1,'has_more'=>count($rows)>$page['number']);
        }
        if($tool==='read_plugin_archive'){return MoeVibe_Management::versioned(self::model(self::record($c['owner_id'],$a['archive_id'],$c['id'])));}
        return MoeVibe_Store::lock(function()use($c,$tool,$a){
            $state=self::prepare($c,$tool,$a);
            if(isset($a['revision'])&&!hash_equals($a['revision'],MoeVibe_Management::revision($state))){throw new RuntimeException('Archive target changed.');}
            self::api();
            if($tool==='archive_plugin'){
                $id=MoeVibe_Store::id();$target=self::folder($id,true);$root=MoeVibe_Backup::package_root('plugin',$a['slug']);
                $source_stat=stat($root);$target_stat=stat(dirname($target));
                if(($source_stat['dev']??null)!==($target_stat['dev']??null)){throw new RuntimeException('Archive storage must be on the same filesystem for an atomic move.');}
                MoeVibe_Store::put('plugin-archive',$id,$state,array('connection_id'=>$c['id']??'','owner_id'=>$c['owner_id'],'status'=>'archiving','expires_at'=>0));
                foreach($state['entries']as $entry){if($entry['active']){deactivate_plugins($entry['plugin'],false,false);}}
                // Hooks may edit their own files. Preserve those final bytes, then move atomically.
                $state['files']=self::hashes($root);MoeVibe_Store::update('plugin-archive',$id,array('data'=>$state));
                if(!rename($root,$target)){throw new RuntimeException('Plugin was stopped but archive move failed; inspect this archive record.');}
                if(self::hashes($target)!==$state['files']){throw new RuntimeException('Archive readback changed; files retained for owner inspection.');}
                MoeVibe_Store::update('plugin-archive',$id,array('status'=>'archived'));wp_clean_plugins_cache(true);
                MoeVibe_Store::audit('plugin.archived',$c['id']??'',$id);
                return MoeVibe_Management::versioned(self::model(self::record($c['owner_id'],$id)));
            }
            $r=self::record($c['owner_id'],$a['archive_id'],$c['id']??null);$path=self::folder($r['id']);
            if($tool==='reconcile_plugin_archive'){
                $target=MoeVibe_Backup::package_root('plugin',$r['data']['slug'],true);$stored=is_dir($path);$installed=is_dir($target);$status=$r['status'];
                if($status==='purging'&&!$stored){$status='purged';}
                elseif($status==='purging'){throw new MoeVibe_Archive_Exception('永久清除尚未完成；檔案仍保留，可重新確認後繼續清除。');}
                elseif($stored&&!$installed&&self::hashes($path)===$r['data']['files']){$status='archived';}
                elseif(!$stored&&$installed&&self::hashes($target)===$r['data']['files']){$status=$status==='restoring'?'restored':'not-archived';}
                else{throw new MoeVibe_Archive_Exception('檔案現況有衝突，未移動或覆蓋任何檔案；請由管理員檢查。');}
                MoeVibe_Store::update('plugin-archive',$r['id'],array('status'=>$status));wp_clean_plugins_cache(true);
                MoeVibe_Store::audit('plugin.archive_reconciled',$c['id']??'',$r['id']);
            }elseif($tool==='restore_archived_plugin'){
                $target=MoeVibe_Backup::package_root('plugin',$r['data']['slug'],true);MoeVibe_Store::update('plugin-archive',$r['id'],array('status'=>'restoring'));
                if(!rename($path,$target)){MoeVibe_Store::update('plugin-archive',$r['id'],array('status'=>'restore-failed'));throw new RuntimeException('Restore move failed; archive retained.');}
                wp_clean_plugins_cache(true);
                if(self::hashes($target)!==$r['data']['files']){throw new RuntimeException('Restore readback changed; inspect the restored plugin.');}
                // Keep restored code inactive. Activation is a separate explicit operation.
                MoeVibe_Store::update('plugin-archive',$r['id'],array('status'=>'restored'));MoeVibe_Store::audit('plugin.archive_restored',$c['id']??'',$r['id']);
            }else{
                MoeVibe_Store::update('plugin-archive',$r['id'],array('status'=>'purging'));
                $prefix=rtrim(wp_normalize_path(realpath($path)),'/').'/';
                $iterator=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
                foreach($iterator as $file){
                    if($file->isLink()||!str_starts_with(wp_normalize_path($file->getPathname()),$prefix)){throw new RuntimeException('Unsafe archive entry; deletion stopped.');}
                    if(!($file->isDir()?rmdir($file->getPathname()):unlink($file->getPathname()))){throw new RuntimeException('Archive deletion partially completed; inspect before retry.');}
                }
                if(!rmdir($path)){throw new RuntimeException('Archive deletion incomplete.');}
                MoeVibe_Store::update('plugin-archive',$r['id'],array('status'=>'purged'));MoeVibe_Store::audit('plugin.archive_purged',$c['id']??'',$r['id']);
            }
            return MoeVibe_Management::versioned(self::model(self::record($c['owner_id'],$r['id'])));
        },'plugin-archives');
    }
    public static function owner_action($id,$revision,$purge=false) {
        MoeVibe_Management::cap('manage_options');$owner=get_current_user_id();self::record($owner,$id);
        // Owner can recover archives even after the originating AI connection was revoked.
        return self::run(array('owner_id'=>$owner),$purge?'purge_plugin_archive':'restore_archived_plugin',array('archive_id'=>$id,'revision'=>$revision));
    }
    public static function owner_reconcile($id,$revision) {
        MoeVibe_Management::cap('manage_options');$owner=get_current_user_id();self::record($owner,$id);
        return self::run(array('owner_id'=>$owner),'reconcile_plugin_archive',array('archive_id'=>$id,'revision'=>$revision));
    }
}
