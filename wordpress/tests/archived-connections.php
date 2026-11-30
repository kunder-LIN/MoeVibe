<?php
// Synthetic data for the native HTTPS admin form tests.
require __DIR__.'/management-bootstrap.php';

if(($argv[1]??'')==='prepare'){
    $source=mv_connection();
    $workspace=mv_call($source,'scaffold_code',array('kind'=>'plugin','slug'=>'retained-archive-draft','name'=>'Retained draft'))['result']['data']['workspace_id'];
    $draft=wp_insert_post(array('post_status'=>'draft','post_title'=>'Retained archive draft','post_author'=>$source['subject_id']));
    $pending=MoeVibe_Store::put('operation',MoeVibe_Store::id(),array('test'=>'pending'),array('status'=>'pending','owner_id'=>1,'connection_id'=>$source['id']));
    MoeVibe_Store::update('connection',$source['id'],array('expires_at'=>time()-10));
    MoeVibe_Store::archive_connection($source['id'],1);
    $ids=array($source['id']);
    $data=$source['data'];
    for($i=1;$i<17;$i++){
        $data['owner_label']='Archived fixture '.$i;
        $row=MoeVibe_Store::put('connection',MoeVibe_Store::id(),$data,array('status'=>'revoked','owner_id'=>1,'subject_id'=>$source['subject_id']));
        MoeVibe_Store::archive_connection($row['id'],1);
        $ids[]=$row['id'];
    }
    $active=mv_connection(array('read'));
    $inactive=MoeVibe_Store::put('connection',MoeVibe_Store::id(),$data,array('status'=>'revoked','owner_id'=>1,'subject_id'=>$source['subject_id']));
    $owner=wp_insert_user(array('user_login'=>'archive-fixture-owner','user_pass'=>wp_generate_password(48),'role'=>'administrator'));
    if(is_wp_error($owner)){throw new RuntimeException('Second owner fixture unavailable.');}
    $foreign=MoeVibe_Store::put('connection',MoeVibe_Store::id(),$data,array('status'=>'revoked','owner_id'=>$owner,'subject_id'=>$source['subject_id']));
    MoeVibe_Store::archive_connection($foreign['id'],$owner);

    // A failure at the second row must roll back both deletion and the first audit entry.
    $rows=MoeVibe_Store::archived_removal_selection(1,'selected',array_slice($ids,0,2));
    $review=wp_create_nonce(MoeVibe_Store::archived_removal_action('selected',$rows));
    $deletes=0;
    $interrupt=function($sql)use(&$deletes){
        if(str_starts_with($sql,'DELETE FROM')&&str_contains($sql,"kind='connection'")&&++$deletes===2){return $sql.' AND 1=0';}
        return $sql;
    };
    add_filter('query',$interrupt);
    try{mv_denied(fn()=>MoeVibe_Store::delete_archived_connections(1,'selected',array_slice($ids,0,2),$review),'A partial batch cannot commit');}
    finally{remove_filter('query',$interrupt);}
    mv_expect($deletes===2&&count(MoeVibe_Store::archived_removal_selection(1,'all',array()))===17,'A mid-batch error preserves all 17 grants');
    mv_expect(!in_array('connection.deleted',array_column(array_column(MoeVibe_Store::find('audit',array('connection_id'=>$rows[0]['id'])),'data'),'action'),true),'A failed batch rolls back its audit entry');
    echo wp_json_encode(array('ids'=>$ids,'active'=>$active['id'],'inactive'=>$inactive['id'],'foreign'=>$foreign['id'],'workspace'=>$workspace,'draft'=>$draft,
        'subject'=>$source['subject_id'],'pending'=>$pending['id'],'checks'=>$checks));
    exit;
}

$f=json_decode(stream_get_contents(STDIN),true,32,JSON_THROW_ON_ERROR);
foreach($f['ids'] as $id){
    if(MoeVibe_Store::get('connection',$id)!==null||MoeVibe_Store::connection($id)!==null){throw new RuntimeException('Deleted grant is still available.');}
    $events=array_column(array_column(MoeVibe_Store::find('audit',array('connection_id'=>$id)),'data'),'action');
    if(!in_array('connection.archived',$events,true)||count(array_keys($events,'connection.deleted',true))!==1){throw new RuntimeException('Missing or duplicate audit entry.');}
}
mv_expect(true,'Every confirmed grant is gone with its archive history and exactly one deletion event');
mv_expect(MoeVibe_Store::connection($f['active'])!==null&&MoeVibe_Store::get('connection',$f['inactive'])!==null
    &&MoeVibe_Store::get('connection',$f['foreign'])!==null,'Active, unarchived and other-owner grants survive');
mv_expect(get_post_status($f['draft'])==='draft'&&get_user_by('id',$f['subject'])!==false,'Content draft and service account survive');
$operation=MoeVibe_Store::get('operation',$f['pending']);
mv_expect($operation['status']==='cancelled'&&$operation['data']===array(),'Deletion cancels pending operations for an expired grant');
$wid=$f['workspace'];$c=array('id'=>$f['ids'][0]);
foreach(array('workspace_trash'=>'trashed','workspace_restore'=>'active') as $command=>$state){
    $_POST['revision']=MoeVibe_Management::revision(MoeVibe_Development::model(MoeVibe_Development::workspace($c,$wid,true)));
    MoeVibe_Development_UI::control($command,$wid);
    mv_expect(MoeVibe_Store::get('workspace',$wid)['status']===$state,'The owner can use '.$command.' after grant deletion');
}
wp_set_current_user((int)MoeVibe_Store::get('connection',$f['foreign'])['owner_id']);
mv_denied(fn()=>MoeVibe_Development_UI::control('workspace_trash',$wid),'Another administrator cannot operate the retained workspace');
echo wp_json_encode(array('checks'=>$checks));
