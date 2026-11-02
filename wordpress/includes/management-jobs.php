<?php
if (!defined('ABSPATH')) { exit; }

final class MoeVibe_Jobs {
    public static function boot() { add_action('moevibe_job_tick',array(__CLASS__,'tick')); }
    public static function available($scope) { return $scope!=='sites:coordinate'&&!is_multisite(); }
    public static function migration($c,$a) {
        if(!$a['ids']||$a['find']===''||$a['find']===$a['replace']){throw new InvalidArgumentException('Specify target IDs and a nonempty literal replacement.');}
        $ids=$a['ids'];sort($ids,SORT_NUMERIC);$items=array();
        foreach($ids as $id){
            $p=MoeVibe_Content::post($c,$id,'edit_post');
            if($p->post_password!==''||$p->post_status==='private'||!in_array(MoeVibe_Content::builder($p),array('classic','gutenberg'),true)){throw new RuntimeException('This migration supports unprotected core content only.');}
            MoeVibe_Management::scope($c,$p->post_status==='publish'?'content:write:published':'content:write:drafts');
            $count=0;$after=str_replace($a['find'],$a['replace'],$p->post_content,$count);$after=MoeVibe_Content::safe_content($after,$p);
            $items[]=array('id'=>$id,'before'=>MoeVibe_Content::model($p),'after_content'=>$after,'matches'=>$count);
        }
        return array('items'=>$items,'find'=>$a['find'],'replace'=>$a['replace'],'side_effects'=>'WordPress content save hooks run; file rollback does not reverse external effects.');
    }
    public static function batch($c,$a) {
        $steps=array();$seen=array();
        foreach($a['steps']as $i=>$step){
            $tool=$step['tool'];$action=MoeVibe_Management::action($tool);
            if(!$action||$action['read']||in_array($action['module'],array('MoeVibe_Jobs','MoeVibe_Packages','MoeVibe_Plugin_Archive','MoeVibe_Plugin_Update'),true)||in_array($tool,array('deploy_code','publish_theme_draft','rollback_code','preview_code','preview_theme_draft','build_code'),true)){throw new RuntimeException('This action requires its own operation rather than a nested batch.');}
            $args=json_decode($step['arguments_json'],true,32,JSON_THROW_ON_ERROR);
            if(!is_array($args)||array_is_list($args)){throw new InvalidArgumentException('Batch arguments must be a JSON object.');}
            $args['request_id']=$a['request_id'].':'.($i+1);MoeVibe_Management::validate($tool,$args);
            if(!MoeVibe_Registry::allows($c,$tool)){throw new RuntimeException('A child action is not granted.');}
            $before=MoeVibe_Management::prepare($c,$tool,$args);
            // Multiple operations against the same versioned object are ambiguous: the
            // second snapshot would be stale after the first. Refuse before any mutation.
            $key=$action['module'].':'.($args['id']??$args['workspace_id']??$args['menu_id']??$args['hook']??$args['slug']??'singleton');
            if(isset($seen[$key])){throw new InvalidArgumentException('A batch cannot contain overlapping targets.');}$seen[$key]=true;
            $steps[]=array('tool'=>$tool,'arguments'=>$args,'before'=>$before);
        }
        return array('steps'=>$steps,'count'=>count($steps),'execution'=>'Sequential; stops after first uncertain result. Never rolls back unrelated completed steps.');
    }
    private static function job($c,$id) {
        $r=MoeVibe_Store::get('job',$id);if(!$r||$r['connection_id']!==$c['id']){throw new RuntimeException('Job is unavailable for this connection.');}return $r;
    }
    public static function prepare($c,$tool,$a) {
        if($tool==='apply_migration'){return self::migration($c,$a);}
        if($tool==='create_batch'){return self::batch($c,$a);}
        if($tool==='cancel_job'){$r=self::job($c,$a['job_id']);if($r['status']!=='queued'){throw new RuntimeException('Only a queued job can be cancelled; completed or uncertain writes are never replayed.');}return self::model($r);}
        throw new InvalidArgumentException('Unknown job action.');
    }
    private static function model($r) {
        return array('job_id'=>$r['id'],'status'=>$r['status'],'steps'=>array_map(fn($v)=>array_diff_key($v,array('result_sealed'=>true)),$r['data']['receipts']??array()),'expires_at'=>$r['data']['deadline']??null,'message'=>'Queued work needs WordPress cron. Running work is never resumed after a crash; inspect its receipts before proposing a new change.');
    }
    public static function tick($id) {
        if(!is_string($id)||!preg_match('/^[a-zA-Z0-9_-]{8,96}$/D',$id)){return;}
        $r=MoeVibe_Store::lock(function()use($id){
            $r=MoeVibe_Store::get('job',$id);if(!$r||$r['status']!=='queued'){return;}
            // Persist once before running any hook. A crash leaves 'running'; no retry
            // tick may enter this loop again, including cron duplicate deliveries.
            // Cancellation uses a separate execution lock. Only one claimant may
            // change queued, even if it changed after the read above.
            if(!MoeVibe_Store::transition('job',$id,'queued',array('status'=>'running'))){return;}
            return $r;
        });
        if(!$r){return;}
            $data=$r['data'];$payload=MoeVibe_Store::open($data['sealed']);$receipts=array();$finished=true;
            foreach($payload['steps']as $index=>$step){
                $c=MoeVibe_Store::connection($r['connection_id']);
                if(!MoeVibe_Store::ready()||!$c||time()>=$data['deadline']||($c['data']['policy_revision']??1)!==$payload['policy_revision']){$finished=false;break;}
                $c['token_scopes']=$payload['token_scopes'];$c['token_expires']=$data['deadline'];
                if(!MoeVibe_Registry::allows($c,$step['tool'])){$finished=false;break;}
                try{
                    $now=MoeVibe_Management::prepare($c,$step['tool'],$step['arguments']);
                    if(!hash_equals(MoeVibe_Management::revision($now),MoeVibe_Management::revision($step['before']))){throw new RuntimeException('Conflict.');}
                }catch(Throwable $e){$receipts[$index]=array('tool'=>$step['tool'],'status'=>'blocked');$finished=false;break;}
                $receipts[$index]=array('tool'=>$step['tool'],'status'=>'executing');$data['receipts']=$receipts;MoeVibe_Store::update('job',$id,array('data'=>$data));
                try{
                    $result=MoeVibe_Operations::run_locked($step['tool'],$step['arguments'],function()use($c,$step){
                        $current=MoeVibe_Operations::assert_current($c,$step['tool']);
                        return MoeVibe_Management::run($current,$step['tool'],$step['arguments'],$step['before']);
                    });
                    $receipts[$index]['status']=MoeVibe_Operation_Result::status($result);
                    $receipts[$index]['result_sealed']=MoeVibe_Store::seal($result);
                    if($receipts[$index]['status']!=='succeeded'){$finished=false;}
                }
                catch(Throwable $e){$receipts[$index]['status']='unknown';$finished=false;}
                $data['receipts']=$receipts;MoeVibe_Store::update('job',$id,array('data'=>$data));if(!$finished){break;}
            }
            $data['receipts']=$receipts;unset($data['sealed']);MoeVibe_Store::update('job',$id,array('status'=>$finished?'succeeded':'stopped','data'=>$data));
            MoeVibe_Store::audit($finished?'job.succeeded':'job.stopped',$r['connection_id'],$id);
    }
    public static function run($c,$tool,$a) {
        if($tool==='read_report'){
            if($a['report']==='content-counts'){
                MoeVibe_Management::scope($c,'content:read:public');$counts=array();foreach(MoeVibe_Content::types($c)as $type){$q=new WP_Query(array('post_type'=>$type,'post_status'=>'publish','has_password'=>false,'posts_per_page'=>1,'fields'=>'ids','author__in'=>$c['data']['data_limits']['authors']??array(),'post__in'=>$c['data']['data_limits']['post_ids']??array()));$counts[$type]=(int)$q->found_posts;}return array('public_content'=>$counts,'personal_data'=>false);
            }
            if($a['report']==='media-counts'){
                MoeVibe_Management::scope($c,'media:read:library');$q=new WP_Query(array('post_type'=>'attachment','post_status'=>'inherit','posts_per_page'=>1,'fields'=>'ids','post__in'=>$c['data']['data_limits']['media_ids']??array()));return array('attachment_count'=>(int)$q->found_posts,'personal_data'=>false);
            }
            MoeVibe_Management::scope($c,'users:read');$allowed=$c['data']['data_limits']['user_ids']??array();$counts=array();$roles=wp_roles()->roles;foreach(array_keys($roles)as $role){if($role===MoeArt_Site_Bridge::ROLE){continue;}$q=new WP_User_Query(array('role'=>$role,'include'=>$allowed,'number'=>1,'count_total'=>true));$counts[$role]=(int)$q->get_total();}return array('roles'=>$counts,'personal_data'=>false);
        }
        if($tool==='preview_migration'){return MoeVibe_Management::versioned(self::migration($c,$a));}
        if($tool==='read_job'){return MoeVibe_Management::versioned(self::model(self::job($c,$a['job_id'])));}
        $state=self::prepare($c,$tool,$a);
        if($tool==='cancel_job'){
            if(!MoeVibe_Store::transition('job',$a['job_id'],'queued',array('status'=>'cancelled'))){throw new RuntimeException('Job already started or changed; cancellation was not applied.');}
            wp_clear_scheduled_hook('moevibe_job_tick',array($a['job_id']));return array('job_id'=>$a['job_id'],'status'=>'cancelled');
        }
        if($tool==='apply_migration'){
            $backup=MoeVibe_Backup::content($c,$a['ids']);$receipts=array();$complete=true;
            foreach($state['items']as $item){
                if(!$item['matches']){continue;}
                try{
                    MoeVibe_Mutation::posts(array($item['id']),function()use($c,$item){
                        MoeVibe_Operations::assert_current($c,'apply_migration');
                        $current=MoeVibe_Content::model(MoeVibe_Content::post($c,$item['id'],'edit_post'));
                        if(MoeVibe_Management::revision($current)!==MoeVibe_Management::revision($item['before'])){throw new RuntimeException('Migration target changed.');}
                        MoeVibe_Management::result(wp_update_post(wp_slash(array('ID'=>$item['id'],'post_content'=>$item['after_content'])),true));
                        clean_post_cache($item['id']);
                        if(get_post($item['id'])->post_content!==$item['after_content']){throw new RuntimeException('Migration readback mismatch.');}
                    });
                    $receipts[]=array('id'=>$item['id'],'status'=>'succeeded');
                }catch(Throwable $e){$receipts[]=array('id'=>$item['id'],'status'=>'unknown');$complete=false;break;}
            }
            return array('complete'=>$complete,'backup_id'=>$backup,'items'=>$receipts,'retry'=>false);
        }
        if($tool==='create_batch'){
            $id=MoeVibe_Store::id();$deadline=min(time()+600,$c['token_expires']??time());
            if($deadline<=time()+10){throw new RuntimeException('Insufficient authorization lifetime to queue this job.');}
            $payload=array('steps'=>$state['steps'],'policy_revision'=>$c['data']['policy_revision']??1,'token_scopes'=>$c['token_scopes']);
            $r=MoeVibe_Store::put('job',$id,array('receipts'=>array(),'deadline'=>$deadline,'sealed'=>MoeVibe_Store::seal($payload)),array('status'=>'queued','connection_id'=>$c['id'],'owner_id'=>$c['owner_id']));
            $scheduled=wp_schedule_single_event(time()+10,'moevibe_job_tick',array($id),true);
            if(is_wp_error($scheduled)||!$scheduled){MoeVibe_Store::transition('job',$id,'queued',array('status'=>'stopped'));throw new RuntimeException('Queue scheduling failed; inspect the job before any new request.');}
            return MoeVibe_Management::versioned(self::model($r));
        }
        throw new InvalidArgumentException('Unknown job action.');
    }
}
