<?php
require __DIR__.'/management-bootstrap.php';
if (!str_starts_with($fixture['url'],'https://127.0.0.1:')) { throw new RuntimeException('Loopback fixture required'); }
MoeVibe_OAuth::setup_keys();update_option(MoeVibe_Store::SETTINGS,array('enabled'=>true,'registration'=>true),false);
function dv_json($r){return json_decode((string)$r->getBody(),true,64,JSON_THROW_ON_ERROR);}
function dv_start(){
    $c=MoeVibe_OAuth::register(array('client_name'=>'Synthetic device','redirect_uris'=>array(home_url('/moevibe/oauth/device')),'moevibe_device_flow'=>true));
    if(is_wp_error($c)){throw new RuntimeException('Device registration failed');}
    $v=dv_json(MoeVibe_Device::start(array('client_id'=>$c['client_id'],'resource'=>MoeVibe_HTTP::endpoint(),'scope'=>'read')));
    $id='device-'.hash('sha256',$v['device_code']);
    $body=array('grant_type'=>MoeVibe_Device::GRANT,'client_id'=>$c['client_id'],'resource'=>MoeVibe_HTTP::endpoint(),'device_code'=>$v['device_code']);
    return array($id,$body,$v);
}
function dv_tick($id){$r=MoeVibe_Store::get('device',$id);$d=$r['data'];$d['last_poll']=time()-120;MoeVibe_Store::update('device',$id,array('data'=>$d));}
function dv_consent($id,$allow=true){
    $r=MoeVibe_Store::get('device',$id);$d=$r['data'];$d['session']=hash('sha256',wp_get_session_token());
    MoeVibe_Store::update('device',$id,array('status'=>'approving','owner_id'=>1,'data'=>$d));
    $q=MoeVibe_Store::open($d['sealed'])['query'];$consent=MoeVibe_Store::id();
    MoeVibe_Store::put('consent',$consent,array('sealed'=>MoeVibe_Store::seal($q),'session'=>$d['session']),array('owner_id'=>1,'expires_at'=>time()+600));
    return array($consent,MoeVibe_OAuth::complete($consent,$allow,array('read'),'ask'));
}
mv_expect(in_array(MoeVibe_Device::GRANT,MoeVibe_OAuth::metadata()['grant_types_supported'],true),'Metadata advertises device grant');
list($id,$body,$codes)=dv_start();
$raw=wp_json_encode(MoeVibe_Store::get('device',$id));
mv_expect(!str_contains($raw,$codes['device_code'])&&!str_contains($raw,$codes['user_code']),'Device code and user code are not stored in plaintext');
mv_expect(dv_json(MoeVibe_Device::token($body))['error']==='slow_down','Too-fast polling increases interval');
dv_tick($id);mv_expect(dv_json(MoeVibe_Device::token($body))['error']==='authorization_pending','Pending authorization does not issue credentials');
$bad=$body;$bad['client_id']='foreign';mv_expect(dv_json(MoeVibe_Device::token($bad))['error']==='invalid_grant','Device secret is bound to original client');
$bad=$body;$bad['resource']='https://foreign.invalid/mcp';mv_denied(fn()=>MoeVibe_Device::token($bad),'Wrong resource rejected');
list($consent,$response)=dv_consent($id);
mv_expect($response->getHeaderLine('Location')===home_url('/moevibe/oauth/device?finished=1'),'Browser completion contains neither callback code nor tokens');
mv_denied(fn()=>MoeVibe_OAuth::complete($consent,true,array('read'),'ask'),'Consent cannot be replayed');
dv_tick($id);$token=dv_json(MoeVibe_Device::token($body));
mv_expect(isset($token['access_token'],$token['refresh_token'])&&$token['scope']==='read','Approved device exchanges through native League PKCE and scoped grant');
mv_expect(dv_json(MoeVibe_Device::token($body))['error']==='invalid_grant','Device exchange is single use');
$_SERVER['HTTP_AUTHORIZATION']='Bearer '.$token['access_token'];$principal=MoeVibe_OAuth::principal();
mv_expect($principal['token_scopes']===array('read'),'Device token grants only selected read scope');
$next=dv_json(MoeVibe_OAuth::token(array('grant_type'=>'refresh_token','client_id'=>$body['client_id'],'resource'=>$body['resource'],'refresh_token'=>$token['refresh_token'])));
mv_expect(isset($next['access_token'],$next['refresh_token']),'Device connection uses existing refresh lifecycle');
MoeVibe_Store::update('connection',$principal['id'],array('status'=>'revoked'));$_SERVER['HTTP_AUTHORIZATION']='Bearer '.$next['access_token'];
mv_denied(fn()=>MoeVibe_OAuth::principal(),'Revocation invalidates device-issued credentials');unset($_SERVER['HTTP_AUTHORIZATION']);
list($denied,$b)=dv_start();dv_consent($denied,false);mv_expect(dv_json(MoeVibe_Device::token($b))['error']==='access_denied','Owner denial is returned to polling client');
list($expired,$b)=dv_start();MoeVibe_Store::update('device',$expired,array('expires_at'=>time()-1));
mv_expect(dv_json(MoeVibe_Device::token($b))['error']==='expired_token','Expired device code cannot exchange');
mv_denied(fn()=>dv_consent($expired),'Expired device code cannot gain consent');
global $wpdb;$wpdb->query("DELETE FROM ".MoeVibe_Store::table()." WHERE kind='rate'");
echo wp_json_encode(array('passed'=>count($checks),'checks'=>$checks));
