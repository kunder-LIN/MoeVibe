<?php
// Actual child theme and third-party selected-file lifecycle in a disposable site.
if(PHP_SAPI!=='cli'){exit;}
define('MOEVIBE_RUNNER_TIMEOUT',150);
require __DIR__.'/management-bootstrap.php';
$phase=$argv[1]??'';$c=mv_connection();$parent='twentytwentyfive';$originalTheme=get_stylesheet();
function mv_preview_package($c,$workspace){
    $w=$workspace['data'];$p=mv_call($c,'preview_code',array('workspace_id'=>$w['workspace_id'],'revision'=>$workspace['revision']),true)['result'];$until=time()+210;
    while(in_array($p['status'],array('queued','running'),true)&&time()<$until){usleep(2000000);$p=mv_call($c,'read_code_preview',array('workspace_id'=>$w['workspace_id'],'preview_id'=>$p['preview_id']));}
    mv_expect($p['status']==='passed'&&$p['result']['passed'],'Real isolated preview passes for '.$w['target']);return $p;
}
function mv_finish_package($c,$w,$preview){
    $v=mv_call($c,'validate_code',array('workspace_id'=>$w['data']['workspace_id'],'revision'=>$w['revision']))['result'];
    mv_expect($v['result']['passed'],'Exact package syntax validates before deployment');
    $result=mv_call($c,'deploy_code',array('workspace_id'=>$w['data']['workspace_id'],'revision'=>$w['revision'],'validation_id'=>$v['validation_id'],'preview_id'=>$preview['preview_id']),true);
    mv_expect($result['status']==='succeeded'&&$result['result']['data']['deployment_accepted'],'Owner approval deploys exact package with healthy HTTP readback');return $result['result'];
}
if($phase==='child'){
    $slug='synthetic-child-theme';
    $w=mv_call($c,'scaffold_code',array('kind'=>'child-theme','slug'=>$slug,'name'=>'Synthetic child theme','parent'=>$parent))['result'];
    mv_expect($w['data']['new_package']&&!is_dir(get_theme_root().'/'.$slug),'Child theme scaffold remains outside the live theme tree');
    $source=MoeVibe_Development::workspace($c,$w['data']['workspace_id'])['files']['functions.php'];
    $w=mv_call($c,'patch_code_workspace',array('workspace_id'=>$w['data']['workspace_id'],'revision'=>$w['revision'],'changes'=>array(array('op'=>'replace','path'=>'functions.php','before_sha256'=>hash('sha256',$source),'content'=>$source."\nadd_action('wp_footer',function(){echo '<div>Child theme runtime proof</div>';});\n"))))['result'];
    $preview=mv_preview_package($c,$w);mv_expect(str_contains($preview['result']['preview_html'],'Child theme runtime proof'),'Child theme runs against its real parent inside the isolated browser');
    $deployed=mv_finish_package($c,$w,$preview);mv_expect(get_stylesheet()===$originalTheme,'Source deployment does not silently switch the active theme');
    switch_theme($slug);$body=wp_remote_retrieve_body(wp_remote_get(home_url('/')));
    mv_expect(str_contains($body,'Child theme runtime proof'),'Native WordPress theme switch renders the reviewed child theme');switch_theme($originalTheme);
    $rolled=mv_call($c,'rollback_code',array('deployment_id'=>$deployed['data']['deployment_id'],'revision'=>$deployed['revision']),true);
    mv_expect($rolled['status']==='succeeded'&&!is_file(get_theme_root().'/'.$slug.'/functions.php'),'Child theme rollback removes only deployed files');
}elseif($phase==='vendor'){
    $data=$c['data'];$data['data_limits']['source_targets'][]='theme:'.$parent;MoeVibe_Store::update('connection',$c['id'],array('data'=>$data));$c['data']=$data;
    $path=get_theme_root().'/'.$parent.'/functions.php';$before=file_get_contents($path);$after=$before."\nadd_action('wp_footer',function(){echo '<div>Vendor patch runtime proof</div>';});\n";
    $w=mv_call($c,'prepare_vendor_patch',array('target'=>'theme:'.$parent,'paths'=>array('functions.php'),'changes'=>array(array('op'=>'replace','path'=>'functions.php','before_sha256'=>hash('sha256',$before),'content'=>$after))))['result'];
    mv_expect($w['data']['vendor_patch']&&array_keys($w['data']['files'])===array('functions.php'),'Third-party patch records only the explicitly selected original file');
    $preview=mv_preview_package($c,$w);mv_expect(str_contains($preview['result']['preview_html'],'Vendor patch runtime proof'),'Exact parent baseline plus selected patch renders in the isolated browser');
    $v=mv_call($c,'validate_code',array('workspace_id'=>$w['data']['workspace_id'],'revision'=>$w['revision']))['result'];
    $args=array('workspace_id'=>$w['data']['workspace_id'],'revision'=>$w['revision'],'validation_id'=>$v['validation_id'],'preview_id'=>$preview['preview_id']);
    file_put_contents($path,$before.'// Synthetic later upstream edit');
    mv_denied(fn()=>mv_call($c,'deploy_code',$args),'A later upstream edit blocks deployment without overwriting it');
    mv_expect(file_get_contents($path)===$before.'// Synthetic later upstream edit','Rejected vendor deployment preserves the newer upstream bytes');file_put_contents($path,$before);
    $deployed=mv_finish_package($c,$w,$preview);mv_expect(file_get_contents($path)===$after,'Approved third-party patch writes exactly the reviewed bytes');
    $rolled=mv_call($c,'rollback_code',array('deployment_id'=>$deployed['data']['deployment_id'],'revision'=>$deployed['revision']),true);
    mv_expect($rolled['status']==='succeeded'&&file_get_contents($path)===$before,'Third-party rollback restores the original exact file');
}else{throw new RuntimeException('Unknown fixture phase');}
echo wp_json_encode(array('checks'=>$checks,'phase'=>$phase,'production_touched'=>false));
