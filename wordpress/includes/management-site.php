<?php
if (!defined('ABSPATH')) { exit; }

/** Core taxonomies, navigation, comments and explicitly named public settings. */
final class MoeVibe_Site {
    const BASIC=array('blogname','blogdescription','timezone_string','WPLANG','date_format','time_format');
    const STRUCTURAL=array('show_on_front','page_on_front','page_for_posts','permalink_structure','users_can_register','default_comment_status','comment_moderation','blog_public');
    public static function available($scope) {
        if(is_multisite()){return false;}
        return !str_starts_with($scope,'seo:')||(!defined('WPSEO_VERSION')&&!defined('RANK_MATH_VERSION')&&!defined('AIOSEO_VERSION'));
    }
    public static function og_provider() {
        if(defined('WPSEO_VERSION')){return 'Yoast SEO';}
        if(defined('RANK_MATH_VERSION')){return 'Rank Math';}
        if(defined('AIOSEO_VERSION')){return 'All in One SEO';}
        if(function_exists('Avada')){
            $avada=Avada();
            if(is_object($avada)&&isset($avada->settings)&&is_object($avada->settings)&&method_exists($avada->settings,'get')&&$avada->settings->get('status_opengraph')){
                // Confirm the active output hook; an installed theme alone does not take over SEO.
                global $wp_filter;
                foreach(($wp_filter['wp_head']->callbacks??array())as $callbacks){foreach($callbacks as $callback){$fn=$callback['function'];if(is_array($fn)&&is_object($fn[0])&&is_a($fn[0],'Avada_Head')&&$fn[1]==='insert_og_meta'){return 'Avada';}}}
            }
        }
        return 'MoeVibe';
    }
    public static function seo_notice() {
        if(!self::available('seo:read')){return '目前由其他 SEO 外掛或網站環境接管：MoeVibe 的 SEO 輸出、noindex 與轉址設定沒有生效，請到目前使用的 SEO 工具管理。';}
        return self::og_provider()==='Avada'?'分享預覽由 Avada 輸出；MoeVibe 保留其他 SEO 設定，避免重複 OG 標籤。':'';
    }
    public static function boot() {
        add_filter('document_title_parts',function($parts){if(is_singular()&&self::available('seo:read')){$v=get_post_meta(get_queried_object_id(),'_moevibe_seo',true);if(!empty($v['title'])){$parts['title']=$v['title'];}}return $parts;});
        add_filter('wp_robots',function($robots){if(is_singular()&&self::available('seo:read')){$v=get_post_meta(get_queried_object_id(),'_moevibe_seo',true);if(!empty($v['noindex'])){unset($robots['index']);$robots['noindex']=true;}}return $robots;});
        add_filter('get_canonical_url',function($url,$post){$v=get_post_meta($post->ID,'_moevibe_seo',true);return self::available('seo:read')&&!empty($v['canonical_path'])?home_url($v['canonical_path']):$url;},10,2);
        add_action('wp_head',function(){
            if(!is_singular()||!self::available('seo:read')){return;}$v=(array)get_post_meta(get_queried_object_id(),'_moevibe_seo',true);
            if(!empty($v['description'])){echo '<meta name="description" content="'.esc_attr($v['description']).'">' . "\n";}
            if(self::og_provider()!=='MoeVibe'){return;}
            foreach(array('title'=>'og:title','description'=>'og:description')as $k=>$property){if(!empty($v[$k])){echo '<meta property="'.esc_attr($property).'" content="'.esc_attr($v[$k]).'">' . "\n";}}
            if(!empty($v['image_id'])&&($url=wp_get_attachment_image_url($v['image_id'],'full'))){echo '<meta property="og:image" content="'.esc_url($url).'">' . "\n";}
        });
        add_action('template_redirect',function(){if(!is_singular()||!self::available('seo:read')){return;}$v=get_post_meta(get_queried_object_id(),'_moevibe_seo',true);if(!empty($v['redirect_path'])){wp_safe_redirect(home_url($v['redirect_path']),302,'MoeVibe');exit;}},5);
    }
    public static function taxonomy($name,$cap='manage_terms') {
        $tax=get_taxonomy($name);
        if(!$tax||!$tax->show_in_rest||in_array($name,array('nav_menu','wp_theme','wp_template_part_area'),true)){throw new RuntimeException('Taxonomy unavailable.');}
        MoeVibe_Management::cap($tax->cap->$cap);return $tax;
    }
    public static function term($name,$id) {
        self::taxonomy($name);$t=get_term($id,$name);if(!$t||is_wp_error($t)){throw new RuntimeException('Term unavailable.');}
        return array('id'=>(int)$t->term_id,'taxonomy'=>$name,'name'=>$t->name,'slug'=>$t->slug,'description'=>$t->description,'parent'=>(int)$t->parent);
    }
    public static function affected_terms($c,$id,$taxonomy) {
        $ids=MoeVibe_Management::result(get_objects_in_term($id,$taxonomy));sort($ids,SORT_NUMERIC);
        if(count($ids)>100){throw new RuntimeException('Split this taxonomy change into at most 100 affected posts.');}
        $posts=array();foreach($ids as $pid){$p=MoeVibe_Content::post($c,(int)$pid,'edit_post');if($p->post_status==='publish'){MoeVibe_Management::scope($c,'content:write:published');}$posts[]=MoeVibe_Content::model($p);}return $posts;
    }
    public static function menu($id) {
        $m=wp_get_nav_menu_object($id);if(!$m){throw new RuntimeException('Menu unavailable.');}$items=array();
        foreach((wp_get_nav_menu_items($id,array('post_status'=>'any'))?:array())as $v){$items[]=array('id'=>(int)$v->ID,'title'=>$v->title,'url'=>$v->url,'parent_id'=>(int)$v->menu_item_parent,'position'=>(int)$v->menu_order,'type'=>$v->type,'object'=>$v->object,'object_id'=>(int)$v->object_id);}
        $locations=get_nav_menu_locations();ksort($locations);return array('id'=>(int)$m->term_id,'name'=>$m->name,'items'=>$items,'locations'=>array_keys(array_filter($locations,fn($v)=>(int)$v===$id)));
    }
    public static function comment($c,$id) {
        $v=get_comment($id);if(!$v){throw new RuntimeException('Comment unavailable.');}
        MoeVibe_Management::cap('edit_comment',$id);MoeVibe_Content::post($c,(int)$v->comment_post_ID);
        return array('id'=>(int)$v->comment_ID,'post_id'=>(int)$v->comment_post_ID,'parent_id'=>(int)$v->comment_parent,'author'=>$v->comment_author,'content'=>$v->comment_content,'status'=>wp_get_comment_status($v),'date_gmt'=>$v->comment_date_gmt);
    }
    public static function settings() {
        $result=array();foreach(array_merge(self::BASIC,self::STRUCTURAL)as $key){$result[$key]=get_option($key,'');}return $result;
    }
    public static function seo($c,$id) {
        $p=MoeVibe_Content::post($c,$id);$stored=(array)get_post_meta($id,'_moevibe_seo',true);
        $value=array_intersect_key($stored,array_flip(array('title','description','image_id','noindex','canonical_path','redirect_path')));
        return array('id'=>$id,'post_revision'=>MoeVibe_Management::revision(MoeVibe_Content::model($p)),'adapter'=>'moevibe-native','fields'=>$value,'sitemap'=>home_url('/wp-sitemap.xml'),'virtual_robots'=>home_url('/robots.txt'));
    }
    private static function local_path($value) {
        if($value==='' ){return;}
        if(!str_starts_with($value,'/')||str_starts_with($value,'//')||preg_match('~[\\\\\x00-\x20#?]~',$value)||str_contains(rawurldecode($value),'..')||str_contains(rawurldecode($value),'//')){throw new InvalidArgumentException('Use a same-site absolute path without a query or fragment.');}
        $url=home_url($value);if(!wp_validate_redirect($url,false)){throw new InvalidArgumentException('Redirect target is not on this site.');}
    }
    public static function prepare($c,$tool,$a) {
        if($tool==='assign_terms'){
            $tax=self::taxonomy($a['taxonomy'],'assign_terms');$p=MoeVibe_Content::post($c,$a['id'],'edit_post');
            if(!in_array($p->post_type,$tax->object_type,true)){throw new RuntimeException('Taxonomy does not apply to this content.');}
            if($p->post_status==='publish'){MoeVibe_Management::scope($c,'content:write:published');}
            foreach($a['term_ids']as $id){self::term($a['taxonomy'],$id);}return MoeVibe_Content::model($p);
        }
        if(in_array($tool,array('write_term','delete_term'),true)){
            self::taxonomy($a['taxonomy'],$tool==='delete_term'?'delete_terms':'edit_terms');
            if(!empty($a['parent'])){self::term($a['taxonomy'],$a['parent']);if(($a['id']??0)===$a['parent']){throw new InvalidArgumentException('A term cannot parent itself.');}}
            if(!empty($a['id'])){if(empty($a['revision'])){throw new InvalidArgumentException('Existing term requires its revision.');}$state=self::term($a['taxonomy'],$a['id']);}
            else{$state=array('taxonomy'=>$a['taxonomy'],'existing_name'=>term_exists($a['name'],$a['taxonomy'])?:null);}
            if($tool==='delete_term'){
                if($a['taxonomy']==='category'&&(int)get_option('default_category')===$a['id']){throw new RuntimeException('The default category cannot be deleted.');}
                if(isset($a['merge_into'])){self::term($a['taxonomy'],$a['merge_into']);if($a['merge_into']===$a['id']){throw new InvalidArgumentException('Cannot merge a term into itself.');}}
                self::affected_terms($c,$a['id'],$a['taxonomy']);
            }
            return $state;
        }
        if($tool==='write_menu'){if(!empty($a['id'])){if(empty($a['revision'])){throw new InvalidArgumentException('Existing menu requires revision.');}return self::menu($a['id']);}return array('name_exists'=>(bool)wp_get_nav_menu_object($a['name']));}
        if($tool==='write_menu_item'){
            $m=self::menu($a['menu_id']);$ids=array_column($m['items'],'id');
            if($a['item_id']&&!in_array($a['item_id'],$ids,true)){throw new RuntimeException('Item does not belong to this menu.');}
            if(!empty($a['parent_id'])&&!in_array($a['parent_id'],$ids,true)){throw new RuntimeException('Parent does not belong to this menu.');}
            if(!empty($a['parent_id'])&&$a['parent_id']===$a['item_id']){throw new InvalidArgumentException('A menu item cannot parent itself.');}
            if(!empty($a['parent_id'])){
                $parents=array_column($m['items'],'parent_id','id');$seen=array();$parent=$a['parent_id'];
                while($parent){if($parent===$a['item_id']||isset($seen[$parent])){throw new InvalidArgumentException('A menu hierarchy cannot contain a cycle.');}$seen[$parent]=true;$parent=$parents[$parent]??0;}
            }
            if(empty($a['delete'])&&(!$a['item_id']&&(!isset($a['title'])||!isset($a['url'])))){throw new InvalidArgumentException('New menu item needs title and URL.');}
            if(isset($a['url'])&&(!filter_var($a['url'],FILTER_VALIDATE_URL)||!in_array(wp_parse_url($a['url'],PHP_URL_SCHEME),array('https','http'),true)||wp_parse_url($a['url'],PHP_URL_USER)||wp_parse_url($a['url'],PHP_URL_PASS))){throw new InvalidArgumentException('Use an HTTP(S) navigation URL without credentials.');}
            return $m;
        }
        if($tool==='set_menu_location'){if(!isset(get_registered_nav_menus()[$a['location']])){throw new RuntimeException('Theme menu location is unavailable.');}return self::menu($a['id']);}
        if(in_array($tool,array('moderate_comment','delete_comment'),true)){
            $state=self::comment($c,$a['id']);if($tool==='delete_comment'&&!$a['permanent']&&(!EMPTY_TRASH_DAYS||$state['status']==='trash')){throw new RuntimeException('Reversible comment trash is unavailable.');}return $state;
        }
        if(in_array($tool,array('write_seo','set_indexing'),true)){
            $p=MoeVibe_Content::post($c,$a['id'],'edit_post');if($p->post_status==='publish'){MoeVibe_Management::scope($c,'content:write:published');}
            if(!empty($a['image_id'])){MoeVibe_Media::attachment($c,$a['image_id']);}
            foreach(array('canonical_path','redirect_path')as $key){if(isset($a[$key])){self::local_path($a[$key]);}}
            if(!empty($a['redirect_path'])){
                $destination=url_to_postid(home_url($a['redirect_path']));
                if($destination===$a['id']||!$destination){throw new InvalidArgumentException('Redirect must target a different existing public post.');}
                $target=get_post($destination);$meta=(array)get_post_meta($destination,'_moevibe_seo',true);
                if(!$target||$target->post_status!=='publish'||$target->post_password!==''||!empty($meta['redirect_path'])){throw new InvalidArgumentException('Redirect chains or private targets are not supported.');}
            }
            return self::seo($c,$a['id']);
        }
        if(in_array($tool,array('write_basic_settings','write_structural_settings'),true)){
            if(count(array_diff(array_keys($a),array('revision','request_id')))<1){throw new InvalidArgumentException('Provide a setting.');}
            if(isset($a['timezone_string'])&&$a['timezone_string']!==''&&!in_array($a['timezone_string'],timezone_identifiers_list(),true)){throw new InvalidArgumentException('Unknown timezone.');}
            if(isset($a['WPLANG'])){require_once ABSPATH.'wp-admin/includes/translation-install.php';if(!in_array($a['WPLANG'],array_merge(array('','en_US'),get_available_languages()),true)){throw new InvalidArgumentException('Install this translation in WordPress before selecting it.');}}
            foreach(array('page_on_front','page_for_posts')as $key){if(!empty($a[$key])){$p=MoeVibe_Content::post($c,$a[$key],'edit_post');if($p->post_type!=='page'||$p->post_status!=='publish'||$p->post_password!==''){throw new RuntimeException('Choose an existing public page.');}}}
            if(!empty($a['users_can_register'])&&get_option('default_role')!=='subscriber'){throw new RuntimeException('Public registration requires the default subscriber role.');}
            $state=self::settings();$next=array_merge($state,$a);
            if($next['show_on_front']==='page'&&(!(int)$next['page_on_front']||(int)$next['page_on_front']===(int)$next['page_for_posts'])){throw new InvalidArgumentException('Home and posts pages must be valid and different.');}
            return $state;
        }
        throw new InvalidArgumentException('Unknown site action.');
    }
    public static function guard($c,$tool,$a,$state) {
        if($tool==='delete_term'){return array('affected_posts'=>self::affected_terms($c,$a['id'],$a['taxonomy']),'merge_target'=>isset($a['merge_into'])?self::term($a['taxonomy'],$a['merge_into']):null);}
        if($tool==='set_menu_location'){return array('all_locations'=>get_nav_menu_locations());}
        return null;
    }
    public static function run($c,$tool,$a) {
        if($tool==='read_settings'){return MoeVibe_Management::versioned(self::settings());}
        if($tool==='read_seo'){return MoeVibe_Management::versioned(self::seo($c,$a['id']));}
        if($tool==='read_term'){return MoeVibe_Management::versioned(self::term($a['taxonomy'],$a['id']));}
        if($tool==='list_terms'){
            self::taxonomy($a['taxonomy']);$page=MoeVibe_Management::page($a);$terms=MoeVibe_Management::result(get_terms(array('taxonomy'=>$a['taxonomy'],'hide_empty'=>false,'number'=>$page['number'],'offset'=>$page['offset'],'orderby'=>'term_id','order'=>'ASC')));
            return array('items'=>array_map(fn($t)=>MoeVibe_Management::versioned(self::term($a['taxonomy'],(int)$t->term_id)),$terms));
        }
        if($tool==='list_menus'){return array('items'=>array_map(fn($m)=>MoeVibe_Management::versioned(self::menu((int)$m->term_id)),wp_get_nav_menus()),'registered_locations'=>get_registered_nav_menus());}
        if($tool==='read_menu'){return MoeVibe_Management::versioned(self::menu($a['id']));}
        if($tool==='read_comment'){return MoeVibe_Management::versioned(self::comment($c,$a['id']));}
        if($tool==='list_comments'){
            $q=MoeVibe_Management::page($a)+array('status'=>$a['status']??'hold','orderby'=>'comment_ID','order'=>'ASC');if(isset($a['post_id'])){MoeVibe_Content::post($c,$a['post_id']);$q['post_id']=$a['post_id'];}
            $out=array();foreach(get_comments($q)as $v){try{$out[]=MoeVibe_Management::versioned(self::comment($c,(int)$v->comment_ID));}catch(RuntimeException $e){continue;}}return array('items'=>$out);
        }
        $state=self::prepare($c,$tool,$a);
        switch($tool){
            case 'write_term':
                $fields=array_intersect_key($a,array_flip(array('name','slug','description','parent')));$r=empty($a['id'])?wp_insert_term($a['name'],$a['taxonomy'],$fields):wp_update_term($a['id'],$a['taxonomy'],$fields);$r=MoeVibe_Management::result($r);return MoeVibe_Management::versioned(self::term($a['taxonomy'],(int)$r['term_id']));
            case 'assign_terms':MoeVibe_Management::result(wp_set_object_terms($a['id'],$a['term_ids'],$a['taxonomy'],false));return MoeVibe_Management::versioned(MoeVibe_Content::model(get_post($a['id'])));
            case 'delete_term':
                if(isset($a['merge_into'])){foreach(self::affected_terms($c,$a['id'],$a['taxonomy'])as $post){MoeVibe_Management::result(wp_set_object_terms($post['id'],array($a['merge_into']),$a['taxonomy'],true));}}
                $r=MoeVibe_Management::result(wp_delete_term($a['id'],$a['taxonomy']));if(!$r||term_exists($a['id'],$a['taxonomy'])){throw new RuntimeException('Term deletion not confirmed.');}return array('deleted_id'=>$a['id']);
            case 'write_menu':$id=empty($a['id'])?MoeVibe_Management::result(wp_create_nav_menu($a['name'])):MoeVibe_Management::result(wp_update_nav_menu_object($a['id'],array('menu-name'=>$a['name'])));return MoeVibe_Management::versioned(self::menu((int)$id));
            case 'write_menu_item':
                if(!empty($a['delete'])){if(!wp_delete_post($a['item_id'],true)){throw new RuntimeException('Menu item deletion not confirmed.');}}
                else{
                    $old=null;foreach($state['items']as $item){if($item['id']===$a['item_id']){$old=$item;}}
                    $data=array('menu-item-title'=>$a['title']??$old['title'],'menu-item-url'=>$a['url']??$old['url'],'menu-item-parent-id'=>$a['parent_id']??$old['parent_id']??0,'menu-item-position'=>$a['position']??$old['position']??0,'menu-item-type'=>$old['type']??'custom','menu-item-object'=>$old['object']??'custom','menu-item-object-id'=>$old['object_id']??0,'menu-item-status'=>'publish');
                    MoeVibe_Management::result(wp_update_nav_menu_item($a['menu_id'],$a['item_id'],$data));
                }return MoeVibe_Management::versioned(self::menu($a['menu_id']));
            case 'set_menu_location':$locations=get_nav_menu_locations();$locations[$a['location']]=$a['id'];set_theme_mod('nav_menu_locations',$locations);return MoeVibe_Management::versioned(self::menu($a['id']));
            case 'moderate_comment':if(!MoeVibe_Management::result(wp_set_comment_status($a['id'],$a['status'],true))){throw new RuntimeException('Comment moderation not confirmed.');}return MoeVibe_Management::versioned(self::comment($c,$a['id']));
            case 'delete_comment':if(!wp_delete_comment($a['id'],$a['permanent'])){throw new RuntimeException('Comment deletion not confirmed.');}return array('id'=>$a['id'],'permanently_deleted'=>$a['permanent'],'status'=>$a['permanent']?'deleted':wp_get_comment_status($a['id']));
            case 'write_seo':case 'set_indexing':
                $fields=$state['fields'];foreach(array('title','description','image_id','noindex','canonical_path','redirect_path')as $key){if(isset($a[$key])){$fields[$key]=is_string($a[$key])?sanitize_text_field($a[$key]):$a[$key];}}
                update_post_meta($a['id'],'_moevibe_seo',$fields);if(get_post_meta($a['id'],'_moevibe_seo',true)!==$fields){throw new RuntimeException('SEO readback failed.');}return MoeVibe_Management::versioned(self::seo($c,$a['id']));
            case 'write_basic_settings':case 'write_structural_settings':
                $keys=$tool==='write_basic_settings'?self::BASIC:self::STRUCTURAL;foreach($keys as $key){if(isset($a[$key])){update_option($key,is_bool($a[$key])?(int)$a[$key]:$a[$key]);}}
                if(isset($a['permalink_structure'])){flush_rewrite_rules(false);}$result=self::settings();foreach($keys as $key){if(isset($a[$key])&&(string)$result[$key]!== (string)(is_bool($a[$key])?(int)$a[$key]:$a[$key])){throw new RuntimeException('Settings readback failed.');}}return MoeVibe_Management::versioned($result);
        }
        throw new InvalidArgumentException('Unknown site action.');
    }
}
