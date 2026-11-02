<?php
require __DIR__.'/management-bootstrap.php';
$state=json_decode(file_get_contents(dirname($fixture['wp']).'/core-update-state.json'),true);$c=MoeVibe_Store::connection($state['connection_id']);$c['token_scopes']=$c['data']['scopes'];$c['token_expires']=time()+600;
$update=mv_call($c,'read_core_update',array('update_id'=>$state['update_id']));
mv_expect(get_bloginfo('version')==='7.1.3'&&$update['data']['loaded_version']==='7.1.3','New request loads the upgraded WordPress 7.1.3 core');
$result=mv_call($c,'finish_core_update',array('update_id'=>$state['update_id'],'revision'=>$update['revision']),true)['result'];global $wp_db_version;
mv_expect($result['data']['stage']==='completed'&&(int)get_option('db_version')===(int)$wp_db_version,'Native WordPress database upgrade completes and reads back the new schema version');
echo wp_json_encode(array('checks'=>$checks,'count'=>count($checks),'production_touched'=>false));
