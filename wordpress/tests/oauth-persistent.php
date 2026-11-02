<?php
// Real WordPress/League/InnoDB with synthetic credentials only.
require __DIR__.'/management-bootstrap.php';
$pc=MoeVibe_OAuth::register(array('client_name'=>'Synthetic persistent auth','redirect_uris'=>array('https://persistent.invalid/callback')));
function pa_issue($existing='') {
    global $pc;
    $verifier=bin2hex(random_bytes(32));
    $q=array('client_id'=>$pc['client_id'],'redirect_uri'=>'https://persistent.invalid/callback','response_type'=>'code','scope'=>'read','resource'=>MoeVibe_HTTP::endpoint(),
        'state'=>bin2hex(random_bytes(16)),'code_challenge_method'=>'S256','code_challenge'=>rtrim(strtr(base64_encode(hash('sha256',$verifier,true)),'+/','-_'),'='));
    if($existing!==''){$q['connection_id']=$existing;}
    $id=MoeVibe_Store::id();MoeVibe_Store::put('consent',$id,array('sealed'=>MoeVibe_Store::seal($q),'session'=>hash('sha256',wp_get_session_token())),array('owner_id'=>1,'expires_at'=>time()+600));
    $response=MoeVibe_OAuth::complete($id,true,array('read'),'ask');
    parse_str(parse_url($response->getHeaderLine('Location'),PHP_URL_QUERY),$query);
    return pa_exchange(array('grant_type'=>'authorization_code','client_id'=>$pc['client_id'],'code'=>$query['code'],'code_verifier'=>$verifier,'redirect_uri'=>$q['redirect_uri'],'resource'=>$q['resource']));
}
function pa_exchange($body) {return json_decode((string)MoeVibe_OAuth::token($body)->getBody(),true,64,JSON_THROW_ON_ERROR);}
function pa_body($token) {global $pc;return array('grant_type'=>'refresh_token','client_id'=>$pc['client_id'],'refresh_token'=>$token['refresh_token'],'resource'=>MoeVibe_HTTP::endpoint());}
function pa_principal($token) {
    $before=$_SERVER['HTTP_AUTHORIZATION']??null;$_SERVER['HTTP_AUTHORIZATION']='Bearer '.$token['access_token'];
    try{return MoeVibe_OAuth::principal();}finally{if($before===null){unset($_SERVER['HTTP_AUTHORIZATION']);}else{$_SERVER['HTTP_AUTHORIZATION']=$before;}}
}
final class PA_Crypto {
    use MoeVibeVendor\League\OAuth2\Server\CryptTrait;
    public function decode($value){return json_decode($this->decrypt($value),true,64,JSON_THROW_ON_ERROR);}
    public function encode($value){return $this->encrypt(wp_json_encode($value));}
}
$crypto=new PA_Crypto();$crypto->setEncryptionKey(MoeVibe_OAuth::keys()['encryption']);
$a=pa_issue();$c=pa_principal($a);$rid=MoeVibe_Tokens::key('refresh',$crypto->decode($a['refresh_token'])['refresh_token_id']);
mv_expect((int)$c['expires_at']===0&&$a['expires_in']<=900&&$a['expires_in']>0,'New grants last until revocation while access tokens remain short lived');
$r=MoeVibe_Store::get('refresh',$rid);
mv_expect((int)$r['expires_at']===0&&$r['data']['lifetime']==='until_revoked','Refresh credential has no calendar expiry and remains server revocable');
$pending='op_persistent_test';MoeVibe_Store::put('operation',$pending,array(),array('status'=>'pending','connection_id'=>$c['id']));
$again=pa_issue($c['id']);$after=pa_principal($again);
mv_expect($after['id']===$c['id']&&$after['subject_id']===$c['subject_id']&&$after['data']['grant_revision']===$c['data']['grant_revision'],'Unchanged reconsent preserves connection identity and grant revision');
mv_expect(pa_principal($a)['id']===$c['id']&&MoeVibe_Store::get('operation',$pending)['status']==='pending','Unchanged reconsent keeps old access and pending approvals usable');
$body=pa_body($again);$next=pa_exchange($body);$cache=MoeVibe_Store::get('rotation',MoeVibe_Refresh_Recovery::key($body));
$count=count(MoeVibe_Store::find('refresh',array('connection_id'=>$c['id']),0));
$retry=pa_exchange($body);
mv_expect($retry['access_token']===$next['access_token']&&$retry['refresh_token']===$next['refresh_token']&&count(MoeVibe_Store::find('refresh',array('connection_id'=>$c['id']),0))===$count,'Exact refresh retry is idempotent and creates no second token pair');
mv_expect(!str_contains(wp_json_encode($cache['data']),$next['access_token'])&&!str_contains(wp_json_encode($cache['data']),$next['refresh_token']),'Recovery response is encrypted at rest');
$wrong=$body;$wrong['resource']='https://foreign.invalid/mcp';mv_denied(fn()=>pa_exchange($wrong),'Cached refresh cannot bypass resource binding');
$wrong=$body;$wrong['client_id']='foreign-client';mv_denied(fn()=>pa_exchange($wrong),'Cached refresh cannot cross client identities');
mv_expect(pa_principal($next)['id']===$c['id'],'Wrong resource/client attempts do not revoke the legitimate connection');
MoeVibe_Store::update('rotation',$cache['id'],array('expires_at'=>time()-1));
mv_denied(fn()=>pa_exchange($body),'Refresh retry beyond the recovery window is rejected');
mv_expect(MoeVibe_Store::get('connection',$c['id'])['status']==='revoked','Out-of-window refresh replay revokes the grant family');
$a=pa_issue();$c=pa_principal($a);$body=pa_body($a);$next=pa_exchange($body);
MoeVibe_Store::update('connection',$c['id'],array('status'=>'revoked'));
mv_denied(fn()=>pa_exchange($body),'Owner revocation blocks a cached refresh response immediately');
mv_denied(fn()=>pa_principal($next),'Owner revocation blocks current access immediately');

// Simulate an alpha.11 upgrade without changing identities, permissions or old invalid records.
$legacy=pa_issue();$lc=pa_principal($legacy);$payload=$crypto->decode($legacy['refresh_token']);$lrid=MoeVibe_Tokens::key('refresh',$payload['refresh_token_id']);
$lc=MoeVibe_Store::get('connection',$lc['id']);
MoeVibe_Store::update('connection',$lc['id'],array('expires_at'=>time()+30*DAY_IN_SECONDS));
MoeVibe_Store::update('refresh',$lrid,array('expires_at'=>time()+7*DAY_IN_SECONDS,'data'=>array('grant_revision'=>$lc['data']['grant_revision'])));
$expired=pa_issue();$ec=pa_principal($expired);MoeVibe_Store::update('connection',$ec['id'],array('expires_at'=>time()-1));
$revoked=pa_issue();$rc=pa_principal($revoked);MoeVibe_Store::update('connection',$rc['id'],array('status'=>'revoked','expires_at'=>time()+300));
$expiredRefresh='refresh_expired_synthetic';MoeVibe_Store::put('refresh',$expiredRefresh,array('grant_revision'=>$lc['data']['grant_revision']),array('connection_id'=>$lc['id'],'expires_at'=>time()-1));
delete_option('moevibe_persistent_auth_v1');MoeVibe_Store::migrate_persistent_auth();
$migrated=MoeVibe_Store::connection($lc['id']);
mv_expect((int)$migrated['expires_at']===0&&$migrated['subject_id']===$lc['subject_id']&&$migrated['data']===$lc['data'],'Migration extends only lifetime and preserves the complete grant and service account');
mv_expect(MoeVibe_Store::get('refresh',$lrid)['data']['lifetime']==='until_revoked','Migration extends still-valid legacy refresh credentials');
mv_expect(MoeVibe_Store::connection($ec['id'])===null&&MoeVibe_Store::connection($rc['id'])===null&&!isset(MoeVibe_Store::get('refresh',$expiredRefresh)['data']['lifetime']),'Migration never resurrects expired/revoked grants or expired refresh credentials');
$payload['expire_time']=time()-1;$legacy['refresh_token']=$crypto->encode($payload);
$renewed=pa_exchange(pa_body($legacy));mv_expect(pa_principal($renewed)['id']===$lc['id'],'Migrated refresh continues after its former embedded seven-day deadline');
$before=MoeVibe_Store::get('connection',$lc['id']);MoeVibe_Store::migrate_persistent_auth();
mv_expect(MoeVibe_Store::get('connection',$lc['id'])===$before,'Authorization lifetime migration is idempotent');
$_GET=array('page'=>'moeart-site-bridge','tab'=>'connections');ob_start();MoeVibe_Admin::page();$html=ob_get_clean();
mv_expect(str_contains($html,'長期有效・直到撤銷')&&!str_contains($html,'到期 1970'),'Admin renders persistent grants without a false epoch expiry');
mv_expect(!str_contains($html,'需重新同意</span>'),'New feature availability is not labelled as a broken connection');
MoeVibe_Store::cleanup();mv_expect(MoeVibe_Store::connection($lc['id'])!==null,'Routine cleanup retains long-lived authorization');
echo wp_json_encode(array('passed'=>count($checks),'checks'=>$checks,'production_touched'=>false));
