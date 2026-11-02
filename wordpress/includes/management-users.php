<?php
if (!defined('ABSPATH')) { exit; }

final class MoeVibe_Users {
    const ROLES=array('subscriber','contributor','author','editor');
    public static function available($scope) { return !is_multisite(); }
    public static function user($c,$id,$write=false) {
        $u=get_userdata($id);if(!$u||get_user_meta($id,'moevibe_internal_account',true)||in_array(MoeArt_Site_Bridge::ROLE,$u->roles,true)){throw new RuntimeException('User is unavailable.');}
        MoeVibe_Management::limit($c,'user_ids',$id);
        if($write){
            MoeVibe_Management::cap('edit_user',$id);
            if(user_can($u,'manage_options')||user_can($u,'promote_users')||$id===(int)$c['owner_id']||is_super_admin($id)){throw new RuntimeException('Privileged and owning accounts must be managed in the native administrator interface.');}
        }
        return $u;
    }
    public static function model($u) { $roles=$u->roles;sort($roles);return array('id'=>(int)$u->ID,'login'=>$u->user_login,'display_name'=>$u->display_name,'roles'=>$roles,'registered'=>$u->user_registered); }
    public static function state($c,$id,$write=false) {
        $u=self::user($c,$id,$write);$state=self::model($u);
        // Changes in private fields invalidate a proposal without returning the fields.
        $state['personal_revision']=MoeVibe_Management::revision(array($u->user_email,$u->first_name,$u->last_name,$u->user_url,$u->allcaps));return $state;
    }
    private static function role($role) {
        $obj=get_role($role);if(!in_array($role,self::ROLES,true)||!$obj){throw new InvalidArgumentException('Unsupported role.');}
        foreach(array('manage_options','promote_users','create_users','edit_users','delete_users','install_plugins','edit_plugins','edit_themes')as $cap){if(!empty($obj->capabilities[$cap])){throw new RuntimeException('This role has privileged custom capabilities; use the native administrator interface.');}}
    }
    public static function prepare($c,$tool,$a) {
        if($tool==='create_user'){
            if(!empty($c['data']['data_limits']['user_ids'])){throw new RuntimeException('Creation requires an unrestricted user-ID range.');}
            self::role($a['role']);if(!validate_username($a['login'])||str_starts_with(strtolower($a['login']),'moevibe_')||!is_email($a['email'])){throw new InvalidArgumentException('Invalid user login or email.');}
            if(username_exists($a['login'])||email_exists($a['email'])){throw new RuntimeException('An account already uses this login or email.');}
            return array('login'=>$a['login'],'email'=>$a['email'],'role'=>$a['role'],'notification'=>'No notification is sent by MoeVibe; third-party account hooks may run.');
        }
        $write=!str_starts_with($tool,'request_privacy_');$u=self::user($c,$a['id'],$write);$state=self::state($c,$a['id'],$write);
        if($tool==='update_user'){
            if(!array_intersect(array_keys($a),array('display_name','first_name','last_name','url'))){throw new InvalidArgumentException('Provide a user field.');}
            if(array_intersect(array_keys($a),array('first_name','last_name','url'))){MoeVibe_Management::scope($c,'users:personal');foreach(array('first_name','last_name','url')as $key){if(isset($a[$key])&&!in_array($key,$c['data']['data_limits']['personal_fields']??array(),true)){throw new RuntimeException('Personal field is outside this grant.');}}}
            if(!empty($a['url'])&&!wp_http_validate_url($a['url'])){throw new InvalidArgumentException('Use a public HTTP(S) profile URL.');}
        }
        if($tool==='change_user_role'){MoeVibe_Management::cap('promote_user',$a['id']);self::role($a['role']);}
        if($tool==='delete_user'){
            MoeVibe_Management::cap('delete_user',$a['id']);$to=self::user($c,$a['reassign_to']);
            if($to->ID===$u->ID){throw new InvalidArgumentException('Choose another content owner.');}
            MoeVibe_Management::cap('edit_user',$to->ID);
        }
        if(str_starts_with($tool,'request_privacy_')&&user_can($u,'manage_options')){throw new RuntimeException('Administrator privacy requests must be initiated in the native interface.');}
        return $state;
    }
    public static function guard($c,$tool,$a,$state) {
        if($tool==='delete_user'){
            global $wpdb;
            // Match wp_delete_user's complete core reassignment set. WP_Query's
            // "any" omits trash, auto-drafts, revisions and excluded post types.
            $ids=$wpdb->get_col($wpdb->prepare('SELECT ID FROM %i WHERE post_author=%d ORDER BY ID LIMIT 101',$wpdb->posts,$a['id']));
            if($ids===null||$wpdb->last_error!==''){throw new RuntimeException('Could not enumerate authored content.');}
            if(count($ids)>100){throw new RuntimeException('Reassign large accounts in the native administrator interface.');}
            $links=$wpdb->get_var($wpdb->prepare('SELECT link_id FROM %i WHERE link_owner=%d LIMIT 1',$wpdb->links,$a['id']));
            if($wpdb->last_error!==''||$links!==null){throw new RuntimeException('Reassign legacy links in the native administrator interface.');}
            $posts=array();foreach($ids as $id){$p=MoeVibe_Content::post($c,(int)$id,'edit_post');$posts[]=MoeVibe_Content::model($p);}
            return array('content'=>$posts,'reassign_to'=>self::state($c,$a['reassign_to']),'side_effects'=>'WordPress deletion hooks may remove third-party data.');
        }
        return null;
    }
    public static function run($c,$tool,$a) {
        if($tool==='list_users'){
            $p=MoeVibe_Management::page($a);$q=$p+array('orderby'=>'ID','order'=>'ASC');$ids=$c['data']['data_limits']['user_ids']??array();if($ids){$q['include']=$ids;}
            $out=array();foreach(get_users($q)as $u){try{$out[]=MoeVibe_Management::versioned(self::state($c,(int)$u->ID));}catch(RuntimeException $e){continue;}}return array('items'=>$out);
        }
        if($tool==='read_user'){return MoeVibe_Management::versioned(self::state($c,$a['id']));}
        if($tool==='read_user_personal'){
            if(array_diff($a['fields'],$c['data']['data_limits']['personal_fields']??array())){throw new RuntimeException('Requested personal field is outside this grant.');}
            $u=self::user($c,$a['id']);$out=array('id'=>$a['id']);foreach($a['fields']as $field){$out[$field]=$u->{array('email'=>'user_email','url'=>'user_url')[$field]??$field};}return MoeVibe_Management::versioned($out);
        }
        self::prepare($c,$tool,$a);
        if($tool==='create_user'){
            $id=MoeVibe_Management::result(wp_insert_user(array('user_login'=>$a['login'],'user_email'=>$a['email'],'user_pass'=>wp_generate_password(64,true,true),'display_name'=>sanitize_text_field($a['display_name']??$a['login']),'role'=>$a['role'])));
            return MoeVibe_Management::versioned(self::state($c,(int)$id));
        }
        if($tool==='update_user'){
            $data=array('ID'=>$a['id']);foreach(array('display_name','first_name','last_name','url')as $key){if(isset($a[$key])){$data[$key==='url'?'user_url':$key]=sanitize_text_field($a[$key]);}}
            MoeVibe_Management::result(wp_update_user($data));clean_user_cache($a['id']);return MoeVibe_Management::versioned(self::state($c,$a['id']));
        }
        if($tool==='change_user_role'){
            $u=self::user($c,$a['id'],true);$u->set_role($a['role']);clean_user_cache($a['id']);$state=self::state($c,$a['id']);if($state['roles']!==array($a['role'])){throw new RuntimeException('Role readback failed.');}return MoeVibe_Management::versioned($state);
        }
        if($tool==='delete_user'){
            require_once ABSPATH.'wp-admin/includes/user.php';if(!wp_delete_user($a['id'],$a['reassign_to'])||get_userdata($a['id'])){throw new RuntimeException('User deletion was not confirmed.');}return array('id'=>$a['id'],'deleted'=>true,'content_reassigned_to'=>$a['reassign_to']);
        }
        if(str_starts_with($tool,'request_privacy_')){
            $export=$tool==='request_privacy_export';$u=self::user($c,$a['id']);$id=MoeVibe_Management::result(wp_create_user_request($u->user_email,$export?'export_personal_data':'remove_personal_data',array('moevibe_connection'=>$c['id'])));
            return array('request_id'=>$id,'status'=>'request-pending','completed'=>false,'owner_url'=>admin_url($export?'export-personal-data.php':'erase-personal-data.php'),'next_step'=>'Owner sends verification and completes the native WordPress privacy workflow. No personal-data archive is returned to AI.');
        }
        throw new InvalidArgumentException('Unknown user action.');
    }
}
