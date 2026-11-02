<?php
if (!defined('ABSPATH')) { exit; }

final class MoeVibe_Maintenance {
    const HOOKS=array('moevibe_cleanup','wp_version_check','wp_update_plugins','wp_update_themes');
    public static function available($scope) { return !is_multisite(); }
    public static function boot() {
        add_action('template_redirect',function(){
            $state=(array)get_option('moevibe_maintenance',array());
            if(empty($state['until'])||(int)$state['until']<=time()||current_user_can('manage_options')){return;}
            status_header(503);nocache_headers();header('Retry-After: '.max(1,min(3600,(int)$state['until']-time())));
            wp_die('網站正在維護，請稍後再試。','網站維護中',array('response'=>503));
        },0);
    }
    public static function cron($hook) {
        if(!in_array($hook,self::HOOKS,true)){throw new InvalidArgumentException('This cron hook is not registered for AI execution.');}
        $events=array();foreach(_get_cron_array()as $timestamp=>$hooks){if(isset($hooks[$hook])){foreach($hooks[$hook]as $entry){
            if(!empty($entry['args'])){throw new RuntimeException('Only the registered no-argument cron event is supported.');}
            $events[]=array('timestamp'=>(int)$timestamp,'schedule'=>$entry['schedule'],'interval'=>$entry['interval']??null);
        }}}
        return array('hook'=>$hook,'events'=>$events,'effect'=>$hook==='moevibe_cleanup'?'Expire old MoeVibe records':'Contact WordPress.org for update metadata; does not install an update');
    }
    public static function prepare($c,$tool,$a) {
        if($tool==='purge_cache'){return array('target'=>$a['target'],'persistent_object_cache'=>wp_using_ext_object_cache());}
        if(in_array($tool,array('run_cron_event','manage_cron_event'),true)){
            $state=self::cron($a['hook']);
            if($tool==='manage_cron_event'){
                if($a['hook']==='moevibe_cleanup'){throw new RuntimeException('Authorization cleanup cannot be cancelled.');}
                if(!$a['cancel']&&(!isset($a['timestamp'],$a['schedule'])||$a['timestamp']<time()+60||$a['timestamp']>time()+MONTH_IN_SECONDS)){throw new InvalidArgumentException('Provide a schedule and a future time within 30 days.');}
            }return $state;
        }
        if($tool==='toggle_maintenance'){return array('settings'=>(array)get_option('moevibe_maintenance',array()),'requested_enabled'=>$a['enabled'],'duration_minutes'=>$a['minutes']??15,'recovery'=>'Automatically expires; wp-login.php, wp-admin and MCP remain reachable.');}
        throw new InvalidArgumentException('Unknown maintenance action.');
    }
    public static function run($c,$tool,$a) {
        if($tool==='read_cron_event'){return MoeVibe_Management::versioned(self::cron($a['hook']));}
        self::prepare($c,$tool,$a);
        if($tool==='purge_cache'){
            if($a['target']==='object-cache'){if(!wp_cache_flush()){throw new RuntimeException('Object cache adapter did not confirm purge.');}}
            else{flush_rewrite_rules(false);}
            return array('purged'=>$a['target'],'adapter'=>'wordpress-core');
        }
        if($tool==='run_cron_event'){
            // This is a closed dispatch, never a caller-selected do_action/eval gateway.
            switch($a['hook']){case 'moevibe_cleanup':MoeVibe_Store::cleanup();break;case 'wp_version_check':wp_version_check();break;case 'wp_update_plugins':wp_update_plugins();break;case 'wp_update_themes':wp_update_themes();break;}
            return array('executed'=>$a['hook'],'state'=>MoeVibe_Management::versioned(self::cron($a['hook'])));
        }
        if($tool==='manage_cron_event'){
            $r=wp_clear_scheduled_hook($a['hook'],array(),true);MoeVibe_Management::result($r);
            if(!$a['cancel']){MoeVibe_Management::result(wp_schedule_event($a['timestamp'],$a['schedule'],$a['hook'],array(),true));}
            return MoeVibe_Management::versioned(self::cron($a['hook']));
        }
        if($tool==='toggle_maintenance'){
            $state=array('until'=>$a['enabled']?time()+($a['minutes']??15)*MINUTE_IN_SECONDS:0,'owner_id'=>(int)$c['owner_id']);update_option('moevibe_maintenance',$state,false);
            if(get_option('moevibe_maintenance')!==$state){throw new RuntimeException('Maintenance readback failed.');}return array('enabled'=>$a['enabled'],'expires_at'=>$state['until']?gmdate('c',$state['until']):null);
        }
        throw new InvalidArgumentException('Unknown maintenance action.');
    }
}
