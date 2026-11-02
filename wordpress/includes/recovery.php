<?php
if (!defined('ABSPATH')) { exit; }

final class MoeVibe_Recovery {
    public static function directory() {
        $configured=defined('MOEVIBE_RECOVERY_DIR')?MOEVIBE_RECOVERY_DIR:get_option('moevibe_recovery_dir','');
        if(!is_string($configured)||$configured===''||!is_dir($configured)||is_link($configured)){throw new RuntimeException('Owner must prepare an independent recovery directory outside the web root.');}
        $root=realpath($configured);$wp=realpath(ABSPATH);$document=!empty($_SERVER['DOCUMENT_ROOT'])?realpath($_SERVER['DOCUMENT_ROOT']):$wp;
        foreach(array_filter(array($wp,$document))as $public){$rootNormalized=strtolower(wp_normalize_path($root));$publicNormalized=strtolower(rtrim(wp_normalize_path($public),'/'));if($rootNormalized===$publicNormalized||str_starts_with($rootNormalized,$publicNormalized.'/')){throw new RuntimeException('Recovery storage cannot be inside a public document root.');}}
        return $root;
    }
    public static function setup($path) {
        if(!current_user_can('manage_options')||!current_user_can('install_plugins')){throw new RuntimeException('Owner installation capability required.');}
        if((defined('DISALLOW_FILE_MODS')&&DISALLOW_FILE_MODS)||(defined('DISALLOW_FILE_EDIT')&&DISALLOW_FILE_EDIT)){throw new RuntimeException('WordPress file policy forbids recovery setup.');}
        if(!is_string($path)||$path===''||str_contains($path,"\0")||is_link($path)){throw new InvalidArgumentException('Choose a private absolute directory.');}
        if(!preg_match('~^(?:[A-Za-z]:[\\\\/]|/)~',$path)){throw new InvalidArgumentException('Recovery directory must be absolute.');}
        if(!is_dir($path)&&!wp_mkdir_p($path)){throw new RuntimeException('Could not create recovery directory.');}
        $old=get_option('moevibe_recovery_dir','');update_option('moevibe_recovery_dir',$path,false);
        try{$root=self::directory();}catch(Throwable $e){update_option('moevibe_recovery_dir',$old,false);throw $e;}
        @chmod($root,0700);
        if(!is_file($root.'/storage.key')){if(file_put_contents($root.'/storage.key',random_bytes(32),LOCK_EX)!==32){throw new RuntimeException('Could not establish recovery storage.');}@chmod($root.'/storage.key',0600);}
        if(!copy(dirname(__DIR__).'/recovery/engine.php',$root.'/engine.php')){throw new RuntimeException('Could not install independent recovery engine.');}
        if(!copy(dirname(__DIR__).'/recovery/restore-backup.php',$root.'/restore-backup.php')){throw new RuntimeException('Could not install independent owner backup recovery.');}
        @chmod($root.'/restore-backup.php',0600);
        $pointer="<?php\nif (!defined('MOEVIBE_RECOVERY_ROOT')) { define('MOEVIBE_RECOVERY_ROOT', ".var_export($root,true)."); }\nrequire_once MOEVIBE_RECOVERY_ROOT . '/engine.php';\n";
        if(!wp_mkdir_p(WPMU_PLUGIN_DIR)){throw new RuntimeException('MU plugin directory is unavailable.');}
        $mu=$pointer."register_shutdown_function('moevibe_recovery_shutdown');\n";
        if(file_put_contents(WPMU_PLUGIN_DIR.'/moevibe-independent-recovery.php',$mu,LOCK_EX)!==strlen($mu)){throw new RuntimeException('Could not install recovery guard.');}
        $cli="<?php\nif (PHP_SAPI !== 'cli') { http_response_code(404); exit; }\n".substr($pointer,6)."try { moevibe_recovery_restore(\$argv[1] ?? ''); echo \"Recovery complete; database and external effects were not reverted.\\n\"; } catch (Throwable \$error) { fwrite(STDERR, \"Recovery could not be confirmed. Inspect file conflicts with the owner.\\n\"); exit(1); }\n";
        if(file_put_contents($root.'/recover.php',$cli,LOCK_EX)!==strlen($cli)){throw new RuntimeException('Could not create owner recovery entry.');}
        update_option('moevibe_recovery_hashes',array('engine'=>hash_file('sha256',$root.'/engine.php'),'guard'=>hash('sha256',$mu)),false);return array('ready'=>true,'owner_cli'=>$root.'/recover.php');
    }
    public static function ready() {
        $root=self::directory();$hashes=(array)get_option('moevibe_recovery_hashes',array());$guard=WPMU_PLUGIN_DIR.'/moevibe-independent-recovery.php';
        if(!is_file($root.'/storage.key')||filesize($root.'/storage.key')!==32||!is_file($root.'/engine.php')||!is_file($guard)||!hash_equals($hashes['engine']??'',hash_file('sha256',$root.'/engine.php'))||!hash_equals($hashes['guard']??'',hash_file('sha256',$guard))){throw new RuntimeException('Independent recovery setup is missing or changed.');}
        if(!defined('MOEVIBE_RECOVERY_ROOT')){define('MOEVIBE_RECOVERY_ROOT',$root);}if(MOEVIBE_RECOVERY_ROOT!==$root){throw new RuntimeException('Recovery root cannot change during a request.');}
        require_once $root.'/engine.php';return $root;
    }
    public static function stage($target,$before,$after,$id) {
        $root=self::ready();$data=array('root'=>$target['root'],'before'=>$before,'after'=>$after,'status'=>'armed','created_at'=>time(),'automatic_until'=>time()+600);
        moevibe_recovery_save($id,$data);if(file_put_contents($root.'/active',$id,LOCK_EX)!==strlen($id)){throw new RuntimeException('Could not arm recovery.');}return $id;
    }
    public static function finish($id,$status) { self::ready();$d=moevibe_recovery_read($id);$d['status']=$status;moevibe_recovery_save($id,$d); }
}
