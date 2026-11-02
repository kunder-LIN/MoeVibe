<?php
if (!defined('ABSPATH')) { exit; }

require_once dirname(__DIR__) . '/lib/autoload.php';
foreach (array('store','mutation','operation-result','management','limits','artifacts','management-content','frontend','management-media','media-transfer','management-site','management-users','management-maintenance','management-jobs','database-snapshot','management-backup','management-packages','plugin-archive','plugin-update','github-releases','updater','management-integrations','source','runner','recovery','deployment-health','development','profiles','registry','inventory','oauth-entities','oauth-refresh','oauth','oauth-device','operation-summary','operations','http','native-admin','cli','codex','development-ui','admin') as $module) { require_once __DIR__ . '/' . $module . '.php'; }
MoeVibe_Deployment_Health::boot();
add_action('wp_ajax_moevibe_preview_progress',array('MoeVibe_Development_UI','progress'));
MoeVibe_HTTP::boot();
MoeVibe_Native_Admin::boot();
MoeVibe_Admin::boot();
MoeVibe_Updater::boot();
MoeVibe_Site::boot();
MoeVibe_Maintenance::boot();
MoeVibe_Jobs::boot();
add_action('moevibe_cleanup', array('MoeVibe_Store','cleanup'));
add_action('admin_init', function () {
    if (current_user_can('manage_options') && get_option('moevibe_schema_version') !== MoeVibe_Store::VERSION) { MoeArt_Site_Bridge::activate(); }
});
add_filter('wp_is_application_passwords_available_for_user', function ($available,$user) {
    return get_user_meta($user->ID,'moevibe_internal_account',true) ? false : $available;
}, 10, 2);
add_filter('wp_authenticate_user',function($user){
    return get_user_meta($user->ID,'moevibe_internal_account',true) ? new WP_Error('moevibe_service_account','This service account cannot sign in interactively.') : $user;
});
register_deactivation_hook(dirname(__DIR__).'/moeart-site-bridge.php',function(){
    MoeVibe_Store::lock(function(){
        $settings=MoeVibe_Store::settings();$settings['enabled']=false;update_option(MoeVibe_Store::SETTINGS,$settings,false);
        MoeVibe_Native_Admin::revoke_all();
    });
    MoeVibe_Updater::deactivate();
    wp_clear_scheduled_hook('moevibe_cleanup');flush_rewrite_rules(false);
});
