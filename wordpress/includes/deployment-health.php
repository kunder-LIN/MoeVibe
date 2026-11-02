<?php
if (!defined('ABSPATH')) { exit; }

/** Fixed-site probes. No caller URL, cookies, bearer token, redirect or response body is retained. */
final class MoeVibe_Deployment_Health {
    public static function boot() {
        add_action('wp_ajax_nopriv_moevibe_health_probe',array(__CLASS__,'probe'));
        add_action('wp_ajax_moevibe_health_probe',array(__CLASS__,'probe'));
    }
    public static function probe() {
        $ticket=$_SERVER['HTTP_X_MOEVIBE_HEALTH']??'';
        if(!is_string($ticket)||!preg_match('/^[a-f0-9]{64}$/D',$ticket)){status_header(404);exit;}
        $key='moevibe_health_'.hash('sha256',$ticket);$record=get_transient($key);
        if(!is_array($record)||($record['expires']??0)<time()){status_header(404);exit;}
        nocache_headers();
        wp_send_json(array('proof'=>hash_hmac('sha256','moevibe-bootstrap-v1',$ticket),'mcp_ready'=>MoeVibe_Store::ready(),'bridge_version'=>MoeVibe_Store::VERSION),200);
    }
    private static function fixed($url) {
        $p=wp_parse_url($url);
        if(!$p||!isset($p['host'])||isset($p['user'])||isset($p['pass'])||isset($p['fragment'])||!in_array($p['scheme']??'',array('https','http'),true)
            ||($p['scheme']==='http'&&!in_array($p['host'],array('127.0.0.1','[::1]','localhost'),true))){throw new RuntimeException('Health checks require HTTPS or local loopback site URLs.');}
        return $url;
    }
    public static function check($expected_bridge_version=null,$expected_ready=true) {
        $ticket=bin2hex(random_bytes(32));$key='moevibe_health_'.hash('sha256',$ticket);
        if(!set_transient($key,array('expires'=>time()+45),45)){throw new RuntimeException('Cannot prepare the site health probe.');}
        $checks=array();
        try{
            $targets=array('frontend'=>add_query_arg('moevibe_health',bin2hex(random_bytes(12)),home_url('/')),
                'wordpress_bootstrap'=>add_query_arg('action','moevibe_health_probe',admin_url('admin-ajax.php')));
            foreach($targets as $name=>$url){
                $response=wp_remote_get(self::fixed($url),array('timeout'=>8,'redirection'=>0,'sslverify'=>true,'limit_response_size'=>65536,
                    'cookies'=>array(),'headers'=>array('X-MoeVibe-Health'=>$ticket,'Cache-Control'=>'no-cache, no-store')));
                $code=is_wp_error($response)?0:(int)wp_remote_retrieve_response_code($response);
                $ok=$code===200;
                if($ok&&$name==='wordpress_bootstrap'){
                    $body=json_decode(wp_remote_retrieve_body($response),true);
                    $ok=is_array($body)&&is_string($body['proof']??null)&&hash_equals(hash_hmac('sha256','moevibe-bootstrap-v1',$ticket),$body['proof'])&&($body['mcp_ready']??null)===$expected_ready;
                    if($expected_bridge_version!==null){$ok=$ok&&($body['bridge_version']??null)===$expected_bridge_version;}
                }
                $checks[]=array('name'=>$name,'status'=>$ok?'passed':'failed','http_status'=>$code);
            }
        }finally{delete_transient($key);}
        return array('passed'=>!array_filter($checks,fn($c)=>$c['status']!=='passed'),'checks'=>$checks,'checked_at'=>gmdate('c'));
    }
}
