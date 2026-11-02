<?php
require __DIR__.'/management-bootstrap.php';
$c=mv_connection();require_once ABSPATH.'wp-admin/includes/plugin.php';require_once ABSPATH.'wp-admin/includes/class-wp-upgrader.php';
$cache=dirname(__DIR__,2).'/.cache/integration-packages';
// Actual upstream ZIP bytes, with network responses fixed to those bytes. No HTTP,
// updates, emails, or activation is sent to the real site or a real provider.
$network=function($pre,$args,$url)use($cache){
    if($url==='https://api.wordpress.org/plugins/info/1.2/?action=plugin_information&request[slug]=contact-form-7'){$body=wp_json_encode(array('slug'=>'contact-form-7','version'=>'6.1.7','requires'=>'6.7','requires_php'=>'7.4'));}
    elseif($url==='https://downloads.wordpress.org/plugin/contact-form-7.6.1.7.zip'){$body=file_get_contents($cache.'/contact-form-7.6.1.7.zip');}
    else{return new WP_Error('fixture_no_network','Blocked in the isolated fixture.');}
    return array('response'=>array('code'=>200),'headers'=>array(),'body'=>$body,'cookies'=>array());
};add_filter('pre_http_request',$network,99,3);
$current=mv_call($c,'read_package_state',array('kind'=>'plugin','slug'=>'contact-form-7'));
mv_call($c,'deactivate_plugin',array('plugin'=>'contact-form-7/wp-contact-form-7.php','revision'=>$current['revision']),true);
mv_expect(!is_plugin_active('contact-form-7/wp-contact-form-7.php'),'Owner-approved deactivation changes the actual WordPress active list');
$backup=mv_call($c,'create_backup',array('kind'=>'plugin','slug'=>'contact-form-7'))['result'];
$current=mv_call($c,'read_package_state',array('kind'=>'plugin','slug'=>'contact-form-7'));
mv_call($c,'delete_plugin',array('slug'=>'contact-form-7','revision'=>$current['revision'],'backup_id'=>$backup['data']['backup_id']),true);
mv_expect(!is_dir(WP_PLUGIN_DIR.'/contact-form-7'),'Removal uses native WordPress deletion with a matching backup');
mv_call($c,'restore_backup',array('backup_id'=>$backup['data']['backup_id'],'revision'=>$backup['revision']),true);
mv_expect(get_plugins('/contact-form-7')['wp-contact-form-7.php']['Version']==='6.1.7'&&!is_plugin_active('contact-form-7/wp-contact-form-7.php'),'Deleted plugin directory is restored from its encrypted backup without activation');
$current=mv_call($c,'read_package_state',array('kind'=>'plugin','slug'=>'contact-form-7'));
mv_call($c,'delete_plugin',array('slug'=>'contact-form-7','revision'=>$current['revision'],'backup_id'=>$backup['data']['backup_id']),true);
ob_start();$upgrader=new Plugin_Upgrader(new Automatic_Upgrader_Skin());$installed=$upgrader->install($cache.'/contact-form-7.6.1.6.zip');ob_end_clean();
mv_expect(!is_wp_error($installed)&&get_plugins('/contact-form-7')['wp-contact-form-7.php']['Version']==='6.1.6','Previous official Contact Form 7 release is installed as the update fixture');
$old=mv_call($c,'create_backup',array('kind'=>'plugin','slug'=>'contact-form-7'))['result'];
$package=mv_call($c,'prepare_plugin_package',array('slug'=>'contact-form-7','version'=>'6.1.7'));
$updated=mv_call($c,'update_plugin',array('package_id'=>$package['data']['package_id'],'revision'=>$package['revision'],'backup_id'=>$old['data']['backup_id']),true);
mv_expect($updated['result']['installed_version']==='6.1.7'&&get_plugins('/contact-form-7')['wp-contact-form-7.php']['Version']==='6.1.7','Fixed approved official ZIP updates native plugin files from 6.1.6 to 6.1.7');
mv_expect(!is_plugin_active('contact-form-7/wp-contact-form-7.php'),'Updating an inactive package does not implicitly activate it');
mv_denied(fn()=>mv_call($c,'update_plugin',array('package_id'=>$package['data']['package_id'],'revision'=>$package['revision'],'backup_id'=>$old['data']['backup_id'])),'An old backup cannot authorize a second update against changed package files');
$restored=mv_call($c,'restore_backup',array('backup_id'=>$old['data']['backup_id'],'revision'=>$old['revision']),true);
mv_expect($restored['status']==='succeeded'&&get_plugins('/contact-form-7')['wp-contact-form-7.php']['Version']==='6.1.6','Encrypted package backup restores the exact prior official version');
$current=mv_call($c,'read_package_state',array('kind'=>'plugin','slug'=>'contact-form-7'));
mv_call($c,'activate_plugin',array('plugin'=>'contact-form-7/wp-contact-form-7.php','revision'=>$current['revision']),true);
mv_expect(is_plugin_active('contact-form-7/wp-contact-form-7.php'),'Explicit activation is a separate owner-approved operation');
mv_denied(fn()=>mv_call($c,'read_package_state',array('kind'=>'plugin','slug'=>'moeart-site-bridge')),'MoeVibe authorization code is excluded from package replacement targets');
echo wp_json_encode(array('checks'=>$checks,'count'=>count($checks),'real_package_bytes'=>true,'network_fixture'=>'Pinned official metadata and ZIP bytes; all outbound requests blocked','production_touched'=>false));
