<?php
require __DIR__.'/management-bootstrap.php';
MoeVibe_Recovery::setup(dirname($fixture['wp']).'/private-recovery');$c=mv_connection();
mv_expect(!MoeVibe_Runner::status()['runtime_tested'],'Unconfigured runner does not claim runtime verification');
$health=MoeVibe_Deployment_Health::check();mv_expect($health['passed'],'Actual local HTTPS frontend and authenticated bootstrap probe pass');
$intercept=function($pre,$args,$url){return array('response'=>array('code'=>302),'body'=>'','headers'=>array('location'=>'https://example.invalid/'),'cookies'=>array());};
add_filter('pre_http_request',$intercept,999,3);mv_expect(!MoeVibe_Deployment_Health::check()['passed'],'Health checks reject redirects instead of following another host');remove_filter('pre_http_request',$intercept,999);
$badProof=function($pre,$args,$url){return array('response'=>array('code'=>200),'body'=>'{"proof":"wrong","mcp_ready":true}','headers'=>array(),'cookies'=>array());};
add_filter('pre_http_request',$badProof,999,3);mv_expect(!MoeVibe_Deployment_Health::check()['passed'],'HTTP 200 without the one-use bootstrap proof cannot pass');remove_filter('pre_http_request',$badProof,999);

// Native image, genuinely above the former inline limit; no attachment fixture is external.
$im=imagecreatetruecolor(512,512);imagefill($im,0,0,imagecolorallocate($im,70,120,190));ob_start();imagepng($im,null,0);$bytes=ob_get_clean();imagedestroy($im);
mv_expect(strlen($bytes)>131072,'Synthetic PNG exceeds the previous 128 KiB cap');$hash=hash('sha256',$bytes);
$begin=mv_call($c,'begin_media_upload',array('filename'=>'synthetic-large.png','bytes'=>strlen($bytes),'sha256'=>$hash))['result'];$uid=$begin['upload_id'];
mv_denied(fn()=>mv_call(mv_connection(),'read_media_upload',array('upload_id'=>$uid)),'Upload chunks are hidden from another connection');
mv_denied(fn()=>mv_call($c,'upload_media',array('upload_id'=>$uid)),'Incomplete image cannot create a media attachment');
$first=true;
for($offset=0;$offset<strlen($bytes);$offset+=MoeVibe_Media_Transfer::CHUNK){
    $part=substr($bytes,$offset,MoeVibe_Media_Transfer::CHUNK);$args=array('upload_id'=>$uid,'offset'=>$offset,'data_base64'=>base64_encode($part),'sha256'=>hash('sha256',$part),'request_id'=>'chunk-'.MoeVibe_Store::id());
    if($first){$bad=$args;$bad['sha256']=str_repeat('0',64);mv_denied(fn()=>mv_call($c,'append_media_upload',$bad),'Tampered chunk hash is rejected before storage');}
    $receipt=mv_call($c,'append_media_upload',$args);
    if($first){mv_expect(mv_call($c,'append_media_upload',$args)===$receipt,'Same chunk request returns its original receipt without duplicating bytes');$first=false;}
}
$ready=mv_call($c,'read_media_upload',array('upload_id'=>$uid));mv_expect($ready['received_bytes']===strlen($bytes),'All uploaded chunks reassemble at the exact byte count');
$media=mv_call($c,'upload_media',array('upload_id'=>$uid,'title'=>'Large synthetic artwork'))['result'];mv_expect($media['data']['width']===512&&$media['data']['bytes']>0,'Native WordPress creates and reads back a larger image through the full tool pipeline');
mv_denied(fn()=>mv_call($c,'read_media_upload',array('upload_id'=>$uid)),'Consumed upload cannot create a duplicate attachment');
$begin=mv_call($c,'begin_media_upload',array('filename'=>'cancel.png','bytes'=>10,'sha256'=>hash('sha256','0123456789')))['result'];mv_call($c,'cancel_media_upload',array('upload_id'=>$begin['upload_id']));
mv_denied(fn()=>mv_call($c,'read_media_upload',array('upload_id'=>$begin['upload_id'])),'Cancelled upload is unusable');

$text="<?php\n/*".str_repeat('larger source ',25000)."*/\n";mv_expect(MoeVibe_Source::content($text)===$text,'Valid source larger than 192 KiB is accepted within the owner limit');
mv_denied(fn()=>MoeVibe_Source::content(str_repeat('x',MoeVibe_Limits::get('source_bytes')+1)),'Source still rejects data above the owner limit');
$settings=array();foreach(MoeVibe_Limits::specification()as $name=>$spec){$settings[$name]=$spec[0];}$invalid=$settings;$invalid['media_bytes']=PHP_INT_MAX;mv_denied(fn()=>MoeVibe_Limits::save($invalid),'Owner settings cannot remove the absolute capacity bounds');

// Real site health failure after a change: invoke deployment internals to isolate
// this failure contract. Signed runner + approval is covered by development-runtime.php.
$slug='synthetic-health-check';$root=WP_PLUGIN_DIR.'/'.$slug;wp_mkdir_p($root);$path=$slug.'.php';$old="<?php\n/* Plugin Name: Synthetic health check */\n";file_put_contents($root.'/'.$path,$old);
require_once ABSPATH.'wp-admin/includes/plugin.php';activate_plugin($slug.'/'.$path);
$c['data']['data_limits']['source_targets'][]='plugin:'.$slug;
$new=$old."add_action('template_redirect',function(){status_header(503);exit;});\n";
$w=array('id'=>MoeVibe_Store::id(),'target'=>'plugin:'.$slug,'new'=>false,'vendor'=>false,'baseline'=>array($path=>hash('sha256',$old)),'original'=>array($path=>$old),'files'=>array($path=>$new));
$deployed=(new ReflectionMethod(MoeVibe_Development::class,'deploy'))->invoke(null,$c,$w);
mv_expect($deployed['data']['status']==='rolled-back'&&!$deployed['data']['deployment_accepted'],'Actual post-deploy HTTP 503 triggers file recovery and is not accepted as deployment success');
mv_expect(file_get_contents($root.'/'.$path)===$old&&$deployed['data']['health']['recovery']['passed'],'Recovery restores exact original source and rechecks the actual HTTPS site');
deactivate_plugins($slug.'/'.$path);

// Native InnoDB data over both prior limits, encrypted rows never appear in the report.
global $wpdb;$table=$wpdb->prefix.'synthetic_large_backup';$wpdb->query("CREATE TABLE `$table` (id BIGINT PRIMARY KEY, value LONGTEXT NOT NULL) ENGINE=InnoDB");
$db=$wpdb->dbh;$db->begin_transaction();$stmt=$db->prepare("INSERT INTO `$table` VALUES (?,?)");$id=0;$value=str_repeat('synthetic ',180);$stmt->bind_param('is',$id,$value);
for($id=1;$id<=11000;$id++){$stmt->execute();}$stmt->close();$db->commit();
$tables=MoeVibe_Database_Snapshot::capture(true);$digest=MoeVibe_Database_Snapshot::digest($tables);
mv_expect($tables[$table]['row_count']===11000&&count($tables[$table]['row_chunks'])>16,'Streaming encrypted backup handles more than 10,000 rows and 16 MiB');
$count=0;foreach(moevibe_backup_rows($table,$tables[$table])as $row){$count++;}mv_expect($count===11000,'Independent recovery reader verifies and streams every backed-up row');
mv_expect($digest===MoeVibe_Database_Snapshot::digest(MoeVibe_Database_Snapshot::capture(false)),'Streaming backup and fresh preflight have the same content digest');
$ref=$tables[$table]['row_chunks'][0];$chunk=moevibe_recovery_read($ref['record']);$chunk['rows'][0]['value']='tampered';moevibe_recovery_save($ref['record'],$chunk);
mv_denied(function()use($table,$tables){foreach(moevibe_backup_rows($table,$tables[$table])as $row){}},'Recovery rejects a modified encrypted row chunk digest');
$wpdb->query("DROP TABLE `$table`");
echo wp_json_encode(array('checks'=>$checks,'count'=>count($checks),'production_touched'=>false,'scope'=>'Native HTTPS health, scoped chunked media, capacity and streaming InnoDB backup; deployment failure contract uses native internal call.'));
