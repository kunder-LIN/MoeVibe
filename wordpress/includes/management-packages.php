<?php
if (!defined('ABSPATH')) { exit; }

final class MoeVibe_Packages {
    public static function available($scope) { return !is_multisite(); }
    public static function action_available($tool) {
        if($tool==='read_package_state'){return true;}
        if((defined('DISALLOW_FILE_MODS')&&DISALLOW_FILE_MODS)){return false;}
        if(preg_match('/^(prepare|install|update|delete)_/',$tool)){try{MoeVibe_Recovery::ready();}catch(Throwable $e){return false;}}
        return true;
    }
    private static function api() { require_once ABSPATH.'wp-admin/includes/plugin.php';require_once ABSPATH.'wp-admin/includes/file.php';require_once ABSPATH.'wp-admin/includes/class-wp-upgrader.php'; }
    private static function slug($slug) { if(!preg_match('/^[a-z0-9][a-z0-9-]{0,99}$/D',$slug)){throw new InvalidArgumentException('Use a WordPress.org package slug.');}return $slug; }
    public static function protect($slug) {
        if(preg_match('/moevibe|moeart|wordfence|sucuri|ithemes|solid-security|login|two-factor|2fa|backup|updraft|vaultpress|jetpack/i',$slug)){throw new RuntimeException('Manage authorization, security, login and backup packages in the owner interface.');}
        $protected=(array)get_option('moevibe_protected_plugins',array());if(in_array($slug,$protected,true)){throw new RuntimeException('Owner has protected this package.');}
    }
    public static function state($kind,$slug) {
        self::api();$slug=self::slug($slug);$root=MoeVibe_Backup::package_root($kind,$slug);$files=MoeVibe_Backup::files($root);$hashes=array();foreach($files as $path=>$data){$hashes[$path]=hash('sha256',base64_decode($data,true));}
        if($kind==='plugin'){
            $entries=array();foreach(get_plugins('/'.$slug)as $file=>$meta){$id=$slug.'/'.$file;$entries[]=array('file'=>$id,'version'=>$meta['Version'],'active'=>is_plugin_active($id),'requires_php'=>$meta['RequiresPHP']??'','requires_wp'=>$meta['RequiresWP']??'','requires_plugins'=>$meta['RequiresPlugins']??'');}
            return array('kind'=>$kind,'slug'=>$slug,'entries'=>$entries,'files'=>$hashes);
        }
        $theme=wp_get_theme($slug);return array('kind'=>$kind,'slug'=>$slug,'version'=>$theme->get('Version'),'active'=>$slug===get_stylesheet(),'active_parent'=>$slug===get_template(),'parent'=>$theme->get('Template'),'files'=>$hashes);
    }
    private static function read_url($url,$max=2097152) {
        $u=wp_parse_url($url);if(($u['scheme']??'')!=='https'||!in_array($u['host']??'',array('api.wordpress.org','downloads.wordpress.org','wordpress.org'),true)||isset($u['user'])||isset($u['pass'])||isset($u['fragment'])){throw new RuntimeException('Package source is not a registered official upstream.');}
        $r=wp_remote_get($url,array('timeout'=>30,'redirection'=>0,'sslverify'=>true,'limit_response_size'=>$max+1,'cookies'=>array()));
        if(is_wp_error($r)||wp_remote_retrieve_response_code($r)!==200||strlen(wp_remote_retrieve_body($r))>$max){throw new RuntimeException('Official package request failed or exceeded its limit.');}return wp_remote_retrieve_body($r);
    }
    private static function inspect_zip($bytes,$root) {
        if(!class_exists('ZipArchive')){throw new RuntimeException('PHP ZIP extension required.');}
        $temp=wp_tempnam('moevibe-package.zip');if(!$temp||file_put_contents($temp,$bytes)!==strlen($bytes)){throw new RuntimeException('Could not stage package for inspection.');}
        $zip=new ZipArchive();$files=array();$total=0;$case=array();
        try{
            if($zip->open($temp)!==true){throw new RuntimeException('Invalid ZIP.');}
            if($zip->numFiles>15000){throw new RuntimeException('Too many ZIP entries.');}
            for($i=0;$i<$zip->numFiles;$i++){
                $stat=$zip->statIndex($i);$name=$stat['name'];
                if(!str_starts_with($name,$root.'/')||str_contains($name,'\\')||str_contains($name,':')||preg_match('~(?:^|/)\.\.?(/|$)|[\x00-\x1f]~',$name)||strlen($name)>350){throw new RuntimeException('Unsafe ZIP path or unexpected package root.');}
                $zip->getExternalAttributesIndex($i,$opsys,$attr);if((($attr>>16)&0170000)===0120000){throw new RuntimeException('Symlink ZIP entry rejected.');}
                if(str_ends_with($name,'/')){continue;}$fold=strtolower($name);if(isset($case[$fold])){throw new RuntimeException('Duplicate or case-conflicting ZIP path.');}$case[$fold]=true;
                $total+=$stat['size'];if($total>MoeVibe_Backup::MAX_BYTES||$stat['size']>16777216){throw new RuntimeException('Expanded package exceeds supported size.');}
                $value=$zip->getFromIndex($i);if($value===false||strlen($value)!==$stat['size']){throw new RuntimeException('ZIP content verification failed.');}$files[substr($name,strlen($root)+1)]=array('sha256'=>hash('sha256',$value),'bytes'=>strlen($value));
            }
            if(!$files){throw new RuntimeException('Empty package.');}ksort($files);return $files;
        }finally{$zip->close();@unlink($temp);}
    }
    private static function prepare_package($c,$kind,$a) {
        self::api();MoeVibe_Recovery::ready();$slug=$kind==='core'?'wordpress':self::slug($a['slug']);$version=$a['version'];
        if(!preg_match('/^\d+(?:\.\d+){1,3}$/D',$version)){throw new InvalidArgumentException('Use an exact stable numeric version.');}
        if($kind==='core'){
            $meta=json_decode(self::read_url('https://api.wordpress.org/core/version-check/1.7/?version='.rawurlencode(get_bloginfo('version')).'&locale=en_US'),true,32,JSON_THROW_ON_ERROR);$offer=null;
            foreach($meta['offers']??array()as $v){if(($v['version']??'')===$version&&($v['response']??'')==='upgrade'){$offer=$v;break;}}
            if(!$offer){throw new RuntimeException('The selected core release is not offered by the official updater.');}$url='https://downloads.wordpress.org/release/wordpress-'.$version.'.zip';$compat=array('requires_php'=>$offer['php_version']??'','requires_mysql'=>$offer['mysql_version']??'');
        }else{
            $urlInfo='https://api.wordpress.org/'.($kind==='plugin'?'plugins':'themes').'/info/1.2/?action='.($kind==='plugin'?'plugin_information':'theme_information').'&request[slug]='.rawurlencode($slug);
            $meta=json_decode(self::read_url($urlInfo),true,32,JSON_THROW_ON_ERROR);
            if(($meta['slug']??'')!==$slug||($meta['version']??'')!==$version){throw new RuntimeException('This tool installs the explicit current stable release offered by WordPress.org; older releases use a verified backup.');}
            $url='https://downloads.wordpress.org/'.($kind==='plugin'?'plugin':'theme').'/'.$slug.'.'.$version.'.zip';$compat=array('requires_php'=>$meta['requires_php']??'','requires_wp'=>$meta['requires']??'');
        }
        if($compat['requires_php']!==''&&version_compare(PHP_VERSION,$compat['requires_php'],'<')){throw new RuntimeException('This package requires a newer PHP version.');}
        if(!empty($compat['requires_wp'])&&version_compare(get_bloginfo('version'),$compat['requires_wp'],'<')){throw new RuntimeException('This package requires a newer WordPress version.');}
        $bytes=self::read_url($url,67108864);$files=self::inspect_zip($bytes,$slug);$id=MoeVibe_Store::id();$digest=hash('sha256',$bytes);
        $manifest=array('package_id'=>$id,'kind'=>$kind,'slug'=>$slug,'version'=>$version,'sha256'=>$digest,'bytes'=>strlen($bytes),'files'=>$files,'source'=>$url,'compatibility'=>$compat,'prepared_at'=>gmdate('c'));
        MoeVibe_Artifacts::put('package',$id,array('manifest'=>$manifest),array('connection_id'=>$c['id'],'owner_id'=>$c['owner_id'],'expires_at'=>time()+DAY_IN_SECONDS),array('status'=>'package','bytes'=>base64_encode($bytes),'manifest'=>$manifest));
        return MoeVibe_Management::versioned($manifest);
    }
    private static function package($c,$id) {
        return MoeVibe_Store::lock(function()use($c,$id){
        $r=MoeVibe_Store::get('package',$id);if(!MoeVibe_Store::active($r)||$r['connection_id']!==$c['id']){throw new RuntimeException('Prepared package is unavailable or expired.');}
        MoeVibe_Recovery::ready();$d=moevibe_recovery_read($id);$bytes=base64_decode($d['bytes'],true);
        if(($d['status']??'')!=='package'||$bytes===false||!hash_equals($r['data']['manifest']['sha256'],hash('sha256',$bytes))){throw new RuntimeException('Prepared package integrity failed.');}return $d;
        },'artifact-store');
    }
    private static function core_update($c,$id) {
        $r=MoeVibe_Store::get('core-update',$id);if(!$r||$r['connection_id']!==$c['id']){throw new RuntimeException('Core update record unavailable.');}
        return array('update_id'=>$r['id'],'stage'=>$r['status'],'target_version'=>$r['data']['target_version'],'loaded_version'=>get_bloginfo('version'),'db_version'=>(int)get_option('db_version'),'backup_id'=>$r['data']['backup_id']);
    }
    public static function prepare($c,$tool,$a) {
        self::api();
        if((defined('DISALLOW_FILE_MODS')&&DISALLOW_FILE_MODS)||get_filesystem_method(array(),WP_CONTENT_DIR)!=='direct'){throw new RuntimeException('This operation needs WordPress direct filesystem access and enabled file modifications.');}
        if($tool==='finish_core_update'){$state=self::core_update($c,$a['update_id']);if($state['stage']!=='files-updated'||$state['target_version']!==$state['loaded_version']){throw new RuntimeException('The approved new core must load before database upgrade.');}return $state;}
        if(preg_match('/^(install|update)_(plugin|theme|core)$/D',$tool,$m)){
            $package=self::package($c,$a['package_id']);$p=$package['manifest'];if($p['kind']!==$m[2]){throw new RuntimeException('Package type mismatch.');}self::protect($p['slug']);
            if($m[2]==='core'){MoeVibe_Backup::require_core($c,$a['backup_id']);return $p;}
            $base=$m[2]==='plugin'?WP_PLUGIN_DIR:get_theme_root($p['slug']);$exists=is_dir($base.'/'.$p['slug']);
            if($m[1]==='install'&&$exists){throw new RuntimeException('Install cannot overwrite an existing package.');}
            if($m[1]==='update'){
                foreach(MoeVibe_Store::rows('deployment',1000)as $deployment){if($deployment['status']!=='deployed'){continue;}$change=MoeVibe_Store::open($deployment['data']['sealed']);if(($change['target']??'')===$m[2].':'.$p['slug']){throw new RuntimeException('This package has a deployed code patch. Roll it back or rebase it before an upstream update.');}}
                if(!$exists||empty($a['backup_id'])){throw new RuntimeException('Update requires the existing package and a fresh backup.');}
                $state=self::state($m[2],$p['slug']);MoeVibe_Backup::require_package($c,$a['backup_id'],$m[2],$p['slug'],$state['files']);
                $installed=$m[2]==='theme'?$state['version']:($state['entries'][0]['version']??'');if($installed===''||version_compare($p['version'],$installed,'<=')){throw new RuntimeException('Update must increase the installed version.');}
            }return $p;
        }
        if(in_array($tool,array('activate_plugin','deactivate_plugin'),true)){
            $plugin=$a['plugin'];if(validate_file($plugin)!==0||!array_key_exists($plugin,get_plugins())){throw new RuntimeException('Installed plugin entry is unavailable.');}
            $slug=dirname($plugin);self::protect($slug);$state=self::state('plugin',$slug);MoeVibe_Management::cap('activate_plugin',$plugin);
            if($tool==='activate_plugin'){MoeVibe_Management::result(validate_plugin_requirements($plugin));if(class_exists('WP_Plugin_Dependencies')&&WP_Plugin_Dependencies::has_unmet_dependencies($plugin)){throw new RuntimeException('Activate required dependencies first.');}}
            else{if(class_exists('WP_Plugin_Dependencies')&&WP_Plugin_Dependencies::has_active_dependents($plugin)){throw new RuntimeException('Other active plugins depend on this plugin.');}}return $state;
        }
        if(preg_match('/^delete_(plugin|theme)$/D',$tool,$m)){
            $slug=self::slug($a['slug']);self::protect($slug);$state=self::state($m[1],$slug);MoeVibe_Backup::require_package($c,$a['backup_id'],$m[1],$slug,$state['files']);
            if($m[1]==='plugin'){foreach($state['entries']as $entry){if($entry['active']){throw new RuntimeException('Deactivate the plugin before removing it.');}}}
            else{if($state['active']||$state['active_parent']){throw new RuntimeException('Active and parent themes cannot be deleted.');}foreach(wp_get_themes()as $theme){if($theme->get('Template')===$slug){throw new RuntimeException('An installed child theme depends on this parent.');}}}return $state;
        }
        if($tool==='switch_theme'){$state=self::state('theme',$a['slug']);$theme=wp_get_theme($a['slug']);if($theme->errors()){throw new RuntimeException('Theme has validation errors.');}return $state;}
        throw new InvalidArgumentException('Unknown package action.');
    }
    public static function guard($c,$tool,$a,$state) {
        if(preg_match('/^update_(plugin|theme)$/D',$tool,$m)){return self::state($m[1],$state['slug']);}
        if($tool==='update_core'){return MoeVibe_Backup::core_state();}
        if($tool==='switch_theme'){return array('previous_theme'=>get_stylesheet(),'template'=>get_template(),'menus'=>get_nav_menu_locations(),'widgets'=>wp_get_sidebars_widgets());}
        if($tool==='delete_plugin'){return array('uninstall_hooks'=>'Removing a plugin can execute its uninstall code and delete database data. The file backup does not reverse that database effect.');}
        return null;
    }
    public static function run($c,$tool,$a) {
        self::api();
        if($tool==='read_core_update'){return MoeVibe_Management::versioned(self::core_update($c,$a['update_id']));}
        if($tool==='finish_core_update'){
            self::prepare($c,$tool,$a);global $wp_db_version;require_once ABSPATH.'wp-admin/includes/upgrade.php';wp_upgrade();
            if((int)get_option('db_version')!==(int)$wp_db_version){throw new RuntimeException('Core database upgrade readback differs.');}
            MoeVibe_Store::update('core-update',$a['update_id'],array('status'=>'completed'));return MoeVibe_Management::versioned(self::core_update($c,$a['update_id']));
        }
        if(preg_match('/^prepare_(plugin|theme|core)_package$/D',$tool,$m)){return self::prepare_package($c,$m[1],$a);}
        if($tool==='read_package_state'){if($a['kind']==='theme'){MoeVibe_Management::scope($c,'themes:read');}return MoeVibe_Management::versioned(self::state($a['kind'],$a['slug']));}
        $before=self::prepare($c,$tool,$a);
        if($tool==='activate_plugin'){
            ob_start();try{$r=activate_plugin($a['plugin'],'',false,false);}finally{ob_end_clean();}MoeVibe_Management::result($r);if(!is_plugin_active($a['plugin'])){throw new RuntimeException('Plugin activation not confirmed.');}return MoeVibe_Management::versioned(self::state('plugin',dirname($a['plugin'])));
        }
        if($tool==='deactivate_plugin'){deactivate_plugins($a['plugin'],false,false);if(is_plugin_active($a['plugin'])){throw new RuntimeException('Plugin deactivation not confirmed.');}return MoeVibe_Management::versioned(self::state('plugin',dirname($a['plugin'])));}
        if($tool==='delete_plugin'){
            $entries=array_column($before['entries'],'file');if(!$entries){throw new RuntimeException('Plugin entry unavailable.');}MoeVibe_Management::result(delete_plugins($entries));if(is_dir(WP_PLUGIN_DIR.'/'.$a['slug'])){throw new RuntimeException('Plugin removal not confirmed.');}return array('deleted'=>$a['slug'],'uninstall_hooks_executed'=>true,'file_backup_id'=>$a['backup_id']);
        }
        if($tool==='delete_theme'){MoeVibe_Management::result(delete_theme($a['slug']));if(wp_get_theme($a['slug'])->exists()){throw new RuntimeException('Theme deletion not confirmed.');}return array('deleted'=>$a['slug'],'file_backup_id'=>$a['backup_id']);}
        if($tool==='switch_theme'){$old=get_stylesheet();switch_theme($a['slug']);if(get_stylesheet()!==$a['slug']){throw new RuntimeException('Theme switch readback failed.');}return array('theme'=>$a['slug'],'previous_theme'=>$old,'native_rollback_url'=>admin_url('themes.php'));}
        if(preg_match('/^(install|update)_(plugin|theme|core)$/D',$tool,$m)){
            $d=self::package($c,$a['package_id']);$manifest=$d['manifest'];$path=wp_tempnam('moevibe-install.zip');$bytes=base64_decode($d['bytes'],true);if(!$path||file_put_contents($path,$bytes)!==strlen($bytes)){throw new RuntimeException('Package staging failed.');}
            $skin=new Automatic_Upgrader_Skin();$upgrader=match($m[2]){'plugin'=>new Plugin_Upgrader($skin),'theme'=>new Theme_Upgrader($skin),'core'=>new Core_Upgrader($skin)};
            $filter=function($reply,$package)use($path,$manifest){if($package!==$manifest['source']){return new WP_Error('moevibe_source','Unexpected package URL.');}return $path;};
            add_filter('upgrader_pre_download',$filter,10,2);ob_start();
            try{
                if($m[2]==='core'){$offer=(object)array('response'=>'upgrade','current'=>$manifest['version'],'version'=>$manifest['version'],'locale'=>'en_US','php_version'=>$manifest['compatibility']['requires_php'],'mysql_version'=>$manifest['compatibility']['requires_mysql'],'packages'=>(object)array('full'=>$manifest['source'],'partial'=>false,'new_bundled'=>false,'no_content'=>false,'rollback'=>false));$r=$upgrader->upgrade($offer,array('pre_check_md5'=>false,'attempt_rollback'=>false));}
                elseif($m[1]==='install'){$r=$upgrader->install($manifest['source'],array('overwrite_package'=>false));}
                else{
                    $kind=$m[2];$key=$kind==='plugin'?$before['slug'].'/'.array_key_first(get_plugins('/'.$before['slug'])):$before['slug'];$cacheKey=$kind==='plugin'?'update_plugins':'update_themes';$cache=get_site_transient($cacheKey);$saved=$cache;$cache=is_object($cache)?clone $cache:(object)array();$cache->response=is_array($cache->response??null)?$cache->response:array();$entry=array('new_version'=>$manifest['version'],'package'=>$manifest['source'],'slug'=>$manifest['slug']);$cache->response[$key]=$kind==='plugin'?(object)$entry:$entry;set_site_transient($cacheKey,$cache);
                    try{$r=$upgrader->upgrade($key,array('clear_update_cache'=>false));}finally{if($saved!==false){set_site_transient($cacheKey,$saved);}else{delete_site_transient($cacheKey);}}
                }
            }finally{ob_end_clean();remove_filter('upgrader_pre_download',$filter,10);if(is_file($path)){unlink($path);}}
            MoeVibe_Management::result($r);if(!$r){throw new RuntimeException('Package operation not confirmed.');}
            wp_clean_plugins_cache(false);wp_clean_themes_cache(false);
            if($m[2]==='core'){$id=MoeVibe_Store::id();MoeVibe_Store::put('core-update',$id,array('target_version'=>$manifest['version'],'backup_id'=>$a['backup_id']),array('status'=>'files-updated','connection_id'=>$c['id'],'owner_id'=>$c['owner_id']));return array('update_id'=>$id,'version'=>$r,'stage'=>'files-updated','backup_id'=>$a['backup_id'],'database_upgrade_url'=>admin_url('upgrade.php'),'database_upgrade_completed'=>false,'next'=>'Read this update in a new request, then propose finish_core_update.');}
            $installed=self::state($m[2],$manifest['slug']);$version=$m[2]==='theme'?$installed['version']:($installed['entries'][0]['version']??'');
            if($version!==$manifest['version']){throw new RuntimeException('Installed package version differs from the approved release.');}
            return array('package'=>MoeVibe_Management::versioned($installed),'installed_version'=>$version,'activated_by_operation'=>false);
        }
        throw new InvalidArgumentException('Unknown package action.');
    }
}
