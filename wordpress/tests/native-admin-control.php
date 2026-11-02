<?php
// CLI-only control of a synthetic loopback fixture; never packaged or served.
require __DIR__.'/management-bootstrap.php';
$path=dirname(getenv('MOEVIBE_NATIVE_STATE')).'/native-admin-browser.json';
$data=json_decode(file_get_contents($path),true,16,JSON_THROW_ON_ERROR);
if(!in_array(wp_parse_url($data['url'],PHP_URL_HOST),array('127.0.0.1','localhost','::1'),true)){throw new RuntimeException('Loopback fixture required.');}
$c=MoeVibe_Store::connection($data['connection_id']);
if(!$c){throw new RuntimeException('Synthetic connection unavailable.');}
$c['token_scopes']=$c['data']['scopes'];$c['token_expires']=time()+900;
if(($argv[1]??'')==='revoke'){
    $r=mv_call($c,'revoke_admin_session',array('session_id'=>$data['session_id']));
    echo wp_json_encode(array('status'=>$r['result']['status']));
}elseif(($argv[1]??'')==='renew'){
    $r=mv_call($c,'create_admin_session',array('minutes'=>15))['result'];
    $data['session_id']=$r['session_id'];$data['login_url']=$r['login_url'];
    file_put_contents($path,wp_json_encode($data));
    echo wp_json_encode(array('status'=>'ready'));
}else{throw new RuntimeException('Unsupported fixture action.');}
