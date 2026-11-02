<?php
// Native WordPress / League / InnoDB, disposable loopback data only. Never packaged.
require __DIR__.'/management-bootstrap.php';
if (!str_starts_with($fixture['url'], 'https://127.0.0.1:')) { throw new RuntimeException('Loopback fixture required.'); }
$mode=$argv[1]??'current';
MoeVibe_OAuth::setup_keys();
update_option(MoeVibe_Store::SETTINGS,array('enabled'=>true,'registration'=>true),false);
function od_client() {
    $c=MoeVibe_OAuth::register(array('client_name'=>'Synthetic diagnostics','redirect_uris'=>array('https://client.invalid/callback')));
    if(is_wp_error($c)){throw new RuntimeException('Synthetic client unavailable.');}return $c;
}
function od_code($client,$connection='',$scopes=array('read')) {
    $verifier=rtrim(strtr(base64_encode(random_bytes(48)),'+/','-_'),'=');
    $q=array('client_id'=>$client['client_id'],'redirect_uri'=>$client['redirect_uris'][0],'response_type'=>'code','scope'=>'read','resource'=>MoeVibe_HTTP::endpoint(),'state'=>bin2hex(random_bytes(16)),'code_challenge_method'=>'S256','code_challenge'=>rtrim(strtr(base64_encode(hash('sha256',$verifier,true)),'+/','-_'),'='));
    if($connection!==''){$q['connection_id']=$connection;}
    $id=MoeVibe_Store::id();MoeVibe_Store::put('consent',$id,array('sealed'=>MoeVibe_Store::seal($q),'session'=>hash('sha256',wp_get_session_token())),array('owner_id'=>1,'expires_at'=>time()+600));
    $response=MoeVibe_OAuth::complete($id,true,$scopes,'ask','','custom',null,$scopes!==array('read'));
    parse_str(parse_url($response->getHeaderLine('Location'),PHP_URL_QUERY),$query);
    return array('grant_type'=>'authorization_code','client_id'=>$client['client_id'],'code'=>$query['code'],'code_verifier'=>$verifier,'redirect_uri'=>$client['redirect_uris'][0],'resource'=>MoeVibe_HTTP::endpoint());
}
function od_exchange($body){return json_decode((string)MoeVibe_OAuth::token($body)->getBody(),true,64,JSON_THROW_ON_ERROR);}
function od_subject($token){$p=explode('.',$token['access_token'])[1];return json_decode(base64_decode(strtr($p,'-_','+/')),true)['sub'];}
function od_error($fn){try{$fn();return null;}catch(MoeVibeVendor\League\OAuth2\Server\Exception\OAuthServerException $e){return $e;}}
function od_audits(){return array_values(array_filter(MoeVibe_Store::rows('audit',1000),fn($r)=>str_starts_with($r['data']['action'],'oauth.')));}
function od_clear_rates(){global $wpdb;$wpdb->query("DELETE FROM ".MoeVibe_Store::table()." WHERE kind='rate'");}
function od_events($action){return array_values(array_filter(od_audits(),fn($r)=>$r['data']['action']===$action));}
function od_detail($row){return json_decode($row['data']['object'],true);}
if($mode==='probe'){
    $p=json_decode(stream_get_contents(STDIN),true);
    switch($p['action']){
        case 'init': $client=od_client();$tokens=od_exchange(od_code($client));$result=array('client'=>$client,'tokens'=>$tokens,'connection'=>od_subject($tokens));break;
        case 'audit': $result=od_audits();break;
        case 'reset_rates': od_clear_rates();$result=true;break;
        case 'enabled': update_option(MoeVibe_Store::SETTINGS,array('enabled'=>$p['value'],'registration'=>true),false);$result=true;break;
        case 'revoke': MoeVibe_Store::update('connection',$p['id'],array('status'=>'revoked'));$result=true;break;
        case 'expire': MoeVibe_Store::update('connection',$p['id'],array('status'=>'active','expires_at'=>time()-1));$result=true;break;
        case 'state': $r=MoeVibe_Store::get('connection',$p['id']);$result=array('state'=>MoeVibe_Store::connection_state($r),'revision'=>$r['data']['grant_revision']);break;
        default: throw new RuntimeException('Unknown fixture action.');
    }
    echo wp_json_encode($result);return;
}
od_clear_rates();$client=od_client();$tokens=od_exchange(od_code($client));$connection=od_subject($tokens);
$refresh=array('grant_type'=>'refresh_token','client_id'=>$client['client_id'],'refresh_token'=>$tokens['refresh_token']);
$before=count(od_audits());$error=od_error(fn()=>od_exchange($refresh));
mv_expect($error&&$error->getHttpStatusCode()===400&&$error->getErrorType()==='invalid_request','V1 missing refresh resource is rejected with HTTP 400 invalid_request');
if($mode==='baseline'){
    mv_expect(count(od_audits())===$before,'V1 baseline: missing resource leaves no OAuth audit');
}else{
    $rows=od_events('oauth.exchange_rejected');$detail=od_detail($rows[0]);
    mv_expect(count(od_audits())===$before+1&&$detail['reason']==='resource_missing'&&$detail['grant_type']==='refresh_token','V1 rejected refresh now records a bounded reason and grant type');
    mv_expect($detail['client_id']===$client['client_id']&&$detail['client_source']==='claimed'&&$rows[0]['connection_id']==='','Unverified client assertion is labelled and not assigned to a connection');
}
$refresh['resource']=MoeVibe_HTTP::endpoint();$tokens=od_exchange($refresh);
mv_expect(od_subject($tokens)===$connection,'Rejected resource request does not consume refresh credentials');
od_clear_rates();$first=od_code($client,$connection,array('read','plugins:read'));$second=od_code($client,$connection,array('read','plugins:read'));
$before_ids=array_column(od_events('oauth.exchange_rejected'),'id');$before=count($before_ids);$error=od_error(fn()=>od_exchange($first));
mv_expect($error&&$error->getErrorType()==='invalid_grant','V2 superseded expansion code is rejected as invalid_grant');
$all_rows=od_events('oauth.exchange_rejected');mv_expect(count($all_rows)===$before+1,'V2 exchange rejection creates an audit outside the rolled-back transaction');
$rows=array_values(array_filter($all_rows,fn($r)=>!in_array($r['id'],$before_ids,true)));
if($mode==='baseline'){
    mv_expect($rows[0]['connection_id']===''&&$rows[0]['data']['object']==='','V2 baseline: rejection has no connection or cause');
}else{
    $detail=od_detail($rows[0]);
    mv_expect($rows[0]['connection_id']===$connection&&$detail['reason']==='consent_stale'&&$detail['grant_type']==='authorization_code','V2 superseded consent is correlated to the stored credential and cause');
}
$_SERVER['HTTP_AUTHORIZATION']='Bearer '.$tokens['access_token'];
mv_expect(MoeVibe_OAuth::principal()['token_scopes']===array('read'),'V2 rejected expansion preserves original read access');
$latest=od_exchange($second);mv_expect($latest['scope']==='read plugins:read','V2 latest approved expansion still exchanges successfully');
if($mode!=='baseline'){
    // Independent clients must not suppress one another; request claims are not identity proof.
    od_clear_rates();$second_client=od_client();$before=count(od_events('oauth.exchange_rejected'));
    foreach(array($client,$second_client)as $c){od_error(fn()=>od_exchange(array('client_id'=>$c['client_id'],'grant_type'=>'refresh_token')));}
    mv_expect(count(od_events('oauth.exchange_rejected'))===$before+2,'Different known clients receive independent diagnostic buckets');
    od_error(fn()=>od_exchange(array('client_id'=>$client['client_id'],'grant_type'=>'refresh_token')));
    mv_expect(count(od_events('oauth.exchange_rejected'))===$before+2,'Duplicate client failures are deduplicated');
    function od_exchange_reason($body,$reason) {
        od_clear_rates();$ids=array_column(od_events('oauth.exchange_rejected'),'id');$error=od_error(fn()=>od_exchange($body));
        $rows=array_values(array_filter(od_events('oauth.exchange_rejected'),fn($r)=>!in_array($r['id'],$ids,true)));
        $detail=count($rows)===1?od_detail($rows[0]):array();
        mv_expect($error&&$error->getHttpStatusCode()===400&&($detail['reason']??'')===$reason,'League rejection is classified without raw hints: '.$reason);
    }
    function od_expired($encrypted) {
        // Change only a disposable fixture payload; no production credentials are read or emitted.
        $key=MoeVibe_OAuth::keys()['encryption'];
        $value=json_decode(MoeVibeVendor\Defuse\Crypto\Crypto::decryptWithPassword($encrypted,$key),true);
        $value['expire_time']=time()-60;
        return MoeVibeVendor\Defuse\Crypto\Crypto::encryptWithPassword(wp_json_encode($value),$key);
    }
    $error_refresh=array('grant_type'=>'refresh_token','client_id'=>$client['client_id'],'refresh_token'=>$latest['refresh_token'],'resource'=>MoeVibe_HTTP::endpoint());
    $bad=$error_refresh;$bad['refresh_token']=od_expired($bad['refresh_token']);od_exchange_reason($bad,'refresh_expired');
    $bad=$error_refresh;$bad['client_id']=$second_client['client_id'];od_exchange_reason($bad,'refresh_client_mismatch');
    $bad=$error_refresh;$bad['refresh_token']='synthetic-invalid-refresh';od_exchange_reason($bad,'refresh_undecryptable');
    $error_code=od_code($second_client);
    $bad=$error_code;$bad['code']=od_expired($bad['code']);od_exchange_reason($bad,'code_expired');
    $bad=$error_code;$bad['code_verifier']=str_repeat('x',64);od_exchange_reason($bad,'pkce_failed');
    $bad=$error_code;$bad['redirect_uri']='https://other.invalid/callback';od_exchange_reason($bad,'redirect_uri_mismatch');
    $marker='synthetic-sensitive-marker-not-for-audit';od_clear_rates();
    od_error(fn()=>od_exchange(array('client_id'=>$marker,'grant_type'=>$marker,'resource'=>$marker,'code'=>$marker)));
    MoeVibe_OAuth::diagnostic('oauth.request_rejected','',array('reason'=>$marker,'route'=>$marker,'client_id'=>$marker,'hint'=>$marker,'body'=>$marker));
    mv_expect(!str_contains(wp_json_encode(od_audits()),$marker),'Raw client input, arbitrary hint and body never enter diagnostic records');
    od_clear_rates();$before=count(od_events('oauth.request_rejected'));$started=time();$resolved=0;
    for($i=0;$i<75;$i++){
        $cid=MoeVibe_Store::id();MoeVibe_Store::put('client',$cid,array('client_name'=>'Synthetic flood','redirect_uris'=>array('https://client.invalid/callback')));
        MoeVibe_OAuth::diagnostic('oauth.request_rejected','',function() use($cid,&$resolved){$resolved++;return array('',array('client_id'=>$cid,'route'=>'token','reason'=>'form_required'));});
    }
    $windows=(int)floor(time()/60)-(int)floor($started/60)+1;
    mv_expect(count(od_events('oauth.request_rejected'))-$before<=20*$windows&&count(MoeVibe_Store::rows('rate',1000))<=21*$windows,'Site-wide budget bounds records and per-client rate-bucket allocation');
    mv_expect($resolved<=20*$windows,'Diagnostic enrichment only runs after the site-wide budget admits it');
    od_clear_rates();$started=time();for($i=0;$i<75;$i++){MoeVibe_OAuth::diagnostic('oauth.request_rejected','',array('client_id'=>MoeVibe_Store::id(),'reason'=>'form_required'));}
    $windows=(int)floor(time()/60)-(int)floor($started/60)+1;
    mv_expect(count(MoeVibe_Store::rows('rate',1000))<=2*$windows,'Unknown client ids share an anonymous bucket');
    // This saturated path still rejects the original request, whether or not a new minute starts.
    $error=od_error(fn()=>od_exchange(array('grant_type'=>'refresh_token','client_id'=>$client['client_id'])));
    mv_expect($error&&$error->getHttpStatusCode()===400&&$error->getErrorType()==='invalid_request','Diagnostic rate exhaustion preserves OAuth rejection');
    unset($_SERVER['HTTP_AUTHORIZATION']);$error=od_error(fn()=>MoeVibe_OAuth::principal());
    mv_expect($error&&$error->getHttpStatusCode()===401,'Diagnostic rate exhaustion preserves MCP authentication rejection');

    // Sign synthetic variations with the disposable fixture key, never a real-site key.
    function od_signed($tokens,$change=array()){
        $raw=json_decode(base64_decode(strtr(explode('.',$tokens['access_token'])[1],'-_','+/')),true);$keys=MoeVibe_OAuth::keys();
        $config=MoeVibeVendor\Lcobucci\JWT\Configuration::forAsymmetricSigner(new MoeVibeVendor\Lcobucci\JWT\Signer\Rsa\Sha256(),MoeVibeVendor\Lcobucci\JWT\Signer\Key\InMemory::plainText($keys['private']),MoeVibeVendor\Lcobucci\JWT\Signer\Key\InMemory::plainText($keys['public']));
        return $config->builder()->issuedBy(MoeVibe_HTTP::issuer())->permittedFor($change['aud']??MoeVibe_HTTP::endpoint())->identifiedBy($raw['jti'])->issuedAt(new DateTimeImmutable('-1 hour'))->canOnlyBeUsedAfter(new DateTimeImmutable($change['nbf']??'-1 hour'))->expiresAt(new DateTimeImmutable($change['exp']??'+1 hour'))->relatedTo($raw['sub'])->withClaim('client_id',$raw['client_id'])->withClaim('scopes',$raw['scopes'])->getToken($config->signer(),$config->signingKey())->toString();
    }
    function od_access_failure($jwt,$reason,$connection=''){
        od_clear_rates();$ids=array_column(od_events('oauth.access_rejected'),'id');
        if($jwt===null){unset($_SERVER['HTTP_AUTHORIZATION']);}else{$_SERVER['HTTP_AUTHORIZATION']='Bearer '.$jwt;}
        mv_denied(fn()=>MoeVibe_OAuth::principal(),'Rejected access: '.$reason);
        $rows=array_values(array_filter(od_events('oauth.access_rejected'),fn($r)=>!in_array($r['id'],$ids,true)));
        $detail=count($rows)===1?od_detail($rows[0]):array();
        mv_expect(count($rows)===1&&($detail['reason']??'')===$reason&&$detail['route']==='mcp'&&$rows[0]['connection_id']===$connection,'Safe access diagnostic: '.$reason);
    }
    od_access_failure(null,'credential_missing');od_access_failure('synthetic-not-a-jwt','token_malformed');
    $parts=explode('.',$latest['access_token']);$parts[2][0]=$parts[2][0]==='a'?'b':'a';
    od_access_failure(implode('.',$parts),'token_signature_invalid');
    od_access_failure(od_signed($latest,array('exp'=>'-1 minute')),'token_expired',$connection);
    od_access_failure(od_signed($latest,array('nbf'=>'+1 hour','exp'=>'+2 hours')),'token_not_yet_valid',$connection);
    od_access_failure(od_signed($latest,array('aud'=>'https://other.invalid/mcp')),'audience_mismatch',$connection);
    od_access_failure($tokens['access_token'],'grant_outdated',$connection);
    $record=MoeVibe_Store::get('connection',$connection);
    MoeVibe_Store::update('connection',$connection,array('status'=>'revoked'));od_access_failure($latest['access_token'],'connection_revoked',$connection);
    try{MoeVibe_OAuth::upgrade_target($connection,$client['client_id']);throw new RuntimeException('Inactive upgrade was allowed.');}catch(MoeVibe_Connection_Exception $e){mv_expect($e->reason==='connection_revoked'&&str_contains($e->getMessage(),'--new'),'F6 same-client revoked connection has an actionable recovery reason');}
    try{MoeVibe_OAuth::upgrade_target($connection,$second_client['client_id'],true);throw new RuntimeException('Cross-client lookup was allowed.');}catch(MoeVibe_Connection_Exception $e){mv_expect($e->reason==='connection_unavailable'&&!str_contains($e->getMessage(),'已撤銷'),'F6 foreign client cannot discover a revoked connection state');}
    $other_owner=wp_insert_user(array('user_login'=>'diagnostics_other_owner','user_pass'=>wp_generate_password(32),'role'=>'administrator'));wp_set_current_user($other_owner);
    try{MoeVibe_OAuth::upgrade_target($connection,$client['client_id'],true);throw new RuntimeException('Cross-owner lookup was allowed.');}catch(MoeVibe_Connection_Exception $e){mv_expect($e->reason==='connection_unavailable','F6 foreign owner cannot inspect the connection');}finally{wp_set_current_user(1);}
    MoeVibe_Store::update('connection',$connection,array('status'=>'active','expires_at'=>time()-1));od_access_failure($latest['access_token'],'connection_expired',$connection);
    try{MoeVibe_OAuth::upgrade_target($connection,$client['client_id']);throw new RuntimeException('Expired upgrade was allowed.');}catch(MoeVibe_Connection_Exception $e){mv_expect($e->reason==='connection_expired','F6 expired and revoked connections are distinguished');}
    MoeVibe_Store::update('connection',$connection,array('expires_at'=>$record['expires_at']));
    $payload=json_decode(base64_decode(strtr(explode('.',$latest['access_token'])[1],'-_','+/')),true);$key=MoeVibe_Tokens::key('access',$payload['jti']);$access=MoeVibe_Store::get('access',$key);
    MoeVibe_Store::update('access',$key,array('status'=>'revoked'));od_access_failure($latest['access_token'],'credential_revoked',$connection);
    $bad=$access['data'];$bad['client_id']=$second_client['client_id'];MoeVibe_Store::update('access',$key,array('status'=>'active','data'=>$bad));od_access_failure($latest['access_token'],'token_binding_mismatch',$connection);
    MoeVibe_Store::update('access',$key,array('data'=>$access['data']));$_SERVER['HTTP_AUTHORIZATION']='Bearer '.$latest['access_token'];
    mv_expect(MoeVibe_OAuth::principal()['id']===$connection,'Diagnostic failures do not change valid credential acceptance');
    mv_expect(!str_contains(wp_json_encode(od_audits()),$latest['access_token'])&&!str_contains(wp_json_encode(od_audits()),$first['code']),'Audit never contains the tested bearer token or authorization code');
    final class OD_Failing_Audit_DB {
        private $inner;public function __construct($inner){$this->inner=$inner;}
        public function __get($name){return $this->inner->$name;}
        public function __call($name,$args){return $this->inner->$name(...$args);}
        public function insert($table,$data,$format=null){return ($data['kind']??'')==='audit'?false:$this->inner->insert($table,$data,$format);}
    }
    od_clear_rates();$real=$wpdb;$wpdb=new OD_Failing_Audit_DB($real);
    try{
        $error=od_error(fn()=>od_exchange(array('grant_type'=>'refresh_token','client_id'=>$client['client_id'])));
        mv_expect($error&&$error->getErrorType()==='invalid_request','Audit write failure cannot change the original OAuth rejection');
        unset($_SERVER['HTTP_AUTHORIZATION']);$error=od_error(fn()=>MoeVibe_OAuth::principal());
        mv_expect($error&&$error->getHttpStatusCode()===401,'Audit write failure cannot change the original MCP authentication rejection');
        $_SERVER['HTTP_AUTHORIZATION']='Bearer '.$latest['access_token'];
        mv_expect(MoeVibe_OAuth::principal()['id']===$connection,'Audit write failure cannot deny a valid existing credential');
    }finally{$wpdb=$real;}
    for($i=0;$i<205;$i++){MoeVibe_Store::audit('synthetic.general.operation');}
    $filtered=MoeVibe_Store::audit_rows(true);
    mv_expect($filtered&&count($filtered)<=200&&count(array_filter($filtered,fn($r)=>!str_starts_with($r['data']['action'],'oauth.')))===0,'Diagnostic filter is applied before the latest-200 limit');
    $_GET=array('tab'=>'activity','activity_kind'=>'oauth');ob_start();MoeVibe_Admin::page();$html=ob_get_clean();
    mv_expect(str_contains($html,'連線診斷')&&str_contains($html,'請求申告，尚未驗證')&&str_contains($html,'resource_missing'),'Admin exposes diagnostic reason and unverified client provenance');
}
echo wp_json_encode(array('passed'=>count($checks),'checks'=>$checks,'mode'=>$mode,'production_touched'=>false));
