<?php
if (!defined('ABSPATH')) { exit; }

/** RFC 8628 transport, reusing the existing consent, PKCE, grant and token policies. */
final class MoeVibe_Device {
    const GRANT = 'urn:ietf:params:oauth:grant-type:device_code';
    const TTL = 600;
    public static function response($data, $status=400) {
        return new MoeVibeVendor\Nyholm\Psr7\Response($status, array('Content-Type'=>'application/json','Cache-Control'=>'no-store'), wp_json_encode($data));
    }
    public static function start($body) {
        MoeVibe_OAuth::validate_resource($body);
        $client=MoeVibe_Store::get('client',$body['client_id']??'');
        if(!MoeVibe_Store::active($client)||empty($client['data']['moevibe_device_flow'])){return self::response(array('error'=>'invalid_client'));}
        if(!MoeVibe_Store::rate('device-start:'.($_SERVER['REMOTE_ADDR']??''),10,600)||!MoeVibe_Store::rate('device-start:site',100,600)){return self::response(array('error'=>'slow_down'),429);}
        $scope=$body['scope']??'read';
        $scopes=explode(' ',$scope);
        if(!in_array('read',$scopes,true)||array_diff($scopes,MoeVibe_Registry::scopes())){return self::response(array('error'=>'invalid_scope'));}
        $profile=$body['moevibe_profile']??'custom';
        if(!in_array($profile,array('custom','read-only','content','management','developer','full-access'),true)){return self::response(array('error'=>'invalid_request'));}
        $device=rtrim(strtr(base64_encode(random_bytes(32)),'+/','-_'),'=');
        $alphabet='BCDFGHJKLMNPQRSTVWXYZ23456789';$user='';
        for($i=0;$i<10;$i++){$user.=$alphabet[random_int(0,strlen($alphabet)-1)];}
        $user=substr($user,0,5).'-'.substr($user,5);
        $id='device-'.hash('sha256',$device);
        $verifier=rtrim(strtr(base64_encode(random_bytes(48)),'+/','-_'),'=');
        $query=array('response_type'=>'code','client_id'=>$client['id'],'redirect_uri'=>home_url('/moevibe/oauth/device'),
            'resource'=>MoeVibe_HTTP::endpoint(),'scope'=>implode(' ',array_unique($scopes)),'moevibe_profile'=>$profile,
            'state'=>bin2hex(random_bytes(24)),'code_challenge_method'=>'S256',
            'code_challenge'=>rtrim(strtr(base64_encode(hash('sha256',$verifier,true)),'+/','-_'),'='),'moevibe_device'=>$id);
        if(isset($body['connection_id'])){$query['connection_id']=$body['connection_id'];}
        MoeVibe_Store::lock(function()use($id,$client,$query,$verifier,$user){
            MoeVibe_Store::put('device',$id,array('client_id'=>$client['id'],'interval'=>5,'last_poll'=>time(),
                'sealed'=>MoeVibe_Store::seal(array('query'=>$query,'verifier'=>$verifier))),array('status'=>'pending','expires_at'=>time()+self::TTL));
            // Both codes are only persisted as hashes; PKCE and authorization codes are sealed.
            MoeVibe_Store::put('device_user','device-user-'.hash('sha256',$user),array('device_id'=>$id),array('expires_at'=>time()+self::TTL));
        });
        return self::response(array('device_code'=>$device,'user_code'=>$user,'verification_uri'=>home_url('/moevibe/oauth/device'),
            'expires_in'=>self::TTL,'interval'=>5),200);
    }
    public static function browser($method) {
        MoeVibe_HTTP::require_owner();
        if($method==='POST'){
            check_admin_referer('moevibe-device');
            if(!MoeVibe_Store::rate('device-code:'.get_current_user_id(),10,600)||!MoeVibe_Store::rate('device-code:site',100,600)){throw new RuntimeException('Too many code attempts');}
            $code=strtoupper(trim(is_string($_POST['user_code']??null)?wp_unslash($_POST['user_code']):''));
            if(!preg_match('/^[BCDFGHJKLMNPQRSTVWXYZ23456789]{5}-[BCDFGHJKLMNPQRSTVWXYZ23456789]{5}$/D',$code)){throw new RuntimeException('Invalid code');}
            $query=MoeVibe_Store::lock(function()use($code){
                $lookup=MoeVibe_Store::get('device_user','device-user-'.hash('sha256',$code));
                $record=$lookup?MoeVibe_Store::get('device',$lookup['data']['device_id']):null;
                if(!$record||$record['status']!=='pending'||$record['expires_at']<=time()){throw new RuntimeException('Code unavailable');}
                $data=$record['data'];$data['session']=hash('sha256',wp_get_session_token());
                MoeVibe_Store::update('device',$record['id'],array('status'=>'approving','owner_id'=>get_current_user_id(),'data'=>$data));
                return MoeVibe_Store::open($data['sealed'])['query'];
            });
            MoeVibe_OAuth::begin_authorization($query,true);return;
        }
        header('Content-Type: text/html; charset=utf-8');
        echo '<!doctype html><html lang="zh-Hant"><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title>MoeVibe 裝置授權</title><body><main><h1>MoeVibe 裝置授權</h1>';
        if(isset($_GET['finished'])){echo '<p>已處理這次授權選擇。請回到發起連線的客戶端查看結果。</p>';}
        else{
            echo '<p>只輸入你剛才親自在 DOT／CLI 發起的短碼。不要替他人提供的短碼授權。</p><form method="post" action="'.esc_url(home_url('/moevibe/oauth/device')).'">';
            wp_nonce_field('moevibe-device');
            echo '<label>裝置短碼 <input name="user_code" maxlength="11" required autocomplete="off" placeholder="XXXXX-XXXXX"></label><button>核對並選擇權限</button></form>';
        }
        echo '</main></body></html>';
    }
    public static function assert_consent($query) {
        $row=MoeVibe_Store::get('device',$query['moevibe_device']);
        if(!$row||$row['status']!=='approving'||$row['expires_at']<=time()||(int)$row['owner_id']!==get_current_user_id()
            ||$row['data']['client_id']!==$query['client_id']||!hash_equals($row['data']['session'],hash('sha256',wp_get_session_token()))
            ||MoeVibe_Store::open($row['data']['sealed'])['query']!==$query){throw new RuntimeException('Device consent unavailable');}
        return $row;
    }
    public static function complete($query,$response=null) {
        $row=self::assert_consent($query);$data=$row['data'];
        if($response){
            parse_str(wp_parse_url($response->getHeaderLine('Location'),PHP_URL_QUERY)??'',$values);
            if(empty($values['code'])||!hash_equals($query['state'],$values['state']??'')){throw new RuntimeException('Device exchange unavailable');}
            $secret=MoeVibe_Store::open($data['sealed']);$secret['code']=$values['code'];$data['sealed']=MoeVibe_Store::seal($secret);
        }else{unset($data['sealed']);}
        MoeVibe_Store::update('device',$row['id'],array('status'=>$response?'approved':'denied','data'=>$data));
        return new MoeVibeVendor\Nyholm\Psr7\Response(302,array('Location'=>home_url('/moevibe/oauth/device?finished=1')));
    }
    public static function token($body) {
        MoeVibe_OAuth::validate_resource($body);
        if(!MoeVibe_Store::rate('device-poll:'.($_SERVER['REMOTE_ADDR']??''),120,60)){return self::response(array('error'=>'slow_down'),429);}
        if(!preg_match('/^[A-Za-z0-9_-]{43}$/D',$body['device_code']??'')){return self::response(array('error'=>'invalid_grant'));}
        return MoeVibe_Store::lock(function()use($body){
            $id='device-'.hash('sha256',$body['device_code']);$row=MoeVibe_Store::get('device',$id);
            if(!$row||!hash_equals($row['data']['client_id'],$body['client_id']??'')){return self::response(array('error'=>'invalid_grant'));}
            if($row['expires_at']<=time()){return self::response(array('error'=>'expired_token'));}
            if($row['status']==='used'){return self::response(array('error'=>'invalid_grant'));}
            if($row['status']==='denied'){return self::response(array('error'=>'access_denied'));}
            $data=$row['data'];$early=time()-$data['last_poll']<$data['interval'];
            if($early){$data['interval']+=5;}
            $data['last_poll']=time();MoeVibe_Store::update('device',$id,array('data'=>$data));
            if($early){return self::response(array('error'=>'slow_down'));}
            if($row['status']!=='approved'){return self::response(array('error'=>'authorization_pending'));}
            $secret=MoeVibe_Store::open($data['sealed']);
            $response=MoeVibe_OAuth::token(array('grant_type'=>'authorization_code','client_id'=>$body['client_id'],
                'resource'=>$body['resource'],'code'=>$secret['code'],'code_verifier'=>$secret['verifier'],
                'redirect_uri'=>$secret['query']['redirect_uri']));
            // Original authorization code is single use. Never cache or log token responses here.
            MoeVibe_Store::update('device',$id,array('status'=>'used','data'=>array('client_id'=>$body['client_id'])));
            return $response;
        });
    }
}
