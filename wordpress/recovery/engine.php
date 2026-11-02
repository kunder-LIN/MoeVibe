<?php
/** Independent deployment recovery. Does not load WordPress or an edited plugin. */
if (!defined('MOEVIBE_RECOVERY_ROOT')) { exit; }

function moevibe_recovery_read($id) {
    if(!preg_match('/^[a-f0-9-]{36}$/D',$id)){throw new RuntimeException('Invalid recovery ID.');}
    $root=MOEVIBE_RECOVERY_ROOT;$key=file_get_contents($root.'/storage.key');$raw=base64_decode(file_get_contents($root.'/'.$id.'.sealed'),true);
    if(strlen($key)!==32||$raw===false||strlen($raw)<28){throw new RuntimeException('Recovery record unavailable.');}
    $plain=openssl_decrypt(substr($raw,28),'aes-256-gcm',$key,OPENSSL_RAW_DATA,substr($raw,0,12),substr($raw,12,16),'moevibe-recovery-v1');
    if($plain===false){throw new RuntimeException('Recovery authentication failed.');}
    if(str_starts_with($plain,"\x1f\x8b")){$plain=gzdecode($plain,268435456);if($plain===false){throw new RuntimeException('Recovery data decompression failed.');}}
    $d=json_decode($plain,true,64,JSON_THROW_ON_ERROR);
    if(($d['before_encoding']??'')==='base64'){foreach($d['before']as $name=>$value){if($value!==null){$value=base64_decode($value,true);if($value===false){throw new RuntimeException('Invalid recovery bytes.');}$d['before'][$name]=$value;}}unset($d['before_encoding']);}return $d;
}
function moevibe_recovery_save($id,$data) {
    if(!preg_match('/^[a-f0-9-]{36}$/D',$id)){throw new RuntimeException('Invalid recovery ID.');}
    if(isset($data['before'])){$data['before_encoding']='base64';foreach($data['before']as $name=>$value){$data['before'][$name]=$value===null?null:base64_encode($value);}}
    $plain=json_encode($data,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);if(function_exists('gzencode')){$plain=gzencode($plain,1);}
    $key=file_get_contents(MOEVIBE_RECOVERY_ROOT.'/storage.key');$iv=random_bytes(12);$tag='';$cipher=openssl_encrypt($plain,'aes-256-gcm',$key,OPENSSL_RAW_DATA,$iv,$tag,'moevibe-recovery-v1');unset($plain);
    if($cipher===false){throw new RuntimeException('Recovery encryption failed.');}
    $path=MOEVIBE_RECOVERY_ROOT.'/'.$id.'.sealed';$tmp=$path.'.tmp';
    if(file_put_contents($tmp,base64_encode($iv.$tag.$cipher),LOCK_EX)===false||!rename($tmp,$path)){throw new RuntimeException('Recovery journal could not be persisted.');}@chmod($path,0600);
}
function moevibe_recovery_path($root,$relative) {
    if(!preg_match('~^[a-zA-Z0-9_][a-zA-Z0-9_./-]*$~D',$relative)||str_contains($relative,'..')||str_contains($relative,'//')||is_link($root)){throw new RuntimeException('Unsafe recovery path.');}
    $walk=$root;foreach(explode('/',$relative)as $part){$walk.='/'.$part;if(is_link($walk)){throw new RuntimeException('Symlink recovery is forbidden.');}}
    return $walk;
}
function moevibe_backup_file_bytes($name,$reference) {
    static $cached_id=null,$cached_files=array();
    if(is_string($reference)){$bytes=base64_decode($reference,true);}
    else{
        $id=$reference['record']??'';
        if($cached_id!==$id){$d=moevibe_recovery_read($id);if(($d['status']??'')!=='backup-files'){throw new RuntimeException('Backup file record missing.');}$cached_files=$d['files'];$cached_id=$id;}
        $bytes=base64_decode($cached_files[$name]??'',true);
        if($bytes===false||strlen($bytes)!==($reference['bytes']??-1)||!hash_equals($reference['sha256']??'',hash('sha256',$bytes))){throw new RuntimeException('Backup file integrity mismatch.');}
    }
    if($bytes===false){throw new RuntimeException('Invalid backup bytes.');}return $bytes;
}
function moevibe_backup_rows($name,$table) {
    if(isset($table['rows'])){foreach($table['rows']as $row){yield $row;}return;}
    $count=0;$hash=hash_init('sha256');
    foreach($table['row_chunks']??array()as $ref){
        $d=moevibe_recovery_read($ref['record']);
        if(($d['status']??'')!=='backup-database-rows'||($d['table']??'')!==$name||count($d['rows']??array())!==$ref['rows']
            ||!hash_equals($ref['sha256'],hash('sha256',json_encode($d['rows'],JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)))){throw new RuntimeException('Database backup chunk failed authentication.');}
        foreach($d['rows']as $row){$encoded=json_encode($row,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);hash_update($hash,strlen($encoded).':'.$encoded);$count++;yield $row;}
    }
    if($count!==($table['row_count']??-1)||!hash_equals($table['rows_sha256']??'',hash_final($hash))){throw new RuntimeException('Database backup row digest mismatch.');}
}
function moevibe_recovery_restore($id,$automatic=false) {
    $lock=fopen(MOEVIBE_RECOVERY_ROOT.'/recovery.lock','c');if(!$lock||!flock($lock,LOCK_EX|LOCK_NB)){throw new RuntimeException('Recovery is busy.');}
    try{
        $d=moevibe_recovery_read($id);
        if(!in_array($d['status'],array('armed','deployed','recovery-required','recovering'),true)){throw new RuntimeException('Recovery already handled.');}
        if($automatic&&(!in_array($d['status'],array('armed','deployed'),true)||time()>$d['automatic_until'])){return false;}
        // Do not overwrite a later edit. Partial deployment may contain either old or new bytes.
        foreach($d['before']as $name=>$before){$path=moevibe_recovery_path($d['root'],$name);$hash=is_file($path)?hash_file('sha256',$path):null;$old=$before===null?null:hash('sha256',$before);if($hash!==$old&&$hash!==($d['after'][$name]??null)){throw new RuntimeException('Source conflict requires manual recovery.');}}
        $d['status']='recovering';moevibe_recovery_save($id,$d);
        foreach($d['before']as $name=>$before){
            $path=moevibe_recovery_path($d['root'],$name);
            if($before===null){if(is_file($path)&&!unlink($path)){throw new RuntimeException('Could not remove newly deployed file.');}}
            else{
                if(!is_dir(dirname($path))&&!mkdir(dirname($path),0755,true)){throw new RuntimeException('Recovery directory could not be created.');}
                $tmp=$path.'.recovery-'.bin2hex(random_bytes(6)).'.tmp';if(file_put_contents($tmp,$before,LOCK_EX)!==strlen($before)||!rename($tmp,$path)){throw new RuntimeException('Recovery write failed.');}
                if(hash_file('sha256',$path)!==hash('sha256',$before)){throw new RuntimeException('Recovery readback failed.');}
            }
            if(function_exists('opcache_invalidate')){opcache_invalidate($path,true);}
        }
        $d['status']='rolled-back';$d['recovered_at']=time();$d['automatic']=$automatic;moevibe_recovery_save($id,$d);return true;
    }finally{flock($lock,LOCK_UN);fclose($lock);}
}
function moevibe_recovery_shutdown() {
    $error=error_get_last();if(!$error||!in_array($error['type'],array(E_ERROR,E_PARSE,E_CORE_ERROR,E_COMPILE_ERROR,E_USER_ERROR),true)){return;}
    $active=MOEVIBE_RECOVERY_ROOT.'/active';if(!is_file($active)){return;}$id=trim(file_get_contents($active));
    try{
        $d=moevibe_recovery_read($id);$root=rtrim(str_replace('\\','/',$d['root']),'/').'/';$file=str_replace('\\','/',$error['file']);
        if(!str_starts_with($file,$root)||!array_key_exists(substr($file,strlen($root)),$d['after'])){return;}
        moevibe_recovery_restore($id,true);
    }catch(Throwable $error){/* No raw exception, source, secrets or fatal text is logged. */}
}
