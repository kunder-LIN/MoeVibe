<?php
if (!defined('ABSPATH')) { exit; }

final class MoeVibe_Media {
    public static function available($scope) { return !is_multisite(); }
    public static function attachment($c,$id) {
        $p=get_post($id);if(!$p||$p->post_type!=='attachment'){throw new RuntimeException('Attachment unavailable.');}
        MoeVibe_Management::cap('edit_post',$id);MoeVibe_Management::limit($c,'media_ids',$id);
        if($p->post_parent){MoeVibe_Content::post($c,(int)$p->post_parent);}
        elseif((int)$p->post_author!==(int)$c['subject_id']){MoeVibe_Management::limit($c,'authors',(int)$p->post_author);}
        return $p;
    }
    public static function file($id) {
        $root=realpath(wp_get_upload_dir()['basedir']);$raw=get_attached_file($id);$path=$raw?realpath($raw):false;
        if(!$root||!$path||!str_starts_with(wp_normalize_path($path),wp_normalize_path($root).'/')||is_link($raw)){throw new RuntimeException('Attachment file is outside uploads or unavailable.');}
        $relative=substr(wp_normalize_path($raw),strlen(wp_normalize_path($root))+1);$walk=$root;
        foreach(explode('/',$relative)as $part){$walk.='/'.$part;if(is_link($walk)){throw new RuntimeException('Symlink media is not supported.');}}
        return $path;
    }
    public static function model($c,$id) {
        global $wpdb;$p=self::attachment($c,$id);$meta=wp_get_attachment_metadata($id);$file=self::file($id);
        $refs=$wpdb->get_col($wpdb->prepare("SELECT ID FROM %i WHERE post_type IN ('post','page') AND (post_content LIKE %s OR post_content LIKE %s) ORDER BY ID LIMIT 51",$wpdb->posts,'%'.$wpdb->esc_like('wp-image-'.$id).'%','%'.$wpdb->esc_like(wp_get_attachment_url($id)).'%'));
        $featured=$wpdb->get_col($wpdb->prepare('SELECT post_id FROM %i WHERE meta_key=%s AND meta_value=%s ORDER BY post_id LIMIT 51',$wpdb->postmeta,'_thumbnail_id',(string)$id));
        $all=array_values(array_unique(array_map('intval',array_merge($refs,$featured,$p->post_parent?array($p->post_parent):array()))));sort($all);
        $visible=array();$hidden=0;foreach($all as $pid){try{MoeVibe_Content::post($c,$pid);$visible[]=$pid;}catch(RuntimeException $e){$hidden++;}}
        $sizes=array();foreach(($meta['sizes']??array())as $name=>$size){$sizes[$name]=array('width'=>$size['width'],'height'=>$size['height']);}
        return array('id'=>$id,'title'=>$p->post_title,'caption'=>$p->post_excerpt,'alt'=>get_post_meta($id,'_wp_attachment_image_alt',true),
            'parent_id'=>(int)$p->post_parent,'mime'=>$p->post_mime_type,'width'=>$meta['width']??null,'height'=>$meta['height']??null,'sizes'=>$sizes,
            'url'=>wp_get_attachment_url($id),'file_sha256'=>hash_file('sha256',$file),'bytes'=>filesize($file),'references'=>$visible,
            'restricted_reference_count'=>$hidden,'references_complete'=>count($refs)<=50&&count($featured)<=50,'reference_scope'=>'Core post/page HTML, featured images and attachment parent; third-party tables are not scanned.');
    }
    private static function image($a) {
        $bytes=base64_decode($a['data_base64'],true);
        if($bytes===false||strlen($bytes)>MoeVibe_Limits::get('media_bytes')||!hash_equals($a['sha256'],hash('sha256',$bytes))){throw new InvalidArgumentException('Invalid image data, SHA-256 or owner upload limit.');}
        $info=@getimagesizefromstring($bytes);$types=array('image/png'=>'png','image/jpeg'=>'jpg','image/webp'=>'webp');
        if(!$info||!isset($types[$info['mime']])||$info[0]>8192||$info[1]>8192||$info[0]*$info[1]>16777216){throw new InvalidArgumentException('Only PNG, JPEG and WebP up to 16 megapixels are supported.');}
        $name=sanitize_file_name($a['filename']);$ext=strtolower(pathinfo($name,PATHINFO_EXTENSION));
        if(!in_array($ext,$info['mime']==='image/jpeg'?array('jpg','jpeg'):array($types[$info['mime']]),true)){throw new InvalidArgumentException('Filename extension does not match image.');}
        // Trailing polyglot bytes are removed by the WordPress image editor before storage.
        return array($bytes,$info,$name);
    }
    private static function resolve_image($c,$a) {
        if(isset($a['upload_id'])){
            if(array_intersect(array_keys($a),array('filename','data_base64','sha256'))){throw new InvalidArgumentException('Choose one complete upload or inline image.');}
            return $a+MoeVibe_Media_Transfer::image($c,$a['upload_id']);
        }
        if(!isset($a['filename'],$a['data_base64'],$a['sha256'])||strlen($a['data_base64'])>180000){throw new InvalidArgumentException('Inline image requires filename, data and SHA-256; use chunked upload for larger files.');}
        return $a;
    }
    public static function prepare($c,$tool,$a) {
        if(in_array($tool,array('upload_media','replace_media'),true)){$a=self::resolve_image($c,$a);}
        if(in_array($tool,array('upload_media','transform_media'),true)&&!empty($c['data']['data_limits']['media_ids'])){throw new RuntimeException('Creating a new attachment requires an unrestricted media-ID range.');}
        if(in_array($tool,array('upload_media','replace_media'),true)){self::image($a);}
        if($tool==='upload_media'){
            if(isset($a['parent_id'])){MoeVibe_Content::post($c,$a['parent_id'],'edit_post');}
            return array('sha256'=>$a['sha256'],'parent_id'=>$a['parent_id']??0,'file_type'=>'validated raster image');
        }
        $state=self::model($c,$a['id']);
        if($tool==='update_media_metadata'){
            if(!array_intersect(array_keys($a),array('title','caption','alt','featured_post_id'))){throw new InvalidArgumentException('Provide a media field.');}
            if(isset($a['featured_post_id'])){
                $p=MoeVibe_Content::post($c,$a['featured_post_id'],'edit_post');
                if($p->post_status==='publish'){MoeVibe_Management::scope($c,'content:write:published');}
                if(empty($a['featured_post_revision'])||!hash_equals(MoeVibe_Management::revision(MoeVibe_Content::model($p)),$a['featured_post_revision'])){throw new RuntimeException('Featured-image target changed or its revision is missing.');}
            }
        }
        if(in_array($tool,array('replace_media','delete_media'),true)){
            MoeVibe_Management::cap('delete_post',$a['id']);
            if(!$state['references_complete']||$state['restricted_reference_count']){throw new RuntimeException('All affected references must be available before a destructive media operation.');}
            foreach($state['references']as $pid){$p=MoeVibe_Content::post($c,$pid,'edit_post');if($p->post_status==='publish'){MoeVibe_Management::scope($c,'content:write:published');}}
            if($tool==='replace_media'){list($_,$info)=self::image($a);if($info['mime']!==$state['mime']){throw new RuntimeException('Replacement must preserve MIME and filename extension.');}}
        }
        if($tool==='transform_media'&&($a['x']+$a['width']>$state['width']||$a['y']+$a['height']>$state['height'])){throw new InvalidArgumentException('Crop extends beyond the original image.');}
        return $state;
    }
    private static function save_image($a) {
        require_once ABSPATH.'wp-admin/includes/file.php';require_once ABSPATH.'wp-admin/includes/image.php';
        list($bytes,$info,$name)=self::image($a);$temp=wp_tempnam($name);
        if(!$temp||file_put_contents($temp,$bytes)===false){throw new RuntimeException('Image staging unavailable.');}
        try{
            $editor=MoeVibe_Management::result(wp_get_image_editor($temp));
            $saved=MoeVibe_Management::result($editor->save($temp.'.'.pathinfo($name,PATHINFO_EXTENSION),$info['mime']));
            try{$upload=wp_upload_bits($name,null,file_get_contents($saved['path']));}finally{wp_delete_file($saved['path']);}
            if(!empty($upload['error'])){throw new RuntimeException('Upload failed.');}
            return array($upload,$info);
        }finally{wp_delete_file($temp);}
    }
    public static function run($c,$tool,$a) {
        if($tool==='list_library'){
            $args=array('post_type'=>'attachment','post_status'=>'inherit','posts_per_page'=>$a['per_page']??20,'paged'=>$a['page']??1,'orderby'=>'ID','order'=>'ASC');
            if(!empty($c['data']['data_limits']['media_ids'])){$args['post__in']=$c['data']['data_limits']['media_ids'];}
            $q=new WP_Query($args);$items=array();foreach($q->posts as $p){try{$items[]=MoeVibe_Management::versioned(self::model($c,(int)$p->ID));}catch(RuntimeException $e){continue;}}
            return array('items'=>$items,'has_more'=>($a['page']??1)<$q->max_num_pages);
        }
        if($tool==='read_media'){return MoeVibe_Management::versioned(self::model($c,$a['id']));}
        $state=self::prepare($c,$tool,$a);require_once ABSPATH.'wp-admin/includes/image.php';require_once ABSPATH.'wp-admin/includes/file.php';
        if(in_array($tool,array('upload_media','replace_media'),true)){$a=self::resolve_image($c,$a);}
        if($tool==='upload_media'){
            list($upload,$info)=self::save_image($a);
            $id=MoeVibe_Management::result(wp_insert_attachment(array('post_mime_type'=>$info['mime'],'post_title'=>sanitize_text_field($a['title']??pathinfo($a['filename'],PATHINFO_FILENAME)),'post_status'=>'inherit','post_author'=>$c['subject_id']),$upload['file'],$a['parent_id']??0,true));
            if(!$id){throw new RuntimeException('Attachment creation failed.');}
            update_post_meta($id,'_wp_attachment_image_alt',sanitize_text_field($a['alt']??''));wp_update_attachment_metadata($id,wp_generate_attachment_metadata($id,$upload['file']));
            if(isset($a['upload_id'])){MoeVibe_Media_Transfer::consume($c,$a['upload_id']);}
            return MoeVibe_Management::versioned(self::model($c,$id));
        }
        $id=$a['id'];
        if($tool==='update_media_metadata'){
            $data=array('ID'=>$id);foreach(array('title'=>'post_title','caption'=>'post_excerpt')as $k=>$field){if(isset($a[$k])){$data[$field]=$k==='title'?sanitize_text_field($a[$k]):wp_kses_post($a[$k]);}}
            if(count($data)>1){MoeVibe_Management::result(wp_update_post(wp_slash($data),true));}
            if(isset($a['alt'])){update_post_meta($id,'_wp_attachment_image_alt',sanitize_text_field($a['alt']));}
            if(isset($a['featured_post_id'])){set_post_thumbnail($a['featured_post_id'],$id);if((int)get_post_thumbnail_id($a['featured_post_id'])!==$id){throw new RuntimeException('Featured image readback failed.');}}
        }elseif($tool==='transform_media'){
            $editor=MoeVibe_Management::result(wp_get_image_editor(self::file($id)));MoeVibe_Management::result($editor->crop($a['x'],$a['y'],$a['width'],$a['height']));
            $upload=wp_get_upload_dir();$path=$upload['path'].'/'.wp_unique_filename($upload['path'],'crop-'.basename(self::file($id)));
            $saved=MoeVibe_Management::result($editor->save($path));
            $id=MoeVibe_Management::result(wp_insert_attachment(array('post_title'=>$state['title'].' (crop)','post_mime_type'=>$saved['mime-type'],'post_status'=>'inherit','post_author'=>$c['subject_id']),$saved['path'],0,true));
            wp_update_attachment_metadata($id,wp_generate_attachment_metadata($id,$saved['path']));
        }elseif($tool==='replace_media'){
            $backup=MoeVibe_Backup::media($c,$id);list($upload)=self::save_image($a);$target=self::file($id);
            if(!copy($upload['file'],$target)){throw new RuntimeException('Replacement could not be confirmed.');}wp_delete_file($upload['file']);
            wp_update_attachment_metadata($id,wp_generate_attachment_metadata($id,$target));clean_post_cache($id);
            if(isset($a['upload_id'])){MoeVibe_Media_Transfer::consume($c,$a['upload_id']);}
            return array('media'=>MoeVibe_Management::versioned(self::model($c,$id)),'backup_id'=>$backup);
        }elseif($tool==='delete_media'){
            if(!wp_delete_attachment($id,true)||get_post($id)){throw new RuntimeException('Attachment deletion not confirmed.');}
            return array('id'=>$id,'permanently_deleted'=>true,'affected_content_ids'=>$state['references']);
        }else{throw new InvalidArgumentException('Unknown media action.');}
        return MoeVibe_Management::versioned(self::model($c,$id));
    }
}
