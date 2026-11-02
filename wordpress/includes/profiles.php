<?php
if (!defined('ABSPATH')) { exit; }

final class MoeVibe_Profiles {
    public static function definitions() { return json_decode(file_get_contents(__DIR__.'/profiles.json'),true,32,JSON_THROW_ON_ERROR); }
    public static function scopes($id) {
        $spec=self::definitions();$profiles=array_column($spec['profiles'],null,'id');
        if(!isset($profiles[$id])){throw new InvalidArgumentException('Unknown permission profile.');}
        // Resolve once at consent. Stored action snapshots never grow on an upgrade.
        if(!empty($profiles[$id]['all_implemented'])){return MoeVibe_Registry::scopes();}
        $ids=$profiles[$id]['add'];$parent=$profiles[$id]['inherits'];
        while($parent){$ids=array_merge($ids,$profiles[$parent]['add']);$parent=$profiles[$parent]['inherits'];}
        $catalog=json_decode(file_get_contents(__DIR__.'/catalog.json'),true,32,JSON_THROW_ON_ERROR);
        $scopes=array('read');
        foreach($catalog as $r){
            if(!in_array($r['id'],$ids,true)||isset($spec['excluded'][$r['id']])){continue;}
            if(str_contains($r['scope'],'<id>')){
                $suffix=str_ends_with($r['scope'],':read')?':read':':write';
                foreach(MoeVibe_Registry::scopes()as $s){if(str_starts_with($s,'integration:')&&str_ends_with($s,$suffix)){$scopes[]=$s;}}
            }elseif(in_array($r['scope'],MoeVibe_Registry::scopes(),true)){$scopes[]=$r['scope'];}
        }
        return array_values(array_unique($scopes));
    }
    public static function catalog($owner=null) {
        $result=array();$spec=self::definitions();
        foreach($spec['profiles']as $p){$scopes=self::scopes($p['id']);$result[]=array('id'=>$p['id'],'label'=>$p['label'],'version'=>$spec['profile_version'],'scopes'=>$scopes,'available_scopes'=>$owner===null?$scopes:array_values(array_intersect($scopes,MoeVibe_Registry::grantable($owner))),'selectable_scopes'=>$owner===null?$scopes:array_values(array_intersect($scopes,MoeVibe_Registry::consentable($owner))));}
        return $result;
    }
    public static function primary($owner=null) {
        return array_values(array_filter(self::catalog($owner),fn($p)=>in_array($p['id'],array('management','developer','full-access'),true)));
    }
    public static function selection($scopes,$profile='custom') {
        $known=array_column(self::definitions()['profiles'],'id');
        if(!in_array($profile,$known,true)){$profile='custom';}
        $base=$profile==='custom'?array():self::scopes($profile);
        return array('id'=>$profile,'version'=>self::definitions()['profile_version'],'include'=>array_values(array_diff($scopes,$base)),'exclude'=>array_values(array_diff($base,$scopes)),'resolved_scopes'=>array_values($scopes));
    }
    public static function limits($input,$scopes) {
        $input=is_array($input)?$input:array();$result=array();
        foreach(array('post_types','authors','post_ids','media_ids','user_ids','product_ids','order_ids','form_ids','personal_fields','source_targets')as $key){
            $raw=$input[$key]??'';if(!is_string($raw)||strlen($raw)>4000){throw new InvalidArgumentException('Invalid data range.');}
            $values=array_values(array_unique(array_filter(array_map('trim',explode(',',$raw)),fn($v)=>$v!=='')));
            if(count($values)>100){throw new InvalidArgumentException('Too many data targets.');}
            if(in_array($key,array('authors','post_ids','media_ids','user_ids','product_ids','order_ids','form_ids'),true)){foreach($values as $v){if(!ctype_digit($v)||(int)$v<1){throw new InvalidArgumentException('IDs must be positive integers.');}}$values=array_map('intval',$values);}
            elseif($key==='post_types'){$values=$values?:array('post','page');foreach($values as $v){$type=get_post_type_object($v);if(!$type||!$type->show_in_rest||in_array($v,array('attachment','revision','wp_template','wp_template_part','wp_global_styles','wp_navigation','user_request','product','product_variation','shop_order','shop_order_refund','wpcf7_contact_form'),true)){throw new InvalidArgumentException('Post type is not permitted.');}}}
            elseif($key==='personal_fields'){if(array_diff($values,array('email','first_name','last_name','url'))){throw new InvalidArgumentException('Unsupported personal field.');}}
            elseif($key==='source_targets'){foreach($values as $v){if(!preg_match('~^(plugin|theme):[a-zA-Z0-9][a-zA-Z0-9._/-]*$~D',$v)||str_contains($v,'..')){throw new InvalidArgumentException('Invalid source target.');}}}
            $result[$key]=$values;
        }
        // Empty numeric ranges mean all matching objects of the explicitly selected type.
        // Empty source/PII ranges mean none; these are never silently expanded.
        return $result;
    }
}
