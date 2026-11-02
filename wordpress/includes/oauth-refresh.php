<?php
if (!defined('ABSPATH')) { exit; }

/** Site-owned lifetime policy. The bundled OAuth implementation remains unchanged. */
final class MoeVibe_Refresh_Grant extends MoeVibeVendor\League\OAuth2\Server\Grant\RefreshTokenGrant {
    protected function validateOldRefreshToken(MoeVibeVendor\Psr\Http\Message\ServerRequestInterface $request, string $clientId): array {
        $encrypted=$this->getRequestParameter('refresh_token',$request);
        if(!is_string($encrypted)||$encrypted===''){
            throw MoeVibeVendor\League\OAuth2\Server\Exception\OAuthServerException::invalidRequest('refresh_token');
        }
        try{$data=json_decode($this->decrypt($encrypted),true,64,JSON_THROW_ON_ERROR);}
        catch(Throwable $e){throw MoeVibeVendor\League\OAuth2\Server\Exception\OAuthServerException::invalidRefreshToken('Cannot decrypt the refresh token');}
        if(!is_array($data)||!is_string($data['refresh_token_id']??null)||!is_string($data['access_token_id']??null)
            ||!is_string($data['user_id']??null)||!is_array($data['scopes']??null)||!is_numeric($data['expire_time']??null)){
            throw MoeVibeVendor\League\OAuth2\Server\Exception\OAuthServerException::invalidRefreshToken('Invalid refresh token');
        }
        if(($data['client_id']??null)!==$clientId){
            throw MoeVibeVendor\League\OAuth2\Server\Exception\OAuthServerException::invalidRefreshToken('Token is not linked to client');
        }
        $record=MoeVibe_Store::get('refresh',MoeVibe_Tokens::key('refresh',$data['refresh_token_id']));
        // Only an explicit, server-side lifetime policy can override an old embedded deadline.
        $unlimited=$record&&($record['data']['lifetime']??'')==='until_revoked'
            &&$record['connection_id']===$data['user_id'];
        if(!$unlimited&&(int)$data['expire_time']<time()){
            throw MoeVibeVendor\League\OAuth2\Server\Exception\OAuthServerException::invalidRefreshToken('Token has expired');
        }
        if($this->refreshTokenRepository->isRefreshTokenRevoked($data['refresh_token_id'])){
            throw MoeVibeVendor\League\OAuth2\Server\Exception\OAuthServerException::invalidRefreshToken('Token has been revoked');
        }
        return $data;
    }
}

/** Bounded, encrypted replay of the SAME refresh response, never a second rotation. */
final class MoeVibe_Refresh_Recovery {
    const WINDOW=120;
    public static function key($body) {
        if(($body['grant_type']??'')!=='refresh_token'||!is_string($body['refresh_token']??null)){return null;}
        // Include every supplied parameter. A changed client, resource or scope is not a retry.
        $canonical=$body;ksort($canonical);
        return 'rotation_'.hash_hmac('sha256',wp_json_encode($canonical),wp_salt('auth'));
    }
    public static function response($body) {
        $key=self::key($body);$r=$key?MoeVibe_Store::get('rotation',$key):null;
        if(!MoeVibe_Store::active($r)){return null;}
        $c=MoeVibe_Store::connection($r['connection_id']);
        $next=MoeVibe_Store::get('refresh',$r['data']['next_refresh']);
        if(!$c||!MoeVibe_Store::active(MoeVibe_Store::get('client',$body['client_id']??''))||!MoeVibe_Store::active($next)||$next['connection_id']!==$c['id']
            ||$c['data']['client_id']!==($body['client_id']??null)
            ||($c['data']['grant_revision']??1)!==$r['data']['grant_revision']
            ||($c['data']['policy_revision']??1)!==$r['data']['policy_revision']){return null;}
        $value=MoeVibe_Store::open($r['data']['sealed']);
        $value['expires_in']=max(0,$r['data']['access_expires_at']-time());
        if($value['expires_in']===0){return null;}
        return new MoeVibeVendor\Nyholm\Psr7\Response(200,array('Content-Type'=>'application/json; charset=UTF-8','Cache-Control'=>'no-store','Pragma'=>'no-cache'),wp_json_encode($value));
    }
    public static function remember($body,$response) {
        $key=self::key($body);if(!$key){return;}
        $value=json_decode((string)$response->getBody(),true,64,JSON_THROW_ON_ERROR);
        $issued=MoeVibe_Tokens::issued_refresh();
        if(!$issued||!isset($value['refresh_token'],$value['access_token'],$value['expires_in'])){throw new RuntimeException('Refresh recovery unavailable.');}
        $c=MoeVibe_Store::connection($issued['connection_id']);
        MoeVibe_Store::put('rotation',$key,array('sealed'=>MoeVibe_Store::seal($value),'next_refresh'=>$issued['id'],
            'grant_revision'=>$c['data']['grant_revision']??1,'policy_revision'=>$c['data']['policy_revision']??1,
            'access_expires_at'=>time()+(int)$value['expires_in']),array('connection_id'=>$c['id'],'expires_at'=>time()+self::WINDOW));
    }
}
