<?php
// Native WordPress/MariaDB regression cases; only the disposable fixture is used.
require __DIR__.'/management-bootstrap.php';
if(!str_contains(wp_normalize_path(realpath($fixture['wp'])),'/.cache/wordpress-native/run-')){throw new RuntimeException('Disposable fixture required.');}
MoeVibe_Recovery::setup(dirname($fixture['wp']).'/private-recovery');
function ar_db() {
    global $fixture;
    $db=new mysqli('127.0.0.1',DB_USER,DB_PASSWORD,DB_NAME,(int)$fixture['db_port']);
    $db->query('SET SESSION innodb_lock_wait_timeout=1');return $db;
}
function ar_author() {
    $id=wp_insert_user(array('user_login'=>'review_'.str_replace('-','',MoeVibe_Store::id()),'user_pass'=>wp_generate_password(64),'role'=>'author'));
    if(is_wp_error($id)){throw new RuntimeException('Synthetic author setup failed.');}return $id;
}
function ar_post($author,$status='draft',$type='post') {
    return MoeVibe_Management::result(wp_insert_post(array('post_author'=>$author,'post_type'=>$type,'post_status'=>$status,'post_title'=>'Synthetic review target','post_content'=>'Original text'),true));
}
function ar_delete_args($c,$id) { return array('id'=>$id,'revision'=>MoeVibe_Management::revision(MoeVibe_Users::state($c,$id)),'reassign_to'=>1,'request_id'=>'review-'.MoeVibe_Store::id()); }
// Change the row from a real second connection immediately before the main
// connection attempts its write. The test also fails if the interleaving did not run.
function ar_status_race($kind,$id,$attempt,$from,$winner,&$hit) {
    return function($sql)use($kind,$id,$attempt,$from,$winner,&$hit){
        if($hit||!str_starts_with($sql,'UPDATE ')||!str_contains($sql,MoeVibe_Store::table())||!str_contains($sql,$id)||!str_contains($sql,"`status` = '$attempt'")){return $sql;}
        $db=ar_db();$statement=$db->prepare('UPDATE `'.MoeVibe_Store::table().'` SET status=? WHERE kind=? AND id=? AND status=?');
        $statement->bind_param('ssss',$winner,$kind,$id,$from);$statement->execute();$changed=$statement->affected_rows;
        $statement->close();$db->close();$hit=$changed===1;
        if(!$hit){throw new RuntimeException('Synthetic race did not win the expected source state.');}return $sql;
    };
}

// Complete core reassignment inventory, without WP_Query visibility shortcuts.
$c=mv_connection();$victim=ar_author();$hidden=ar_post($victim,'trash');
$c['data']['data_limits']['post_ids']=array(ar_post(1));MoeVibe_Store::update('connection',$c['id'],array('data'=>$c['data']));
mv_denied(fn()=>mv_call($c,'delete_user',ar_delete_args($c,$victim),true),'Restricted trash content prevents user deletion before approval');
mv_expect((int)get_post($hidden)->post_author===$victim&&get_userdata($victim)!==false,'Denied deletion preserves out-of-scope content and user');
$c=mv_connection();$a=ar_delete_args($c,$victim);$before=MoeVibe_Management::prepare($c,'delete_user',$a);
mv_expect(array_column($before['effects']['content'],'id')===array($hidden),'Unrestricted deletion approval explicitly includes trashed content');
$r=mv_call($c,'delete_user',$a,true);clean_post_cache($hidden);
mv_expect($r['status']==='succeeded'&&(int)get_post($hidden)->post_author===1,'Approved complete reassignment succeeds');
foreach(array(array('auto-draft','post'),array('inherit','attachment'),array('inherit','revision'))as [$status,$type]){
    $victim=ar_author();$id=ar_post($victim,$status,$type);$a=ar_delete_args($c,$victim);
    if($type==='post'){
        mv_expect(count(MoeVibe_Management::prepare($c,'delete_user',$a)['effects']['content'])===1,'Auto-draft is included in the deletion snapshot');
    }else{
        mv_denied(fn()=>mv_call($c,'delete_user',$a,true),'Unsupported authored '.$type.' fails closed');
    }
}
register_post_type('review_excluded',array('public'=>false,'exclude_from_search'=>true,'show_in_rest'=>false));
$victim=ar_author();ar_post($victim,'draft','review_excluded');
mv_denied(fn()=>mv_call($c,'delete_user',ar_delete_args($c,$victim),true),'Excluded custom types cannot disappear from deletion safeguards');
$victim=ar_author();$wpdb->insert($wpdb->links,array('link_url'=>'https://example.invalid/','link_name'=>'Synthetic','link_owner'=>$victim));
mv_denied(fn()=>mv_call($c,'delete_user',ar_delete_args($c,$victim),true),'Legacy links require native reassignment instead of silent scope expansion');
$victim=ar_author();for($i=0;$i<101;$i++){ar_post($victim,'trash');}
mv_denied(fn()=>mv_call($c,'delete_user',ar_delete_args($c,$victim),true),'The 100-object limit includes hidden trash objects');
$victim=ar_author();$pending=mv_call($c,'delete_user',ar_delete_args($c,$victim));ar_post($victim,'trash');
$op=MoeVibe_Store::get('operation',$pending['operation_id']);
mv_denied(fn()=>MoeVibe_Operations::review($op['id'],$op['data']['fingerprint'],true),'Content created after approval snapshot invalidates deletion');
mv_expect(get_userdata($victim)!==false,'Changed impact set does not delete the user');

$victim=ar_author();$source_id=ar_post($victim,'trash');
$row=$wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE ID=%d',$wpdb->posts,$source_id),ARRAY_A);unset($row['ID']);
$insert_blocked=false;
$during_delete=function($deleted)use($victim,$row,&$insert_blocked){
    if((int)$deleted!==$victim){return;}$db=ar_db();
    $columns=implode(',',array_map(fn($name)=>'`'.$name.'`',array_keys($row)));
    $statement=$db->prepare('INSERT INTO `'.$GLOBALS['wpdb']->posts.'` ('.$columns.') VALUES ('.implode(',',array_fill(0,count($row),'?')).')');
    $values=array_values($row);$statement->bind_param(str_repeat('s',count($values)),...$values);
    try{$ok=$statement->execute();$insert_blocked=!$ok&&in_array($statement->errno,array(1205,1213),true);}
    catch(mysqli_sql_exception $e){$insert_blocked=in_array($e->getCode(),array(1205,1213),true);}
    finally{$statement->close();$db->close();}
};
add_action('delete_user',$during_delete,10,1);
try{$r=mv_call($c,'delete_user',ar_delete_args($c,$victim),true);}finally{remove_action('delete_user',$during_delete,10);}
mv_expect($insert_blocked&&$r['status']==='succeeded','Author range lock prevents new unapproved posts during native user deletion');

// A writer that already committed wins over stale cache; a writer in the
// protected interval cannot commit over the locked post row.
$c=mv_connection();$id=ar_post($c['subject_id']);$read=mv_call($c,'read_drafts_content',array('id'=>$id));
$db=ar_db();$db->query("UPDATE `{$wpdb->posts}` SET post_content='Already committed' WHERE ID=".(int)$id);$db->close();
mv_denied(fn()=>MoeVibe_Management::run($c,'update_content_draft',array('id'=>$id,'revision'=>$read['revision'],'content'=>'Stale replacement')),'Fresh revision check inside row lock rejects a cached stale write');
clean_post_cache($id);mv_expect(get_post($id)->post_content==='Already committed','Committed external content is preserved');
$read=mv_call($c,'read_drafts_content',array('id'=>$id));$blocked=false;$committed=false;$transaction=false;
$hook=function($post_id)use($id,&$blocked,&$committed,&$transaction){
    if((int)$post_id!==$id){return;}$db=ar_db();
    $transaction=(int)$GLOBALS['wpdb']->get_var('SELECT @@in_transaction')===1;
    try{
        $written=$db->query("UPDATE `{$GLOBALS['wpdb']->posts}` SET post_content='Concurrent writer' WHERE ID=".(int)$id);
        // WordPress sets MYSQLI_REPORT_OFF; support that mode as well as strict mysqli.
        $blocked=$written===false&&in_array($db->errno,array(1205,1213),true);
        $committed=$written===true&&$db->affected_rows===1;
    }
    catch(mysqli_sql_exception $e){$blocked=in_array($e->getCode(),array(1205,1213),true);}
    finally{$db->close();}
};
add_action('pre_post_update',$hook,10,1);
try{$r=mv_call($c,'update_content_draft',array('id'=>$id,'revision'=>$read['revision'],'content'=>'Approved replacement'),true);}
finally{remove_action('pre_post_update',$hook,10);}
mv_expect($transaction&&$blocked&&!$committed&&$r['status']==='succeeded','Second DB connection cannot commit in the revision/write interval');
clean_post_cache($id);mv_expect(get_post($id)->post_content==='Approved replacement','Protected native update reads back the approved content');
$read=mv_call($c,'read_drafts_content',array('id'=>$id));
$pending=mv_call($c,'update_content_draft',array('id'=>$id,'revision'=>$read['revision'],'content'=>'Must roll back'));
$throw_after_write=function($post_id)use($id){if((int)$post_id===$id){throw new RuntimeException('Synthetic hook rejection after SQL.');}};
add_action('save_post',$throw_after_write,999,1);
try{$op=MoeVibe_Store::get('operation',$pending['operation_id']);MoeVibe_Operations::review($op['id'],$op['data']['fingerprint'],true);}
finally{remove_action('save_post',$throw_after_write,999);}
clean_post_cache($id);$receipt=MoeVibe_Operations::receipt(MoeVibe_Store::get('operation',$op['id']));
mv_expect($receipt['status']==='unknown'&&get_post($id)->post_content==='Approved replacement','Hook failure rolls back native content but leaves an uncertain non-replayable claim');
$legacy=mv_call($c,'get_content',array('id'=>$id));$blocked=false;$committed=false;$transaction=false;
add_action('pre_post_update',$hook,10,1);
try{$r=mv_call($c,'update_draft',array('id'=>$id,'revision'=>$legacy['revision'],'content'=>'Legacy protected replacement'),true);}
finally{remove_action('pre_post_update',$hook,10);}
mv_expect($transaction&&$blocked&&!$committed&&$r['status']==='succeeded'&&get_post($id)->post_content==='Legacy protected replacement','Legacy draft compatibility path also protects the revision/write interval');

// Start/cancel and approval/trash no longer share one global lock. Their state
// transitions must remain atomic across the independent lock domains.
$c=mv_connection();$id=ar_post($c['subject_id']);$read=mv_call($c,'read_drafts_content',array('id'=>$id));
$step=array('tool'=>'update_content_draft','arguments_json'=>wp_json_encode(array('id'=>$id,'revision'=>$read['revision'],'content'=>'Must not run')));
$queued=mv_call($c,'create_batch',array('steps'=>array($step)),true)['result'];$jid=$queued['data']['job_id'];
$hit=false;$race=ar_status_race('job',$jid,'running','queued','cancelled',$hit);add_filter('query',$race,999);
try{MoeVibe_Jobs::tick($jid);}finally{remove_filter('query',$race,999);}
mv_expect($hit&&MoeVibe_Store::get('job',$jid)['status']==='cancelled'&&get_post($id)->post_content==='Original text','Worker cannot overwrite a cancellation committed after its queued read');
MoeVibe_Jobs::tick($jid);
mv_expect(MoeVibe_Store::get('job',$jid)['data']['receipts']===array(),'Duplicate cron delivery cannot execute the cancelled race loser');
$queued=mv_call($c,'create_batch',array('steps'=>array($step)),true)['result'];$jid=$queued['data']['job_id'];
$pending=mv_call($c,'cancel_job',array('job_id'=>$jid,'revision'=>$queued['revision']));$op=MoeVibe_Store::get('operation',$pending['operation_id']);
$hit=false;$race=ar_status_race('job',$jid,'cancelled','queued','running',$hit);add_filter('query',$race,999);
try{MoeVibe_Operations::review($op['id'],$op['data']['fingerprint'],true);}finally{remove_filter('query',$race,999);}
mv_expect($hit&&MoeVibe_Store::get('job',$jid)['status']==='running'&&MoeVibe_Store::get('operation',$op['id'])['status']==='unknown','Losing cancellation cannot overwrite an active worker or report success');
$pending=mv_call($c,'update_content_draft',array('id'=>$id,'revision'=>$read['revision'],'content'=>'Must not be approved'));
$op=MoeVibe_Store::get('operation',$pending['operation_id']);$hit=false;$race=ar_status_race('operation',$op['id'],'executing','pending','cancelled',$hit);add_filter('query',$race,999);
try{mv_denied(fn()=>MoeVibe_Operations::review($op['id'],$op['data']['fingerprint'],true),'Approval refuses an operation cancelled after its pending read');}finally{remove_filter('query',$race,999);}
mv_expect($hit&&MoeVibe_Store::get('operation',$op['id'])['status']==='cancelled'&&get_post($id)->post_content==='Original text','Cancelled claim cannot revive or mutate content');
$c=mv_connection(null,'ask');$w=mv_call($c,'scaffold_code',array('kind'=>'plugin','slug'=>'race-'.substr(MoeVibe_Store::id(),0,8),'name'=>'Synthetic race'),true)['result'];$wid=$w['data']['workspace_id'];
$pending=mv_call($c,'patch_code_workspace',array('workspace_id'=>$wid,'revision'=>$w['revision'],'changes'=>array(array('op'=>'add','path'=>'note.txt','content'=>'Synthetic pending edit'))));
$hit=false;$race=ar_status_race('operation',$pending['operation_id'],'cancelled','pending','executing',$hit);add_filter('query',$race,999);
try{MoeVibe_Store::lock(fn()=>MoeVibe_Development::transition($c,$wid,$w['revision']),'workspace:'.$wid);}finally{remove_filter('query',$race,999);}
$op=MoeVibe_Store::get('operation',$pending['operation_id']);
mv_expect($hit&&$op['status']==='executing'&&isset($op['data']['sealed'])&&MoeVibe_Store::get('workspace',$wid)['status']==='trashed','Workspace trash does not overwrite an operation claimed after its pending scan');

// Per-item transactions preserve successful steps, but the aggregate is partial.
$c=mv_connection();$ids=array(ar_post($c['subject_id']),ar_post($c['subject_id']));
$a=array('ids'=>$ids,'find'=>'Original','replace'=>'Changed');$a['revision']=mv_call($c,'preview_migration',$a)['revision'];$a['request_id']='partial-'.MoeVibe_Store::id();
$reject=fn($empty,$postarr)=>(int)($postarr['ID']??0)===$ids[1]?true:$empty;
add_filter('wp_insert_post_empty_content',$reject,10,2);
try{$r=mv_call($c,'apply_migration',$a,true);}finally{remove_filter('wp_insert_post_empty_content',$reject,10);}
mv_expect($r['status']==='partial'&&$r['executed']&&$r['result']['complete']===false,'Partial migration is never reported as successful completion');
mv_expect(array_column($r['result']['items'],'status')===array('succeeded','unknown'),'Partial receipt retains each item outcome');
mv_expect(get_post($ids[0])->post_content==='Changed text'&&get_post($ids[1])->post_content==='Original text','Successful migration item remains while rejected item is unchanged');
mv_expect(mv_call($c,'apply_migration',$a)['status']==='partial'&&get_post($ids[1])->post_content==='Original text','Reusing partial request ID only reads its receipt');
mv_expect(MoeVibe_Operation_Result::status(array('built'=>false))==='failed'&&MoeVibe_Operation_Result::status(array('data'=>array('deployment_accepted'=>false)))==='failed','Build and deployment failures share the outcome contract');

// Expired exports are collected; retained drafts and recovery data are not.
$c=mv_connection();$expired=MoeVibe_Store::id();$live=MoeVibe_Store::id();$retained=MoeVibe_Store::id();
foreach(array($expired=>time()-3*DAY_IN_SECONDS,$live=>time()+DAY_IN_SECONDS)as $key=>$expiry){MoeVibe_Store::put('code-package',$key,array('synthetic'=>true),array('connection_id'=>$c['id'],'expires_at'=>$expiry));}
MoeVibe_Store::put('workspace',$retained,array('synthetic'=>true),array('connection_id'=>$c['id'],'expires_at'=>time()-DAY_IN_SECONDS));
$package=MoeVibe_Store::id();$manifest=array('package_id'=>$package,'bytes'=>8);
MoeVibe_Artifacts::put('package',$package,array('manifest'=>$manifest),array('connection_id'=>$c['id'],'expires_at'=>time()+100),array('status'=>'package','manifest'=>$manifest,'bytes'=>base64_encode('fixture')));
MoeVibe_Store::update('package',$package,array('expires_at'=>time()-10));
$backup=MoeVibe_Store::id();moevibe_recovery_save($backup,array('status'=>'backup','manifest'=>array('package_id'=>$backup)));
MoeVibe_Store::put('package',$backup,array(),array('connection_id'=>$c['id'],'expires_at'=>time()-10));
MoeVibe_Store::cleanup();MoeVibe_Store::cleanup();
mv_expect(MoeVibe_Store::get('code-package',$expired)===null&&MoeVibe_Store::get('code-package',$live)!==null,'Cleanup expires exports and preserves active downloads');
mv_expect(MoeVibe_Store::get('workspace',$retained)!==null,'Cleanup does not remove retained owner drafts');
mv_expect(MoeVibe_Store::get('package',$package)===null&&!file_exists(MoeVibe_Recovery::directory().'/'.$package.'.sealed'),'Expired prepared package and its private file are collected together');
mv_expect(MoeVibe_Store::get('package',$backup)!==null&&file_exists(MoeVibe_Recovery::directory().'/'.$backup.'.sealed'),'A backup record is never deleted as an expiring package');
$quota=mv_connection();for($i=0;$i<100;$i++){MoeVibe_Store::put('code-package',MoeVibe_Store::id(),array('synthetic'=>true),array('connection_id'=>$quota['id'],'expires_at'=>time()+60));}
mv_denied(fn()=>MoeVibe_Artifacts::put('code-package',MoeVibe_Store::id(),array('synthetic'=>true),array('connection_id'=>$quota['id'],'expires_at'=>time()+60)),'Per-connection artifact count is bounded');
$saved_limits=get_option('moevibe_capacity_v1',array());update_option('moevibe_capacity_v1',array('artifact_connection_bytes'=>16777216,'artifact_site_bytes'=>33554432),false);
try{mv_denied(fn()=>MoeVibe_Artifacts::put('package',MoeVibe_Store::id(),array('manifest'=>array('bytes'=>16777216)),array('connection_id'=>$c['id'],'expires_at'=>time()+60)),'Artifact bytes are bounded before private file creation');}
finally{update_option('moevibe_capacity_v1',$saved_limits,false);}

// Signed synthetic runner response exercises the actual PHP build receipt and
// lock boundaries, not actual container compilation or isolation.
$saved_runner=get_option('moevibe_runner_v1',null);$key=str_repeat('synthetic-review-key-',3);
update_option('moevibe_runner_v1',MoeVibe_Store::seal(array('url'=>'https://runner.invalid','key'=>$key)),false);
try{
    $c=mv_connection();$w=mv_call($c,'scaffold_code',array('kind'=>'plugin','slug'=>'review-'.substr(MoeVibe_Store::id(),0,8),'name'=>'Synthetic review'))['result'];
    $wid=$w['data']['workspace_id'];
    $w=mv_call($c,'patch_code_workspace',array('workspace_id'=>$wid,'revision'=>$w['revision'],'changes'=>array(array('op'=>'add','path'=>'entry.ts','content'=>'const value: number = "invalid";'))))['result'];
    $args=array('workspace_id'=>$wid,'revision'=>$w['revision'],'entry'=>'entry.ts','output'=>'bundle.js','request_id'=>'build-'.MoeVibe_Store::id());
    $policy_free=false;$workspace_locked=false;$replayed=false;$revoke=false;$calls=0;
    $transport=function($pre,$options,$url)use($key,$c,$wid,&$args,&$policy_free,&$workspace_locked,&$replayed,&$revoke,&$calls){
        if($url!=='https://runner.invalid/v1/build'){return $pre;}$calls++;
        $db=ar_db();$base=$GLOBALS['wpdb']->prefix.DB_NAME;
        $policy='moevibe_'.substr(hash('sha256',$base),0,40);$workspace='moevibe_'.substr(hash('sha256',$base.':workspace:'.$wid),0,40);
        $policy_free=(int)$db->query("SELECT GET_LOCK('$policy',0)")->fetch_row()[0]===1;
        if($policy_free){$db->query("SELECT RELEASE_LOCK('$policy')");}
        $workspace_locked=(int)$db->query("SELECT GET_LOCK('$workspace',0)")->fetch_row()[0]===0;
        $replayed=MoeVibe_Operations::call($c,'build_code',$args)['status']==='executing';
        if($revoke){$statement=$db->prepare("UPDATE `{$GLOBALS['wpdb']->prefix}moevibe_records` SET status='revoked' WHERE id=?");$statement->bind_param('s',$c['id']);$statement->execute();}
        $db->close();$request=json_decode($options['body'],true);
        $body=wp_json_encode(array('protocol'=>'moevibe-runner/1','nonce'=>$request['nonce'],'timestamp'=>time(),'package_digest'=>$request['payload']['package_digest'],'isolation'=>'container-no-network-synthetic-db','passed'=>false,'diagnostics'=>array(array('path'=>'entry.ts','line'=>1,'code'=>2322,'message'=>'Synthetic type error'))));
        return array('response'=>array('code'=>200),'headers'=>array('x-moevibe-signature'=>hash_hmac('sha256',$body,$key)),'body'=>$body);
    };
    add_filter('pre_http_request',$transport,999,3);
    try{
        $r=mv_call($c,'build_code',$args);
        mv_expect($r['status']==='failed'&&$r['result']['built']===false,'Signed runner build failure produces a failed operation receipt');
        mv_expect($policy_free&&$workspace_locked,'Runner wait releases the policy lock while protecting its workspace');
        mv_expect($replayed&&$calls===1,'Executing claim is durable and duplicate build intent cannot run twice');
        $bad=mv_call($c,'scaffold_code',array('kind'=>'plugin','slug'=>'invalid-'.substr(MoeVibe_Store::id(),0,8),'name'=>'Synthetic invalid workspace'))['result'];
        $bad=mv_call($c,'patch_code_workspace',array('workspace_id'=>$bad['data']['workspace_id'],'revision'=>$bad['revision'],'changes'=>array(array('op'=>'add','path'=>'bad.js','content'=>'export const = ;'))))['result'];
        $step=array('tool'=>'validate_code','arguments_json'=>wp_json_encode(array('workspace_id'=>$bad['data']['workspace_id'],'revision'=>$bad['revision'])));
        $job=mv_call($c,'create_batch',array('steps'=>array($step)),true)['result']['data']['job_id'];
        MoeVibe_Jobs::tick($job);$job_result=mv_call($c,'read_job',array('job_id'=>$job))['data'];
        mv_expect($job_result['status']==='stopped'&&$job_result['steps'][0]['status']==='failed','Queued validation failure stops the job with the same domain outcome');
        $revoke=true;$args['request_id']='revoked-build-'.MoeVibe_Store::id();$r=MoeVibe_Operations::call($c,'build_code',$args);
        mv_expect($r['status']==='unknown','Revocation from another DB connection is rechecked after runner I/O');
        mv_expect(!isset(MoeVibe_Development::workspace($c,$wid)['files']['bundle.js']),'Revoked build never applies generated workspace files');
    }finally{remove_filter('pre_http_request',$transport,999);}
}finally{if($saved_runner===null){delete_option('moevibe_runner_v1');}else{update_option('moevibe_runner_v1',$saved_runner,false);}}
echo wp_json_encode(array('checks'=>$checks,'passed'=>count($checks),'production_touched'=>false,'container_execution_tested'=>false,'scope'=>'Native core writes and two-connection interleaving; runner transport is a signed synthetic response.'));
