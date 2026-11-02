<?php
if (!defined('ABSPATH')) { exit; }

/** Source is opt-in by package, never an arbitrary server pathname. */
final class MoeVibe_Source {
    const EXTENSIONS=array('php','js','mjs','cjs','jsx','ts','tsx','css','scss','html','json','md','txt','xml','svg');
    const MAX_FILE=196608;
    const MAX_TOTAL=4194304;
    const MAX_FILES=300;
    public static function path($name) {
        if(!is_string($name)||strlen($name)>240||!preg_match('~^[A-Za-z0-9_][A-Za-z0-9_./-]*$~D',$name)||str_contains($name,'//')){throw new InvalidArgumentException('Invalid relative source path.');}
        foreach(explode('/',$name)as $part){if($part==='.'||$part==='..'||str_ends_with($part,'.')||preg_match('/^(CON|PRN|AUX|NUL|COM[0-9]|LPT[0-9])(?:\.|$)/i',$part)){throw new InvalidArgumentException('Reserved source path.');}}
        $base=strtolower(basename($name));
        if(preg_match('~(?:^|/)(?:node_modules|vendor|uploads|cache|logs?|data|backups?|\.git)(?:/|$)~i',$name)||preg_match('~(?:^|[._-])(?:env|secrets?|credentials?|passwords?|tokens?|private|config|settings|debug|auth)(?:[._-]|$)~i',$base)||!in_array(strtolower(pathinfo($name,PATHINFO_EXTENSION)),self::EXTENSIONS,true)){throw new RuntimeException('This path is excluded from AI source access.');}
        return $name;
    }
    public static function content($text) {
        if(!is_string($text)||strlen($text)>MoeVibe_Limits::get('source_bytes')||str_contains($text,"\0")||!preg_match('//u',$text)){throw new InvalidArgumentException('Source must be bounded UTF-8 text.');}
        if(preg_match('~-----BEGIN (?:RSA |EC |OPENSSH )?PRIVATE KEY-----|(?:AKIA|ASIA)[A-Z0-9]{16}|sk-[A-Za-z0-9_-]{24,}|gh[pousr]_[A-Za-z0-9]{24,}|(?:password|passwd|api[_-]?key|client[_-]?secret|access[_-]?token|refresh[_-]?token|DB_PASSWORD)[\x20\t\x22\x27\)]*(?:=>|:|=|,)[\x20\t]*[\x22\x27][^\x22\x27\r\n]{8,}[\x22\x27]~i',$text)){throw new RuntimeException('Source may contain a credential; remove it through the owner interface before AI access.');}
        return $text;
    }
    public static function target($c,$target,$new=false,$owned=false) {
        if(!preg_match('~^(plugin|theme):([a-zA-Z0-9][a-zA-Z0-9._-]*)$~D',$target,$m)||str_contains($m[2],'..')){throw new InvalidArgumentException('Use plugin:slug or theme:slug.');}
        if(in_array(strtolower($m[2]),array('moevibe','moeart-site-bridge'),true)||strtolower($m[2])===strtolower(basename(dirname(__DIR__)))){throw new RuntimeException('MoeVibe authorization and recovery code cannot be edited through this connection.');}
        if(!$new&&!$owned&&!in_array($target,$c['data']['data_limits']['source_targets']??array(),true)){throw new RuntimeException('This source package has not been explicitly granted by the owner.');}
        $base=$m[1]==='plugin'?WP_PLUGIN_DIR:get_theme_root($m[2]);$real=realpath($base);if(!$real||is_link($base)){throw new RuntimeException('Source root unavailable.');}
        $path=$real.'/'.$m[2];if(is_link($path)){throw new RuntimeException('Symlink packages are not supported.');}
        if($new&&file_exists($path)){throw new RuntimeException('Package already exists.');}
        if(!$new&&(!is_dir($path)||realpath($path)===false)){throw new RuntimeException('Package unavailable.');}
        return array('kind'=>$m[1],'slug'=>$m[2],'root'=>$path);
    }
    public static function disk($root,$relative,$existing=true) {
        self::path($relative);$walk=$root;
        if(is_link($root)){throw new RuntimeException('Symlink root rejected.');}
        foreach(explode('/',$relative)as $part){$walk.='/'.$part;if(is_link($walk)){throw new RuntimeException('Symlink source rejected.');}}
        $base=realpath($root);
        if($existing){$real=realpath($walk);if(!$base||!$real||!is_file($real)||!str_starts_with(wp_normalize_path($real),rtrim(wp_normalize_path($base),'/').'/')||(stat($real)['nlink']??1)>1){throw new RuntimeException('Source file unavailable or multiply linked.');}return $real;}
        $parent=dirname($walk);while(!file_exists($parent)&&$parent!==dirname($parent)){$parent=dirname($parent);}
        $real=realpath($parent);$allowed=$base?:realpath(dirname($root));
        if(!$real||!$allowed||($real!==$allowed&&!str_starts_with(wp_normalize_path($real),rtrim(wp_normalize_path($allowed),'/').'/'))){throw new RuntimeException('Destination escapes package.');}return $walk;
    }
    public static function inventory($c,$target) {
        $t=self::target($c,$target);$out=array();$walked=0;
        $filter=new RecursiveCallbackFilterIterator(new RecursiveDirectoryIterator($t['root'],FilesystemIterator::SKIP_DOTS),function($f){return !$f->isLink()&&(!$f->isDir()||!preg_match('/^(node_modules|vendor|uploads|cache|logs?|data|backups?|\.git)$/i',$f->getFilename()));});
        foreach(new RecursiveIteratorIterator($filter)as $f){if(++$walked>20000){throw new RuntimeException('Source inventory exceeds 20,000 files.');}if(!$f->isFile()){continue;}
            $path=substr(wp_normalize_path($f->getPathname()),strlen(wp_normalize_path($t['root']))+1);
            try{self::path($path);$disk=self::disk($t['root'],$path);}catch(RuntimeException|InvalidArgumentException $e){continue;}
            $out[$path]=array('sha256'=>hash_file('sha256',$disk),'bytes'=>$f->getSize(),'workspace_eligible'=>$f->getSize()<=MoeVibe_Limits::get('source_bytes'));
        }ksort($out);return $out;
    }
    public static function read($c,$target,$name) {
        $t=self::target($c,$target);$path=self::disk($t['root'],$name);if(filesize($path)>MoeVibe_Limits::get('source_bytes')){throw new RuntimeException('This file exceeds the bounded source limit.');}return self::content(file_get_contents($path));
    }
    public static function files($c,$target,$paths=null) {
        $t=self::target($c,$target);$out=array();$size=0;
        if($paths===null){$paths=array_keys(self::inventory($c,$target));}
        if(!$paths||count($paths)>self::MAX_FILES){throw new RuntimeException('Specify selected file paths for a large package.');}
        foreach($paths as $path){
            $text=self::read($c,$target,$path);$out[$path]=$text;$size+=strlen($text);
            if($size>MoeVibe_Limits::get('workspace_bytes')){throw new RuntimeException('Selected files exceed the configured workspace limit; use a smaller explicit selection.');}
        }
        ksort($out);return $out;
    }
    public static function hashes($files) { $out=array();foreach($files as $path=>$text){$out[$path]=hash('sha256',$text);}ksort($out);return $out; }
    public static function inspect($root,$names) {
        $out=array();foreach($names as $name){$path=self::disk($root,$name,false);if(is_file($path)){$out[$name]=hash_file('sha256',self::disk($root,$name));}else{$out[$name]=null;}}ksort($out);return $out;
    }
    public static function write($root,$files,$delete=array()) {
        if(defined('DISALLOW_FILE_MODS')&&DISALLOW_FILE_MODS){throw new RuntimeException('WordPress file modifications are disabled.');}
        if(defined('DISALLOW_FILE_EDIT')&&DISALLOW_FILE_EDIT){throw new RuntimeException('WordPress source editing is disabled.');}
        foreach($files as $name=>$text){self::path($name);self::content($text);self::disk($root,$name,false);}
        foreach($delete as $name){self::disk($root,$name,false);}
        // All names have been checked before the first write. Caller holds the site lock
        // and has already persisted a recovery journal containing the exact old bytes.
        foreach($files as $name=>$text){
            $path=self::disk($root,$name,false);if(!wp_mkdir_p(dirname($path))){throw new RuntimeException('Could not create source directory.');}
            self::disk($root,$name,false);$tmp=$path.'.moevibe-'.bin2hex(random_bytes(8)).'.tmp';
            $handle=fopen($tmp,'x');if(!$handle){throw new RuntimeException('Cannot stage source write.');}
            try{if(fwrite($handle,$text)!==strlen($text)||!fflush($handle)){throw new RuntimeException('Incomplete source write.');}}finally{fclose($handle);}
            if(!rename($tmp,$path)){@unlink($tmp);throw new RuntimeException('Cannot replace source file.');}
            if(!hash_equals(hash('sha256',$text),hash_file('sha256',$path))){throw new RuntimeException('Source readback mismatch.');}
            if(function_exists('opcache_invalidate')){opcache_invalidate($path,true);}
        }
        foreach($delete as $name){$path=self::disk($root,$name,false);if(file_exists($path)&&!unlink($path)){throw new RuntimeException('Source deletion not confirmed.');}}
    }
}
