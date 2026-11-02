<?php
require __DIR__.'/management-bootstrap.php';
$ids=json_decode(file_get_contents(dirname($fixture['wp']).'/editor-fixture.json'),true);
$p=get_post($ids['post_id']);mv_expect($p->post_status==='draft'&&str_contains($p->post_content,'Synthetic visual editor roundtrip passed.'),'Native browser edit preserves draft status and saved block text');
mv_expect(serialize_blocks(parse_blocks($p->post_content))===$p->post_content,'Browser saved Gutenberg content still round-trips through native block parsing');
$c=MoeVibe_Store::connection($ids['connection_id']);$c['token_scopes']=$c['data']['scopes'];$c['token_expires']=time()+60;
$form=mv_call($c,'read_contact_forms',array('id'=>$ids['form_id']));mv_expect(str_contains($form['data']['form'],'Synthetic browser form roundtrip passed.'),'MoeVibe adapter reads the template saved through the native CF7 browser');
$saved=WPCF7_ContactForm::get_instance($ids['form_id'])->prop('mail');
foreach(array('recipient','sender','subject','body','additional_headers','attachments')as $key){mv_expect(($saved[$key]??'')===($ids['mail_config'][$key]??''),'Native browser form editing preserves mail '.$key);}
foreach(array('use_html','exclude_blank')as $key){mv_expect((bool)($saved[$key]??false)===(bool)($ids['mail_config'][$key]??false),'Native CF7 checkbox normalization preserves '.$key);}
echo wp_json_encode(array('checks'=>$checks,'count'=>count($checks)));
