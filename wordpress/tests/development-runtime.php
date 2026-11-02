<?php
// Real isolated runner plus synthetic native WordPress. Never packaged.
if(PHP_SAPI!=='cli'){exit;}
define('MOEVIBE_RUNNER_TIMEOUT',150); // Software-emulated VM; owner-only fixture setting.
define('MOEVIBE_NODE_BINARY','moevibe-synthetic-node-unavailable'); // Build evidence works on PHP hosts without Node.
require __DIR__.'/management-bootstrap.php';
$phase=$argv[1]??'deploy';$contextPath=dirname($fixture['wp']).'/development-context.json';
$slug='synthetic-runtime-native';$target=WP_PLUGIN_DIR.'/'.$slug;
if($phase==='deploy'){
    $runner=json_decode(file_get_contents($fixture['runner_config']),true,32,JSON_THROW_ON_ERROR);
    MoeVibe_Runner::validate_configuration($runner);
    update_option('moevibe_runner_v1',MoeVibe_Store::seal($runner),false);
    MoeVibe_Recovery::setup(dirname($fixture['wp']).'/private-recovery');
    $c=mv_connection();
    mv_expect(MoeVibe_Registry::allows($c,'preview_code')&&MoeVibe_Registry::allows($c,'deploy_code'),'Configured isolated runner exposes scoped preview and deployment tools');
    $workspace=mv_call($c,'scaffold_code',array('kind'=>'plugin','slug'=>$slug,'name'=>'Synthetic runtime native'))['result'];
    $wid=$workspace['data']['workspace_id'];
    $php="<?php\n/* Plugin Name: Synthetic runtime native */\nif(!defined('ABSPATH')){exit;}\nadd_action('wp_enqueue_scripts',function(){wp_enqueue_script('mv-proof',plugins_url('proof.js',__FILE__),array('wp-element'),'1',true);wp_enqueue_style('mv-proof',plugins_url('proof.css',__FILE__),array(),'1');});\nadd_action('wp_footer',function(){echo '<div id=\"mv-proof\">PHP executed in isolated WordPress</div><div id=\"typed-root\"></div>';},5);\n";
    $tsx="import {message} from './message'; document.documentElement.dataset.moevibeProof='javascript-executed'; wp.element.render(<span id=\"typed-proof\">{message}</span>,document.getElementById('typed-root'));\n";
    $css='#mv-proof { color: rgb(20, 80, 140); }';
    $workspace=mv_call($c,'patch_code_workspace',array('workspace_id'=>$wid,'revision'=>$workspace['revision'],'changes'=>array(
        array('op'=>'replace','path'=>$slug.'.php','before_sha256'=>$workspace['data']['files'][$slug.'.php'],'content'=>$php),
        array('op'=>'add','path'=>'src/main.tsx','content'=>$tsx),array('op'=>'add','path'=>'src/message.ts','content'=>'export const message: number="Typed JSX executed";'),array('op'=>'add','path'=>'proof.css','content'=>$css)
    )))['result'];
    mv_expect(!is_dir($target),'PHP JavaScript and CSS remain outside the live site before approval');
    $buildArgs=array('workspace_id'=>$wid,'revision'=>$workspace['revision'],'entry'=>'src/main.tsx','output'=>'proof.js');
    $old=$c;$old['data']['permission_snapshot']['actions']=array_values(array_diff($old['data']['permission_snapshot']['actions'],array('build_code')));
    mv_denied(fn()=>mv_call($old,'build_code',$buildArgs),'Older frozen grants cannot silently acquire compilation');
    $failed=mv_call($c,'build_code',$buildArgs)['result'];
    mv_expect($failed['built']===false&&!empty($failed['diagnostics'])&&$failed['workspace']['revision']===$workspace['revision'],'Real isolated TypeScript error reports diagnostics without changing the workspace');
    $workspace=mv_call($c,'patch_code_workspace',array('workspace_id'=>$wid,'revision'=>$workspace['revision'],'changes'=>array(array('op'=>'replace','path'=>'src/message.ts','before_sha256'=>$workspace['data']['files']['src/message.ts'],'content'=>'export const message: string="Typed JSX executed";'))))['result'];
    $unbuilt=mv_call($c,'validate_code',array('workspace_id'=>$wid,'revision'=>$workspace['revision']))['result'];
    mv_expect(!$unbuilt['result']['passed'],'Raw TypeScript cannot pass validation before a verified build');
    $buildArgs['revision']=$workspace['revision'];$workspace=mv_call($c,'build_code',$buildArgs)['result'];
    mv_expect($workspace['data']['build']['current']&&isset($workspace['data']['files']['proof.js']),'Signed isolated compilation adds the generated JavaScript to the reviewable workspace');
    $js=MoeVibe_Development::workspace($c,$wid)['files']['proof.js'];
    $workspace=mv_call($c,'patch_code_workspace',array('workspace_id'=>$wid,'revision'=>$workspace['revision'],'changes'=>array(array('op'=>'replace','path'=>'proof.js','before_sha256'=>$workspace['data']['files']['proof.js'],'content'=>$js.'// changed after compilation'))))['result'];
    $stale=mv_call($c,'validate_code',array('workspace_id'=>$wid,'revision'=>$workspace['revision']))['result'];
    mv_expect(!$stale['result']['passed']&&!$workspace['data']['build']['current'],'Changing generated output invalidates compilation evidence');
    $buildArgs['revision']=$workspace['revision'];$workspace=mv_call($c,'build_code',$buildArgs)['result'];
    $js=MoeVibe_Development::workspace($c,$wid)['files']['proof.js'];
    $validation=mv_call($c,'validate_code',array('workspace_id'=>$wid,'revision'=>$workspace['revision']))['result'];
    mv_expect($validation['result']['passed'],'PHP parser and signed compiler evidence validate the exact workspace without host Node');
    mv_expect(MoeVibe_Runner::diagnose()['passed']&&!MoeVibe_Runner::status()['runtime_tested'],'Signed runner connection check is separate from actual execution');
    $preview=mv_call($c,'preview_code',array('workspace_id'=>$wid,'revision'=>$workspace['revision']),true)['result'];
    mv_expect(in_array($preview['status'],array('queued','running'),true),'Preview returns a persistent background job before completion');
    $deadline=time()+210;
    while(in_array($preview['status'],array('queued','running'),true)&&time()<$deadline){usleep(2000000);$preview=mv_call($c,'read_code_preview',array('workspace_id'=>$wid,'preview_id'=>$preview['preview_id']));}
    mv_expect($preview['status']==='passed','Polling the original preview reaches a terminal passing result');
    mv_expect($preview['result']['passed']&&$preview['result']['isolation']==='container-no-network-synthetic-db','Real signed isolated runner preview returns passing bound evidence');
    mv_expect(str_contains($preview['result']['preview_html'],'PHP executed in isolated WordPress'),'Isolated preview includes executed PHP output');
    mv_expect(str_contains($preview['result']['preview_html'],'id="typed-proof">Typed JSX executed</span>'),'Actual isolated Chromium executes the compiled TypeScript and renders JSX');
    mv_expect(MoeVibe_Runner::status()['runtime_tested'],'Environment status records real execution against the current runner configuration');
    mv_expect(!is_dir($target),'Successful isolated preview still does not deploy the package');
    $args=array('workspace_id'=>$wid,'revision'=>$workspace['revision'],'validation_id'=>$validation['validation_id'],'preview_id'=>$preview['preview_id']);
    $pending=mv_call($c,'deploy_code',$args);
    mv_expect($pending['status']==='pending'&&!is_dir($target),'Code deployment waits for exact owner approval even in full mode');
    $oldPending=$pending;$oldArgs=$args;
    $trashed=mv_call($c,'trash_code_workspace',array('workspace_id'=>$wid,'revision'=>$workspace['revision']),true)['result'];
    mv_expect(MoeVibe_Store::get('operation',$oldPending['operation_id'])['status']==='cancelled','Trashing a tested draft cancels its actual pending deployment');
    mv_denied(fn()=>mv_call($c,'deploy_code',array_merge($oldArgs,array('revision'=>$trashed['revision']))),'Trashed work cannot deploy using a real passing preview');
    $workspace=mv_call($c,'restore_code_workspace',array('workspace_id'=>$wid,'revision'=>$trashed['revision']),true)['result'];
    mv_denied(fn()=>mv_call($c,'deploy_code',array_merge($oldArgs,array('revision'=>$workspace['revision']))),'Restoration rejects the earlier real validation and preview receipts');
    mv_expect(!is_dir($target),'Discarding and restoring a tested draft leave the live directory unchanged');
    $buildArgs['revision']=$workspace['revision'];$workspace=mv_call($c,'build_code',$buildArgs)['result'];
    $validation=mv_call($c,'validate_code',array('workspace_id'=>$wid,'revision'=>$workspace['revision']))['result'];
    mv_denied(fn()=>mv_call($c,'deploy_code',array('workspace_id'=>$wid,'revision'=>$workspace['revision'],'validation_id'=>$validation['validation_id'],'preview_id'=>$oldArgs['preview_id'])),'Fresh syntax validation cannot revive a preview from before trash');
    $preview=mv_call($c,'preview_code',array('workspace_id'=>$wid,'revision'=>$workspace['revision']),true)['result'];
    $deadline=time()+210;while(in_array($preview['status'],array('queued','running'),true)&&time()<$deadline){usleep(2000000);$preview=mv_call($c,'read_code_preview',array('workspace_id'=>$wid,'preview_id'=>$preview['preview_id']));}
    mv_expect($preview['status']==='passed'&&$preview['generation']===$workspace['data']['generation'],'Restored draft passes a new real isolated preview bound to its generation');
    $args=array('workspace_id'=>$wid,'revision'=>$workspace['revision'],'validation_id'=>$validation['validation_id'],'preview_id'=>$preview['preview_id']);$pending=mv_call($c,'deploy_code',$args);
    $operation=MoeVibe_Store::get('operation',$pending['operation_id']);
    MoeVibe_Operations::review($operation['id'],$operation['data']['fingerprint'],true);
    $deployed=MoeVibe_Operations::receipt(MoeVibe_Store::get('operation',$operation['id']));
    mv_expect($deployed['status']==='succeeded','Owner approval deploys the tested package');
    mv_expect($deployed['result']['data']['deployment_accepted']&&$deployed['result']['data']['health']['after']['passed'],'Deployment receipt includes actual product HTTP health acceptance');
    foreach(array($slug.'.php'=>$php,'proof.js'=>$js,'proof.css'=>$css)as $name=>$bytes){mv_expect(file_get_contents($target.'/'.$name)===$bytes,'Deployed bytes match reviewed '.$name);}
    require_once ABSPATH.'wp-admin/includes/plugin.php';
    mv_expect(!is_plugin_active($slug.'/'.$slug.'.php'),'New package is not silently activated by source deployment');
    $active=activate_plugin($slug.'/'.$slug.'.php');mv_expect(!is_wp_error($active),'Synthetic owner activates the deployed plugin through WordPress');
    file_put_contents($contextPath,wp_json_encode(array('connection'=>$c,'deployment'=>$deployed['result'],'js'=>$js)));
}elseif($phase==='rollback'){
    $context=json_decode(file_get_contents($contextPath),true,64,JSON_THROW_ON_ERROR);$c=$context['connection'];$deployment=$context['deployment'];
    file_put_contents($target.'/proof.js','// Synthetic concurrent owner change');
    mv_denied(fn()=>mv_call($c,'rollback_code',array('deployment_id'=>$deployment['data']['deployment_id'],'revision'=>$deployment['revision'])),'Rollback refuses to overwrite a later owner source edit');
    mv_expect(file_get_contents($target.'/proof.js')==='// Synthetic concurrent owner change','Rejected rollback preserves the later owner edit');
    file_put_contents($target.'/proof.js',$context['js']);
    require_once ABSPATH.'wp-admin/includes/plugin.php';deactivate_plugins($slug.'/'.$slug.'.php');
    $rolled=mv_call($c,'rollback_code',array('deployment_id'=>$deployment['data']['deployment_id'],'revision'=>$deployment['revision']),true);
    mv_expect($rolled['status']==='succeeded'&&$rolled['result']['data']['status']==='rolled-back','Owner approved rollback completes through the actual deployment receipt');
    mv_expect(!is_file($target.'/'.$slug.'.php')&&!is_file($target.'/proof.js')&&!is_file($target.'/proof.css'),'Rollback removes only the new package files recorded in the receipt');
}else{throw new RuntimeException('Unknown synthetic test phase');}
echo wp_json_encode(array('checks'=>$checks,'phase'=>$phase,'runtime_preview_tested'=>true,'production_touched'=>false));
