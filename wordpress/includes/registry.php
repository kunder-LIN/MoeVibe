<?php
if (!defined('ABSPATH')) { exit; }

/** Only implemented actions enter the grantable registry. Future catalog rows never grant access. */
final class MoeVibe_Registry {
    const VERSION = 8;
    const LEGACY_ACTIONS=array('site_info','get_policy','get_operation','list_content','get_content','access_catalog','create_draft','update_draft','list_media','trash_draft','inspect_site','list_plugins','list_themes','get_site_health','list_cron','discover_integrations');
    public static function approved_actions($connection) { return $connection['data']['permission_snapshot']['actions']??self::LEGACY_ACTIONS; }
    public static function features() {
        $features = array(
            'read'=>array('基本讀取：公開內容與本連線草稿','既有內容功能',array(),array('site_info','get_policy','get_operation','list_content','get_content','access_catalog'),true),
            'content:draft'=>array('新增與修改本連線草稿','既有內容功能',array(),array('create_draft','update_draft'),false),
            'media:read'=>array('讀取本連線上傳的媒體','既有內容功能',array(),array('list_media'),true),
            'content:trash'=>array('申請將本連線草稿移到垃圾桶','既有內容功能',array(),array('trash_draft'),false),
            'site:inspect'=>array('網站、WordPress、PHP 與資料庫版本摘要','網站盤點',array('manage_options'),array('inspect_site'),true),
            'plugins:read'=>array('外掛清單、版本、啟用狀態與快取更新資訊','網站盤點',array('activate_plugins'),array('list_plugins'),true),
            'themes:read'=>array('佈景主題、父子關係與快取更新資訊','網站盤點',array('edit_theme_options'),array('list_themes'),true),
            'health:read'=>array('本地環境健康摘要（不含原始紀錄與 checksum）','網站盤點',array('view_site_health_checks'),array('get_site_health'),true),
            'cron:read'=>array('排程摘要（不含參數內容）','網站盤點',array('manage_options'),array('list_cron'),true),
            'integrations:discover'=>array('偵測支援範圍與已知整合（不讀外掛設定）','網站盤點',array('activate_plugins'),array('discover_integrations'),true)
        );
        foreach(MoeVibe_Management::features() as $scope=>$feature){
            if(isset($features[$scope])){$features[$scope][3]=array_values(array_unique(array_merge($features[$scope][3],$feature[3])));}
            else{$features[$scope]=$feature;}
        }
        return $features;
    }
    public static function scopes() { return array_keys(self::features()); }
    public static function owner_capable($scope,$owner) {
        $f=self::features()[$scope]??null;
        if (!$f || !user_can((int)$owner,'manage_options')) { return false; }
        if ($scope==='site:admin') {
            $user=get_userdata((int)$owner);
            if (!$user || !in_array('administrator',$user->roles,true)) { return false; }
        }
        foreach($f[2] as $cap){ if (!user_can((int)$owner,$cap)) { return false; } }
        return true;
    }
    public static function owner_allows($scope,$owner) { return self::owner_capable($scope,$owner)&&MoeVibe_Management::supported($scope); }
    public static function consentable($owner) { return array_values(array_filter(self::scopes(),fn($s)=>self::owner_capable($s,$owner))); }
    public static function grantable($owner) { return array_values(array_filter(self::scopes(),fn($s)=>self::owner_allows($s,$owner))); }
    public static function scope($tool) {
        foreach(self::features() as $scope=>$f){if(in_array($tool,$f[3],true)){return $scope;}}
        throw new InvalidArgumentException('Unknown tool.');
    }
    public static function readonly($tool) { $a=MoeVibe_Management::action($tool);return $a?$a['read']:self::features()[self::scope($tool)][4]; }
    public static function allows($connection,$tool) {
        $scope=self::scope($tool);
        $action=MoeVibe_Management::action($tool);
        if(!MoeVibe_Management::action_available($tool)){return false;}
        if($action){foreach($action['caps']as $cap){if(!user_can((int)$connection['owner_id'],$cap)){return false;}}}
        return in_array($scope,$connection['token_scopes']??array(),true) && in_array($scope,$connection['data']['scopes'],true)
            && in_array($tool,self::approved_actions($connection),true)
            && self::owner_allows($scope,$connection['owner_id']);
    }
    public static function snapshot($scopes) {
        $tools=array();foreach(self::features() as $scope=>$f){if(in_array($scope,$scopes,true)){$tools=array_merge($tools,$f[3]);}}
        return array('registry_version'=>self::VERSION,'actions'=>$tools);
    }
    public static function catalog($connection) {
        $features=array();
        foreach(self::features() as $scope=>$f){$effective=array_values(array_filter($f[3],fn($tool)=>self::allows($connection,$tool)));$features[]=array('scope'=>$scope,'label'=>$f[0],'group'=>$f[1],'tools'=>$f[3],
            'implemented'=>true,'environment_available'=>MoeVibe_Management::supported($scope),'supported'=>MoeVibe_Management::supported($scope),'owner_allowed'=>self::owner_allows($scope,$connection['owner_id']),
            'owner_capable'=>self::owner_capable($scope,$connection['owner_id']),'unavailable_reason'=>MoeVibe_Management::unavailable_reason($scope),
            'effective'=>(bool)$effective,'effective_tools'=>$effective,
            'requested'=>in_array($scope,$connection['data']['desired_scopes']??$connection['data']['scopes'],true),'read_only'=>$f[4]);}
        return array('registry_version'=>self::VERSION,'connection_id'=>$connection['id'],'features'=>$features,
            'profiles'=>MoeVibe_Profiles::primary($connection['owner_id']),'planned'=>self::planned(),'reauthorization_required_for_new_scopes'=>true,
            'authorization_endpoint'=>home_url('/moevibe/oauth/authorize'),'client_id'=>$connection['data']['client_id'],
            'instructions'=>'Reauthorize the same OAuth client with connection_id to preserve its service account. Full-access selects all implemented permissions allowed to the owner. Environment requirements still block execution. Stored grants never expand automatically.');
    }
    public static function planned() {
        $rows=json_decode(file_get_contents(__DIR__.'/catalog.json'),true,32,JSON_THROW_ON_ERROR);
        return array_values(array_filter($rows,fn($r)=>!str_contains($r['scope'],'<id>')&&!in_array($r['scope'],self::scopes(),true)));
    }
}
