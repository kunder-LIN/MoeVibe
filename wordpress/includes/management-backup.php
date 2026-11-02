<?php
if (!defined('ABSPATH')) { exit; }

final class MoeVibe_Backup {
    const MAX_BYTES=134217728;
    public static function available($scope) { return !is_multisite(); }
    public static function action_available($tool) { try{MoeVibe_Recovery::ready();return true;}catch(Throwable $e){return false;} }
    public static function package_root($kind,$slug,$allow_missing=false) {
        if(!in_array($kind,array('plugin','theme'),true)||!preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._-]*$/D',$slug)||str_contains($slug,'..')){throw new InvalidArgumentException('Use a package directory slug.');}
        if(in_array($slug,array('moevibe','moeart-site-bridge',basename(dirname(__DIR__))),true)){throw new RuntimeException('MoeVibe authorization and recovery files are protected.');}
        $base=$kind==='plugin'?WP_PLUGIN_DIR:get_theme_root($slug);$real_base=realpath($base);
        if(!$real_base||is_link($base)||is_link($base.'/'.$slug)){throw new RuntimeException('Package base is unavailable or linked.');}
        if($allow_missing&&!file_exists($base.'/'.$slug)){return $real_base.'/'.$slug;}
        $root=realpath($base.'/'.$slug);
        if(!$root||is_link($base)||is_link($base.'/'.$slug)||!is_dir($root)||!str_starts_with(wp_normalize_path($root),rtrim(wp_normalize_path(realpath($base)),'/').'/')){throw new RuntimeException('Package root unavailable.');}return $root;
    }
    private static function file_path($root,$name) {
        if(strlen($name)>300||str_contains($name,"\0")||str_contains($name,'\\')||str_starts_with($name,'/')||str_contains($name,':')){throw new RuntimeException('Unsafe backup path.');}
        $walk=$root;foreach(explode('/',$name)as $part){if($part===''||$part==='.'||$part==='..'){throw new RuntimeException('Unsafe backup path.');}$walk.='/'.$part;if(is_link($walk)){throw new RuntimeException('Symlink backup is forbidden.');}}return $walk;
    }
    public static function file_manifest($root,$core=false) {
        $out=array();$bytes=0;
        $directory=new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS);
        $filter=new RecursiveCallbackFilterIterator($directory,function($file)use($root,$core){
            if($file->isLink()){throw new RuntimeException('Symlink backups are not supported.');}
            $name=$file->getFilename();if($core&&wp_normalize_path($file->getPath())===wp_normalize_path($root)&&in_array($name,array('wp-content','wp-config.php','.htaccess','.user.ini','.maintenance'),true)){return false;}
            return true;
        });
        foreach(new RecursiveIteratorIterator($filter)as $file){
            if(!$file->isFile()){continue;}$name=substr(wp_normalize_path($file->getPathname()),strlen(wp_normalize_path($root))+1);self::file_path($root,$name);$bytes+=$file->getSize();
            if($bytes>MoeVibe_Limits::get('backup_bytes')||count($out)>=50000||$file->getSize()>16777216){throw new RuntimeException('Backup exceeds the configured total, 50,000 files or 16 MiB per file.');}
            $out[$name]=array('sha256'=>hash_file('sha256',$file->getPathname()),'bytes'=>$file->getSize());
        }ksort($out);return $out;
    }
    public static function files($root,$core=false) {
        $manifest=self::file_manifest($root,$core);self::memory(array_sum(array_column($manifest,'bytes'))*8+16777216);
        $out=array();foreach($manifest as $name=>$info){$bytes=file_get_contents(self::file_path($root,$name));if(!hash_equals($info['sha256'],hash('sha256',$bytes))){throw new RuntimeException('File changed while creating the backup.');}$out[$name]=base64_encode($bytes);}return $out;
    }
    private static function memory($required) {
        $limit=wp_convert_hr_to_bytes(ini_get('memory_limit'));
        if($limit>0&&memory_get_usage(true)+$required>$limit){throw new RuntimeException('This backup exceeds available PHP memory; use a host backup adapter or increase the private worker memory limit.');}
    }
    private static function core_file_records($manifest) {
        $refs=array();$group=array();$size=0;$id=MoeVibe_Store::id();
        foreach($manifest as $name=>$info){
            if($group&&$size+$info['bytes']>4194304){moevibe_recovery_save($id,array('status'=>'backup-files','files'=>$group));$group=array();$size=0;$id=MoeVibe_Store::id();}
            $bytes=file_get_contents(self::file_path(untrailingslashit(ABSPATH),$name));if(!hash_equals($info['sha256'],hash('sha256',$bytes))){throw new RuntimeException('Core file changed during backup.');}
            $group[$name]=base64_encode($bytes);$size+=strlen($bytes);$refs[$name]=array('record'=>$id,'sha256'=>$info['sha256'],'bytes'=>$info['bytes']);
        }
        if($group){moevibe_recovery_save($id,array('status'=>'backup-files','files'=>$group));}return $refs;
    }
    private static function hashes($files) { $out=array();foreach($files as $name=>$value){$out[$name]=hash('sha256',base64_decode($value,true));}return $out; }
    public static function content_state($c,$ids) {
        $items=array();sort($ids,SORT_NUMERIC);foreach($ids as $id){$p=MoeVibe_Content::post($c,$id,'edit_post');$items[]=MoeVibe_Content::model($p);}return $items;
    }
    private static function save($c,$kind,$payload,$manifest) {
        MoeVibe_Recovery::ready();$id=MoeVibe_Store::id();$manifest['kind']=$kind;$manifest['backup_id']=$id;$manifest['created_at']=gmdate('c');$manifest['digest']=MoeVibe_Management::revision($payload);
        moevibe_recovery_save($id,array('status'=>'backup','payload'=>$payload,'manifest'=>$manifest));
        MoeVibe_Store::put('backup',$id,array('manifest'=>$manifest),array('connection_id'=>$c['id'],'owner_id'=>$c['owner_id']));return $id;
    }
    public static function content($c,$ids) { $posts=self::content_state($c,$ids);return self::save($c,'content',array('posts'=>$posts),array('post_ids'=>$ids,'scope'=>'Core title/content/excerpt/status/author/terms/featured-media only; third-party tables and secrets excluded.')); }
    public static function media($c,$id) {
        $model=MoeVibe_Media::model($c,$id);$file=MoeVibe_Media::file($id);$size=filesize($file);
        if($size>self::MAX_BYTES){throw new RuntimeException('Media backup exceeds 128 MiB.');}self::memory($size*8+16777216);$bytes=file_get_contents($file);
        return self::save($c,'media',array('id'=>$id,'bytes'=>base64_encode($bytes),'model'=>$model),array('media_id'=>$id,'bytes'=>strlen($bytes),'file_sha256'=>hash('sha256',$bytes)));
    }
    public static function load($c,$id) {
        $record=MoeVibe_Store::get('backup',$id);if(!$record||$record['connection_id']!==$c['id']){throw new RuntimeException('Backup unavailable for this connection.');}
        MoeVibe_Recovery::ready();$d=moevibe_recovery_read($id);if(($d['status']??'')!=='backup'||!hash_equals($record['data']['manifest']['digest'],MoeVibe_Management::revision($d['payload']))){throw new RuntimeException('Backup integrity check failed.');}return $d;
    }
    public static function require_package($c,$id,$kind,$slug,$hashes) {
        $backup=self::load($c,$id);$m=$backup['manifest'];
        if($m['kind']!==$kind||$m['slug']!==$slug||$m['files']!==$hashes){throw new RuntimeException('Backup does not match the current package. Create a fresh backup first.');}return $backup;
    }
    private static function database($persist=false) { return MoeVibe_Database_Snapshot::capture($persist); }
    public static function core_state() {
        $files=self::file_manifest(untrailingslashit(ABSPATH),true);return array('version'=>get_bloginfo('version'),'db_version'=>(int)get_option('db_version'),'files'=>array_map(fn($f)=>$f['sha256'],$files),'database_digest'=>MoeVibe_Database_Snapshot::digest(self::database()));
    }
    public static function require_core($c,$id) {
        $d=self::load($c,$id);$m=$d['manifest'];if($m['kind']!=='core'||!hash_equals($m['state_digest'],MoeVibe_Management::revision(self::core_state()))){throw new RuntimeException('Core or database changed after backup. Create a fresh core backup.');}return $m;
    }
    public static function prepare($c,$tool,$a) {
        MoeVibe_Recovery::ready();
        if($tool==='create_backup'){
            if($a['kind']==='core'){MoeVibe_Management::cap('update_core');return self::core_state();}
            if($a['kind']==='content'){if(empty($a['ids'])){throw new InvalidArgumentException('Choose content IDs.');}return array('kind'=>'content','posts'=>self::content_state($c,$a['ids']));}
            if(empty($a['slug'])){throw new InvalidArgumentException('Choose a package slug.');}$root=self::package_root($a['kind'],$a['slug']);$files=self::files($root);return array('kind'=>$a['kind'],'slug'=>$a['slug'],'files'=>self::hashes($files));
        }
        if($tool==='restore_backup'){
            $d=self::load($c,$a['backup_id']);$m=$d['manifest'];
            // revision is the immutable backup manifest. Current targets are bound separately.
            if($m['kind']==='content'){
                foreach($d['payload']['posts']as $post){
                    $p=MoeVibe_Content::post($c,$post['id'],'edit_post');MoeVibe_Management::scope($c,$p->post_status==='publish'?'content:write:published':'content:write:drafts');
                    if($post['status']==='publish'){MoeVibe_Management::scope($c,'content:publish');MoeVibe_Management::cap(get_post_type_object($p->post_type)->cap->publish_posts);}
                    if((int)$p->post_author!==$post['author']){MoeVibe_Management::cap(get_post_type_object($p->post_type)->cap->edit_others_posts);MoeVibe_Management::limit($c,'authors',$post['author']);if(!get_userdata($post['author'])){throw new RuntimeException('Original author is unavailable.');}}
                    MoeVibe_Content::safe_content($post['content'],$p);
                    foreach($post['terms']as $tax=>$ids){MoeVibe_Site::taxonomy($tax,'assign_terms');foreach($ids as $id){if(!term_exists($id,$tax)){throw new RuntimeException('Original term is unavailable.');}}}
                    if($post['featured_media']){MoeVibe_Media::attachment($c,$post['featured_media']);}
                }
            }elseif(in_array($m['kind'],array('plugin','theme'),true)){
                MoeVibe_Management::cap($m['kind']==='plugin'?'update_plugins':'update_themes');self::package_root($m['kind'],$m['slug'],true);
                if(defined('DISALLOW_FILE_MODS')&&DISALLOW_FILE_MODS){throw new RuntimeException('WordPress file modifications are disabled.');}
            }elseif($m['kind']==='media'){MoeVibe_Media::prepare($c,'delete_media',array('id'=>$m['media_id']));}
            else{throw new RuntimeException('This backup type requires the owner recovery entry.');}
            return $m;
        }
        throw new InvalidArgumentException('Unknown backup action.');
    }
    public static function guard($c,$tool,$a,$state) {
        if($tool!=='restore_backup'){return null;}$d=self::load($c,$a['backup_id']);$m=$d['manifest'];
        if($m['kind']==='content'){return array('current'=>self::content_state($c,$m['post_ids']),'restore'=>$d['payload']['posts']);}
        if($m['kind']==='media'){return array('current'=>MoeVibe_Media::model($c,$m['media_id']),'restore_sha256'=>$m['file_sha256']);}
        $root=self::package_root($m['kind'],$m['slug'],true);
        return array('current_files'=>is_dir($root)?self::hashes(self::files($root)):array(),'restore_files'=>$m['files'],'database_effects_reverted'=>false);
    }
    private static function restore_files($root,$files) {
        foreach($files as $name=>$value){self::file_path($root,$name);if(base64_decode($value,true)===false){throw new RuntimeException('Backup bytes are corrupt.');}}
        $current=self::files($root);$before=array();$after=array();
        foreach(array_unique(array_merge(array_keys($current),array_keys($files)))as $name){$before[$name]=isset($current[$name])?base64_decode($current[$name],true):null;$after[$name]=isset($files[$name])?hash('sha256',base64_decode($files[$name],true)):null;}
        $recovery=MoeVibe_Recovery::stage(array('root'=>$root),$before,$after,MoeVibe_Store::id());
        foreach($files as $name=>$value){$path=self::file_path($root,$name);if(!wp_mkdir_p(dirname($path))){throw new RuntimeException('Restore directory failed.');}$bytes=base64_decode($value,true);$tmp=$path.'.restore-'.bin2hex(random_bytes(8)).'.tmp';if(file_put_contents($tmp,$bytes,LOCK_EX)!==strlen($bytes)||!rename($tmp,$path)){throw new RuntimeException('Restore write failed.');}if(function_exists('opcache_invalidate')){opcache_invalidate($path,true);}}
        foreach(array_diff(array_keys($current),array_keys($files))as $name){if(!unlink(self::file_path($root,$name))){throw new RuntimeException('Restore cleanup failed.');}}
        if(self::hashes(self::files($root))!==self::hashes($files)){throw new RuntimeException('Restore readback failed.');}
        MoeVibe_Recovery::finish($recovery,'deployed');
    }
    public static function run($c,$tool,$a) {
        if($tool==='read_backup'){$d=self::load($c,$a['backup_id']);return MoeVibe_Management::versioned($d['manifest']);}
        $state=self::prepare($c,$tool,$a);
        if($tool==='create_backup'){
            if($a['kind']==='content'){$id=self::content($c,$a['ids']);}
            elseif($a['kind']==='core'){
                $file_manifest=self::file_manifest(untrailingslashit(ABSPATH),true);$database=self::database(true);$state=array('version'=>get_bloginfo('version'),'db_version'=>(int)get_option('db_version'),'files'=>array_map(fn($f)=>$f['sha256'],$file_manifest),'database_digest'=>MoeVibe_Database_Snapshot::digest($database));
                $files=self::core_file_records($file_manifest);
                global $wpdb;
                $owner=array('wordpress_root'=>untrailingslashit(ABSPATH),'content_root'=>WP_CONTENT_DIR,'host'=>DB_HOST,'user'=>DB_USER,'password'=>DB_PASSWORD,'database'=>DB_NAME,'prefix'=>$wpdb->prefix);
                $id=self::save($c,'core',array('files'=>$files,'database'=>$database,'owner_recovery'=>$owner),array('version'=>$state['version'],'files'=>$state['files'],'database_included'=>true,'database_ai_restore'=>false,'state_digest'=>MoeVibe_Management::revision($state),'recovery'=>'Independent owner recovery; authorization records and current MoeVibe options preserved, AI connections revoked during database restoration.'));
            }
            else{$files=self::files(self::package_root($a['kind'],$a['slug']));$id=self::save($c,$a['kind'],array('files'=>$files),array('slug'=>$a['slug'],'files'=>self::hashes($files),'database_included'=>false));}
            return MoeVibe_Management::versioned(self::load($c,$id)['manifest']);
        }
        $d=self::load($c,$a['backup_id']);$m=$d['manifest'];
        if($m['kind']==='content'){
            $safety=self::content($c,$m['post_ids']);
            foreach($d['payload']['posts']as $post){
                $data=array('ID'=>$post['id'],'post_title'=>$post['title'],'post_content'=>$post['content'],'post_excerpt'=>$post['excerpt'],'post_status'=>$post['status'],'post_author'=>$post['author']);MoeVibe_Management::result(wp_update_post(wp_slash($data),true));
                foreach($post['terms']as $taxonomy=>$ids){MoeVibe_Site::taxonomy($taxonomy,'assign_terms');MoeVibe_Management::result(wp_set_object_terms($post['id'],$ids,$taxonomy,false));}
                if($post['featured_media']){MoeVibe_Media::attachment($c,$post['featured_media']);set_post_thumbnail($post['id'],$post['featured_media']);}else{delete_post_thumbnail($post['id']);}
            }
        }elseif($m['kind']==='media'){
            $safety=self::media($c,$m['media_id']);$path=MoeVibe_Media::file($m['media_id']);$bytes=base64_decode($d['payload']['bytes'],true);if(file_put_contents($path,$bytes,LOCK_EX)!==strlen($bytes)){throw new RuntimeException('Media restore failed.');}
            require_once ABSPATH.'wp-admin/includes/image.php';wp_update_attachment_metadata($m['media_id'],wp_generate_attachment_metadata($m['media_id'],$path));
        }else{
            $root=self::package_root($m['kind'],$m['slug'],true);$current=is_dir($root)?self::files($root):array();$safety=self::save($c,$m['kind'],array('files'=>$current),array('slug'=>$m['slug'],'files'=>self::hashes($current),'database_included'=>false));
            if(!is_dir($root)&&!wp_mkdir_p($root)){throw new RuntimeException('Restore package directory could not be created.');}
            self::restore_files($root,$d['payload']['files']);wp_clean_plugins_cache(false);wp_clean_themes_cache(false);
        }
        return array('restored_backup'=>$a['backup_id'],'pre_restore_backup'=>$safety,'database_effects_reverted'=>false);
    }
}
