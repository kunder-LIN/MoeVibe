<?php
/** Owner CLI only. This file is copied outside the web root and never loads WordPress. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('MOEVIBE_RECOVERY_ROOT', __DIR__);
require_once __DIR__ . '/engine.php';

try {
    $id = $argv[1] ?? '';
    $mode = $argv[2] ?? 'plan';
    $record = moevibe_recovery_read($id);
    if (($record['status'] ?? '') !== 'backup' || ($record['manifest']['kind'] ?? '') !== 'core') {
        throw new RuntimeException('A core backup is required.');
    }
    $payload = $record['payload'];
    $confirmation = hash('sha256', json_encode(array($id, $record['manifest']), JSON_UNESCAPED_SLASHES));
    if ($mode === 'plan') {
        echo json_encode(array('backup_id'=>$id, 'core_version'=>$record['manifest']['version'],
            'files'=>count($payload['files']), 'tables'=>count($payload['database']), 'confirmation'=>$confirmation,
            'file_effect'=>'Restore backed-up core files; leave wp-content, wp-config and unrecognized files untouched.',
            'database_effect'=>'Replace the backed-up tables, including user password hashes and content. Preserve current MoeVibe settings, revoke AI connections, WordPress sessions and application passwords, and retain previous tables for owner recovery.',
            'commands'=>array('apply-files','apply-database')), JSON_PRETTY_PRINT)."\n";
        exit;
    }
    if (!in_array($mode, array('apply-files','apply-database'), true) || !hash_equals($confirmation, $argv[3] ?? '')) {
        throw new RuntimeException('Read the plan and supply its exact confirmation digest.');
    }
    $lock = fopen(__DIR__.'/owner-restore.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) { throw new RuntimeException('Owner recovery is busy.'); }
    $root = $payload['owner_recovery']['wordpress_root'];
    if (!is_dir($root) || is_link($root)) { throw new RuntimeException('WordPress root changed.'); }
    if ($mode === 'apply-files') {
        $before = array(); $after = array();
        foreach ($payload['files'] as $name=>$value) {
            if (str_starts_with($name,'wp-content/') || in_array($name,array('wp-config.php','.htaccess','.user.ini','.maintenance'),true)) {
                throw new RuntimeException('A protected path appeared in the backup.');
            }
            $path = moevibe_recovery_path($root,$name);
            $bytes = moevibe_backup_file_bytes($name,$value);
            if ($bytes === false) { throw new RuntimeException('Invalid backup bytes.'); }
            if (is_file($path) && hash_file('sha256',$path) === hash('sha256',$bytes)) { continue; }
            $before[$name] = is_file($path) ? file_get_contents($path) : null;
            $after[$name] = hash('sha256',$bytes);
        }
        $journal = sprintf('%s-%s-%s-%s-%s',bin2hex(random_bytes(4)),bin2hex(random_bytes(2)),bin2hex(random_bytes(2)),bin2hex(random_bytes(2)),bin2hex(random_bytes(6)));
        moevibe_recovery_save($journal,array('root'=>$root,'before'=>$before,'after'=>$after,'status'=>'armed','created_at'=>time(),'automatic_until'=>0));
        foreach ($after as $name=>$hash) {
            $path = moevibe_recovery_path($root,$name);
            if (!is_dir(dirname($path)) && !mkdir(dirname($path),0755,true)) { throw new RuntimeException('Restore directory unavailable.'); }
            $bytes=moevibe_backup_file_bytes($name,$payload['files'][$name]);$tmp=$path.'.owner-restore-'.bin2hex(random_bytes(6)).'.tmp';
            if (file_put_contents($tmp,$bytes,LOCK_EX)!==strlen($bytes) || !rename($tmp,$path) || hash_file('sha256',$path)!==$hash) {
                throw new RuntimeException('Core file restore was interrupted; use the separate recovery journal.');
            }
        }
        $d=moevibe_recovery_read($journal);$d['status']='deployed';moevibe_recovery_save($journal,$d);
        echo json_encode(array('restored_files'=>count($after),'safety_journal'=>$journal,'database_changed'=>false))."\n";
    } else {
        if (is_file($payload['owner_recovery']['content_root'].'/object-cache.php')) {
            throw new RuntimeException('Disable and flush the external object cache through the host before restoring a database.');
        }
        $config=$payload['owner_recovery'];$host=$config['host'];$port=3306;$socket=null;
        if (preg_match('/^(.+):([0-9]+)$/D',$host,$m)) {$host=trim($m[1],'[]');$port=(int)$m[2];}
        elseif (preg_match('~^([^:]+):(/.+)$~D',$host,$m)) {$host=$m[1];$socket=$m[2];}
        $db=new mysqli($host,$config['user'],$config['password'],$config['database'],$port,$socket);$db->set_charset('utf8mb4');
        $prefix=$config['prefix'];if(!preg_match('/^[A-Za-z0-9_]+$/D',$prefix)){throw new RuntimeException('Unsafe database prefix.');}
        $q=$db->prepare('SELECT COUNT(*) FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=?');$q->bind_param('s',$config['database']);$q->execute();
        if((int)$q->get_result()->fetch_row()[0]){throw new RuntimeException('Foreign-key schemas require a host database recovery tool.');}
        $tables=$payload['database'];$map=array();$nonce=bin2hex(random_bytes(6));
        // Validate every name, schema and column before the first database mutation.
        foreach($tables as $name=>$table){
            if(!preg_match('/^[A-Za-z0-9_]+$/D',$name)||!str_starts_with($name,$prefix)||$name===$prefix.'moevibe_records'
                ||!str_starts_with($table['schema'],'CREATE TABLE `'.$name.'`')||str_contains(strtoupper($table['schema']),'FOREIGN KEY')){throw new RuntimeException('Unsupported backup table.');}
            foreach(moevibe_backup_rows($name,$table) as $row){foreach(array_keys($row)as $column){if(!preg_match('/^[A-Za-z0-9_]+$/D',$column)){throw new RuntimeException('Unsupported column.');}}}
            $map[$name]=array('new'=>'mvr_new_'.$nonce.'_'.substr(hash('sha256',$name),0,10),'old'=>'mvr_old_'.$nonce.'_'.substr(hash('sha256',$name),0,10));
        }
        $preserve=array();$options=$prefix.'options';
        $query=$db->query("SELECT * FROM `$options` WHERE LEFT(option_name,8)='moevibe_' OR LEFT(option_name,7)='moeart_'");while($row=$query->fetch_assoc()){$preserve[]=$row;}
        foreach($tables as $name=>$table){
            $target=$map[$name]['new'];$schema=preg_replace('/^CREATE TABLE `'.preg_quote($name,'/').'`/','CREATE TABLE `'.$target.'`',$table['schema'],1);$db->query($schema);
            $expected=0;
            $insert=function($row)use($db,$target,$name,$options,&$expected){
                if($name===$options){unset($row['option_id']);}$columns=array_keys($row);$values=array_values($row);
                $statement=$db->prepare('INSERT INTO `'.$target.'` (`'.implode('`,`',$columns).'`) VALUES ('.implode(',',array_fill(0,count($columns),'?')).')');
                $statement->bind_param(str_repeat('s',count($values)),...$values);$statement->execute();$statement->close();$expected++;
            };
            foreach(moevibe_backup_rows($name,$table)as $row){
                if($name===$options&&(str_starts_with($row['option_name'],'moevibe_')||str_starts_with($row['option_name'],'moeart_'))){continue;}
                if($name===$prefix.'usermeta'&&in_array($row['meta_key'],array('_application_passwords','session_tokens'),true)){continue;}
                $insert($row);
            }
            if($name===$options){foreach($preserve as $row){$insert($row);}}
            if((int)$db->query('SELECT COUNT(*) FROM `'.$target.'`')->fetch_row()[0]!==$expected){throw new RuntimeException('Rebuilt table row count differs.');}
        }
        $receipt=$record;$receipt['database_restore']=array('status'=>'prepared','tables'=>$map,'created_at'=>time());moevibe_recovery_save($id,$receipt);
        $maintenance=$root.'/.maintenance';if(file_exists($maintenance)){throw new RuntimeException('Another maintenance operation is active.');}
        if(file_put_contents($maintenance,'<?php $upgrading = '.time().';',LOCK_EX)===false){throw new RuntimeException('Cannot enter maintenance.');}
        try{
            $records=$prefix.'moevibe_records';$db->query("UPDATE `$records` SET status='revoked' WHERE kind='connection'");
            $renames=array();foreach($map as $name=>$pair){$renames[]='`'.$name.'` TO `'.$pair['old'].'`';$renames[]='`'.$pair['new'].'` TO `'.$name.'`';}
            $db->query('RENAME TABLE '.implode(', ',$renames));
            $receipt['database_restore']['status']='restored';moevibe_recovery_save($id,$receipt);
        }finally{unlink($maintenance);}
        echo json_encode(array('restored_tables'=>count($map),'previous_tables_retained'=>true,'all_ai_connections_revoked'=>true,'database_password_returned'=>false))."\n";
    }
    flock($lock,LOCK_UN);fclose($lock);
} catch (Throwable $error) {
    // Driver error strings can include credentials or row data. Keep them private.
    fwrite(STDERR,"Owner recovery was not confirmed. No automatic retry. Inspect the plan, maintenance state and retained recovery journals.\n");exit(1);
}
