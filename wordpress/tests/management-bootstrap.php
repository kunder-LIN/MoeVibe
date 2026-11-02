<?php
// Synthetic native WordPress tests. CLI-only, never packaged, never a live-site endpoint.
if(PHP_SAPI!=='cli'){exit;}
$fixture=json_decode(file_get_contents(getenv('MOEVIBE_NATIVE_STATE')),true,64,JSON_THROW_ON_ERROR);
$_SERVER['HTTPS']='on';$_SERVER['HTTP_HOST']=parse_url($fixture['url'],PHP_URL_HOST).':'.parse_url($fixture['url'],PHP_URL_PORT);
require $fixture['wp'].'/wp-load.php';wp_set_current_user(1);
$checks=array();
function mv_expect($ok,$name){global $checks;if(!$ok){throw new RuntimeException('FAIL: '.$name);}$checks[]=$name;}
function mv_denied($callback,$name){$denied=false;try{$callback();}catch(Throwable $e){$denied=true;}mv_expect($denied,$name);}
function mv_connection($scopes=null,$mode='full'){
    $id=MoeVibe_Store::id();$uid=wp_insert_user(array('user_login'=>'moevibe_test_'.str_replace('-','',$id),'user_pass'=>wp_generate_password(64),'role'=>MoeArt_Site_Bridge::ROLE));
    if(is_wp_error($uid)){throw new RuntimeException('Synthetic user creation failed.');}update_user_meta($uid,'moevibe_internal_account','1');
    $scopes=$scopes??MoeVibe_Registry::grantable(1);$data=array('client_id'=>'synthetic-management-tests','label'=>'Synthetic management tests','scopes'=>$scopes,'max_scopes'=>$scopes,'mode'=>$mode,'policy_revision'=>1,'permission_snapshot'=>MoeVibe_Registry::snapshot($scopes),'data_limits'=>array('post_types'=>array('post','page'),'personal_fields'=>array('email','first_name','last_name','url'),'source_targets'=>array('plugin:synthetic-source')));
    $r=MoeVibe_Store::put('connection',$id,$data,array('owner_id'=>1,'subject_id'=>$uid,'expires_at'=>time()+3600));$r['token_scopes']=$scopes;$r['token_expires']=time()+900;return $r;
}
function mv_call($c,$tool,$a=array(),$approve=false){
    if(!MoeVibe_Registry::readonly($tool)){$a['request_id']=$a['request_id']??'fixture-'.MoeVibe_Store::id();}
    $r=MoeVibe_Operations::call($c,$tool,$a);
    if($approve&&($r['status']??'')==='pending'){$op=MoeVibe_Store::get('operation',$r['operation_id']);MoeVibe_Operations::review($op['id'],$op['data']['fingerprint'],true);$r=MoeVibe_Operations::receipt(MoeVibe_Store::get('operation',$op['id']));}
    if(($r['status']??'')==='unknown'){$op=MoeVibe_Store::get('operation',$r['operation_id']);throw new RuntimeException('Unexpected unknown result: '.$tool.' '.wp_json_encode($op['data']['diagnostic']??array()));}
    return $r;
}
