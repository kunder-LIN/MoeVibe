<?php
if (!defined('ABSPATH')) { exit; }

/** Explicit management actions. Legacy scopes and service-account routes remain unchanged. */
final class MoeVibe_Management {
    public static function actions() {
        static $actions;
        if ($actions === null) { $actions = require __DIR__.'/management-actions.php'; }
        return $actions;
    }
    public static function action($tool) { return self::actions()[$tool] ?? null; }
    public static function features() {
        $features = array();
        foreach (self::actions() as $name=>$a) {
            if (!isset($features[$a['scope']])) { $features[$a['scope']] = array($a['label'],$a['group'],$a['caps'],array(),true); }
            $features[$a['scope']][3][]=$name;
            $features[$a['scope']][4]=$features[$a['scope']][4] && $a['read'];
        }
        return $features;
    }
    public static function definitions() {
        $out=array();
        foreach(self::actions() as $name=>$a) {
            $out[]=array('name'=>$name,'description'=>$a['description'],
                'inputSchema'=>array('type'=>'object','properties'=>(object)$a['properties'],'required'=>$a['required'],'additionalProperties'=>false),
                'annotations'=>array('readOnlyHint'=>$a['read'],'destructiveHint'=>!$a['read'],'idempotentHint'=>true,'openWorldHint'=>false));
        }
        return $out;
    }
    public static function supported($scope) {
        if(in_array($scope,array('read','content:draft','media:read','content:trash','site:inspect','plugins:read','themes:read','health:read','cron:read','integrations:discover'),true)){return true;}
        foreach(self::actions()as $tool=>$a){if($a['scope']===$scope&&self::action_available($tool)){return true;}}return false;
    }
    public static function action_available($tool) {
        $a=self::action($tool);if(!$a){return true;}$class=$a['module'];
        return class_exists($class)&&$class::available($a['scope'])&&(!method_exists($class,'action_available')||$class::action_available($tool));
    }
    public static function unavailable_reason($scope) {
        if(self::supported($scope)){return '';}
        if(is_multisite()){return '本站的多站台環境尚不支援此操作';}
        $files=in_array($scope,array('plugins:install','plugins:update','plugins:update:custom','bridge:update','plugins:delete','plugins:archive','plugins:restore','themes:install','themes:update','themes:delete','code:deploy','theme-draft:publish','backup:create','backup:restore'),true);
        if($files&&defined('DISALLOW_FILE_MODS')&&DISALLOW_FILE_MODS){return '主機設定禁止修改檔案';}
        if(in_array($scope,array('code:deploy','theme-draft:publish'),true)&&defined('DISALLOW_FILE_EDIT')&&DISALLOW_FILE_EDIT){return '主機設定禁止編輯程式';}
        $missing=array();
        if($files){try{MoeVibe_Recovery::ready();}catch(Throwable $e){$missing[]='獨立復原尚未就緒';}}
        if(in_array($scope,array('code:deploy','theme-draft:preview','theme-draft:publish'),true)&&!MoeVibe_Runner::status()['configured']){$missing[]='隔離預覽服務尚未設定';}
        if($missing){return implode('；',$missing);}
        if(str_starts_with($scope,'integration:')||str_starts_with($scope,'commerce:')||$scope==='plugins:settings'){return '尚未安裝或啟用支援的整合套件';}
        return '本站尚未具備此功能的執行條件';
    }
    public static function validate_value($value,$schema,$path='arguments') {
        $type=$schema['type'] ?? null;
        $ok=match($type) {
            'object'=>$value instanceof stdClass||(is_array($value)&&(!$value||!array_is_list($value))),
            'array'=>is_array($value)&&array_is_list($value),
            'string'=>is_string($value),'integer'=>is_int($value),'boolean'=>is_bool($value),
            'number'=>is_int($value)||is_float($value),default=>false
        };
        if (!$ok) { throw new InvalidArgumentException('Invalid type: '.$path); }
        if(isset($schema['enum'])&&!in_array($value,$schema['enum'],true)) { throw new InvalidArgumentException('Invalid choice: '.$path); }
        if(is_string($value)) {
            if(strlen($value)>($schema['maxLength']??65536)||strlen($value)<($schema['minLength']??0)
                || (isset($schema['pattern'])&&!preg_match('~'.$schema['pattern'].'~D',$value))) { throw new InvalidArgumentException('Invalid string: '.$path); }
        }
        if(is_int($value)||is_float($value)) { if(!is_finite((float)$value)||$value<($schema['minimum']??-PHP_INT_MAX)||$value>($schema['maximum']??PHP_INT_MAX)) { throw new InvalidArgumentException('Invalid range: '.$path); } }
        if($type==='object') {
            $value=(array)$value;$props=(array)($schema['properties']??array());
            if(array_diff(array_keys($value),array_keys($props))||array_diff($schema['required']??array(),array_keys($value))) { throw new InvalidArgumentException('Missing or unsupported field: '.$path); }
            foreach($value as $key=>$v){self::validate_value($v,$props[$key],$path.'.'.$key);}
        }
        if($type==='array') {
            if(count($value)<($schema['minItems']??0)||count($value)>($schema['maxItems']??50)) { throw new InvalidArgumentException('Invalid list length: '.$path); }
            foreach($value as $i=>$v){self::validate_value($v,$schema['items'],$path.'.'.$i);}
            if(!empty($schema['uniqueItems'])&&count($value)!==count(array_unique(array_map('serialize',$value)))) { throw new InvalidArgumentException('Duplicate list items: '.$path); }
        }
    }
    public static function validate($tool,$args) {
        $a=self::action($tool);if(!$a){throw new InvalidArgumentException('Unknown management action.');}
        self::validate_value($args,array('type'=>'object','properties'=>$a['properties'],'required'=>$a['required']));
        if(strlen(wp_json_encode($args))>8388608){throw new InvalidArgumentException('Arguments exceed the 8 MiB management limit.');}
    }
    public static function normalize($value) {
        if($value instanceof stdClass){$value=(array)$value;}
        if(is_array($value)){foreach($value as $k=>$v){$value[$k]=self::normalize($v);}}
        return $value;
    }
    public static function context($connection,$tool,$callback) {
        if(!MoeVibe_Registry::allows($connection,$tool)){throw new RuntimeException('Management permission denied.');}
        $old=get_current_user_id();wp_set_current_user((int)$connection['owner_id']);
        try { return $callback(); } finally {wp_set_current_user($old);}
    }
    public static function prepare($connection,$tool,$args) {
        return self::context($connection,$tool,function()use($connection,$tool,$args){
            $a=self::action($tool);$class=$a['module'];
            $state=$class::prepare($connection,$tool,self::normalize($args));
            if(isset($args['revision'])&&!hash_equals(self::revision($state),$args['revision'])){throw new RuntimeException('Target changed. Read its current revision before another proposal.');}
            return array('state'=>$state,'revision'=>self::revision($state),'notice'=>$a['description'],'effects'=>method_exists($class,'guard')?$class::guard($connection,$tool,self::normalize($args),$state):null);
        });
    }
    public static function run($connection,$tool,$args,$expected=null) {
        return self::context($connection,$tool,function()use($connection,$tool,$args,$expected){
            $a=self::action($tool);$class=$a['module'];$args=self::normalize($args);
            if($a['read']){return $class::run($connection,$tool,$args);}
            return MoeVibe_Mutation::run($tool,$args,function()use($connection,$tool,$args,$expected,$class){
                $fresh=self::prepare($connection,$tool,$args);
                if($expected!==null&&!hash_equals(self::revision($expected),self::revision($fresh))){throw new RuntimeException('Approved target changed before execution.');}
                return $class::run($connection,$tool,$args);
            });
        });
    }
    public static function canonical($value) {
        $value=self::normalize($value);
        if(is_array($value)){if(!array_is_list($value)){ksort($value,SORT_STRING);}foreach($value as $k=>$v){$value[$k]=self::canonical($v);}}
        return $value;
    }
    public static function revision($value) { return hash('sha256',wp_json_encode(self::canonical($value),JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)); }
    public static function versioned($value) { return array('data'=>$value,'revision'=>self::revision($value)); }
    public static function result($value) { if(is_wp_error($value)){throw new RuntimeException('WordPress rejected this operation: '.$value->get_error_code());} return $value; }
    public static function cap($cap,...$args) { if(!current_user_can($cap,...$args)){throw new RuntimeException('WordPress object capability denied.');} }
    public static function scope($c,$scope) {
        $feature=MoeVibe_Registry::features()[$scope]??null;
        if(!$feature||!in_array($scope,$c['data']['scopes'],true)||!in_array($scope,$c['token_scopes']??array(),true)||!MoeVibe_Registry::owner_allows($scope,$c['owner_id'])){throw new RuntimeException('Additional data scope required.');}
    }
    public static function limit($c,$key,$value) {
        $limits=$c['data']['data_limits']??array();
        $allowed=$limits[$key]??($key==='post_types'?array('post','page'):array());
        if($allowed&&!in_array($value,$allowed,true)){throw new RuntimeException('Target is outside this connection data range.');}
    }
    public static function page($args) { return array('number'=>$args['per_page']??20,'offset'=>(($args['page']??1)-1)*($args['per_page']??20)); }
    public static function needs_approval($mode,$tool,$args,$before) {
        if($mode==='autonomous'){
            if($tool==='create_batch'){
                foreach($before['state']['steps']??array()as $step){if(self::needs_approval($mode,$step['tool'],$step['arguments'],$step['before'])){return true;}}
                return empty($before['state']['steps']);
            }
            // Owner's one-time opt-in never includes destructive deletion or refunds.
            if(preg_match('/^(delete_|trash_)/',$tool)||in_array($tool,array('erase_personal_data','request_privacy_erase','request_refund','purge_plugin_archive'),true)){return true;}
            if($tool==='write_menu_item'&&!empty($args['delete'])){return true;}
            if($tool==='moderate_comment'&&in_array($args['status']??'',array('trash','delete'),true)){return true;}
            return !self::action($tool);
        }
        if(in_array($tool,array('append_media_upload','cancel_media_upload','cancel_code_preview','append_plugin_package_upload','cancel_plugin_package_upload'),true)){return false;}
        if($mode==='ask'){return true;}
        // These operations only create or edit unexecuted, connection-owned work.
        if(in_array($tool,array('create_code_workspace','patch_code_workspace','build_code','scaffold_code','stage_snippet','prepare_vendor_patch','validate_code','package_code','write_theme_draft','begin_plugin_package_upload','finish_plugin_package_upload'),true)){return false;}
        if(in_array($tool,array('create_content','begin_media_upload','upload_media','transform_media','create_backup','purge_cache'),true)){return false;}
        if($mode==='full'&&$tool==='update_content_draft'){
            $state=$before['state'];
            foreach(array('title','content','excerpt')as $key){if(isset($args[$key])&&($state[$key]??'')!==''&&!str_starts_with(wp_kses_post($args[$key]),$state[$key])){return true;}}
            return false;
        }
        return true;
    }
}
