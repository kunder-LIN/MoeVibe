<?php
require __DIR__.'/management-bootstrap.php';
MoeVibe_Recovery::ready();$c=mv_connection();$root=WP_PLUGIN_DIR.'/synthetic-recovery';wp_mkdir_p($root);
$before=array('entry.php'=>"<?php return 42;\n",'style.css'=>"body { color: blue; }\n",'data.bin'=>"\x00\xff\x90");
foreach($before as $name=>$bytes){file_put_contents($root.'/'.$name,$bytes);}
$new="<?php this is invalid syntax;\n";$id=MoeVibe_Store::id();$after=array('entry.php'=>hash('sha256',$new),'style.css'=>hash('sha256','changed'),'data.bin'=>hash('sha256','changed'));
MoeVibe_Recovery::stage(array('root'=>$root),$before,$after,$id);file_put_contents($root.'/entry.php',$new);
$worker=dirname($fixture['wp']).'/synthetic-fatal.php';file_put_contents($worker,"<?php define('MOEVIBE_RECOVERY_ROOT', ".var_export(MoeVibe_Recovery::directory(),true)."); require MOEVIBE_RECOVERY_ROOT.'/engine.php'; register_shutdown_function('moevibe_recovery_shutdown'); require ".var_export($root.'/entry.php',true).";\n");
$null=PHP_OS_FAMILY==='Windows'?'NUL':'/dev/null';$pipes=array();$p=proc_open(array(PHP_BINARY,'-c',php_ini_loaded_file(),$worker),array(0=>array('file',$null,'r'),1=>array('file',$null,'w'),2=>array('file',$null,'w')),$pipes,null,null,array('bypass_shell'=>true));$exit=proc_close($p);
mv_expect($exit!==0&&file_get_contents($root.'/entry.php')===$before['entry.php'],'Independent shutdown guard restores a real PHP parse failure without loading WordPress or MoeVibe');
mv_expect(file_get_contents($root.'/data.bin')===$before['data.bin']&&moevibe_recovery_read($id)['status']==='rolled-back','Partial deployment recovery preserves old files and binary bytes');
$id=MoeVibe_Store::id();MoeVibe_Recovery::stage(array('root'=>$root),$before,$after,$id);file_put_contents($root.'/entry.php','Concurrent owner edit');
mv_denied(fn()=>moevibe_recovery_restore($id),'Independent recovery refuses to overwrite a subsequent owner edit');
mv_expect(file_get_contents($root.'/entry.php')==='Concurrent owner edit','Recovery conflict preserves the newer bytes');
// Test the full core backup and owner-only restoration in this disposable database.
$backup=mv_call($c,'create_backup',array('kind'=>'core'))['result'];$bid=$backup['data']['backup_id'];
mv_expect($backup['data']['database_included']&&!$backup['data']['database_ai_restore'],'Core backup includes an encrypted database snapshot and keeps database restore outside AI tools');
$helper=MoeVibe_Recovery::directory().'/restore-backup.php';
function mv_owner_recovery($helper,$id,$mode,$digest=''){
    $out=tmpfile();$err=tmpfile();$pipes=array();$null=PHP_OS_FAMILY==='Windows'?'NUL':'/dev/null';
    $proc=proc_open(array(PHP_BINARY,'-c',php_ini_loaded_file(),$helper,$id,$mode,$digest),array(0=>array('file',$null,'r'),1=>$out,2=>$err),$pipes,null,null,array('bypass_shell'=>true));$code=proc_close($proc);rewind($out);$raw=stream_get_contents($out);fclose($out);fclose($err);
    if($code!==0){throw new RuntimeException('Synthetic owner recovery failed: '.$mode);}return json_decode($raw,true,32,JSON_THROW_ON_ERROR);
}
$plan=mv_owner_recovery($helper,$bid,'plan');
mv_expect($plan['files']>3000&&$plan['tables']>10&&!str_contains(wp_json_encode($plan),$fixture['db_password']),'Independent owner plan lists counts and confirmation digest without database credentials');
$file=ABSPATH.'wp-includes/version.php';$original=file_get_contents($file);file_put_contents($file,$original."\n// Synthetic recovery probe\n");
$restored=mv_owner_recovery($helper,$bid,'apply-files',$plan['confirmation']);
mv_expect($restored['restored_files']===1&&file_get_contents($file)===$original,'Standalone owner utility restores a changed core file from the encrypted snapshot');
$old=get_option('blogdescription');update_option('blogdescription','Synthetic database recovery probe');
$db=mv_owner_recovery($helper,$bid,'apply-database',$plan['confirmation']);wp_cache_flush();
mv_expect($db['restored_tables']>10&&get_option('blogdescription')===$old,'Standalone database restore rebuilds and atomically swaps actual WordPress and integration tables');
mv_expect(MoeVibe_Store::connection($c['id'])===null&&$db['all_ai_connections_revoked'],'Database restoration revokes existing AI sessions and preserves the authorization store');
echo wp_json_encode(array('checks'=>$checks,'count'=>count($checks),'production_touched'=>false,'isolated_code_runner_tested'=>false));
