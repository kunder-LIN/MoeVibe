<?php
// Real League + WordPress + InnoDB; synthetic loopback fixture only, never packaged.
require __DIR__.'/management-bootstrap.php';
$client=MoeVibe_OAuth::register(array('client_name'=>'Synthetic ChatGPT handoff','redirect_uris'=>array('https://client.invalid/callback')));
if(is_wp_error($client)){throw new RuntimeException('Synthetic registration failed.');}
function oh_consent($connection='') {
    global $client;
    $verifier=rtrim(strtr(base64_encode(random_bytes(48)),'+/','-_'),'=');
    $query=array('client_id'=>$client['client_id'],'redirect_uri'=>'https://client.invalid/callback','response_type'=>'code','scope'=>'read','resource'=>MoeVibe_HTTP::endpoint(),'state'=>bin2hex(random_bytes(16)),'code_challenge_method'=>'S256','code_challenge'=>rtrim(strtr(base64_encode(hash('sha256',$verifier,true)),'+/','-_'),'='));
    if($connection!==''){$query['connection_id']=$connection;}
    $id=MoeVibe_Store::id();MoeVibe_Store::put('consent',$id,array('sealed'=>MoeVibe_Store::seal($query),'session'=>hash('sha256',wp_get_session_token())),array('owner_id'=>1,'expires_at'=>time()+600));
    return array('id'=>$id,'verifier'=>$verifier);
}
function oh_approve($consent,$scopes=array('read'),$expanded=false,$mode='ask',$limits=null) {
    global $client;
    $response=MoeVibe_OAuth::complete($consent['id'],true,$scopes,$mode,'','custom',$limits,$expanded);
    parse_str(parse_url($response->getHeaderLine('Location'),PHP_URL_QUERY),$query);
    return array('grant_type'=>'authorization_code','client_id'=>$client['client_id'],'code'=>$query['code'],'code_verifier'=>$consent['verifier'],'redirect_uri'=>'https://client.invalid/callback','resource'=>MoeVibe_HTTP::endpoint());
}
function oh_exchange($body) {return json_decode((string)MoeVibe_OAuth::token($body)->getBody(),true,64,JSON_THROW_ON_ERROR);}
function oh_subject($tokens) {$p=explode('.',$tokens['access_token'])[1];return json_decode(base64_decode(strtr($p,'-_','+/')),true)['sub'];}
function oh_principal($tokens) {
    $previous=$_SERVER['HTTP_AUTHORIZATION']??null;$_SERVER['HTTP_AUTHORIZATION']='Bearer '.$tokens['access_token'];
    try{return MoeVibe_OAuth::principal();}finally{if($previous===null){unset($_SERVER['HTTP_AUTHORIZATION']);}else{$_SERVER['HTTP_AUTHORIZATION']=$previous;}}
}
function oh_new($scopes=array('read'),$mode='ask') {return oh_exchange(oh_approve(oh_consent(),$scopes,$scopes!==array('read'),$mode));}
function oh_refresh($tokens) {global $client;return array('grant_type'=>'refresh_token','client_id'=>$client['client_id'],'refresh_token'=>$tokens['refresh_token'],'resource'=>MoeVibe_HTTP::endpoint());}

$tokens=oh_new();$id=oh_subject($tokens);$before=MoeVibe_Store::connection($id);
mv_expect($tokens['scope']==='read'&&$before['data']['handoff']['status']==='issued','Token response declares actual scope and records issuance separately from use');
oh_principal($tokens);mv_expect(MoeVibe_Store::connection($id)['data']['handoff']['status']==='confirmed','First authenticated request confirms client credential adoption');
$desired=array('read','plugins:read');$data=$before['data'];$data['desired_scopes']=$desired;$data['owner_label']='ChatGPT・自訂名稱';$data['policy_revision']++;
MoeVibe_Store::update('connection',$id,array('data'=>$data));$before=MoeVibe_Store::connection($id);
$consent=oh_consent($id);
$_GET=array('page'=>'moeart-site-bridge','tab'=>'connect','consent'=>$consent['id']);ob_start();MoeVibe_Admin::page();$html=ob_get_clean();
mv_expect(str_contains($html,'name="approve_expanded_scopes"')&&preg_match('/value="plugins:read"[^>]*checked/',$html),'Read-only client request prefills stored desired scopes and requires explicit expansion consent');
mv_denied(fn()=>oh_approve($consent,$desired),'Server rejects expanded scopes without explicit owner approval');
mv_expect(MoeVibe_Store::active(MoeVibe_Store::get('consent',$consent['id'])),'Failed consent validation does not consume the authorization request');
$body=oh_approve($consent,$desired,true);
mv_expect(MoeVibe_Store::connection($id)['data']['grant_revision']===$before['data']['grant_revision']&&oh_principal($tokens)['token_scopes']===array('read'),'Pending expansion leaves the original credential and original scope valid');
$wrong=$body;$wrong['code_verifier']=str_repeat('x',64);mv_denied(fn()=>oh_exchange($wrong),'Wrong PKCE cannot activate pending permissions');
$wrong=$body;$wrong['redirect_uri']='https://other.invalid/callback';mv_denied(fn()=>oh_exchange($wrong),'Wrong callback cannot activate pending permissions');
mv_expect(oh_principal($tokens)['token_scopes']===array('read'),'Rejected exchanges preserve old credential usability');
$upgraded=oh_exchange($body);$current=MoeVibe_Store::connection($id);
mv_expect($upgraded['scope']==='read plugins:read'&&oh_principal($upgraded)['token_scopes']===$desired,'Read-only request can receive exactly the extra scopes explicitly approved by its owner');
mv_expect(oh_subject($upgraded)===$id&&$current['subject_id']===$before['subject_id']&&$current['data']['owner_label']==='ChatGPT・自訂名稱','Successful handoff preserves connection, service account and owner label');
mv_denied(fn()=>oh_principal($tokens),'Old access token becomes invalid only after successful expansion exchange');
mv_denied(fn()=>oh_exchange(oh_refresh($tokens)),'Old refresh token cannot mint the expanded grant');
mv_expect(oh_principal($upgraded)['id']===$id,'Old-revision refresh replay cannot revoke the new grant');

$stable=oh_new();$sid=oh_subject($stable);$b=oh_approve(oh_consent($sid),$desired,true);$c=MoeVibe_Store::connection($sid);
MoeVibe_Store::update('code',$c['data']['handoff']['code_key'],array('expires_at'=>time()-1));
mv_denied(fn()=>oh_exchange($b),'Expired pending code cannot activate permissions');mv_expect(oh_principal($stable)['token_scopes']===array('read'),'Expired expansion leaves old authorization usable');
$b=oh_approve(oh_consent($sid),$desired,true);$d=MoeVibe_Store::connection($sid)['data'];$d['policy_revision']++;MoeVibe_Store::update('connection',$sid,array('data'=>$d));
mv_denied(fn()=>oh_exchange($b),'Policy change after approval makes pending expansion stale');
$first=oh_approve(oh_consent($sid),$desired,true);$last=oh_approve(oh_consent($sid),$desired,true);
mv_denied(fn()=>oh_exchange($first),'Only the latest pending consent may activate');$latest=oh_exchange($last);
mv_expect(oh_principal($latest)['token_scopes']===$desired,'Latest consent still exchanges after older consent rejection');
$b=oh_approve(oh_consent($sid),array('read'),false);
mv_denied(fn()=>oh_principal($latest),'Consent scope reduction invalidates old broader credentials immediately');
$reduced=oh_exchange($b);mv_expect(oh_principal($reduced)['token_scopes']===array('read'),'Reduced grant never regains old scopes during exchange');
$b=oh_approve(oh_consent($sid),array('read'),false,'ask',array('post_ids'=>'123'));
mv_denied(fn()=>oh_principal($reduced),'Data-range changes invalidate old credentials immediately');
$bounded=oh_exchange($b);mv_expect(oh_principal($bounded)['data']['data_limits']['post_ids']===array(123),'Explicit data range remains bounded after handoff');
$b=oh_approve(oh_consent($sid),array('read'),false,'ask',array('post_ids'=>'456'));
mv_expect(MoeVibe_Store::connection($sid)['data']['data_limits']['post_ids']===array(456),'Disjoint object ranges never become an empty unrestricted intersection');
oh_exchange($b);
$full=oh_new(array('read'),'full');$fid=oh_subject($full);$b=oh_approve(oh_consent($fid),array('read'),false,'ask');
mv_denied(fn()=>oh_principal($full),'Mode reduction invalidates prior automatic-execution credentials immediately');oh_exchange($b);
$revocable=oh_new();$rid=oh_subject($revocable);$b=oh_approve(oh_consent($rid),$desired,true);MoeVibe_Store::update('connection',$rid,array('status'=>'revoked'));
mv_denied(fn()=>oh_exchange($b),'Revocation during handoff cannot be undone by exchange');

// Inject one real database write failure after the new access token and grant are written.
final class OH_Failing_DB {
    private $inner;public function __construct($inner){$this->inner=$inner;}
    public function __get($name){return $this->inner->$name;}
    public function __call($name,$args){return $this->inner->$name(...$args);}
    public function insert($table,$data,$format=null){if(($data['kind']??'')==='refresh'){return false;}return $this->inner->insert($table,$data,$format);}
}
function oh_fail_refresh_write($body) {global $wpdb;$real=$wpdb;$wpdb=new OH_Failing_DB($real);try{return oh_exchange($body);}finally{$wpdb=$real;}}
$safe=oh_new();$safeid=oh_subject($safe);$b=oh_approve(oh_consent($safeid),$desired,true);$pre=MoeVibe_Store::connection($safeid);
$access_count=count(MoeVibe_Store::find('access',array('connection_id'=>$safeid),0));
mv_denied(fn()=>oh_fail_refresh_write($b),'Injected refresh persistence failure rejects the exchange');
$post=MoeVibe_Store::connection($safeid);
mv_expect($post['data']['grant_revision']===$pre['data']['grant_revision']&&$post['data']['handoff']['status']==='awaiting_exchange'&&count(MoeVibe_Store::find('access',array('connection_id'=>$safeid),0))===$access_count,'Failed expansion rolls back grant revision, issuance and new access token atomically');
mv_expect(oh_principal($safe)['token_scopes']===array('read')&&MoeVibe_Store::active(MoeVibe_Store::get('code',$pre['data']['handoff']['code_key'])),'Failed expansion preserves original login and unused authorization code');
$safe=oh_exchange($b);mv_expect(oh_principal($safe)['token_scopes']===$desired,'Same code succeeds after a confirmed rolled-back persistence failure');
$refresh=oh_refresh($safe);mv_denied(fn()=>oh_fail_refresh_write($refresh),'Refresh rotation persistence failure is rejected');
mv_expect(oh_principal($safe)['token_scopes']===$desired,'Failed rotation restores previous access token revocation');
$rotated=oh_exchange($refresh);mv_expect(oh_principal($rotated)['token_scopes']===$desired,'Failed rotation restores previous refresh token for a valid retry');
$recovered=oh_exchange($refresh);mv_expect($rotated['access_token']===$recovered['access_token']&&$rotated['refresh_token']===$recovered['refresh_token'],'Immediate exact refresh retry returns the same token pair');
oh_exchange(oh_refresh($rotated));
mv_denied(fn()=>oh_exchange($refresh),'Used refresh token replay remains rejected');
mv_expect(MoeVibe_Store::get('connection',$safeid)['status']==='revoked','Replay family revocation persists after exchange rollback');
$audits=MoeVibe_Store::find('audit',array('connection_id'=>$safeid),0);
mv_expect(in_array('oauth.refresh.replay_revoked',array_column(array_column($audits,'data'),'action'),true),'Refresh replay cause is diagnosable without recording credentials');
echo wp_json_encode(array('passed'=>count($checks),'checks'=>$checks,'production_touched'=>false));
