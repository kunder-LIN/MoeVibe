<?php
// CLI-only fixture mutations/assertions, excluded from the installable plugin.
if (PHP_SAPI !== 'cli') { exit; }
$state=json_decode(file_get_contents(getenv('MOEVIBE_NATIVE_STATE')),true);
$_SERVER['HTTPS']='on';$_SERVER['HTTP_HOST']=parse_url($state['url'],PHP_URL_HOST).':'.parse_url($state['url'],PHP_URL_PORT);
require $state['wp'].'/wp-load.php';wp_set_current_user(1);
$input=json_decode(stream_get_contents(STDIN),true);$result=null;
switch($input['action']){
    case 'snapshot_action':
        $r=MoeVibe_Store::get('connection',$input['id']);$d=$r['data'];
        $d['permission_snapshot']['actions']=array_values(array_diff($d['permission_snapshot']['actions'],array($input['tool'])));
        if($input['allow']){$d['permission_snapshot']['actions'][]=$input['tool'];}
        MoeVibe_Store::update('connection',$r['id'],array('data'=>$d));$result=true;break;
    case 'token_counts':
        global $wpdb;$result=array();foreach(array('access','refresh') as $kind){$result[$kind]=(int)$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE kind=%s AND connection_id=%s',MoeVibe_Store::table(),$kind,$input['id']));}break;
    case 'owner_cap': $u=get_userdata(1);if($input['allowed']){$u->remove_cap($input['cap']);}else{$u->add_cap($input['cap'],false);}$result=true;break;
    case 'edit': $result=wp_update_post(array('ID'=>$input['id'],'post_title'=>'Changed by human after proposal'),true);break;
    case 'expire': MoeVibe_Store::update($input['kind'],$input['id'],array('expires_at'=>time()-1));$result=true;break;
    case 'legacy':
        $id=wp_insert_user(array('user_login'=>'legacy_synthetic','user_pass'=>wp_generate_password(32),'role'=>MoeArt_Site_Bridge::ROLE));
        update_option(MoeArt_Site_Bridge::ACCESS,array($id=>array('enabled'=>true,'scopes'=>MoeArt_Site_Bridge::SCOPES)),false);
        $password=WP_Application_Passwords::create_new_application_password($id,array('name'=>'synthetic fixture'));
        $result=array('user'=>'legacy_synthetic','password'=>$password[0]);break;
    case 'connection':
        $r=MoeVibe_Store::connection($input['id']);$u=get_userdata((int)$r['subject_id']);
        $result=array('roles'=>$u->roles,'can_edit'=>user_can($u,'edit_posts'),'can_manage'=>user_can($u,'manage_options'),'app_passwords'=>wp_is_application_passwords_available_for_user($u));break;
    case 'storage':
        global $wpdb;$raw=implode('', $wpdb->get_col('SELECT data FROM '.$wpdb->prefix.'moevibe_records'));
        $result=array('contains_token'=>str_contains($raw,$input['token']),'contains_content'=>str_contains($raw,'保留的重要文字'),
            'private_key_plaintext'=>str_contains((string)get_option('moevibe_oauth_keys_v1'),'PRIVATE KEY'));break;
    case 'role_expand':
        $r=MoeVibe_Store::get('connection',$input['id']);$u=get_userdata((int)$r['subject_id']);$u->add_cap('manage_options');$result=true;break;
}
echo wp_json_encode($result);
