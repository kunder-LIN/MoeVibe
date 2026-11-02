<?php
if (!defined('ABSPATH')) { exit; }

final class MoeVibe_Content {
    public static function available($scope) { return !is_multisite(); }
    public static function post($c,$id,$cap='read_post') {
        $p=get_post($id);
        if(!$p||!in_array($p->post_type,self::types($c),true)){throw new RuntimeException('Unsupported or unavailable content.');}
        MoeVibe_Management::limit($c,'authors',(int)$p->post_author);
        MoeVibe_Management::limit($c,'post_ids',(int)$p->ID);
        MoeVibe_Management::cap($cap,$p->ID);
        if($p->post_status==='private'||$p->post_password!==''){MoeVibe_Management::scope($c,'content:read:private');}
        elseif($p->post_status==='publish'){MoeVibe_Management::scope($c,'content:read:public');}
        else{MoeVibe_Management::scope($c,'content:read:drafts');}
        return $p;
    }
    public static function types($c) {
        $types=$c['data']['data_limits']['post_types']??array('post','page');
        return array_values(array_filter($types,function($t){$o=get_post_type_object($t);return $o&&$o->show_in_rest&&!in_array($t,array('attachment','revision','wp_template','wp_template_part','wp_global_styles','wp_navigation','user_request','product','product_variation','shop_order','shop_order_refund','wpcf7_contact_form'),true);}));
    }
    public static function model($p) {
        $terms=array();foreach(get_object_taxonomies($p->post_type,'objects')as $tax){if(!$tax->show_in_rest){continue;}$values=wp_get_object_terms($p->ID,$tax->name,array('fields'=>'ids'));if(!is_wp_error($values)){sort($values);$terms[$tax->name]=$values;}}ksort($terms);
        return array('id'=>(int)$p->ID,'post_type'=>$p->post_type,'author'=>(int)$p->post_author,'status'=>$p->post_status,
            'title'=>$p->post_title,'content'=>$p->post_content,'excerpt'=>$p->post_excerpt,'modified_gmt'=>$p->post_modified_gmt,
            'date_gmt'=>$p->post_date_gmt,'slug'=>$p->post_name,'protected'=>$p->post_password!=='','terms'=>$terms,'featured_media'=>(int)get_post_thumbnail_id($p->ID),
            'url'=>$p->post_status==='publish'?get_permalink($p):null,'builder'=>self::builder($p));
    }
    public static function builder($p) {
        if(get_post_meta($p->ID,'_elementor_edit_mode',true)==='builder'){return 'elementor';}
        if(str_contains($p->post_content,'[fusion_')){return 'avada';}
        if(str_contains($p->post_content,'[vc_')){return 'wpbakery';}
        return has_blocks($p->post_content)?'gutenberg':'classic';
    }
    public static function safe_content($value,$existing=null) {
        if($existing&&!in_array(self::builder($existing),array('classic','gutenberg'),true)){throw new RuntimeException('A verified adapter is required for this builder.');}
        if(preg_match('/\[(?:fusion_|vc_|elementor)/i',$value)){throw new RuntimeException('Unsupported builder markup.');}
        $clean=wp_kses_post($value);
        if(has_blocks($value)&&serialize_blocks(parse_blocks($value))!==$value){throw new InvalidArgumentException('Block content must round-trip without structural changes.');}
        return $clean;
    }
    private static function visibility($c,$p,$kind) {
        if($kind==='public'&&($p->post_status!=='publish'||$p->post_password!=='')){throw new RuntimeException('Not public content.');}
        if($kind==='drafts'&&(!in_array($p->post_status,array('draft','pending','future','trash'),true)||$p->post_password!=='')){throw new RuntimeException('Not an unprotected draft.');}
        if($kind==='private'&&$p->post_status!=='private'&&$p->post_password===''){throw new RuntimeException('Not private content.');}
    }
    public static function prepare($c,$tool,$a) {
        if($tool==='create_content'){
            if(!empty($c['data']['data_limits']['post_ids'])){throw new RuntimeException('Creation requires an unrestricted content-ID range; existing-ID grants cannot cover a new post.');}
            MoeVibe_Management::scope($c,'content:read:drafts');
            if(!in_array($a['post_type'],self::types($c),true)){throw new RuntimeException('Post type is outside this grant.');}
            $o=get_post_type_object($a['post_type']);MoeVibe_Management::cap($o->cap->create_posts);
            $author=$a['author']??(int)$c['subject_id'];MoeVibe_Management::limit($c,'authors',$author);
            if(!get_userdata($author)){throw new RuntimeException('Author unavailable.');}
            if($author!==(int)$c['subject_id']){MoeVibe_Management::cap($o->cap->edit_others_posts);}
            self::safe_content($a['content']);
            return array('post_type'=>$a['post_type'],'author'=>$author,'status'=>'draft','content_will_be_sanitized'=>true);
        }
        $delete=in_array($tool,array('trash_content','delete_content','delete_content_revision'),true);
        $p=self::post($c,$a['id'],$delete?'delete_post':'edit_post');$o=get_post_type_object($p->post_type);
        if($tool==='delete_content_revision'){$rev=wp_get_post_revision($a['revision_id']);if(!$rev||(int)$rev->post_parent!==(int)$p->ID){throw new RuntimeException('Revision does not belong to the approved content.');}}
        if($tool==='update_content_draft'&&!in_array($p->post_status,array('draft','pending'),true)){throw new RuntimeException('Only a draft may use this action.');}
        if($tool==='update_published_content'&&$p->post_status!=='publish'){throw new RuntimeException('Only published content may use this action.');}
        if(in_array($tool,array('update_content_draft','update_published_content'),true)){
            if(!array_intersect(array('title','content','excerpt'),array_keys($a))){throw new InvalidArgumentException('Provide a content field.');}
            if(isset($a['content'])){self::safe_content($a['content'],$p);}
        }
        if($tool==='publish_content'){
            MoeVibe_Management::cap($o->cap->publish_posts);
            if(!in_array($p->post_status,array('draft','pending','future'),true)||$p->post_password!==''){throw new RuntimeException('Only an unprotected draft or scheduled post may be published.');}
            if(isset($a['publish_at'])){
                if(!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(Z|[+-]\d{2}:\d{2})$/D',$a['publish_at'])){throw new InvalidArgumentException('Schedule requires ISO 8601 with timezone.');}
                $time=strtotime($a['publish_at']);if(!$time||$time<time()+60||$time>time()+YEAR_IN_SECONDS){throw new InvalidArgumentException('Schedule must be 1 minute to 1 year in the future.');}
            }
        }
        if($tool==='unpublish_content'&&!in_array($p->post_status,array('publish','future','private'),true)){throw new RuntimeException('Content is already unpublished.');}
        if($tool==='trash_content'&&(!EMPTY_TRASH_DAYS||$p->post_status==='trash')){throw new RuntimeException('A reversible trash operation is unavailable.');}
        if($tool==='restore_content'){
            if(isset($a['revision_id'])){$rev=wp_get_post_revision($a['revision_id']);if(!$rev||(int)$rev->post_parent!==(int)$p->ID){throw new RuntimeException('Revision does not belong to target.');}self::safe_content($rev->post_content,$p);}
            elseif($p->post_status!=='trash'){throw new RuntimeException('Specify a revision or a trashed post.');}
            if($p->post_status==='publish'){MoeVibe_Management::scope($c,'content:write:published');}
        }
        return self::model($p);
    }
    public static function guard($c,$tool,$a,$state) {
        if($tool==='delete_content_revision'){$r=wp_get_post_revision($a['revision_id']);return $r?array('revision_id'=>(int)$r->ID,'parent_id'=>(int)$r->post_parent,'title'=>$r->post_title,'content'=>$r->post_content,'excerpt'=>$r->post_excerpt,'date_gmt'=>$r->post_date_gmt):null;}
        return null;
    }
    public static function run($c,$tool,$a) {
        if(preg_match('/^search_(public|drafts|private)_content$/D',$tool,$m)){
            $kind=$m[1];$type=$a['post_type']??'post';if(!in_array($type,self::types($c),true)){throw new RuntimeException('Post type outside data range.');}
            $statuses=match($kind){'public'=>array('publish'),'drafts'=>array('draft','pending','future','trash'),'private'=>array('private','publish','draft','pending','future')};
            $args=array('post_type'=>$type,'post_status'=>$statuses,'posts_per_page'=>$a['per_page']??20,'paged'=>$a['page']??1,'s'=>$a['search']??'','orderby'=>'ID','order'=>'ASC','has_password'=>$kind==='private'?null:false);
            $limits=$c['data']['data_limits']??array();
            if(!empty($limits['authors'])){$args['author__in']=$limits['authors'];}
            if(isset($a['author'])){MoeVibe_Management::limit($c,'authors',$a['author']);$args['author']=$a['author'];}
            if(!empty($limits['post_ids'])){$args['post__in']=$limits['post_ids'];}
            $q=new WP_Query($args);$out=array();
            foreach($q->posts as $p){try{$p=self::post($c,$p->ID);self::visibility($c,$p,$kind);$v=self::model($p);$out[]=MoeVibe_Management::versioned($v);}catch(RuntimeException $e){continue;}}
            return array('items'=>$out,'page'=>$a['page']??1,'has_more'=>($a['page']??1)<$q->max_num_pages);
        }
        if(preg_match('/^read_(public|drafts|private)_content$/D',$tool,$m)){$p=self::post($c,$a['id']);self::visibility($c,$p,$m[1]);return MoeVibe_Management::versioned(self::model($p));}
        if($tool==='list_content_revisions'){
            $p=self::post($c,$a['id'],'edit_post');$out=array();$page=MoeVibe_Management::page($a);
            foreach(wp_get_post_revisions($p->ID,array('posts_per_page'=>$page['number'],'offset'=>$page['offset'],'order'=>'DESC'))as $r){$out[]=array('id'=>$r->ID,'parent_id'=>$r->post_parent,'title'=>$r->post_title,'content'=>$r->post_content,'excerpt'=>$r->post_excerpt,'date_gmt'=>$r->post_date_gmt);}
            return array('items'=>$out,'target_revision'=>MoeVibe_Management::revision(self::model($p)));
        }
        $before=self::prepare($c,$tool,$a);
        if($tool==='delete_content_revision'){
            $r=wp_delete_post_revision($a['revision_id']);if(!$r||get_post($a['revision_id'])){throw new RuntimeException('Revision deletion could not be confirmed.');}
            return array('id'=>$a['id'],'revision_id'=>$a['revision_id'],'permanently_deleted'=>true,'current_content_preserved'=>MoeVibe_Management::revision($before)===MoeVibe_Management::revision(self::model(get_post($a['id']))));
        }
        if($tool==='create_content'){$data=array('post_type'=>$a['post_type'],'post_author'=>$before['author'],'post_status'=>'draft');}
        else{$data=array('ID'=>$a['id']);}
        foreach(array('title'=>'post_title','content'=>'post_content','excerpt'=>'post_excerpt')as $key=>$field){if(isset($a[$key])){$data[$field]=$key==='content'?self::safe_content($a[$key],isset($a['id'])?get_post($a['id']):null):($key==='title'?sanitize_text_field($a[$key]):wp_kses_post($a[$key]));}}
        switch($tool){
            case 'create_content':$id=MoeVibe_Management::result(wp_insert_post(wp_slash($data),true));break;
            case 'update_content_draft':case 'update_published_content':$id=MoeVibe_Management::result(wp_update_post(wp_slash($data),true));break;
            case 'publish_content':
                $data['post_status']=isset($a['publish_at'])?'future':'publish';
                if(isset($a['publish_at'])){$data['post_date_gmt']=gmdate('Y-m-d H:i:s',strtotime($a['publish_at']));$data['post_date']=get_date_from_gmt($data['post_date_gmt']);}
                elseif($before['status']==='future'){$data['post_date_gmt']=gmdate('Y-m-d H:i:s');$data['post_date']=get_date_from_gmt($data['post_date_gmt']);}
                // Without edit_date, wp_update_post resets dates on an undated
                // draft and can immediately publish an explicitly scheduled post.
                $id=MoeVibe_Management::result(wp_update_post($data+array('edit_date'=>true),true));break;
            case 'unpublish_content':$data['post_status']=$a['status'];$id=MoeVibe_Management::result(wp_update_post($data,true));break;
            case 'restore_content':
                if(isset($a['revision_id'])){$id=wp_restore_post_revision($a['revision_id']);}else{$v=wp_untrash_post($a['id']);$id=$v?$v->ID:false;}break;
            case 'trash_content':$v=wp_trash_post($a['id']);$id=$v?$v->ID:false;break;
            case 'delete_content':$v=wp_delete_post($a['id'],true);if(!$v||get_post($a['id'])){throw new RuntimeException('Deletion could not be confirmed.');}return array('id'=>$a['id'],'permanently_deleted'=>true);
            default:throw new InvalidArgumentException('Unknown content action.');
        }
        if(!$id){throw new RuntimeException('Content write could not be confirmed.');}
        clean_post_cache($id);$p=get_post($id);if(!$p){throw new RuntimeException('Content readback failed.');}
        foreach($data as $k=>$v){if($k==='ID'){continue;}if((string)$p->$k!==(string)$v){throw new RuntimeException('A WordPress hook changed the requested result; inspect current content.');}}
        return MoeVibe_Management::versioned(self::model($p));
    }
}
