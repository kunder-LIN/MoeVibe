<?php
require __DIR__.'/management-bootstrap.php';
$c=mv_connection();
$page=mv_call($c,'create_content',array('post_type'=>'page','title'=>'Synthetic editor roundtrip','content'=>'<!-- wp:paragraph --><p>Synthetic adapter paragraph.</p><!-- /wp:paragraph -->'))['result'];
require_once ABSPATH.'wp-admin/includes/plugin.php';$activated=activate_plugin('contact-form-7/wp-contact-form-7.php');mv_expect(!is_wp_error($activated),'Native CF7 fixture activates');
$f=WPCF7_ContactForm::get_template();$f->set_title('Synthetic visual form');
// Native CF7 form saves use booleans; its PHP template initializes these as 0.
$mail=$f->prop('mail');foreach(array('use_html','exclude_blank')as $key){$mail[$key]=(bool)$mail[$key];}$f->set_properties(array('mail'=>$mail));$id=$f->save();
$c=mv_connection();$form=mv_call($c,'read_contact_forms',array('id'=>$id));
$form=mv_call($c,'write_contact_form',array('id'=>$id,'revision'=>$form['revision'],'title'=>'Synthetic visual form','form'=>$form['data']['form']."\n<p>Synthetic adapter footer.</p>"),true)['result'];
$formPage=wp_insert_post(array('post_type'=>'page','post_status'=>'draft','post_author'=>1,'post_title'=>'Synthetic CF7 preview','post_content'=>'[contact-form-7 id="'.$id.'"]'));
$result=array('post_id'=>$page['data']['id'],'form_id'=>$id,'form_page_id'=>$formPage,'connection_id'=>$c['id'],'mail_config'=>WPCF7_ContactForm::get_instance($id)->prop('mail'));
file_put_contents(dirname($fixture['wp']).'/editor-fixture.json',wp_json_encode($result));echo wp_json_encode(array('checks'=>$checks,'post_id'=>$result['post_id'],'form_id'=>$id));
