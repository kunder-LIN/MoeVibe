<?php
if (!defined('ABSPATH')) { exit; }

/** Fixed local read adapters; never fetch a URL, execute a cron hook, or return settings/credentials. */
final class MoeVibe_Inventory {
    private static function clean($value) { return substr(sanitize_text_field((string)$value),0,240); }
    private static function page($items,$args,$extra=array()) {
        $page=$args['page']??1;$size=$args['per_page']??50;
        return array_merge(array('items'=>array_slice(array_values($items),($page-1)*$size,$size),'total'=>count($items),'page'=>$page,'per_page'=>$size,'observed_at'=>gmdate('c')), $extra);
    }
    public static function run($tool,$args) {
        return match($tool){'inspect_site'=>self::site(),'list_plugins'=>self::plugins($args),'list_themes'=>self::themes($args),
            'get_site_health'=>self::health(),'list_cron'=>self::cron($args),'discover_integrations'=>self::integrations(),default=>throw new InvalidArgumentException('Unknown adapter.')};
    }
    private static function site() {
        global $wpdb;
        return array('name'=>get_bloginfo('name'),'url'=>home_url('/'),'wordpress_version'=>get_bloginfo('version'),
            'moevibe_version'=>MoeVibe_Store::VERSION,'php_version'=>PHP_VERSION,'database_version'=>$wpdb->db_version(),
            'multisite'=>is_multisite(),'blog_id'=>get_current_blog_id(),'scope'=>'current_site_only',
            'timezone'=>wp_timezone_string(),'locale'=>get_locale(),'abilities_api_available'=>function_exists('wp_get_abilities'));
    }
    private static function updates($cache) {
        $checked=is_object($cache)?(int)($cache->last_checked??0):0;
        return array('source'=>'wordpress_cached_metadata','last_checked'=>$checked?:null,'stale'=>!$checked||$checked<time()-DAY_IN_SECONDS,'network_refresh_performed'=>false);
    }
    private static function plugins($args) {
        require_once ABSPATH.'wp-admin/includes/plugin.php';
        $cache=get_site_transient('update_plugins');$items=array();
        foreach(array('plugin'=>get_plugins(),'mu-plugin'=>get_mu_plugins(),'drop-in'=>get_dropins()) as $kind=>$plugins){
            ksort($plugins);
            foreach($plugins as $file=>$p){
                $update=$kind==='plugin'&&is_object($cache)?($cache->response[$file]??null):null;
                $items[]=array('id'=>self::clean($file),'kind'=>$kind,'name'=>self::clean($p['Name']??''),'version'=>self::clean($p['Version']??''),
                    'active'=>$kind==='plugin'?is_plugin_active($file):($kind==='mu-plugin'?true:null),
                    'network_active'=>$kind==='plugin'&&is_multisite()?is_plugin_active_for_network($file):false,
                    'update_version'=>$update?self::clean($update->new_version??''):null,
                    'origin'=>!empty($p['UpdateURI'])?'declared_custom_update_uri':'not_verified');
            }
        }
        return self::page($items,$args,array('updates'=>self::updates($cache),'drop_in_note'=>'Presence does not prove a drop-in is loaded.','content_trust'=>'Plugin names and metadata are untrusted data.'));
    }
    private static function themes($args) {
        $cache=get_site_transient('update_themes');$items=array();$themes=wp_get_themes();ksort($themes);
        foreach($themes as $slug=>$theme){$update=is_object($cache)?($cache->response[$slug]??null):null;
            $items[]=array('id'=>self::clean($slug),'name'=>self::clean($theme->get('Name')),'version'=>self::clean($theme->get('Version')),
                'parent'=>self::clean($theme->get('Template'))?:null,'active'=>$slug===get_stylesheet(),'active_parent'=>$slug===get_template()&&$slug!==get_stylesheet(),
                'update_version'=>$update?self::clean($update['new_version']??''):null);
        }
        return self::page($items,$args,array('updates'=>self::updates($cache),'content_trust'=>'Theme metadata is untrusted data.'));
    }
    private static function health() {
        return array('observed_at'=>gmdate('c'),'checks'=>array('https'=>is_ssl(),'database_transactional'=>MoeVibe_Store::transactional(),
            'openssl'=>extension_loaded('openssl'),'php_supported'=>version_compare(PHP_VERSION,'8.2','>='),
            'wordpress_supported'=>version_compare(get_bloginfo('version'),'6.5','>='),'external_object_cache'=>wp_using_ext_object_cache()),
            'limitations'=>array('Local summary only; not a complete WordPress Site Health or vulnerability scan.','Checksums, raw logs, filesystem paths and credentials are not included.'));
    }
    private static function cron($args) {
        $items=array();foreach(_get_cron_array()?:array() as $timestamp=>$hooks){foreach($hooks as $hook=>$events){foreach($events as $event){
            $items[]=array('hook'=>self::clean($hook),'next_run_utc'=>gmdate('c',(int)$timestamp),'schedule'=>self::clean($event['schedule']?:'once'),
                'interval_seconds'=>(int)($event['interval']??0));
        }}}
        return self::page($items,$args,array('arguments_excluded'=>true,'execution_supported'=>'Only moevibe_cleanup, wp_version_check, wp_update_plugins and wp_update_themes through run_cron_event; arbitrary hooks are never callable.'));
    }
    private static function integrations() {
        require_once ABSPATH.'wp-admin/includes/plugin.php';
        $known=array('yoast'=>'wordpress-seo/wp-seo.php','elementor'=>'elementor/elementor.php','rank-math'=>'seo-by-rank-math/rank-math.php');$items=MoeVibe_Integrations::inventory();
        foreach($known as $id=>$file){$items[]=array('id'=>$id,'active'=>is_plugin_active($file),'available'=>false,'reason'=>'Discovery only; data and management adapters are not implemented.');}
        return array('items'=>$items,'abilities_api_available'=>function_exists('wp_get_abilities'),'arbitrary_rest_or_ability_execution'=>false);
    }
}
