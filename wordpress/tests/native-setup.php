<?php
// Synthetic, disposable native WordPress fixture. Never point this at a live site.
$state = json_decode(file_get_contents(getenv('MOEVIBE_NATIVE_STATE')),true,64,JSON_THROW_ON_ERROR);
$db = new mysqli('127.0.0.1','root','',null,$state['db_port']);
$db->query('CREATE DATABASE moevibe_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$password = $db->real_escape_string($state['db_password']);
$db->query("CREATE USER 'moevibe_test'@'127.0.0.1' IDENTIFIED BY '$password'");
$db->query("GRANT ALL ON moevibe_test.* TO 'moevibe_test'@'127.0.0.1'");
$config = array('DB_NAME'=>'moevibe_test','DB_USER'=>'moevibe_test','DB_PASSWORD'=>$state['db_password'],'DB_HOST'=>'127.0.0.1:'.$state['db_port'],
    'DB_CHARSET'=>'utf8mb4','DB_COLLATE'=>'','WP_HOME'=>$state['url'],'WP_SITEURL'=>$state['url'],'DISABLE_WP_CRON'=>true,
    'WP_ENVIRONMENT_TYPE'=>'local','WP_DEBUG'=>false,'AUTOMATIC_UPDATER_DISABLED'=>true,'WP_AUTO_UPDATE_CORE'=>false,'FS_METHOD'=>'direct');
foreach(array('AUTH_KEY','SECURE_AUTH_KEY','LOGGED_IN_KEY','NONCE_KEY','AUTH_SALT','SECURE_AUTH_SALT','LOGGED_IN_SALT','NONCE_SALT') as $key){$config[$key]=bin2hex(random_bytes(32));}
$php="<?php\n";
foreach($config as $key=>$value){$php.='define('.var_export($key,true).','.var_export($value,true).");\n";}
$php.='$table_prefix = "wp_";' . "\nif (!defined('ABSPATH')) { define('ABSPATH', __DIR__ . '/'); }\nrequire_once ABSPATH . 'wp-settings.php';\n";
file_put_contents($state['wp'].'/wp-config.php',$php);
$_SERVER['HTTPS']='on'; $_SERVER['HTTP_HOST']=parse_url($state['url'],PHP_URL_HOST).':'.parse_url($state['url'],PHP_URL_PORT);
define('WP_INSTALLING',true);
require $state['wp'].'/wp-load.php';
add_filter('pre_wp_mail',fn()=>true);
require_once ABSPATH.'wp-admin/includes/upgrade.php';
wp_install('MoeVibe 隔離驗證站','moevibe_owner','owner@example.invalid',false,'',$state['admin_password']);
require_once ABSPATH.'wp-admin/includes/plugin.php';
$result=activate_plugin('moeart-site-bridge/moeart-site-bridge.php');
if(is_wp_error($result)){fwrite(STDERR,'Plugin activation failed: '.$result->get_error_code());exit(1);}
if(!empty($state['integrations'])){
    foreach(array('woocommerce/woocommerce.php','contact-form-7/wp-contact-form-7.php')as $plugin){
        $r=activate_plugin($plugin);if(is_wp_error($r)){fwrite(STDERR,'Fixture activation failed: '.$r->get_error_code());exit(1);}
    }
}
$other=wp_insert_user(array('user_login'=>'test_editor','user_pass'=>wp_generate_password(32),'role'=>'editor','user_email'=>'editor@example.invalid'));
wp_insert_post(array('post_title'=>'Published content stays published','post_content'=>'public content','post_status'=>'publish','post_author'=>1));
wp_insert_post(array('post_title'=>'Other author private draft','post_content'=>'private content','post_status'=>'draft','post_author'=>$other));
echo wp_json_encode(array('wordpress'=>get_bloginfo('version'),'plugin'=>MoeVibe_Store::VERSION,'activated'=>true,'db'=> $db->server_info));
