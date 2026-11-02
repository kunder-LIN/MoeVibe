<?php
if (!defined('ABSPATH')) { exit; }

use MoeVibeVendor\League\OAuth2\Server\Entities as E;
use MoeVibeVendor\League\OAuth2\Server\Repositories as R;
use MoeVibeVendor\League\OAuth2\Server\Entities\Traits as T;

final class MoeVibe_Client implements E\ClientEntityInterface {
    use T\EntityTrait, T\ClientTrait;
    public function __construct($record) {
        $this->setIdentifier($record['id']); $this->name = $record['data']['client_name'];
        $this->redirectUri = $record['data']['redirect_uris'];
    }
}
final class MoeVibe_Scope implements E\ScopeEntityInterface {
    use T\EntityTrait, T\ScopeTrait;
    public function __construct($id) { $this->setIdentifier($id); }
}
final class MoeVibe_User implements E\UserEntityInterface {
    use T\EntityTrait;
    public function __construct($id) { $this->setIdentifier($id); }
}
final class MoeVibe_AccessToken implements E\AccessTokenEntityInterface {
    use T\EntityTrait, T\TokenEntityTrait, T\AccessTokenTrait;
    public function toString(): string {
        $this->initJwtConfiguration();
        return $this->jwtConfiguration->builder()
            ->issuedBy(MoeVibe_HTTP::issuer())->permittedFor(MoeVibe_HTTP::endpoint())
            ->identifiedBy($this->getIdentifier())->issuedAt(new DateTimeImmutable())
            ->canOnlyBeUsedAfter(new DateTimeImmutable())->expiresAt($this->getExpiryDateTime())
            ->relatedTo($this->getUserIdentifier())->withClaim('scopes', $this->getScopes())
            ->withClaim('client_id', $this->getClient()->getIdentifier())
            ->getToken($this->jwtConfiguration->signer(), $this->jwtConfiguration->signingKey())->toString();
    }
}
final class MoeVibe_AuthCode implements E\AuthCodeEntityInterface { use T\EntityTrait, T\TokenEntityTrait, T\AuthCodeTrait; }
final class MoeVibe_RefreshToken implements E\RefreshTokenEntityInterface { use T\EntityTrait, T\RefreshTokenTrait; }
final class MoeVibe_BearerResponse extends MoeVibeVendor\League\OAuth2\Server\ResponseTypes\BearerTokenResponse {
    protected function getExtraParams(E\AccessTokenEntityInterface $accessToken): array {
        return array('scope'=>implode(' ',array_map(fn($s)=>$s->getIdentifier(),$accessToken->getScopes())),
            'moevibe_refresh_retry_window'=>MoeVibe_Refresh_Recovery::WINDOW,'moevibe_grant_lifetime'=>'until_revoked');
    }
}

final class MoeVibe_Clients implements R\ClientRepositoryInterface {
    public function getClientEntity(string $clientIdentifier): ?E\ClientEntityInterface {
        $record = MoeVibe_Store::get('client', $clientIdentifier);
        return MoeVibe_Store::active($record) ? new MoeVibe_Client($record) : null;
    }
    public function validateClient(string $clientIdentifier, ?string $clientSecret, ?string $grantType): bool {
        return $clientSecret === null && $this->getClientEntity($clientIdentifier) !== null && in_array($grantType, array('authorization_code', 'refresh_token'), true);
    }
}
final class MoeVibe_Scopes implements R\ScopeRepositoryInterface {
    public function getScopeEntityByIdentifier(string $identifier): ?E\ScopeEntityInterface {
        return in_array($identifier, MoeVibe_Registry::scopes(), true) ? new MoeVibe_Scope($identifier) : null;
    }
    public function finalizeScopes(array $scopes, string $grantType, E\ClientEntityInterface $clientEntity, ?string $userIdentifier = null, ?string $authCodeId = null): array {
        // League's refresh grant does not pass the subject at this stage.
        // Its old-scope ceiling is already enforced by the grant; the current
        // connection ceiling is enforced in getNewToken once the subject exists.
        if ($grantType === 'refresh_token' && $userIdentifier === null) { return $scopes; }
        $connection = MoeVibe_Store::connection($userIdentifier ?? '');
        if (!$connection || $connection['data']['client_id'] !== $clientEntity->getIdentifier()) {
            throw MoeVibeVendor\League\OAuth2\Server\Exception\OAuthServerException::accessDenied('Connection is inactive.');
        }
        if($grantType==='authorization_code'&&$authCodeId!==null){$connection=MoeVibe_OAuth::exchange_scopes($connection,$authCodeId);}
        return array_values(array_filter($scopes, fn($scope) => in_array($scope->getIdentifier(), $connection['data']['scopes'], true)));
    }
}
final class MoeVibe_Tokens implements R\AccessTokenRepositoryInterface, R\AuthCodeRepositoryInterface, R\RefreshTokenRepositoryInterface {
    private static $replays=array();
    private static $diagnostics=array();
    private static $issued_refresh=null;
    public static function reset_issued() { self::$issued_refresh=null; }
    public static function issued_refresh() { return self::$issued_refresh; }
    public static function key($kind, $id) { return $kind . '_' . hash('sha256', $id); }
    public function getNewToken(E\ClientEntityInterface $clientEntity, array $scopes, ?string $userIdentifier = null): E\AccessTokenEntityInterface {
        $connection = MoeVibe_Store::connection($userIdentifier ?? '');
        if (!$connection || $connection['data']['client_id'] !== $clientEntity->getIdentifier()) {
            throw MoeVibeVendor\League\OAuth2\Server\Exception\OAuthServerException::accessDenied('Connection is inactive.');
        }
        // League reaches this hook only after validating the code's PKCE verifier.
        $connection=MoeVibe_OAuth::activate_exchange($connection);
        $scopes = array_values(array_filter($scopes, fn($scope) => in_array($scope->getIdentifier(), $connection['data']['scopes'], true)));
        $token = new MoeVibe_AccessToken(); $token->setClient($clientEntity); $token->setUserIdentifier($userIdentifier);
        foreach ($scopes as $scope) { $token->addScope($scope); } return $token;
    }
    private function save($kind, $entity, $connection, $data = array()) {
        $record=MoeVibe_Store::connection($connection);
        if (!$record) { throw new RuntimeException('Connection is inactive.'); }
        $data['grant_revision']=$record['data']['grant_revision']??1;
        MoeVibe_Store::put($kind, self::key($kind, $entity->getIdentifier()), $data,
            array('connection_id' => $connection, 'expires_at' => $entity->getExpiryDateTime()->getTimestamp()));
    }
    public function persistNewAccessToken(E\AccessTokenEntityInterface $accessTokenEntity): void {
        $this->save('access', $accessTokenEntity, $accessTokenEntity->getUserIdentifier(), array('client_id' => $accessTokenEntity->getClient()->getIdentifier()));
        MoeVibe_OAuth::mark_issued($accessTokenEntity->getUserIdentifier());
    }
    public function revokeAccessToken(string $tokenId): void { MoeVibe_Store::update('access', self::key('access', $tokenId), array('status' => 'revoked')); }
    public function isAccessTokenRevoked(string $tokenId): bool { return $this->invalid('access', $tokenId); }
    public function getNewAuthCode(): E\AuthCodeEntityInterface { return new MoeVibe_AuthCode(); }
    public function persistNewAuthCode(E\AuthCodeEntityInterface $authCodeEntity): void {
        $connection=$authCodeEntity->getUserIdentifier();$candidate=MoeVibe_OAuth::consent_update($connection);
        $this->save('code',$authCodeEntity,$connection,$candidate?array('upgrade_sealed'=>MoeVibe_Store::seal($candidate)):array());
        MoeVibe_OAuth::bind_handoff($connection,self::key('code',$authCodeEntity->getIdentifier()));
    }
    public function revokeAuthCode(string $codeId): void {
        $r=MoeVibe_Store::get('code',self::key('code',$codeId));$c=$r?MoeVibe_Store::connection($r['connection_id']):null;
        MoeVibe_Store::update('code',self::key('code',$codeId),array('status'=>'used','data'=>array('grant_revision'=>$c['data']['grant_revision']??1)));
    }
    public function isAuthCodeRevoked(string $codeId): bool { return $this->invalid('code', $codeId); }
    public function getNewRefreshToken(): ?E\RefreshTokenEntityInterface { return new MoeVibe_RefreshToken(); }
    public function persistNewRefreshToken(E\RefreshTokenEntityInterface $refreshTokenEntity): void {
        $refreshTokenEntity->setExpiryDateTime(new DateTimeImmutable('@0'));
        $connection=$refreshTokenEntity->getAccessToken()->getUserIdentifier();
        $this->save('refresh', $refreshTokenEntity, $connection, array('lifetime'=>'until_revoked'));
        self::$issued_refresh=array('id'=>self::key('refresh',$refreshTokenEntity->getIdentifier()),'connection_id'=>$connection);
    }
    public function revokeRefreshToken(string $tokenId): void { MoeVibe_Store::update('refresh', self::key('refresh', $tokenId), array('status' => 'used','expires_at'=>time()+30*DAY_IN_SECONDS)); }
    public function isRefreshTokenRevoked(string $tokenId): bool { return $this->invalid('refresh', $tokenId); }
    private function invalid($kind, $id) {
        $record = MoeVibe_Store::get($kind, self::key($kind, $id));
        if(in_array($kind,array('code','refresh'),true)){MoeVibe_OAuth::credential_context($record);}
        $connection=$record?MoeVibe_Store::connection($record['connection_id']):null;
        // Old consent credentials cannot revoke the newly approved grant on replay.
        if (!$record || !$connection) { return true; }
        if(($record['data']['grant_revision']??1)!==($connection['data']['grant_revision']??1)){
            self::$diagnostics['oauth.'.$kind.'.old_grant:'.$connection['id']]=array('oauth.'.$kind.'.old_grant',$connection['id']);
            if(!MoeVibe_OAuth::in_exchange()){self::flush_diagnostics();}return true;
        }
        if ($record && $record['status'] === 'used' && in_array($kind, array('code', 'refresh'), true)) {
            // The wrapper applies this AFTER rollback, so a failed exchange cannot undo revocation.
            self::$replays[$record['connection_id']]=array('revision'=>$connection['data']['grant_revision']??1,'kind'=>$kind);
            if(!MoeVibe_OAuth::in_exchange()){self::apply_replays();}
        }
        return !MoeVibe_Store::active($record) || !MoeVibe_Store::connection($record['connection_id']);
    }
    public static function apply_replays() {
        $replays=self::$replays;self::$replays=array();
        foreach($replays as $id=>$reason){$c=MoeVibe_Store::connection($id);if($c&&($c['data']['grant_revision']??1)===$reason['revision']){
            MoeVibe_Store::update('connection',$id,array('status'=>'revoked'));MoeVibe_Store::cancel_pending($id);MoeVibe_Store::audit('oauth.'.$reason['kind'].'.replay_revoked',$id);
        }}
    }
    public static function flush_diagnostics() {
        $events=self::$diagnostics;self::$diagnostics=array();
        foreach($events as $event){MoeVibe_OAuth::diagnostic($event[0],$event[1]);}
    }
}
