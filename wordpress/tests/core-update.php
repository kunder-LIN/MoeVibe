<?php
require __DIR__.'/management-bootstrap.php';
MoeVibe_Recovery::ready();$c=mv_connection();$cache=dirname(__DIR__,2).'/.cache/integration-packages';
add_filter('pre_http_request',function($pre,$args,$url)use($cache){
    if(str_starts_with($url,'https://api.wordpress.org/core/version-check/1.7/')){$body=wp_json_encode(array('offers'=>array(array('version'=>'7.1.3','response'=>'upgrade','php_version'=>'7.4','mysql_version'=>'5.5.5'))));}
    elseif($url==='https://downloads.wordpress.org/release/wordpress-7.1.3.zip'){$body=file_get_contents($cache.'/wordpress-7.1.3.zip');}
    else{return new WP_Error('fixture_no_network','Fixture blocks outbound requests.');}
    return array('response'=>array('code'=>200),'headers'=>array(),'body'=>$body,'cookies'=>array());
},99,3);
mv_expect(get_bloginfo('version')==='6.8.3','Core update starts from the actual pinned WordPress 6.8.3 fixture');
$backup=mv_call($c,'create_backup',array('kind'=>'core'))['result'];
$package=mv_call($c,'prepare_core_package',array('version'=>'7.1.3'));
mv_expect($package['data']['sha256']===hash_file('sha256',$cache.'/wordpress-7.1.3.zip'),'Core update is bound to the exact official 7.1.3 archive bytes');
$result=mv_call($c,'update_core',array('package_id'=>$package['data']['package_id'],'revision'=>$package['revision'],'backup_id'=>$backup['data']['backup_id']),true)['result'];
mv_expect($result['stage']==='files-updated'&&!$result['database_upgrade_completed'],'Native core updater distinguishes file replacement from the next-request database upgrade');
file_put_contents(dirname($fixture['wp']).'/core-update-state.json',wp_json_encode(array('connection_id'=>$c['id'],'update_id'=>$result['update_id'])));
echo wp_json_encode(array('checks'=>$checks,'count'=>count($checks),'production_touched'=>false));
