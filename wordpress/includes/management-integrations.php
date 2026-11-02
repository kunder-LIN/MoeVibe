<?php
if (!defined('ABSPATH')) { exit; }

/** Version-bounded adapters. No generic option, REST, payment or shortcode execution tool. */
final class MoeVibe_Integrations {
    public static function available($scope) {
        if(is_multisite()){return false;}
        if(str_contains($scope,'contact-form-7')){return defined('WPCF7_VERSION')&&version_compare(WPCF7_VERSION,'6.1','>=')&&version_compare(WPCF7_VERSION,'6.2','<')&&class_exists('WPCF7_ContactForm');}
        if(str_contains($scope,'avada')){return self::avada_ready();}
        return defined('WC_VERSION')&&version_compare(WC_VERSION,'11.2','>=')&&version_compare(WC_VERSION,'11.3','<')&&version_compare(get_bloginfo('version'),'7.0','>=')&&function_exists('wc_get_product');
    }
    public static function avada_ready() {
        $theme=wp_get_theme(get_template());
        return $theme->get('Name')==='Avada'&&version_compare($theme->get('Version'),'7.15','>=')&&version_compare($theme->get('Version'),'7.17','<')
            &&defined('FUSION_BUILDER_VERSION')&&defined('FUSION_CORE_VERSION')&&shortcode_exists('fusion_builder_container')&&shortcode_exists('fusion_text');
    }
    public static function inventory() {
        $theme=wp_get_theme(get_template());
        return array(
            array('id'=>'woocommerce','version'=>defined('WC_VERSION')?WC_VERSION:null,'available'=>self::available('commerce:catalog'),'supported_range'=>'11.2.x; WordPress >= 7.0','fields'=>'Simple products; order summaries/status; explicitly approved refunds. Customer addresses and payment credentials are excluded.'),
            array('id'=>'contact-form-7','version'=>defined('WPCF7_VERSION')?WPCF7_VERSION:null,'available'=>self::available('integration:contact-form-7:read'),'supported_range'=>'6.1.x','fields'=>'Form title and template; mail routing and integration secrets are preserved and excluded.'),
            array('id'=>'avada','version'=>$theme->get('Name')==='Avada'?$theme->get('Version'):null,'available'=>self::avada_ready(),'supported_range'=>'Avada 7.15–7.16, active Fusion Core and Builder required','fields'=>'Native shortcode content; existing layout metadata is preserved. Code elements and nested external shortcodes are rejected.')
        );
    }
    private static function allowed($c,$key,$id) { MoeVibe_Management::limit($c,$key,(int)$id); }
    private static function product($c,$id,$write=false) {
        self::allowed($c,'product_ids',$id);$p=wc_get_product($id);
        if(!$p||!wc_rest_check_post_permissions('product',$write?'edit':'read',$id)){throw new RuntimeException('Product is unavailable or outside native permissions.');}
        if($write&&!$p->is_type('simple')){throw new RuntimeException('This adapter edits simple products; variations require a dedicated adapter.');}
        return $p;
    }
    private static function product_model($p) {
        return array('id'=>$p->get_id(),'type'=>$p->get_type(),'name'=>$p->get_name('edit'),'description'=>$p->get_description('edit'),'status'=>$p->get_status('edit'),
            'regular_price'=>$p->get_regular_price('edit'),'sale_price'=>$p->get_sale_price('edit'),'manage_stock'=>$p->get_manage_stock('edit'),'stock_quantity'=>$p->get_stock_quantity('edit'),
            'stock_status'=>$p->get_stock_status('edit'),'category_ids'=>$p->get_category_ids('edit'),'catalog_visibility'=>$p->get_catalog_visibility('edit'),'purchase_note'=>$p->get_purchase_note('edit'),
            'native_revision'=>MoeVibe_Management::revision($p->get_data()));
    }
    private static function order($c,$id,$write=false) {
        self::allowed($c,'order_ids',$id);$o=wc_get_order($id);
        if(!$o||$o->get_type()!=='shop_order'||!wc_rest_check_post_permissions('shop_order',$write?'edit':'read',$id)){throw new RuntimeException('Order is unavailable or outside native permissions.');}
        return $o;
    }
    private static function order_model($o) {
        $items=array();foreach($o->get_items()as $i){$items[]=array('product_id'=>$i->get_product_id(),'variation_id'=>$i->get_variation_id(),'quantity'=>$i->get_quantity(),'total'=>$i->get_total());}
        return array('id'=>$o->get_id(),'status'=>$o->get_status(),'currency'=>$o->get_currency(),'total'=>$o->get_total(),'refunded'=>$o->get_total_refunded(),
            'remaining_refundable'=>$o->get_remaining_refund_amount(),'items'=>$items,'personal_data_excluded'=>true,
            'native_revision'=>MoeVibe_Management::revision(array($o->get_data(),$o->get_total_refunded(),array_map(fn($r)=>$r->get_id(),$o->get_refunds()))));
    }
    private static function decimal($text) {
        $precision=wc_get_price_decimals();
        if(!preg_match('/^(0|[1-9][0-9]{0,8})(\.[0-9]{1,'.max(1,$precision).'})?$/D',$text)||($precision===0&&str_contains($text,'.'))){throw new InvalidArgumentException('Use a non-negative decimal in store currency precision.');}
        return wc_format_decimal($text,$precision);
    }
    private static function form($c,$id) {
        self::allowed($c,'form_ids',$id);MoeVibe_Management::cap('wpcf7_edit_contact_form',$id);$f=WPCF7_ContactForm::get_instance($id);
        if(!$f){throw new RuntimeException('Contact form unavailable.');}return $f;
    }
    private static function form_model($f) {
        return array('id'=>$f->id(),'title'=>$f->title(),'form'=>$f->prop('form'),'properties_revision'=>MoeVibe_Management::revision($f->get_properties()),'mail_and_integration_settings_excluded'=>true);
    }
    private static function validate_form($form,$old) {
        if(wp_kses_post($form)!==$form){throw new InvalidArgumentException('Form template contains unsupported HTML.');}
        $clone=clone $old;$clone->set_properties(array('form'=>$form));
        $tags=WPCF7_FormTagsManager::get_instance()->scan($form);$names=array();
        foreach($tags as $tag){if(!in_array($tag->basetype,array('text','email','url','tel','number','range','date','textarea','select','checkbox','radio','acceptance','quiz','submit','hidden','response'),true)){throw new RuntimeException('Unsupported form tag; file upload and executable integrations require native review.');}if($tag->name!==''){$names[]=$tag->name;}}
        $mail=wp_json_encode(array($old->prop('mail'),$old->prop('mail_2')));
        foreach($old->scan_form_tags()as $tag){if($tag->name!==''&&str_contains($mail,'['.$tag->name.']')&&!in_array($tag->name,$names,true)){throw new RuntimeException('A field used by the existing mail template cannot be removed or renamed.');}}
    }
    private static function avada($c,$id,$write=false) {
        $p=MoeVibe_Content::post($c,$id,$write?'edit_post':'read_post');
        if(!in_array(MoeVibe_Content::builder($p),array('avada','classic'),true)){throw new RuntimeException('A different builder owns this content.');}
        if($write){MoeVibe_Management::scope($c,'builder:write');MoeVibe_Management::scope($c,$p->post_status==='publish'?'content:write:published':'content:write:drafts');}
        $meta=array();foreach(get_post_meta($id)as $key=>$values){if(str_starts_with($key,'pyre_')||str_contains($key,'fusion')){$meta[$key]=$values;}}
        return MoeVibe_Content::model($p)+array('layout_metadata_revision'=>MoeVibe_Management::revision($meta));
    }
    public static function validate_avada($content) {
        if(wp_kses_post($content)!==$content||preg_match('/\[(?:fusion_code|fusion_raw|fusion_form|fusion_user_login|fusion_privacy|php|exec|raw|iframe)/i',$content)){throw new InvalidArgumentException('Code, forms, unsafe HTML and executable elements require a separate workflow.');}
        preg_match_all('/\[(\/?)([a-zA-Z][a-zA-Z0-9_-]*)([^\]]*)\]/',$content,$tags,PREG_SET_ORDER);$stack=array();
        foreach($tags as $tag){$name=$tag[2];if(!str_starts_with($name,'fusion_')||!shortcode_exists($name)){throw new InvalidArgumentException('Unknown or external shortcode.');}
            if($tag[1]==='/'){if(array_pop($stack)!==$name){throw new InvalidArgumentException('Unbalanced builder structure.');}continue;}
            foreach(shortcode_parse_atts($tag[3])?:array()as $key=>$value){if(!is_string($key)||preg_match('/^(on|code|script)|base64|javascript:|data:|<|>/i',$key.' '.$value)){throw new InvalidArgumentException('Unsupported builder attribute.');}}
            if(!str_ends_with(trim($tag[3]),'/')&&preg_match('/\[\/'.$name.'\]/',$content)){$stack[]=$name;}
        }
        if($stack){throw new InvalidArgumentException('Unbalanced builder structure.');}
    }
    public static function prepare($c,$tool,$a) {
        if($tool==='write_contact_form'){$f=self::form($c,$a['id']);self::validate_form($a['form'],$f);return self::form_model($f);}
        if($tool==='write_avada_content'){self::validate_avada($a['content']);return self::avada($c,$a['id'],true);}
        if($tool==='write_product'){
            if(isset($a['regular_price'])){self::decimal($a['regular_price']);}
            if(isset($a['description'])&&wp_kses_post($a['description'])!==$a['description']){throw new InvalidArgumentException('Product description contains unsupported HTML.');}
            if(isset($a['category_ids'])){MoeVibe_Management::cap('assign_product_terms');foreach($a['category_ids']as $id){if(!term_exists($id,'product_cat')){throw new RuntimeException('Product category unavailable.');}}}
            if(empty($a['id'])){if(!empty($c['data']['data_limits']['product_ids'])){throw new RuntimeException('Creating a product requires an unrestricted product ID range.');}MoeVibe_Management::cap('edit_products');if(($a['status']??'draft')!=='draft'){throw new RuntimeException('Create as draft, then propose publication.');}return array('new'=>true,'status'=>'draft');}
            if(empty($a['revision'])){throw new InvalidArgumentException('An existing product requires its revision.');}
            $p=self::product($c,$a['id'],true);if(($a['status']??$p->get_status())==='publish'){MoeVibe_Management::cap('publish_products');}
            return self::product_model($p);
        }
        if(in_array($tool,array('write_integration','write_plugin_settings'),true)){MoeVibe_Management::scope($c,'commerce:catalog');return self::product_model(self::product($c,$a['product_id'],true));}
        $o=self::order($c,$a['id'],true);
        if($tool==='request_refund'){
            $amount=self::decimal($a['amount']);if((float)$amount<=0||wc_add_number_precision((float)$amount)>wc_add_number_precision($o->get_remaining_refund_amount())){throw new RuntimeException('Refund exceeds the remaining refundable amount.');}
            if($a['refund_payment']){$gateway=wc_get_payment_gateway_by_order($o);if(!$gateway||!$gateway->supports('refunds')){throw new RuntimeException('The original payment gateway does not support refunds.');}}
        }elseif($tool!=='update_order_status'){throw new InvalidArgumentException('Unknown integration action.');}
        return self::order_model($o);
    }
    public static function guard($c,$tool,$a,$state) {
        return array('adapter_version'=>str_contains($tool,'contact_form')?WPCF7_VERSION:(str_contains($tool,'avada')?array(wp_get_theme(get_template())->get('Version'),FUSION_BUILDER_VERSION,FUSION_CORE_VERSION):WC_VERSION),
            'external_effects'=>in_array($tool,array('update_order_status','request_refund','write_product'),true)?'Native hooks may send mail, change stock or contact configured integrations. Refund payment cannot be undone by file restoration.':'Native save hooks run; unrelated settings are preserved.',
            'payment_refund'=>$tool==='request_refund'&&!empty($a['refund_payment']));
    }
    public static function run($c,$tool,$a) {
        if($tool==='read_integration'){return array('adapter'=>'woocommerce','version'=>WC_VERSION,'currency'=>get_woocommerce_currency(),'price_decimals'=>wc_get_price_decimals(),'personal_data_returned'=>false,'supported_product_types'=>array('simple'));}
        if($tool==='read_products'){
            if(isset($a['id'])){return MoeVibe_Management::versioned(self::product_model(self::product($c,$a['id'])));}
            MoeVibe_Management::cap('read_private_products');$args=array('limit'=>$a['per_page']??20,'page'=>$a['page']??1,'orderby'=>'ID','order'=>'ASC','return'=>'ids');
            if(!empty($c['data']['data_limits']['product_ids'])){$args['include']=$c['data']['data_limits']['product_ids'];}
            $items=array();foreach(wc_get_products($args)as $id){$items[]=MoeVibe_Management::versioned(self::product_model(self::product($c,$id)));}return array('items'=>$items);
        }
        if($tool==='read_orders'){
            if(isset($a['id'])){return MoeVibe_Management::versioned(self::order_model(self::order($c,$a['id'])));}
            MoeVibe_Management::cap('read_private_shop_orders');$args=array('limit'=>$a['per_page']??20,'page'=>$a['page']??1,'orderby'=>'ID','order'=>'ASC','return'=>'ids','type'=>'shop_order');
            if(!empty($c['data']['data_limits']['order_ids'])){$args['include']=$c['data']['data_limits']['order_ids'];}
            $items=array();foreach(wc_get_orders($args)as $id){$items[]=MoeVibe_Management::versioned(self::order_model(self::order($c,$id)));}return array('items'=>$items,'personal_data_excluded'=>true);
        }
        if($tool==='read_contact_forms'){
            if(isset($a['id'])){return MoeVibe_Management::versioned(self::form_model(self::form($c,$a['id'])));}
            $q=array('post_type'=>'wpcf7_contact_form','post_status'=>'publish','posts_per_page'=>$a['per_page']??20,'paged'=>$a['page']??1,'orderby'=>'ID','order'=>'ASC');
            if(!empty($c['data']['data_limits']['form_ids'])){$q['post__in']=$c['data']['data_limits']['form_ids'];}
            $items=array();foreach(get_posts($q)as $p){$items[]=MoeVibe_Management::versioned(self::form_model(self::form($c,$p->ID)));}return array('items'=>$items);
        }
        if($tool==='read_avada_content'){return MoeVibe_Management::versioned(self::avada($c,$a['id']));}
        $state=self::prepare($c,$tool,$a);
        if($tool==='write_contact_form'){
            $f=self::form($c,$a['id']);$before=$f->get_properties();$f->set_title(sanitize_text_field($a['title']));$f->set_properties(array('form'=>$a['form']));
            if(!$f->save()){throw new RuntimeException('Contact form save failed.');}$f=WPCF7_ContactForm::get_instance($a['id']);$expected=$before;$expected['form']=$a['form'];
            if($f->get_properties()!==$expected||$f->title()!==sanitize_text_field($a['title'])){throw new RuntimeException('Contact form native readback differs.');}return MoeVibe_Management::versioned(self::form_model($f));
        }
        if($tool==='write_avada_content'){
            MoeVibe_Management::result(wp_update_post(wp_slash(array('ID'=>$a['id'],'post_content'=>$a['content'])),true));$after=self::avada($c,$a['id']);
            if($after['content']!==$a['content']||$after['layout_metadata_revision']!==$state['layout_metadata_revision']){throw new RuntimeException('Builder readback or unrelated metadata differs.');}return MoeVibe_Management::versioned($after);
        }
        if(in_array($tool,array('write_product','write_integration','write_plugin_settings'),true)){
            $p=$tool==='write_product'?(empty($a['id'])?new WC_Product_Simple():self::product($c,$a['id'],true)):self::product($c,$a['product_id'],true);
            $fields=$tool==='write_product'?array('name','description','regular_price','stock_quantity','status','category_ids'):($tool==='write_integration'?array('purchase_note'):array('catalog_visibility'));
            foreach($fields as $key){if(!array_key_exists($key,$a)){continue;}$value=$a[$key];if($key==='regular_price'){$value=self::decimal($value);}if(in_array($key,array('name','purchase_note'),true)){$value=sanitize_text_field($value);}if($key==='stock_quantity'){$p->set_manage_stock(true);}$p->{'set_'.$key}($value);}
            if(!$p->get_id()){$p->set_status('draft');}if(!$p->save()){throw new RuntimeException('Product save failed.');}return MoeVibe_Management::versioned(self::product_model(wc_get_product($p->get_id())));
        }
        $o=self::order($c,$a['id'],true);
        if($tool==='update_order_status'){
            if(!$o->update_status($a['status'],'MoeVibe owner-approved status change.')){throw new RuntimeException('Order status change failed.');}
            $o=wc_get_order($a['id']);if($o->get_status()!==$a['status']){throw new RuntimeException('Order status readback differs.');}return MoeVibe_Management::versioned(self::order_model($o));
        }
        $refund=MoeVibe_Management::result(wc_create_refund(array('order_id'=>$a['id'],'amount'=>self::decimal($a['amount']),'reason'=>sanitize_text_field($a['reason']),'refund_payment'=>$a['refund_payment'],'restock_items'=>false)));
        if(!$refund||!$refund->get_id()){throw new RuntimeException('Refund result is uncertain; inspect the original order and payment provider.');}
        return array('refund_id'=>$refund->get_id(),'payment_refund_requested'=>$a['refund_payment'],'restocked'=>false,'order'=>MoeVibe_Management::versioned(self::order_model(wc_get_order($a['id']))));
    }
}
