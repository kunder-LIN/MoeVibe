<?php
// Real synthetic WordPress records and owner controls; no candidate execution.
require __DIR__.'/management-bootstrap.php';
function mv_approval_heading($operation_id=null) {
    $saved=$_GET;
    try {
        $_GET=array('page'=>'moeart-site-bridge','tab'=>'approvals');
        if($operation_id!==null){$_GET['operation']=$operation_id;}
        ob_start();MoeVibe_Admin::page();$html=ob_get_clean();
        preg_match('/<details class="mv-operation"[^>]*><summary><span>(.*?)<\/span>/s',$html,$match);
        return html_entity_decode($match[1]??'',ENT_QUOTES,'UTF-8');
    } finally {$_GET=$saved;}
}
$c=mv_connection();$other=mv_connection();
$w=mv_call($c,'scaffold_code',array('kind'=>'plugin','slug'=>'synthetic-draft-lifecycle','name'=>'Synthetic draft lifecycle'))['result'];$id=$w['data']['workspace_id'];
$text="<script>window.moevibeDraftInjected=true</script>\nSynthetic review text.";
$w=mv_call($c,'patch_code_workspace',array('workspace_id'=>$id,'revision'=>$w['revision'],'changes'=>array(array('op'=>'replace','path'=>'README.md','before_sha256'=>$w['data']['files']['README.md'],'content'=>$text))))['result'];
$before=$w;
$export=mv_call($c,'package_code',array('workspace_id'=>$id,'revision'=>$w['revision']))['result'];
$packages=MoeVibe_Store::rows('code-package',1);$manifest=MoeVibe_Store::open($packages[0]['data']['sealed'])['manifest'];
mv_expect(MoeVibe_Development::package_current($manifest),'Active draft exports have a current lifecycle binding');
mv_expect(!is_dir(WP_PLUGIN_DIR.'/synthetic-draft-lifecycle'),'Draft creation and edits leave the active plugin directory unchanged');
$list=mv_call($c,'list_code_workspaces');mv_expect(count($list['items'])===1&&$list['items'][0]['data']['workspace_id']===$id,'Connection lists its active draft');
mv_expect(mv_call($other,'list_code_workspaces')['items']===array(),'Draft list excludes other connections');
mv_denied(fn()=>mv_call($other,'read_code_diff',array('workspace_id'=>$id,'file'=>'README.md')),'Other connection cannot inspect draft differences');
$diff=mv_call($c,'read_code_diff',array('workspace_id'=>$id,'file'=>'README.md'));
mv_expect($diff['after']===$text&&$diff['before']!==$text&&!$diff['live_files_changed'],'Diff returns exact before and after source without applying it');
mv_denied(fn()=>mv_call($c,'read_code_diff',array('workspace_id'=>$id,'file'=>'../wp-config.php')),'Diff cannot escape the workspace');
$old=$c;$old['data']['permission_snapshot']['actions']=array_values(array_diff($old['data']['permission_snapshot']['actions'],array('trash_code_workspace')));
mv_denied(fn()=>mv_call($old,'trash_code_workspace',array('workspace_id'=>$id,'revision'=>$w['revision'])),'Old frozen action snapshots cannot acquire draft trash control');
$pending=mv_call($c,'trash_code_workspace',array('workspace_id'=>$id,'revision'=>$w['revision']));
mv_expect($pending['status']==='pending'&&MoeVibe_Store::get('workspace',$id)['status']==='active','AI trash requires human approval even with full access');
mv_expect($pending['summary']['label']==='程式草稿移到垃圾桶'&&$pending['summary']['changes']===array('程式草稿移到垃圾桶'),'Trash approval names the actual destructive action instead of the shared workspace permission');
mv_expect(mv_call($c,'get_operation',array('operation_id'=>$pending['operation_id']))['summary']['label']==='程式草稿移到垃圾桶','Operation readback preserves the explicit trash approval label');
mv_expect(mv_approval_heading()==='程式草稿移到垃圾桶','Actual collapsed approval list renders the trash action instead of the shared permission');
mv_expect(mv_approval_heading($pending['operation_id'])==='程式草稿移到垃圾桶','Actual single-operation approval page renders the trash action');
$trashed=mv_call($c,'trash_code_workspace',array('workspace_id'=>$id,'revision'=>$w['revision']),true)['result'];
mv_expect($trashed['data']['status']==='trashed'&&$trashed['data']['generation']===1&&$trashed['revision']!==$before['revision'],'Trash creates a new generation and invalidates previous revisions');
mv_expect(MoeVibe_Store::get('operation',$pending['operation_id'])['status']==='cancelled','Trash cancels other pending requests for the same draft');
mv_expect(mv_approval_heading($pending['operation_id'])==='程式草稿移到垃圾桶','Historical cancelled approval keeps the correct rendered action title');
mv_expect(mv_call($c,'list_code_workspaces')['items']===array()&&count(mv_call($c,'list_code_workspaces',array('status'=>'trashed'))['items'])===1,'Trashed draft moves out of the active list');
mv_expect(mv_call($c,'read_code_diff',array('workspace_id'=>$id,'file'=>'README.md'))['after']===$text,'Trash preserves readable source for recovery');
mv_expect(!MoeVibe_Development::package_current($manifest),'Discarding a draft invalidates its retained ZIP download');
mv_denied(fn()=>MoeVibe_Development_UI::control('download_code_package',$packages[0]['id']),'Owner download endpoint also rejects a discarded export');
mv_denied(fn()=>mv_call($c,'patch_code_workspace',array('workspace_id'=>$id,'revision'=>$trashed['revision'],'changes'=>array(array('op'=>'add','path'=>'extra.js','content'=>'void 0;')))),'Trashed draft cannot be edited');
mv_denied(fn()=>mv_call($c,'validate_code',array('workspace_id'=>$id,'revision'=>$trashed['revision'])),'Trashed draft cannot be validated for deployment');
mv_denied(fn()=>mv_call($c,'package_code',array('workspace_id'=>$id,'revision'=>$trashed['revision'])),'Trashed draft cannot create a new installable export');
$restore=mv_call($c,'restore_code_workspace',array('workspace_id'=>$id,'revision'=>$trashed['revision']));
mv_expect($restore['status']==='pending','AI restoration also requires human approval');
mv_expect($restore['summary']['label']==='還原程式草稿'&&$restore['summary']['changes']===array('還原程式草稿'),'Restore approval names restoration instead of the shared workspace permission');
mv_expect(mv_approval_heading($restore['operation_id'])==='還原程式草稿','Actual restore approval page renders restoration instead of the shared permission');
$restored=mv_call($c,'restore_code_workspace',array('workspace_id'=>$id,'revision'=>$trashed['revision']),true)['result'];
mv_expect($restored['data']['status']==='active'&&$restored['data']['generation']===2&&$restored['data']['files']===$before['data']['files'],'Restoration preserves bytes and creates a fresh evidence generation');
mv_expect($restored['revision']!==$trashed['revision']&&$restored['revision']!==$before['revision'],'Restoration cannot revive earlier approval revisions');
mv_expect(!MoeVibe_Development::package_current($manifest),'Restoration does not revive old ZIP downloads');
mv_denied(fn()=>mv_call($c,'trash_code_workspace',array('workspace_id'=>$id,'revision'=>$before['revision'])),'A stale draft revision cannot be trashed');
mv_denied(fn()=>MoeVibe_Operations::review($pending['operation_id'],MoeVibe_Store::get('operation',$pending['operation_id'])['data']['fingerprint'],true),'Cancelled requests stay unusable after restoration');
// An independently retained pending edit is cancelled by an owner trash action.
$stored=MoeVibe_Store::get('connection',$c['id']);$stored['data']['mode']='ask';MoeVibe_Store::update('connection',$c['id'],array('data'=>$stored['data']));
$edit=mv_call($c,'patch_code_workspace',array('workspace_id'=>$id,'revision'=>$restored['revision'],'changes'=>array(array('op'=>'add','path'=>'pending.js','content'=>'void 1;'))));
mv_expect($edit['status']==='pending','Pending edit fixture awaits owner approval');
$_POST['revision']=$restored['revision'];MoeVibe_Development_UI::control('workspace_trash',$id);
mv_expect(MoeVibe_Store::get('operation',$edit['operation_id'])['status']==='cancelled','Owner trash invalidates a pending source edit');
mv_expect(!is_dir(WP_PLUGIN_DIR.'/synthetic-draft-lifecycle'),'Trash and restore never create or alter a live package');
$archived=mv_call($c,'read_code_workspace',array('workspace_id'=>$id));
$_POST['revision']=$archived['revision'];MoeVibe_Development_UI::control('workspace_restore',$id);
// Owner scoping and post-grant source range changes apply to retained drafts.
$source=WP_PLUGIN_DIR.'/synthetic-source';wp_mkdir_p($source);file_put_contents($source.'/main.php','<?php // Local source range test');
$stored['data']['mode']='full';MoeVibe_Store::update('connection',$c['id'],array('data'=>$stored['data']));
$existing=mv_call($c,'create_code_workspace',array('target'=>'plugin:synthetic-source'))['result'];
$limited=$c;$limited['data']['data_limits']['source_targets']=array();
mv_denied(fn()=>mv_call($limited,'read_code_diff',array('workspace_id'=>$existing['data']['workspace_id'],'file'=>'main.php')),'Narrowed source ranges hide old workspace content');
mv_expect(count(mv_call($limited,'list_code_workspaces')['items'])===1,'Listing also filters workspaces outside the current source range');
$row=MoeVibe_Store::get('workspace',$id);MoeVibe_Store::update('workspace',$id,array('owner_id'=>999999));
$_POST['revision']=mv_call($c,'read_code_workspace',array('workspace_id'=>$id))['revision'];
mv_denied(fn()=>MoeVibe_Development_UI::control('workspace_trash',$id),'Owner controls cannot mutate another owner draft');
MoeVibe_Store::update('workspace',$id,array('owner_id'=>$row['owner_id']));
$fresh=mv_call($c,'read_code_workspace',array('workspace_id'=>$id));
file_put_contents(dirname($fixture['wp']).'/draft-ui-fixture.json',wp_json_encode(array('id'=>$id,'revision'=>$fresh['revision'],'target'=>'plugin:synthetic-draft-lifecycle','text'=>$text)));
echo wp_json_encode(array('checks'=>$checks,'production_touched'=>false,'scope'=>'Actual WordPress workspace records, approval and owner controls; candidate code is not executed'));
