<?php
if (!defined('ABSPATH')) { exit; }

/** Shared, recoverable installation for local uploads and owner-selected releases. */
final class MoeVibe_Plugin_Update {
    const MAX_ZIP=16777216;
    const CHUNK=98304;
    public static function available($scope) { return !is_multisite(); }
    public static function action_available($tool) {
        if((defined('DISALLOW_FILE_MODS')&&DISALLOW_FILE_MODS)||(defined('DISALLOW_FILE_EDIT')&&DISALLOW_FILE_EDIT)||!class_exists('ZipArchive')){return false;}
        try{MoeVibe_Recovery::ready();return true;}catch(Throwable $e){return false;}
    }
    private static function api() { require_once ABSPATH.'wp-admin/includes/plugin.php';require_once ABSPATH.'wp-admin/includes/file.php'; }
    private static function target($c,$plugin,$owner_release=false) {
        self::api();
        if(!preg_match('~^([a-zA-Z0-9][a-zA-Z0-9_-]{0,99})/([a-zA-Z0-9_.-]+\.php)$~D',$plugin,$m)||str_contains($plugin,'..')){throw new InvalidArgumentException('Choose the installed plugin directory and main PHP file.');}
        $slug=$m[1];$bridge=$plugin===basename(dirname(__DIR__)).'/moeart-site-bridge.php';
        if(in_array($slug,(array)get_option('moevibe_protected_plugins',array()),true)){throw new RuntimeException('The owner has protected this plugin from changes.');}
        if($bridge&&!$owner_release){MoeVibe_Management::scope($c,'bridge:update');}
        elseif($owner_release){if(!$bridge){throw new RuntimeException('Release updates only replace MoeVibe.');}}
        else{MoeVibe_Packages::protect($slug);}
        $base=realpath(WP_PLUGIN_DIR);$root=$base.'/'.$slug;
        if(!$base||is_link(WP_PLUGIN_DIR)||is_link($root)||!is_dir($root)||!isset(get_plugins()[$plugin])){throw new RuntimeException('Installed plugin is missing or linked.');}
        MoeVibe_Management::cap('update_plugins');
        return array('root'=>$root,'slug'=>$slug,'plugin'=>$plugin,'bridge'=>$bridge);
    }
    private static function transfer($c,$id) {
        $r=MoeVibe_Store::get('plugin-transfer',$id);
        if(!MoeVibe_Store::active($r)||$r['connection_id']!==$c['id']){throw new RuntimeException('Package upload expired or belongs to another connection.');}
        self::target($c,$r['data']['plugin']);return $r;
    }
    private static function transfer_model($r) {
        return array('upload_id'=>$r['id'],'plugin'=>$r['data']['plugin'],'bytes'=>$r['data']['bytes'],'sha256'=>$r['data']['sha256'],'received_bytes'=>$r['data']['received'],'chunk_bytes'=>self::CHUNK);
    }
    private static function bytes($c,$r) {
        $d=$r['data'];if($d['bytes']!==$d['received']){throw new RuntimeException('Package upload is incomplete.');}
        MoeVibe_Limits::memory($d['bytes']*8+33554432);$bytes='';
        foreach($d['chunks']as $id){$part=MoeVibe_Store::get('plugin-chunk',$id);if(!MoeVibe_Store::active($part)||$part['connection_id']!==$c['id']){throw new RuntimeException('Package chunk unavailable.');}$raw=base64_decode(MoeVibe_Store::open($part['data']['sealed'])['bytes'],true);if($raw===false){throw new RuntimeException('Package chunk is corrupt.');}$bytes.=$raw;}
        if(strlen($bytes)!==$d['bytes']||!hash_equals($d['sha256'],hash('sha256',$bytes))){throw new RuntimeException('Package checksum differs.');}return $bytes;
    }
    private static function consume($r) {
        foreach($r['data']['chunks']as $id){MoeVibe_Store::update('plugin-chunk',$id,array('status'=>'consumed','data'=>array(),'expires_at'=>time()));}
        MoeVibe_Store::update('plugin-transfer',$r['id'],array('status'=>'consumed','data'=>array(),'expires_at'=>time()));
    }
    /** Inspection never extracts or executes uploaded PHP. */
    private static function inspect($bytes,$target,$contents=false) {
        $temp=wp_tempnam('moevibe-upload.zip');$zip=new ZipArchive();$opened=false;
        if(!$temp||file_put_contents($temp,$bytes)!==strlen($bytes)){throw new RuntimeException('Could not inspect ZIP.');}
        try{
            if($zip->open($temp)!==true){throw new RuntimeException('Invalid ZIP.');}$opened=true;
            if($zip->numFiles>15000){throw new RuntimeException('Too many ZIP entries.');}
            $files=array();$values=array();$folded=array();$total=0;$header='';
            for($i=0;$i<$zip->numFiles;$i++){
                $stat=$zip->statIndex($i);$name=$stat['name'];$prefix=$target['slug'].'/';
                if(!str_starts_with($name,$prefix)){throw new RuntimeException('ZIP must contain exactly the selected plugin directory.');}
                $relative=substr($name,strlen($prefix));if($relative===''){continue;}
                moevibe_recovery_path($target['root'],rtrim($relative,'/'));
                $zip->getExternalAttributesIndex($i,$os,$attr);if((($attr>>16)&0170000)===0120000){throw new RuntimeException('Linked ZIP entries are forbidden.');}
                $key=strtolower(rtrim($relative,'/'));if(isset($folded[$key])){throw new RuntimeException('Duplicate or case-conflicting ZIP paths.');}$folded[$key]=true;
                if(str_ends_with($relative,'/')){continue;}
                $total+=$stat['size'];if($total>67108864||$stat['size']>16777216){throw new RuntimeException('Expanded package exceeds 64 MiB or 16 MiB per file.');}
                if($contents){MoeVibe_Limits::memory($total*4+33554432);}
                $value=$zip->getFromIndex($i);if($value===false||strlen($value)!==$stat['size']){throw new RuntimeException('ZIP file integrity failed.');}
                if(str_ends_with(strtolower($relative),'.php')){token_get_all($value,TOKEN_PARSE);}
                $files[$relative]=array('sha256'=>hash('sha256',$value),'bytes'=>strlen($value));if($contents){$values[$relative]=$value;}
                if($name===$target['plugin']){$header=substr($value,0,8192);}
            }
            if(!$files||$header===''){throw new RuntimeException('ZIP is missing the selected plugin entry.');}
            $zip->close();$opened=false;
            // Use the same bounded header parser as WordPress, without including the PHP.
            if(file_put_contents($temp,$header)!==strlen($header)){throw new RuntimeException('Plugin header inspection failed.');}
            $meta=get_file_data($temp,array('name'=>'Plugin Name','version'=>'Version','requires_php'=>'Requires PHP','requires_wp'=>'Requires at least'));
            if($meta['name']===''||!preg_match('/^[0-9]+(?:\.[0-9]+){1,3}(?:[-.][a-zA-Z0-9.-]+)?$/D',$meta['version'])){throw new RuntimeException('Plugin name and explicit version are required.');}
            if(($meta['requires_php']!==''&&version_compare(PHP_VERSION,$meta['requires_php'],'<'))||($meta['requires_wp']!==''&&version_compare(get_bloginfo('version'),$meta['requires_wp'],'<'))){throw new RuntimeException('Package requires a newer PHP or WordPress version.');}
            ksort($files);ksort($values);return array('files'=>$files,'metadata'=>$meta,'contents'=>$values);
        }finally{if($opened){$zip->close();}@unlink($temp);}
    }
    private static function package($c,$id) {
        $r=MoeVibe_Store::get('package',$id);
        if(!MoeVibe_Store::active($r)||$r['connection_id']!==$c['id']||($r['data']['manifest']['source']??'')!=='codex-local-upload'){throw new RuntimeException('Uploaded package is unavailable.');}
        $d=moevibe_recovery_read($id);$bytes=base64_decode($d['bytes']??'',true);
        if(($d['status']??'')!=='package'||$bytes===false||!hash_equals($r['data']['manifest']['sha256'],hash('sha256',$bytes))){throw new RuntimeException('Stored ZIP checksum failed.');}
        self::target($c,$r['data']['manifest']['plugin']);return array('manifest'=>$r['data']['manifest'],'bytes'=>$bytes);
    }
    private static function installed($target) {
        wp_clean_plugins_cache(false);$p=get_plugins()[$target['plugin']]??null;if(!$p){throw new RuntimeException('Installed entry disappeared.');}
        $files=MoeVibe_Backup::file_manifest($target['root']);foreach($files as $name=>$unused){moevibe_recovery_path($target['root'],$name);}
        return array('plugin'=>$target['plugin'],'version'=>$p['Version'],'active'=>is_plugin_active($target['plugin']),'files'=>$files);
    }
    public static function prepare($c,$tool,$a) {
        if(!self::action_available($tool)){throw new RuntimeException('Private recovery and WordPress file changes must be available.');}
        if($tool==='begin_plugin_package_upload'){
            self::target($c,$a['plugin']);
            if($a['bytes']>self::MAX_ZIP){throw new RuntimeException('ZIP exceeds 16 MiB.');}
            global $wpdb;$total=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE kind='plugin-transfer' AND status='active' AND expires_at>%d",MoeVibe_Store::table(),time()));
            $own=count(MoeVibe_Store::find('plugin-transfer',array('connection_id'=>$c['id'],'status'=>'active','live'=>true),4));
            if($total>=12||$own>=2){throw new RuntimeException('Finish or cancel an existing package upload.');}
            return array('plugin'=>$a['plugin'],'bytes'=>$a['bytes'],'sha256'=>$a['sha256']);
        }
        if(in_array($tool,array('append_plugin_package_upload','finish_plugin_package_upload','cancel_plugin_package_upload'),true)){
            $r=self::transfer($c,$a['upload_id']);
            if($tool==='append_plugin_package_upload'){$bytes=base64_decode($a['data_base64'],true);if($bytes===false||!strlen($bytes)||strlen($bytes)>self::CHUNK||!hash_equals($a['sha256'],hash('sha256',$bytes))||$a['offset']!==$r['data']['received']||$a['offset']+strlen($bytes)>$r['data']['bytes']){throw new RuntimeException('Chunk checksum or offset conflict; check the original operation.');}}
            return self::transfer_model($r);
        }
        $p=self::package($c,$a['package_id'])['manifest'];$target=self::target($c,$p['plugin']);
        if(($tool==='update_bridge_from_package')!==$target['bridge']){throw new RuntimeException('Use the separate explicit bridge update permission for MoeVibe itself.');}
        $installed=self::installed($target);
        if(version_compare($p['version'],$installed['version'],'<=')){throw new RuntimeException('Updates must increase the installed version.');}
        return $p;
    }
    public static function guard($c,$tool,$a,$state) {
        return in_array($tool,array('update_plugin_from_package','update_bridge_from_package'),true)?self::installed(self::target($c,$state['plugin'])):null;
    }
    private static function update($c,$tool,$a) {
        return MoeVibe_Store::lock(function()use($c,$tool,$a){
            $manifest=self::prepare($c,$tool,$a);$target=self::target($c,$manifest['plugin']);
            $package=self::package($c,$a['package_id']);
            return self::apply_package($c,$manifest,$target,$package['bytes'],fn()=>MoeVibe_Operations::assert_current($c,$tool));
        },'plugin-package-update');
    }
    /** No synthetic OAuth grant: the saved owner policy is checked again before writing. */
    public static function install_release($bytes,$release,$policy,$automatic) {
        return MoeVibe_Store::lock(function()use($bytes,$release,$policy,$automatic){
            $authorize=fn()=>MoeVibe_Updater::assert_policy($policy,$automatic);
            $authorize();
            if(!self::available('bridge:update')||!self::action_available('update_bridge_from_package')){throw new RuntimeException('Private recovery and file changes must be available.');}
            if(strlen($bytes)>self::MAX_ZIP||strlen($bytes)!==$release['bytes']||!hash_equals($release['sha256'],hash('sha256',$bytes))){throw new RuntimeException('Release checksum differs.');}
            $c=array('owner_id'=>$policy['owner_id'],'id'=>'');
            $target=self::target($c,basename(dirname(__DIR__)).'/moeart-site-bridge.php',true);
            $inspected=self::inspect($bytes,$target);
            if($inspected['metadata']['version']!==$release['version']||$inspected['metadata']['name']!=='MoeVibe'||version_compare($release['version'],self::installed($target)['version'],'<=')){throw new RuntimeException('Release identity or version does not match.');}
            $manifest=array('version'=>$release['version'],'sha256'=>$release['sha256'],'files'=>$inspected['files']);
            return self::apply_package($c,$manifest,$target,$bytes,$authorize,(bool)MoeVibe_Store::settings()['enabled']);
        },'plugin-package-update');
    }
    private static function apply_package($c,$manifest,$target,$bytes,callable $authorize,$require_ready=true) {
            $before=self::installed($target);
            $baseline=MoeVibe_Deployment_Health::check(null,$require_ready);if(!$baseline['passed']){throw new RuntimeException('Site health is not ready; no plugin file was changed.');}
            $authorize();
            if($before!==self::installed($target)){throw new RuntimeException('Installed plugin changed during preflight.');}
            $inspected=self::inspect($bytes,$target,true);
            if($inspected['files']!==$manifest['files']||$inspected['metadata']['version']!==$manifest['version']){throw new RuntimeException('Package manifest changed.');}
            $old=array();$after=array();$files=$inspected['contents'];
            MoeVibe_Limits::memory((array_sum(array_column($before['files'],'bytes'))+array_sum(array_column($manifest['files'],'bytes')))*8+33554432);
            foreach(array_unique(array_merge(array_keys($before['files']),array_keys($files)))as $name){$path=moevibe_recovery_path($target['root'],$name);$old[$name]=isset($before['files'][$name])?file_get_contents($path):null;$after[$name]=$manifest['files'][$name]['sha256']??null;if($old[$name]!==null&&hash('sha256',$old[$name])!==$before['files'][$name]['sha256']){throw new RuntimeException('Original file changed before backup.');}}
            $id=MoeVibe_Store::id();$maintenance=ABSPATH.'.maintenance';$marker="<?php \$upgrading = ".time()."; // moevibe-".$id."\n";
            if(file_exists($maintenance)){throw new RuntimeException('Another WordPress update is in progress.');}
            $authorize();
            MoeVibe_Recovery::stage($target,$old,$after,$id);
            $d=array('update_id'=>$id,'plugin'=>$target['plugin'],'from_version'=>$before['version'],'to_version'=>$manifest['version'],'sha256'=>$manifest['sha256'],'recovery_id'=>$id,'health'=>array('before'=>$baseline),'database_reverted'=>false);
            MoeVibe_Store::put('plugin-update',$id,$d,array('owner_id'=>$c['owner_id'],'connection_id'=>$c['id'],'status'=>'updating'));
            $status='recovery-required';$maintenance_owned=false;
            try{
                $handle=@fopen($maintenance,'x');if(!$handle){throw new RuntimeException('Another update acquired maintenance mode.');}
                try{$maintenance_owned=true;if(fwrite($handle,$marker)!==strlen($marker)){throw new RuntimeException('Could not enable maintenance.');}}finally{fclose($handle);}
                foreach($files as $name=>$value){$path=moevibe_recovery_path($target['root'],$name);if(!wp_mkdir_p(dirname($path))){throw new RuntimeException('Cannot create package directory.');}$tmp=$path.'.moevibe-'.bin2hex(random_bytes(8)).'.tmp';if(file_put_contents($tmp,$value,LOCK_EX)!==strlen($value)||!rename($tmp,$path)){@unlink($tmp);throw new RuntimeException('Package write interrupted.');}if(function_exists('opcache_invalidate')){opcache_invalidate($path,true);}}
                foreach(array_diff(array_keys($before['files']),array_keys($files))as $name){$path=moevibe_recovery_path($target['root'],$name);if(!unlink($path)){throw new RuntimeException('Old package file cleanup failed.');}if(function_exists('opcache_invalidate')){opcache_invalidate($path,true);}}
                MoeVibe_Recovery::finish($id,'deployed');
                if($maintenance_owned&&file_get_contents($maintenance)===$marker){unlink($maintenance);$maintenance_owned=false;}
                $d['health']['after']=MoeVibe_Deployment_Health::check($target['bridge']?$manifest['version']:null,$require_ready);$actual=self::installed($target);
                if(!$d['health']['after']['passed']||$actual['files']!==$manifest['files']||$actual['version']!==$manifest['version']||$actual['active']!==$before['active']){throw new RuntimeException('Updated plugin did not pass readback or health checks.');}
                $status='updated';
            }catch(Throwable $error){
                try{$journal=moevibe_recovery_read($id);if($journal['status']!=='rolled-back'){moevibe_recovery_restore($id);}wp_clean_plugins_cache(false);$status='rolled-back';}
                catch(Throwable $recovery_error){$status='recovery-required';}
            }finally{if($maintenance_owned&&is_file($maintenance)&&file_get_contents($maintenance)===$marker){unlink($maintenance);}}
            if($status!=='updated'){$d['health']['recovery']=MoeVibe_Deployment_Health::check(null,$require_ready);if(!$d['health']['recovery']['passed']){$status='recovery-required';}}
            $d['status']=$status;$d['outcome']=$status==='updated'?'succeeded':'failed';MoeVibe_Store::update('plugin-update',$id,array('status'=>$status,'data'=>$d));
            MoeVibe_Store::audit('plugin.update_'.$status,$c['id'],$id);return $d;
    }
    public static function run($c,$tool,$a) {
        if($tool==='read_plugin_package_upload'){return self::transfer_model(self::transfer($c,$a['upload_id']));}
        if($tool==='read_uploaded_plugin_package'){return MoeVibe_Management::versioned(self::package($c,$a['package_id'])['manifest']);}
        if($tool==='read_plugin_update'){$r=MoeVibe_Store::get('plugin-update',$a['update_id']);if(!$r||$r['connection_id']!==$c['id']){throw new RuntimeException('Update record unavailable.');}return $r['data']+array('status'=>$r['status']);}
        if(in_array($tool,array('update_plugin_from_package','update_bridge_from_package'),true)){return self::update($c,$tool,$a);}
        return MoeVibe_Store::lock(function()use($c,$tool,$a){
            $state=self::prepare($c,$tool,$a);
            if($tool==='begin_plugin_package_upload'){$id=MoeVibe_Store::id();return self::transfer_model(MoeVibe_Store::put('plugin-transfer',$id,$state+array('received'=>0,'chunks'=>array()),array('connection_id'=>$c['id'],'owner_id'=>$c['owner_id'],'expires_at'=>time()+HOUR_IN_SECONDS)));}
            $r=self::transfer($c,$a['upload_id']);$d=$r['data'];
            if($tool==='cancel_plugin_package_upload'){self::consume($r);return array('cancelled'=>true);}
            if($tool==='finish_plugin_package_upload'){
                $bytes=self::bytes($c,$r);$target=self::target($c,$d['plugin']);$inspected=self::inspect($bytes,$target);$id=MoeVibe_Store::id();
                $manifest=array('package_id'=>$id,'plugin'=>$target['plugin'],'slug'=>$target['slug'],'kind'=>'plugin','source'=>'codex-local-upload','version'=>$inspected['metadata']['version'],'name'=>$inspected['metadata']['name'],'bytes'=>strlen($bytes),'sha256'=>hash('sha256',$bytes),'files'=>$inspected['files'],'bridge'=>$target['bridge']);
                MoeVibe_Artifacts::put('package',$id,array('manifest'=>$manifest),array('connection_id'=>$c['id'],'owner_id'=>$c['owner_id'],'expires_at'=>time()+DAY_IN_SECONDS),array('status'=>'package','bytes'=>base64_encode($bytes),'manifest'=>$manifest));
                self::consume($r);return MoeVibe_Management::versioned($manifest);
            }
            $id=MoeVibe_Store::id();MoeVibe_Store::put('plugin-chunk',$id,array('sealed'=>MoeVibe_Store::seal(array('bytes'=>$a['data_base64']))),array('connection_id'=>$c['id'],'owner_id'=>$c['owner_id'],'expires_at'=>$r['expires_at']));
            $d['chunks'][]=$id;$d['received']+=strlen(base64_decode($a['data_base64'],true));MoeVibe_Store::update('plugin-transfer',$r['id'],array('data'=>$d));return self::transfer_model(self::transfer($c,$r['id']));
        },'plugin-package-upload');
    }
}
