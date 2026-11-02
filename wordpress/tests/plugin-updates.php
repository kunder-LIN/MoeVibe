<?php
require __DIR__.'/management-bootstrap.php';
MoeVibe_Recovery::ready();require_once ABSPATH.'wp-admin/includes/plugin.php';require_once ABSPATH.'wp-admin/includes/file.php';
// Real HTTPS to the isolated fixture, trusting only this fixture's generated CA.
$ca=dirname($fixture['wp']).'/ca.pem';
$cert=function($args,$url)use($fixture,$ca){if(str_starts_with($url,$fixture['url'].'/')){$args['sslcertificates']=$ca;}return $args;};add_filter('http_request_args',$cert,99,2);
function pu_zip($files){$tmp=wp_tempnam('fixture.zip');$z=new ZipArchive();$z->open($tmp,ZipArchive::OVERWRITE);foreach($files as $name=>$text){$z->addFromString($name,$text);}$z->close();$bytes=file_get_contents($tmp);unlink($tmp);return $bytes;}
function pu_upload($c,$plugin,$bytes){
    $a=mv_call($c,'begin_plugin_package_upload',array('plugin'=>$plugin,'bytes'=>strlen($bytes),'sha256'=>hash('sha256',$bytes)))['result'];
    for($offset=0;$offset<strlen($bytes);$offset+=$a['chunk_bytes']){$part=substr($bytes,$offset,$a['chunk_bytes']);mv_call($c,'append_plugin_package_upload',array('upload_id'=>$a['upload_id'],'offset'=>$offset,'data_base64'=>base64_encode($part),'sha256'=>hash('sha256',$part)));}
    return mv_call($c,'finish_plugin_package_upload',array('upload_id'=>$a['upload_id']))['result'];
}
$c=mv_connection(null,'autonomous');$slug='synthetic-local-update';$plugin=$slug.'/main.php';$root=WP_PLUGIN_DIR.'/'.$slug;wp_mkdir_p($root);
$original="<?php\n/* Plugin Name: Synthetic local update\nVersion: 1.0.0\n*/\nadd_action('wp_footer',function(){echo 'synthetic-original-101';});\n";
$updated=str_replace(array('1.0.0','synthetic-original-101'),array('1.1.0','synthetic-updated-202'),$original);
file_put_contents($root.'/main.php',$original);file_put_contents($root.'/old.txt','old bytes');wp_clean_plugins_cache(true);mv_expect(!is_wp_error(activate_plugin($plugin)),'Custom update fixture activates in native WordPress');
$before=MoeVibe_Store::get('connection',$c['id']);
$package=pu_upload($c,$plugin,pu_zip(array($plugin=>$updated,$slug.'/asset.bin'=>"\x00\xff\x80binary")));
mv_expect(file_get_contents($root.'/main.php')===$original,'Private ZIP upload never changes installed code');
$other=mv_connection(null,'autonomous');mv_denied(fn()=>mv_call($other,'read_uploaded_plugin_package',array('package_id'=>$package['data']['package_id'])),'Uploaded package cannot be read by another AI connection');
$params=array('package_id'=>$package['data']['package_id'],'revision'=>$package['revision'],'request_id'=>'native-plugin-update-once');
$updatedReceipt=mv_call($c,'update_plugin_from_package',$params);
mv_expect($updatedReceipt['status']==='succeeded'&&$updatedReceipt['result']['status']==='updated','Autonomous custom ZIP update performs real file writes and passes real HTTPS health checks');
mv_expect(get_plugins()[$plugin]['Version']==='1.1.0'&&is_plugin_active($plugin)&&!file_exists($root.'/old.txt')&&file_get_contents($root.'/asset.bin')==="\x00\xff\x80binary",'Custom update preserves activation, replaces old files and supports exact binary assets');
$page=wp_remote_get($fixture['url'].'/',array('sslcertificates'=>$ca));mv_expect(str_contains(wp_remote_retrieve_body($page),'synthetic-updated-202'),'A fresh frontend request actually executes the updated plugin');
mv_expect(MoeVibe_Store::get('connection',$c['id'])['data']===$before['data'],'Updating another plugin preserves the complete existing authorization record');
mv_expect(mv_call($c,'update_plugin_from_package',$params)['operation_id']===$updatedReceipt['operation_id'],'Repeated update request identity reads the same receipt without applying again');
mv_denied(fn()=>mv_call($c,'update_plugin_from_package',array('package_id'=>$package['data']['package_id'],'revision'=>$package['revision'])),'Same or older plugin versions cannot overwrite the current version');
$bad="<?php\n/* Plugin Name: Synthetic local update\nVersion: 1.2.0\n*/\nthrow new RuntimeException('Synthetic runtime failure');\n";
$broken=pu_upload($c,$plugin,pu_zip(array($plugin=>$bad)));
$failed=mv_call($c,'update_plugin_from_package',array('package_id'=>$broken['data']['package_id'],'revision'=>$broken['revision']));
mv_expect($failed['status']==='failed'&&$failed['result']['status']==='rolled-back','Runtime-broken update fails its fresh HTTPS probe and reports rollback, never success');
mv_expect(file_get_contents($root.'/main.php')===$updated&&file_get_contents($root.'/asset.bin')==="\x00\xff\x80binary"&&is_plugin_active($plugin)&&!file_exists(ABSPATH.'.maintenance'),'Automatic recovery restores exact prior bytes, active state and exits maintenance');
mv_denied(fn()=>pu_upload($c,$plugin,pu_zip(array($plugin=>$updated,$slug.'/../escape.php'=>'unsafe'))),'Traversal ZIP is rejected before any installation');
mv_expect(!file_exists(WP_PLUGIN_DIR.'/escape.php'),'Rejected traversal writes no outside file');
$noBridge=mv_connection(array('read','plugins:update:custom'),'autonomous');
mv_denied(fn()=>mv_call($noBridge,'begin_plugin_package_upload',array('plugin'=>'moeart-site-bridge/moeart-site-bridge.php','bytes'=>20,'sha256'=>str_repeat('0',64))),'Ordinary custom-update permission cannot stage replacement of MoeVibe authorization code');
// Exercise self-update with the complete current fixture package. Restore it at
// the end so package-identity acceptance still compares the released candidate.
$bridgeRoot=WP_PLUGIN_DIR.'/moeart-site-bridge';$bridgeFiles=array();$walk=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($bridgeRoot,FilesystemIterator::SKIP_DOTS));
foreach($walk as $file){if($file->isFile()){$relative=substr(wp_normalize_path($file->getPathname()),strlen(wp_normalize_path($bridgeRoot))+1);$bridgeFiles['moeart-site-bridge/'.$relative]=file_get_contents($file->getPathname());}}
$bridgeEntry='moeart-site-bridge/moeart-site-bridge.php';$bridgeFiles[$bridgeEntry]=str_replace('Version: '.MoeVibe_Store::VERSION,'Version: '.MoeVibe_Store::VERSION.'.1',$bridgeFiles[$bridgeEntry]);
$storeEntry='moeart-site-bridge/includes/store.php';$bridgeFiles[$storeEntry]=str_replace("const VERSION = '".MoeVibe_Store::VERSION."'","const VERSION = '".MoeVibe_Store::VERSION.".1'",$bridgeFiles[$storeEntry]);
$bridgeFiles[$bridgeEntry].="\nupdate_option('synthetic_bridge_update_loaded','yes');\n";
$c=mv_connection(null,'autonomous');$saved=MoeVibe_Store::get('connection',$c['id']);$bridge=pu_upload($c,$bridgeEntry,pu_zip($bridgeFiles));
mv_denied(fn()=>mv_call($c,'update_plugin_from_package',array('package_id'=>$bridge['data']['package_id'],'revision'=>$bridge['revision'])),'MoeVibe updates require the dedicated bridge action even with a broad grant');
$r=mv_call($c,'update_bridge_from_package',array('package_id'=>$bridge['data']['package_id'],'revision'=>$bridge['revision']));
wp_cache_delete('synthetic_bridge_update_loaded','options');wp_cache_delete('alloptions','options');wp_cache_delete('notoptions','options');
$loaded=get_option('synthetic_bridge_update_loaded');
if($r['status']!=='succeeded'||$r['result']['status']!=='updated'||$loaded!=='yes'){throw new RuntimeException('Bridge fixture diagnostic: '.wp_json_encode(array('receipt'=>$r['status'],'update'=>$r['result']['status']??null,'health'=>$r['result']['health']??null,'loaded'=>$loaded,'version'=>get_plugins()[$bridgeEntry]['Version'])));}
mv_expect(true,'Explicit bridge-update scope replaces the running MoeVibe package and verifies a fresh bootstrap');
mv_expect(MoeVibe_Store::get('connection',$c['id'])['data']===$saved['data']&&mv_call($c,'get_policy')['connection_id']===$c['id'],'Self-update keeps the same connection, permission snapshot and service account');
moevibe_recovery_restore($r['result']['recovery_id']);wp_clean_plugins_cache(true);
mv_expect(get_plugins()[$bridgeEntry]['Version']===MoeVibe_Store::VERSION,'Independent file recovery can also return the bridge to its exact original version');
deactivate_plugins($plugin);remove_filter('http_request_args',$cert,99);
echo wp_json_encode(array('checks'=>$checks,'count'=>count($checks),'production_touched'=>false,'health_transport'=>'Real fixture HTTPS with its own CA'));
