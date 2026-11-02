<?php
if (!defined('ABSPATH')) { exit; }

final class MoeVibe_Connection_Exception extends RuntimeException {
    public function __construct(public readonly string $reason) {
        $message=array('connection_revoked'=>'原連線已撤銷。','connection_expired'=>'原連線已到期。');
        parent::__construct(isset($message[$reason])?$message[$reason].'無法升級這筆授權。請返回客戶端結束本次登入；CLI 請以相同 --client、--site 先執行 auth status，確認已失效後執行 auth login --new，並保留需要的 --profile。舊紀錄與草稿仍保留，不會自動轉移。':'無法使用指定的原連線。請確認目前登入的網站帳號與原客戶端；不同帳號或客戶端不能接管這筆授權。');
    }
}

final class MoeVibe_OAuth {
    private const DIAGNOSTIC_BUDGET=20;
    private static $pending_consent=null;
    private static $exchange_candidate=null;
    private static $exchanging=false;
    private static $exchange_context=array();
    private static $exchange_reason='';
    public static function keys() {
        $sealed = get_option('moevibe_oauth_keys_v1');
        if (!$sealed) { throw new RuntimeException('請先在 MoeVibe 後台啟用 MCP。'); }
        return MoeVibe_Store::open($sealed);
    }
    public static function setup_keys() {
        if (get_option('moevibe_oauth_keys_v1')) { self::keys(); return; }
        $key = openssl_pkey_new(array('private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA));
        if (!$key || !openssl_pkey_export($key, $private)) { throw new RuntimeException('主機無法產生 OAuth 簽章金鑰，請檢查 OpenSSL。'); }
        $details = openssl_pkey_get_details($key);
        add_option('moevibe_oauth_keys_v1', MoeVibe_Store::seal(array('private' => $private, 'public' => $details['key'], 'encryption' => base64_encode(random_bytes(32)))), '', false);
    }
    public static function server() {
        $keys = self::keys(); $tokens = new MoeVibe_Tokens();
        $server = new MoeVibeVendor\League\OAuth2\Server\AuthorizationServer(new MoeVibe_Clients(), $tokens, new MoeVibe_Scopes(), new MoeVibeVendor\League\OAuth2\Server\CryptKey($keys['private'], null, false), $keys['encryption'],new MoeVibe_BearerResponse());
        $grant = new MoeVibeVendor\League\OAuth2\Server\Grant\AuthCodeGrant($tokens, $tokens, new DateInterval('PT5M'));
        // Refresh expiry is owned by the durable until-revoked record, not a calendar deadline.
        $grant->setRefreshTokenTTL(new DateInterval('P0D'));
        $server->enableGrantType($grant, new DateInterval('PT15M'));
        $refresh = new MoeVibe_Refresh_Grant($tokens);
        $refresh->setRefreshTokenTTL(new DateInterval('P0D'));
        $server->enableGrantType($refresh, new DateInterval('PT15M'));
        $server->setDefaultScope('read');
        return $server;
    }
    public static function request($method, $query = array(), $body = null) {
        $headers = array();
        if (!empty($_SERVER['HTTP_AUTHORIZATION'])) { $headers['Authorization'] = $_SERVER['HTTP_AUTHORIZATION']; }
        elseif (!empty($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) { $headers['Authorization'] = $_SERVER['REDIRECT_HTTP_AUTHORIZATION']; }
        return (new MoeVibeVendor\Nyholm\Psr7\ServerRequest($method, MoeVibe_HTTP::endpoint(), $headers))->withQueryParams($query)->withParsedBody($body);
    }
    public static function validate_resource($params) {
        if (!isset($params['resource']) || !is_string($params['resource']) || $params['resource'] !== MoeVibe_HTTP::endpoint()) {
            throw MoeVibeVendor\League\OAuth2\Server\Exception\OAuthServerException::invalidRequest('resource', 'Use the exact MCP URL.');
        }
    }
    public static function metadata() {
        return array('issuer' => MoeVibe_HTTP::issuer(), 'authorization_endpoint' => home_url('/moevibe/oauth/authorize'),
            'token_endpoint' => home_url('/moevibe/oauth/token'), 'registration_endpoint' => home_url('/moevibe/oauth/register'),
            'response_types_supported' => array('code'), 'grant_types_supported' => array('authorization_code', 'refresh_token', MoeVibe_Device::GRANT),
            'device_authorization_endpoint'=>home_url('/moevibe/oauth/device-authorization'),
            'token_endpoint_auth_methods_supported' => array('none'), 'code_challenge_methods_supported' => array('S256'),
            'scopes_supported' => MoeVibe_Registry::scopes(), 'moevibe_permission_profiles'=>MoeVibe_Profiles::catalog(), 'client_id_metadata_document_supported' => false,
            'moevibe_refresh_retry_window'=>MoeVibe_Refresh_Recovery::WINDOW,'moevibe_grant_lifetime'=>'until_revoked');
    }
    public static function register($body) {
        if (!MoeVibe_Store::settings()['registration']) { return new WP_Error('registration_disabled', '新連線註冊已關閉。', array('status' => 403)); }
        if (!MoeVibe_Store::rate('register:' . ($_SERVER['REMOTE_ADDR'] ?? ''), 10, HOUR_IN_SECONDS) || !MoeVibe_Store::rate('register:site', 100, DAY_IN_SECONDS)) {
            return new WP_Error('rate_limited', 'Too many registrations.', array('status' => 429));
        }
        if (!is_array($body) || empty($body['redirect_uris']) || !is_array($body['redirect_uris']) || count($body['redirect_uris']) > 5
            || (isset($body['token_endpoint_auth_method']) && $body['token_endpoint_auth_method'] !== 'none')
            || (isset($body['grant_types']) && (!is_array($body['grant_types']) || array_diff($body['grant_types'], array('authorization_code','refresh_token'))))
            || (isset($body['response_types']) && $body['response_types'] !== array('code'))) {
            return new WP_Error('invalid_client_metadata', 'Only public authorization-code clients with PKCE are supported.', array('status' => 400));
        }
        foreach ($body['redirect_uris'] as $uri) {
            $parts = is_string($uri) && strlen($uri) <= 2048 ? wp_parse_url($uri) : false;
            if (!$parts || empty($parts['host']) || isset($parts['fragment']) || isset($parts['user']) || isset($parts['pass']) || preg_match('/[\x00-\x20\\\\]/', $uri)
                || !(($parts['scheme'] ?? '') === 'https' || (($parts['scheme'] ?? '') === 'http' && in_array($parts['host'], array('127.0.0.1','[::1]','localhost'), true)))) {
                return new WP_Error('invalid_redirect_uri', 'HTTPS or an explicit loopback HTTP callback is required.', array('status' => 400));
            }
        }
        $name = isset($body['client_name']) && is_string($body['client_name']) ? sanitize_text_field(substr($body['client_name'], 0, 120)) : 'MCP client';
        $data = array('client_name' => $name, 'redirect_uris' => array_values(array_unique($body['redirect_uris'])),
            'token_endpoint_auth_method' => 'none', 'grant_types' => array('authorization_code','refresh_token'), 'response_types' => array('code'));
        if (!empty($body['moevibe_device_flow'])) {
            if ($body['moevibe_device_flow']!==true || $data['redirect_uris']!==array(home_url('/moevibe/oauth/device'))) { return new WP_Error('invalid_client_metadata','Device client callback must be the same-site verification page.',array('status'=>400)); }
            $data['moevibe_device_flow']=true;
        }
        $id = MoeVibe_Store::id();
        MoeVibe_Store::put('client', $id, $data, array('expires_at' => time() + DAY_IN_SECONDS));
        return array_merge($data, array('client_id' => $id, 'client_id_issued_at' => time()));
    }
    public static function begin_authorization($query, $device=false) {
        $client=MoeVibe_Store::get('client',$query['client_id']??'');
        if (isset($query['moevibe_device']) !== $device || (!empty($client['data']['moevibe_device_flow']) && !$device)) { throw new RuntimeException('Use device authorization.'); }
        MoeVibe_HTTP::require_owner();
        self::validate_resource($query);
        if (($query['code_challenge_method'] ?? '') !== 'S256' || !is_string($query['code_challenge'] ?? null) || !preg_match('/^[A-Za-z0-9_-]{43}$/D', $query['code_challenge'])
            || !is_string($query['state'] ?? null) || strlen($query['state']) < 8 || strlen($query['state']) > 1024 || !is_string($query['redirect_uri'] ?? null)) {
            throw MoeVibeVendor\League\OAuth2\Server\Exception\OAuthServerException::invalidRequest('code_challenge/state/redirect_uri');
        }
        $request = self::server()->validateAuthorizationRequest(self::request('GET', $query));
        // Only the same owner/client may see an inactive target's recovery notice.
        if (isset($query['connection_id'])) { self::upgrade_target($query['connection_id'],$query['client_id'],true); }
        if (!MoeVibe_Store::rate('consent:' . get_current_user_id(), 30, HOUR_IN_SECONDS)) { throw new RuntimeException('連線請求過多，請稍後再試。'); }
        $id = MoeVibe_Store::id();
        MoeVibe_Store::put('consent', $id, array('sealed' => MoeVibe_Store::seal($query), 'session' => hash('sha256', wp_get_session_token())),
            array('owner_id' => get_current_user_id(), 'expires_at' => time() + 600));
        wp_safe_redirect(admin_url('admin.php?page=moeart-site-bridge&tab=connect&consent=' . rawurlencode($id)));
    }
    public static function consent($id) {
        MoeVibe_Native_Admin::assert_owner_session();
        $record = MoeVibe_Store::get('consent', $id);
        if (!MoeVibe_Store::active($record) || (int) $record['owner_id'] !== get_current_user_id()
            || !hash_equals($record['data']['session'], hash('sha256', wp_get_session_token()))) { throw new RuntimeException('授權要求已到期或不屬於目前登入者，請從 AI 客戶端重新連線。'); }
        return array($record, MoeVibe_Store::open($record['data']['sealed']));
    }
    public static function upgrade_target($id,$client_id,$allow_inactive=false) {
        $connection=is_string($id)?MoeVibe_Store::get('connection',$id):null;
        if (!$connection || (int)$connection['owner_id']!==get_current_user_id() || $connection['data']['client_id']!==$client_id) {
            throw new MoeVibe_Connection_Exception('connection_unavailable');
        }
        $state=MoeVibe_Store::connection_state($connection);
        if(in_array($state,array('revoked','expired'),true)){
            if(!$allow_inactive){throw new MoeVibe_Connection_Exception('connection_'.$state);}
        }elseif($state!=='active'){throw new MoeVibe_Connection_Exception('connection_unavailable');}
        return $connection;
    }
    public static function complete($id, $allow, $scopes, $mode, $existing_id='', $profile='custom', $limits=null, $expanded=false, $autonomous_confirmed=false) {
        MoeVibe_Native_Admin::assert_owner_session();
        return MoeVibe_Store::lock(function () use ($id, $allow, $scopes, $mode, $existing_id, $profile, $limits, $expanded, $autonomous_confirmed) {
            self::$pending_consent=null;
            try {
            list($record, $query) = self::consent($id);
            if(isset($query['moevibe_device'])) {
                MoeVibe_Device::assert_consent($query);
                if(!$allow) { $response=MoeVibe_Device::complete($query); MoeVibe_Store::update('consent',$id,array('status'=>'used','data'=>array())); return $response; }
            }
            self::validate_resource($query);
            $server = self::server(); $auth = $server->validateAuthorizationRequest(self::request('GET', $query));
            $connection_id = MoeVibe_Store::id();
            if ($allow) {
                $requested = array_map(fn($s) => $s->getIdentifier(), $auth->getScopes());
                $grantable=MoeVibe_Registry::consentable(get_current_user_id());
                if(array_diff($scopes,$grantable)){throw new RuntimeException('Unsupported or unavailable permissions.');}
                $scopes=array_values(array_unique($scopes));
                if(array_diff($scopes,$requested)&&!$expanded){throw new RuntimeException('Explicit owner approval is required for scopes beyond the client request.');}
                if (!in_array('read', $scopes, true)) { throw new RuntimeException('請保留基本讀取權限。'); }
                if (!in_array($mode, array('ask','auto','full','autonomous'), true)) { throw new RuntimeException('無效的權限模式。'); }
                $target=$query['connection_id']??$existing_id;
                $previous=$target!==''?self::upgrade_target($target,$auth->getClient()->getIdentifier()):null;
                if($mode==='autonomous'&&($previous['data']['mode']??'')!=='autonomous'&&!$autonomous_confirmed){throw new RuntimeException('請本人明確確認一次授權自動執行；刪除仍須逐次核准。');}
                $data=array('client_id'=>$auth->getClient()->getIdentifier(),'label'=>$auth->getClient()->getName(),'scopes'=>$scopes,
                    'max_scopes'=>$scopes,'desired_scopes'=>$scopes,'mode'=>$mode,'grant_revision'=>($previous['data']['grant_revision']??0)+1,
                    'policy_revision'=>($previous['data']['policy_revision']??0)+1,'permission_snapshot'=>MoeVibe_Registry::snapshot($scopes),'max_permission_snapshot'=>MoeVibe_Registry::snapshot($scopes),
                    'profile'=>MoeVibe_Profiles::selection($scopes,$profile),
                    'data_limits'=>$limits===null?($previous['data']['data_limits']??MoeVibe_Profiles::limits(array(),$scopes)):MoeVibe_Profiles::limits($limits,$scopes));
                $data['handoff']=array('status'=>'awaiting_exchange','approved_at'=>time(),'expires_at'=>time()+300,'expected_revision'=>$data['grant_revision']);
                if ($previous) {
                    if(isset($previous['data']['owner_label'])){$data['owner_label']=$previous['data']['owner_label'];}
                    $connection_id=$previous['id'];
                    if(self::same_grant($previous['data'],$data)){
                        // Reconfirming unchanged permissions must not invalidate other working tokens or approvals.
                        $data['grant_revision']=$previous['data']['grant_revision']??1;
                        $data['policy_revision']=$previous['data']['policy_revision']??1;
                        $data['handoff']['expected_revision']=$data['grant_revision'];
                        MoeVibe_Store::update('connection',$connection_id,array('data'=>$data,'expires_at'=>0));
                    }elseif(self::can_defer($previous['data'],$data)){
                        self::$pending_consent=array('connection_id'=>$connection_id,'owner_id'=>(int)$previous['owner_id'],'base_grant_revision'=>$previous['data']['grant_revision']??1,'base_policy_revision'=>$previous['data']['policy_revision']??1,'data'=>$data);
                        $current=$previous['data'];$current['handoff']=$data['handoff'];MoeVibe_Store::update('connection',$connection_id,array('data'=>$current));
                    }else{
                        // Scope removals, mode restrictions and ANY data-range change invalidate old credentials immediately.
                        // Never intersect empty ID ranges: in this model an empty range means all objects.
                        MoeVibe_Store::update('connection',$connection_id,array('data'=>$data,'expires_at'=>0));
                        MoeVibe_Store::cancel_pending($connection_id);
                    }
                } else {
                    if (!current_user_can('create_users')) { throw new RuntimeException('目前帳號無法建立受限服務帳號。'); }
                    $uid=wp_insert_user(array('user_login'=>'moevibe_'.str_replace('-','',$connection_id),'user_pass'=>wp_generate_password(64,true,true),
                        'display_name'=>'MoeVibe · '.$auth->getClient()->getName(),'role'=>MoeArt_Site_Bridge::ROLE));
                    if (is_wp_error($uid)) { throw new RuntimeException('無法建立受限服務帳號。'); }
                    update_user_meta($uid,'moevibe_internal_account','1');
                    MoeVibe_Store::put('connection',$connection_id,$data,array('owner_id'=>get_current_user_id(),'subject_id'=>$uid,'expires_at'=>0));
                }
                MoeVibe_Store::update('client', $auth->getClient()->getIdentifier(), array('expires_at' => 0));
                $auth->setScopes(array_map(fn($s) => new MoeVibe_Scope($s), $scopes));
                MoeVibe_Store::audit('connection.consent_approved', $connection_id);
            } elseif(isset($query['connection_id'])) {
                $previous=self::upgrade_target($query['connection_id'],$auth->getClient()->getIdentifier(),true);
                $state=MoeVibe_Store::connection_state($previous);
                if(in_array($state,array('revoked','expired'),true)){
                    // Owner/session/CSRF and the exact registered callback have already been checked.
                    // This denial carries no grant or credential and never reactivates the connection.
                    $location=add_query_arg(array('error'=>'access_denied','error_description'=>'connection_'.$state,'state'=>$auth->getState()),$query['redirect_uri']);
                    MoeVibe_Store::update('consent',$id,array('status'=>'used','data'=>array()));
                    return new MoeVibeVendor\Nyholm\Psr7\Response(302,array('Location'=>$location));
                }
            }
            $auth->setUser(new MoeVibe_User($connection_id)); $auth->setAuthorizationApproved($allow);
            $response=$server->completeAuthorizationRequest($auth, new MoeVibeVendor\Nyholm\Psr7\Response());if(isset($query['moevibe_device'])){$response=MoeVibe_Device::complete($query,$response);}
            MoeVibe_Store::update('consent',$id,array('status'=>'used','data'=>array()));return $response;
            }
            finally{self::$pending_consent=null;}
        });
    }
    public static function token($body) {
        self::$exchange_context=array('route'=>'token','grant_type'=>$body['grant_type']??'unknown','client_id'=>$body['client_id']??'','client_source'=>'claimed');
        self::$exchange_reason='';
        try {
            if(!isset($body['resource'])){self::$exchange_reason='resource_missing';}
            elseif(!is_string($body['resource'])||$body['resource']!==MoeVibe_HTTP::endpoint()){self::$exchange_reason='resource_mismatch';}
            self::validate_resource($body);
            if (!MoeVibe_Store::rate('token:' . ($_SERVER['REMOTE_ADDR'] ?? ''), 60, 60)) { throw new MoeVibe_Rate_Exception('Too many token requests.'); }
            return MoeVibe_Store::lock(function () use ($body) {
            global $wpdb;self::$exchange_candidate=null;self::$exchanging=true;MoeVibe_Tokens::reset_issued();
            if($wpdb->query('START TRANSACTION')===false){self::$exchanging=false;throw new RuntimeException('Token storage unavailable.');}
            try{
                $response=MoeVibe_Refresh_Recovery::response($body);
                if(!$response){
                    $response=self::server()->respondToAccessTokenRequest(self::request('POST',array(),$body),new MoeVibeVendor\Nyholm\Psr7\Response());
                    MoeVibe_Refresh_Recovery::remember($body,$response);
                }
                if($wpdb->query('COMMIT')===false){throw new RuntimeException('Token commit unavailable.');}return $response;
            }catch(Throwable $e){
                $wpdb->query('ROLLBACK');MoeVibe_Tokens::apply_replays();MoeVibe_Tokens::flush_diagnostics();
                throw $e;
            }
            finally{self::$exchange_candidate=null;self::$exchanging=false;}
            });
        }catch(Throwable $e){
            $oauth=$e instanceof MoeVibeVendor\League\OAuth2\Server\Exception\OAuthServerException;
            $action=$oauth?'oauth.exchange_rejected':'oauth.exchange_storage_failed';
            $reason=self::$exchange_reason?:($oauth?self::exchange_error_reason($e):'storage_unavailable');
            if($e instanceof MoeVibe_Rate_Exception){$action='oauth.rate_limited';$reason='rate_limited';}
            if($e instanceof MoeVibe_Busy_Exception){$action='oauth.storage_busy';$reason='storage_busy';}
            self::diagnostic($action,self::$exchange_context['connection_id']??'',array_merge(self::$exchange_context,array('reason'=>$reason,'error_type'=>$oauth?$e->getErrorType():'server_error')));
            throw $e;
        }finally{self::$exchange_context=array();self::$exchange_reason='';}
    }
    private static function exchange_error_reason($error) {
        // Exact hints from the bundled League version become fixed enums, never raw log text.
        $reasons=array('Token has expired'=>'refresh_expired','Token is not linked to client'=>'refresh_client_mismatch',
            'Cannot decrypt the refresh token'=>'refresh_undecryptable','Authorization code has expired'=>'code_expired',
            'Issue decrypting the authorization code'=>'code_undecryptable','Failed to verify `code_verifier`.'=>'pkce_failed',
            'Invalid redirect URI'=>'redirect_uri_mismatch');
        return $reasons[$error->getHint()??'']??$error->getErrorType();
    }
    private static function can_defer($old,$next) {
        $modes=array('ask'=>0,'auto'=>1,'full'=>2,'autonomous'=>3);
        return !array_diff($old['scopes'],$next['scopes'])
            && !array_diff($old['permission_snapshot']['actions']??array(),$next['permission_snapshot']['actions'])
            && ($modes[$next['mode']]??0)>=($modes[$old['mode']]??0)
            && ($old['data_limits']??array())===$next['data_limits'];
    }
    private static function same_grant($old,$next) {
        foreach(array('scopes','max_scopes')as $field){
            if(array_diff($old[$field]??$old['scopes'],$next[$field])||array_diff($next[$field],$old[$field]??$old['scopes'])){return false;}
        }
        foreach(array('permission_snapshot','max_permission_snapshot')as $field){
            $a=$old[$field]['actions']??($old['permission_snapshot']['actions']??MoeVibe_Registry::LEGACY_ACTIONS);
            $b=$next[$field]['actions'];
            if(array_diff($a,$b)||array_diff($b,$a)){return false;}
        }
        return $old['mode']===$next['mode']&&($old['data_limits']??array())===$next['data_limits'];
    }
    public static function consent_update($connection_id) {
        return (self::$pending_consent['connection_id']??null)===$connection_id?self::$pending_consent:null;
    }
    public static function bind_handoff($connection_id,$code_key) {
        $c=MoeVibe_Store::connection($connection_id);if(!$c){throw new RuntimeException('Connection unavailable.');}
        $data=$c['data'];$data['handoff']['code_key']=$code_key;MoeVibe_Store::update('connection',$connection_id,array('data'=>$data));
    }
    private static function check_candidate($connection,$record,$candidate) {
        if(!self::$exchanging || !MoeVibe_Store::active($record) || $record['connection_id']!==$connection['id']
            || ($candidate['connection_id']??'')!==$connection['id'] || (int)($candidate['owner_id']??0)!==(int)$connection['owner_id']
            || ($candidate['data']['client_id']??'')!==$connection['data']['client_id']
            || ($candidate['base_grant_revision']??0)!==($connection['data']['grant_revision']??1)
            || ($candidate['base_policy_revision']??0)!==($connection['data']['policy_revision']??1)
            || ($connection['data']['handoff']['code_key']??'')!==$record['id']
            || array_diff($candidate['data']['scopes']??array(),MoeVibe_Registry::consentable($connection['owner_id']))){
            self::$exchange_reason='consent_stale';
            throw MoeVibeVendor\League\OAuth2\Server\Exception\OAuthServerException::invalidGrant('Consent is stale or no longer permitted.');
        }
    }
    /** Read-only until League has verified PKCE and calls getNewToken. */
    public static function exchange_scopes($connection,$code_id) {
        $r=MoeVibe_Store::get('code',MoeVibe_Tokens::key('code',$code_id));
        if(empty($r['data']['upgrade_sealed'])){return $connection;}
        try{$candidate=MoeVibe_Store::open($r['data']['upgrade_sealed']);}
        catch(Throwable $e){throw MoeVibeVendor\League\OAuth2\Server\Exception\OAuthServerException::invalidGrant('Consent unavailable.');}
        self::check_candidate($connection,$r,$candidate);self::$exchange_candidate=array('record'=>$r,'candidate'=>$candidate);
        $connection['data']=$candidate['data'];return $connection;
    }
    public static function activate_exchange($connection) {
        if(!self::$exchange_candidate){return $connection;}
        $r=self::$exchange_candidate['record'];$candidate=self::$exchange_candidate['candidate'];self::check_candidate($connection,$r,$candidate);
        $data=$candidate['data'];$data['handoff']=$connection['data']['handoff'];
        if(isset($connection['data']['owner_label'])){$data['owner_label']=$connection['data']['owner_label'];}
        MoeVibe_Store::update('connection',$connection['id'],array('data'=>$data,'expires_at'=>0));
        MoeVibe_Store::cancel_pending($connection['id']);MoeVibe_Store::audit('connection.upgrade_activated',$connection['id']);
        self::$exchange_candidate=null;return MoeVibe_Store::connection($connection['id']);
    }
    public static function in_exchange() { return self::$exchanging; }
    /** Called only with a record looked up from a server-issued encrypted credential. */
    public static function credential_context($record) {
        if(!self::$exchanging||!$record){return;}
        try {
        $c=MoeVibe_Store::get('connection',$record['connection_id']);
        if(!$c){return;}
        self::$exchange_context['connection_id']=$c['id'];
        self::$exchange_context['client_id']=$c['data']['client_id'];
        self::$exchange_context['client_source']='credential_record';
        $state=MoeVibe_Store::connection_state($c);
        if($state!=='active'){self::$exchange_reason=in_array($state,array('revoked','expired'),true)?'connection_'.$state:'connection_unavailable';}
        elseif(($record['data']['grant_revision']??1)!==($c['data']['grant_revision']??1)){self::$exchange_reason='grant_outdated';}
        elseif($record['status']==='used'){self::$exchange_reason='credential_replayed';}
        elseif($record['status']!=='active'){self::$exchange_reason='credential_revoked';}
        elseif($record['expires_at']&&(int)$record['expires_at']<=time()){self::$exchange_reason='credential_expired';}
        }catch(Throwable $ignored){} // Diagnostic enrichment must not alter credential validation.
    }
    public static function diagnostic($action,$connection='',$context=array()) {
        // No raw hints, request bodies, tokens, codes, addresses or exception text.
        // A site budget is consumed BEFORE allocating any client-specific bucket.
        $actions=array('oauth.exchange_rejected','oauth.exchange_storage_failed','oauth.rate_limited','oauth.storage_busy','oauth.request_rejected','oauth.access_rejected','oauth.access.old_grant','oauth.code.old_grant','oauth.refresh.old_grant');
        if(!in_array($action,$actions,true)){return;}
        global $wpdb;$suppress=null;
        try{
            $suppress=$wpdb->suppress_errors();
            if(!MoeVibe_Store::rate('oauth-diagnostic:site',self::DIAGNOSTIC_BUDGET,60)){return;}
            // Defer expensive diagnostic-only parsing/signature work until the shared budget admits it.
            if($context instanceof Closure){list($connection,$context)=$context();}
            $routes=array('token','authorize','register','revoke','mcp');
            $errors=array('invalid_request','invalid_client','invalid_grant','invalid_scope','unsupported_grant_type','access_denied','server_error');
            $reasons=array_merge($errors,array('resource_missing','resource_mismatch','consent_stale','refresh_expired','refresh_client_mismatch','refresh_undecryptable','code_expired','code_undecryptable','pkce_failed','redirect_uri_mismatch','storage_unavailable','rate_limited','storage_busy','not_ready','host_mismatch','origin_mismatch','form_required','json_required','invalid_form','invalid_json','object_required','body_too_large','method_not_allowed','credential_missing','token_malformed','token_signature_invalid','token_expired','token_not_yet_valid','audience_mismatch','token_binding_mismatch','credential_unknown','credential_revoked','credential_expired','credential_replayed','connection_revoked','connection_expired','connection_unavailable','grant_outdated','credential_invalid'));
            $safe=array('route'=>in_array($context['route']??'', $routes,true)?$context['route']:'token',
                'grant_type'=>in_array($context['grant_type']??'',array('authorization_code','refresh_token','none'),true)?$context['grant_type']:'unknown',
                'error_type'=>in_array($context['error_type']??'', $errors,true)?$context['error_type']:'invalid_request',
                'reason'=>in_array($context['reason']??'', $reasons,true)?$context['reason']:'credential_invalid');
            $client=$context['client_id']??'';$source=$context['client_source']??'claimed';
            if($connection!==''){
                $c=is_string($connection)&&preg_match('/^[a-f0-9-]{36}$/D',$connection)?MoeVibe_Store::get('connection',$connection):null;
                if($c){$client=$c['data']['client_id'];$source=$source==='signed_token'?'signed_token':'credential_record';}else{$connection='';}
            }
            $known=is_string($client)&&preg_match('/^[a-f0-9-]{36}$/D',$client)?MoeVibe_Store::get('client',$client):null;
            if($known){$safe['client_id']=$client;$safe['client_source']=in_array($source,array('credential_record','signed_token'),true)?$source:'claimed';}
            else{$safe['client_source']='unknown';$connection='';}
            $bucket=$action.':'.($safe['client_id']??'anonymous').':'.$safe['route'].':'.$safe['reason'].':'.$safe['grant_type'];
            if(MoeVibe_Store::rate('oauth-diagnostic:'.$bucket,1,60)){MoeVibe_Store::audit($action,$connection,wp_json_encode($safe));}
        }catch(Throwable $ignored){}finally{
            if($suppress!==null){try{$wpdb->suppress_errors($suppress);}catch(Throwable $ignored){}}
        }
    }
    public static function mark_issued($id) {
        $c=MoeVibe_Store::connection($id);$d=$c['data'];
        if(($d['handoff']['status']??'')==='awaiting_exchange'&&($d['handoff']['expected_revision']??0)===($d['grant_revision']??1)){
            $d['handoff']['status']='issued';$d['handoff']['issued_at']=time();MoeVibe_Store::update('connection',$id,array('data'=>$d));MoeVibe_Store::audit('oauth.tokens_issued',$id);
        }
    }
    private static function mark_seen($connection) {
        if(($connection['data']['handoff']['status']??'')!=='issued'){return;}
        // Update only telemetry fields, without overwriting a concurrent owner policy change.
        global $wpdb;
        $wpdb->query($wpdb->prepare("UPDATE %i SET data=JSON_SET(data, '$.handoff.status', 'confirmed', '$.handoff.confirmed_at', %d) WHERE kind='connection' AND id=%s AND status='active' AND JSON_EXTRACT(data, '$.grant_revision')=%d AND JSON_UNQUOTE(JSON_EXTRACT(data, '$.handoff.status'))='issued'",MoeVibe_Store::table(),time(),$connection['id'],$connection['data']['grant_revision']??1));
    }
    public static function principal($route='mcp') {
        try {
        $keys = self::keys();
        $server = new MoeVibeVendor\League\OAuth2\Server\ResourceServer(new MoeVibe_Tokens(), new MoeVibeVendor\League\OAuth2\Server\CryptKey($keys['public'], null, false));
        $request = $server->validateAuthenticatedRequest(self::request('POST'));
        if ($request->getAttribute('oauth_client_id') !== MoeVibe_HTTP::endpoint()) { throw new RuntimeException('Invalid token audience.'); }
        $connection = MoeVibe_Store::connection($request->getAttribute('oauth_user_id'));
        if (!$connection) { throw new RuntimeException('Inactive connection.'); }
        $record = MoeVibe_Store::get('access', MoeVibe_Tokens::key('access', $request->getAttribute('oauth_access_token_id')));
        if (!$record || $record['data']['client_id'] !== $connection['data']['client_id'] || $record['connection_id'] !== $connection['id']) { throw new RuntimeException('Token binding mismatch.'); }
        $connection['token_scopes'] = array_values(array_intersect($request->getAttribute('oauth_scopes'), $connection['data']['scopes']));
        $connection['token_expires'] = (int) $record['expires_at'];
        self::mark_seen($connection);
        return $connection;
        }catch(Throwable $e){self::access_diagnostic($route);throw $e;}
    }
    private static function access_diagnostic($route) {
        self::diagnostic('oauth.access_rejected','',function() use($route){
        $context=array('route'=>$route,'grant_type'=>'none','error_type'=>'access_denied','reason'=>'credential_invalid');$connection='';
        try {
            $header=self::request('POST')->getHeaderLine('Authorization');
            if($header===''){$context['reason']='credential_missing';}
            elseif(strlen($header)>16384||!preg_match('/^Bearer\s+(.+)$/iD',$header,$match)){$context['reason']='token_malformed';}
            else{
                $config=MoeVibeVendor\Lcobucci\JWT\Configuration::forSymmetricSigner(new MoeVibeVendor\Lcobucci\JWT\Signer\Rsa\Sha256(),MoeVibeVendor\Lcobucci\JWT\Signer\Key\InMemory::plainText('empty'));
                $context['reason']='token_malformed';$token=$config->parser()->parse($match[1]);
                $context['reason']='storage_unavailable';$keys=self::keys();
                $signed=new MoeVibeVendor\Lcobucci\JWT\Validation\Constraint\SignedWith(new MoeVibeVendor\Lcobucci\JWT\Signer\Rsa\Sha256(),MoeVibeVendor\Lcobucci\JWT\Signer\Key\InMemory::plainText($keys['public']));
                $context['reason']='token_signature_invalid';
                if($token instanceof MoeVibeVendor\Lcobucci\JWT\UnencryptedToken&&$config->validator()->validate($token,$signed)){
                    // This second signature check is ONLY diagnostic, never acceptance.
                    $claims=$token->claims();$subject=$claims->get('sub','');$jti=$claims->get('jti','');
                    $c=is_string($subject)&&preg_match('/^[a-f0-9-]{36}$/D',$subject)?MoeVibe_Store::get('connection',$subject):null;
                    $record=is_string($jti)&&strlen($jti)<=128?MoeVibe_Store::get('access',MoeVibe_Tokens::key('access',$jti)):null;
                    if($c&&($claims->get('client_id','')===$c['data']['client_id'])){$connection=$c['id'];$context['client_source']='signed_token';}
                    $now=new DateTimeImmutable();$exp=$claims->get('exp',null);$nbf=$claims->get('nbf',null);$state=MoeVibe_Store::connection_state($c);
                    if($exp instanceof DateTimeInterface&&$exp<=$now){$context['reason']='token_expired';}
                    elseif($nbf instanceof DateTimeInterface&&$nbf>$now){$context['reason']='token_not_yet_valid';}
                    elseif((((array)$claims->get('aud',array()))[0]??'') !== MoeVibe_HTTP::endpoint()){$context['reason']='audience_mismatch';}
                    elseif($state!=='active'){$context['reason']=in_array($state,array('revoked','expired'),true)?'connection_'.$state:'connection_unavailable';}
                    elseif(!$record){$context['reason']='credential_unknown';}
                    elseif($record['connection_id']!==$c['id']||$record['data']['client_id']!==$c['data']['client_id']){$context['reason']='token_binding_mismatch';}
                    elseif(($record['data']['grant_revision']??1)!==($c['data']['grant_revision']??1)){$context['reason']='grant_outdated';}
                    elseif($record['status']!=='active'){$context['reason']='credential_revoked';}
                    elseif($record['expires_at']&&(int)$record['expires_at']<=time()){$context['reason']='credential_expired';}
                    else{$context['reason']='credential_invalid';}
                }
            }
        }catch(Throwable $ignored){}
        return array($connection,$context);
        });
    }
}
