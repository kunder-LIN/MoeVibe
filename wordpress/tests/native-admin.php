<?php
require __DIR__.'/management-bootstrap.php';

mv_expect(in_array('site:admin',MoeVibe_Profiles::scopes('full-access'),true),'Highest profile explicitly includes native site administration');
foreach(array('read-only','content','management','developer')as $profile){
    mv_expect(!in_array('site:admin',MoeVibe_Profiles::scopes($profile),true),'Lower profile does not inherit native administration: '.$profile);
}
$legacy=mv_connection(array('read','site:inspect'),'autonomous');
mv_denied(fn()=>mv_call($legacy,'create_admin_session'),'Existing grants cannot gain dashboard access from a plugin upgrade');
$c=mv_connection(null,'autonomous');
$old_subject=get_userdata((int)$c['subject_id'])->allcaps;
$created=mv_call($c,'create_admin_session',array('minutes'=>15,'request_id'=>'native-admin-single-ticket'));
mv_expect($created['status']==='succeeded','Explicit autonomous scope can create a dashboard handoff');
$handoff=$created['result'];$id=$handoff['session_id'];parse_str(wp_parse_url($handoff['login_url'],PHP_URL_FRAGMENT),$fragment);
mv_expect(!str_contains(wp_parse_url($handoff['login_url'],PHP_URL_QUERY),'ticket')&&strlen($fragment['ticket'])===64,'One-time ticket is confined to the URL fragment');
mv_expect(get_userdata((int)$c['subject_id'])->allcaps===$old_subject&&MoeArt_Site_Bridge::dedicated_user(get_userdata((int)$c['subject_id'])),'Restricted service account never becomes an administrator');
$again=mv_call($c,'create_admin_session',array('minutes'=>15,'request_id'=>'native-admin-single-ticket'));
mv_expect($again['result']===$handoff,'An uncertain creation can be looked up idempotently without another ticket');
$stored=MoeVibe_Store::get(MoeVibe_Native_Admin::KIND,$id);
mv_expect(!str_contains(wp_json_encode($stored),$fragment['ticket']),'Session storage contains only a ticket hash');
$op=MoeVibe_Store::get('operation',$created['operation_id']);
mv_expect(!str_contains(wp_json_encode($op),$fragment['ticket']),'Operation receipt keeps the handoff encrypted at rest');
$read=mv_call($c,'read_admin_session',array('session_id'=>$id));
mv_expect($read['status']==='ready'&&!isset($read['login_url'])&&!str_contains(wp_json_encode($read),$fragment['ticket']),'Session status never returns the sign-in secret');
$other=mv_connection(null,'autonomous');
mv_denied(fn()=>mv_call($other,'read_admin_session',array('session_id'=>$id)),'A different connection cannot inspect this dashboard session');
mv_denied(fn()=>mv_call($other,'revoke_admin_session',array('session_id'=>$id)),'A different connection cannot revoke this dashboard session');
mv_denied(fn()=>MoeVibe_Native_Admin::consume($id,str_repeat('0',64)),'A wrong ticket is rejected without consuming the valid one');
mv_denied(fn()=>mv_call($c,'create_admin_session',array('minutes'=>61)),'Dashboard session lifetime is bounded');
mv_denied(fn()=>mv_call($c,'create_admin_session',array('redirect'=>'https://foreign.invalid/')),'No client-controlled redirect or foreign host is accepted');
$url=wp_parse_url($fixture['url']);$origin=$url['scheme'].'://'.$url['host'].(isset($url['port'])?':'.$url['port']:'');
$challenge=str_repeat('a',48);
MoeVibe_Native_Admin::validate_claim_request($origin,$challenge,$challenge);
mv_denied(fn()=>MoeVibe_Native_Admin::validate_claim_request('https://foreign.invalid',$challenge,$challenge),'Cross-origin login POST is rejected');
mv_denied(fn()=>MoeVibe_Native_Admin::validate_claim_request($origin,$challenge,str_repeat('b',48)),'Login POST must match the same-browser challenge');

$manager=WP_Session_Tokens::get_instance(1);$ordinary=$manager->create(time()+3600);
$ask=mv_connection(null,'ask');$pending=mv_call($ask,'create_admin_session');$pending_op=MoeVibe_Store::get('operation',$pending['operation_id']);
mv_expect($pending['status']==='pending','Ask mode retains owner approval before opening a full dashboard session');
$session=MoeVibe_Native_Admin::consume($id,$fragment['ticket']);
mv_expect($session['owner_id']===1&&$manager->verify($session['token']),'Consumed ticket establishes the existing owner session without making a new admin account');
mv_denied(fn()=>MoeVibe_Native_Admin::consume($id,$fragment['ticket']),'A consumed handoff cannot be replayed');
$cookies=$_COOKIE;
function mv_native_cookie($session){
    $_COOKIE[LOGGED_IN_COOKIE]=wp_generate_auth_cookie($session['owner_id'],$session['expires_at'],'logged_in',$session['token']);
    $_COOKIE[SECURE_AUTH_COOKIE]=wp_generate_auth_cookie($session['owner_id'],$session['expires_at'],'secure_auth',$session['token']);
}
try{
    mv_native_cookie($session);
    mv_expect(wp_validate_auth_cookie('','logged_in')===1&&MoeVibe_Native_Admin::authenticate(1)===1,'Native WordPress accepts the delegated cookie with current authorization');
    mv_denied(fn()=>MoeVibe_Native_Admin::assert_owner_session(),'Delegated administrator is not an owner approval session');
    mv_denied(fn()=>MoeVibe_Operations::review($pending_op['id'],$pending_op['data']['fingerprint'],true),'Delegated administrator cannot approve its own pending operation');
    mv_expect(MoeVibe_Store::get('operation',$pending_op['id'])['status']==='pending','Blocked self-approval leaves the operation untouched');
    mv_denied(fn()=>MoeVibe_OAuth::complete('unused',true,array('read'),'ask'),'Delegated administrator cannot issue new OAuth grants');
    $data=$c['data'];$data['policy_revision']=2;MoeVibe_Store::update('connection',$c['id'],array('data'=>$data));
    mv_expect(MoeVibe_Native_Admin::authenticate(1)===0&&!$manager->verify($session['token']),'A policy change invalidates the delegated login on the next request');
    mv_expect($manager->verify($ordinary),'Invalidation preserves the owner ordinary browser session');
}finally{$_COOKIE=$cookies;}

$c=mv_connection(null,'autonomous');
$new_ticket=function($connection){$r=mv_call($connection,'create_admin_session',array('minutes'=>5))['result'];parse_str(wp_parse_url($r['login_url'],PHP_URL_FRAGMENT),$f);return array($r,$f);};
list($r,$f)=$new_ticket($c);
MoeVibe_Store::update(MoeVibe_Native_Admin::KIND,$r['session_id'],array('expires_at'=>time()-1));
mv_denied(fn()=>MoeVibe_Native_Admin::consume($r['session_id'],$f['ticket']),'An expired handoff cannot establish a login');
list($r,$f)=$new_ticket($c);$s=MoeVibe_Native_Admin::consume($r['session_id'],$f['ticket']);
try{mv_native_cookie($s);MoeVibe_Store::update(MoeVibe_Native_Admin::KIND,$r['session_id'],array('expires_at'=>time()-1));
    mv_expect(MoeVibe_Native_Admin::authenticate(1)===0,'Session expiration is enforced independently of the WordPress cookie lifetime');
}finally{$_COOKIE=$cookies;}
list($r,$f)=$new_ticket($c);$s=MoeVibe_Native_Admin::consume($r['session_id'],$f['ticket']);
$revoked=mv_call($c,'revoke_admin_session',array('session_id'=>$r['session_id']));
mv_expect($revoked['result']['status']==='revoked'&&!$manager->verify($s['token'])&&$manager->verify($ordinary),'Explicit revocation removes only the delegated session');
list($r,$f)=$new_ticket($c);$s=MoeVibe_Native_Admin::consume($r['session_id'],$f['ticket']);
try{mv_native_cookie($s);MoeVibe_Store::update('connection',$c['id'],array('status'=>'revoked'));
    mv_expect(MoeVibe_Native_Admin::authenticate(1)===0,'Revoking the originating connection invalidates native dashboard access');
}finally{$_COOKIE=$cookies;}

// Optional local-browser fixture: only synthetic loopback test credentials, never a production site.
$browser_connection=mv_connection(null,'autonomous');
list($browser,$f)=$new_ticket($browser_connection);
$fixture_host=wp_parse_url($fixture['url'],PHP_URL_HOST);
if(in_array($fixture_host,array('127.0.0.1','localhost','::1'),true)){
    file_put_contents(dirname(getenv('MOEVIBE_NATIVE_STATE')).'/native-admin-browser.json',wp_json_encode(array('url'=>$fixture['url'],'login_url'=>$browser['login_url'],'session_id'=>$browser['session_id'],'connection_id'=>$browser_connection['id'])));
}
$manager->destroy($ordinary);
echo wp_json_encode(array('checks'=>$checks),JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n";
