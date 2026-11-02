<?php
if (!defined('ABSPATH')) { exit; }

/** Encrypted source workspaces. No candidate source is included or evaluated. */
final class MoeVibe_Development {
    public static function available($scope) { return !is_multisite(); }
    public static function action_available($tool) {
        if(in_array($tool,array('deploy_code','publish_theme_draft','rollback_code'),true)){
            if((defined('DISALLOW_FILE_MODS')&&DISALLOW_FILE_MODS)||(defined('DISALLOW_FILE_EDIT')&&DISALLOW_FILE_EDIT)){return false;}
            try{MoeVibe_Recovery::ready();}catch(Throwable $e){return false;}
        }
        if(in_array($tool,array('build_code','preview_code','preview_theme_draft','deploy_code','publish_theme_draft'),true)){return MoeVibe_Runner::status()['configured'];}
        return true;
    }
    public static function record($kind,$c,$id) {
        $r=MoeVibe_Store::get($kind,$id);
        if(!$r||$r['connection_id']!==$c['id']||$r['status']==='cancelled'){throw new RuntimeException('Development record unavailable for this connection.');}
        return $r;
    }
    public static function workspace($c,$id,$include_trashed=false) {
        $r=self::record('workspace',$c,$id);$w=MoeVibe_Store::open($r['data']['sealed']);
        if(!in_array($r['status'],$include_trashed?array('active','trashed'):array('active'),true)){throw new RuntimeException('Workspace is in the trash. Restore it and run fresh checks before editing or deploying.');}
        if(!$w['new']&&!in_array($w['target'],$c['data']['data_limits']['source_targets']??array(),true)){throw new RuntimeException('Workspace source is outside the current connection range.');}
        $w['state']=$r['status'];return $w;
    }
    private static function save($c,$w,$new=false) {
        self::check_files($w['files']);$data=array('sealed'=>MoeVibe_Store::seal($w),'target'=>$w['target'],'digest'=>self::digest($w));
        if($new){MoeVibe_Store::put('workspace',$w['id'],$data,array('connection_id'=>$c['id'],'owner_id'=>$c['owner_id'],'subject_id'=>$c['subject_id']));}
        else{MoeVibe_Store::update('workspace',$w['id'],array('data'=>$data,'status'=>$w['state']??'active'));}return self::model($w);
    }
    public static function digest($w) { return MoeVibe_Management::revision(array('target'=>$w['target'],'baseline'=>$w['baseline'],'files'=>MoeVibe_Source::hashes($w['files']),'new'=>$w['new'],'vendor'=>$w['vendor'])); }
    public static function model($w) {
        $diff=array();$hashes=MoeVibe_Source::hashes($w['files']);$names=array_values(array_unique(array_merge(array_keys($w['baseline']),array_keys($hashes))));sort($names);
        foreach($names as $name){$before=$w['baseline'][$name]??null;$after=$hashes[$name]??null;if($before!==$after){$diff[]=array('path'=>$name,'operation'=>$before===null?'add':($after===null?'delete':'replace'),'before_sha256'=>$before,'after_sha256'=>$after);}}
        return array('workspace_id'=>$w['id'],'target'=>$w['target'],'status'=>$w['state']??'active','generation'=>(int)($w['generation']??0),'new_package'=>$w['new'],'vendor_patch'=>$w['vendor'],'package_digest'=>self::digest($w),'files'=>$hashes,'changes'=>$diff,'executed'=>false,'build'=>isset($w['build'])?array('recipe'=>$w['build']['recipe'],'entry'=>$w['build']['entry'],'output'=>$w['build']['output'],'compiler'=>$w['build']['compiler'],'current'=>self::built($w)):null);
    }
    public static function transition($c,$id,$revision,$restore=false) {
        // Caller holds the workspace lock shared by edits, deployment and owner controls.
        $w=self::workspace($c,$id,true);$expected=$restore?'trashed':'active';
        if(($w['state']??'active')!==$expected||!hash_equals(MoeVibe_Management::revision(self::model($w)),$revision)){throw new RuntimeException('Workspace changed. Reload it before changing its status.');}
        $w['state']=$restore?'active':'trashed';$w['generation']=(int)($w['generation']??0)+1;unset($w['build']);
        $model=self::save($c,$w);
        // Generation binding already makes every older validation/preview unusable,
        // even if cancellation is interrupted or an isolated job finishes later.
        global $wpdb;
        $rows=$wpdb->get_results($wpdb->prepare("SELECT id,data FROM %i WHERE kind='operation' AND status='pending' AND connection_id=%s",MoeVibe_Store::table(),$c['id']),ARRAY_A);
        foreach($rows as $row){$data=json_decode($row['data'],true);if(empty($data['sealed'])){continue;}$payload=MoeVibe_Store::open($data['sealed']);$args=$payload['arguments']??array();
            if(($args['workspace_id']??$args['draft_id']??'')!==$id){continue;}
            MoeVibe_Store::transition('operation',$row['id'],'pending',array('status'=>'cancelled','data'=>array_diff_key($data,array('sealed'=>true))));
        }
        MoeVibe_Store::audit($restore?'workspace.restored':'workspace.trashed',$c['id'],$id);
        return MoeVibe_Management::versioned($model);
    }
    public static function package_current($manifest) {
        $r=MoeVibe_Store::get('workspace',$manifest['workspace_id']??'');if(!$r||$r['status']!=='active'){return false;}
        $w=MoeVibe_Store::open($r['data']['sealed']);return (int)($manifest['generation']??0)===(int)($w['generation']??0);
    }
    public static function check_files($files) {
        if(!$files||count($files)>MoeVibe_Source::MAX_FILES){throw new InvalidArgumentException('Workspace must contain 1 to 300 text files.');}
        $size=0;$case=array();foreach($files as $path=>$text){MoeVibe_Source::path($path);MoeVibe_Source::content($text);$size+=strlen($text);$fold=strtolower($path);if(isset($case[$fold])){throw new InvalidArgumentException('Case-insensitive filename collision.');}$case[$fold]=true;}
        if($size>MoeVibe_Limits::get('workspace_bytes')){throw new InvalidArgumentException('Workspace exceeds the configured capacity.');}
    }
    private static function create($c,$target,$files,$new=false,$vendor=false) {
        self::check_files($files);return array('id'=>MoeVibe_Store::id(),'target'=>$target,'new'=>$new,'vendor'=>$vendor,'baseline'=>$new?array():MoeVibe_Source::hashes($files),'original'=>$new?array():$files,'files'=>$files);
    }
    private static function changes($w,$changes) {
        $files=$w['files'];$touched=array();
        foreach($changes as $change){
            $path=MoeVibe_Source::path($change['path']);$op=$change['op'];$key=strtolower($path);
            if(isset($touched[$key])){throw new InvalidArgumentException('Each path may be changed only once in a proposal.');}$touched[$key]=true;
            if($op==='add'){if(array_key_exists($path,$files)||isset($change['before_sha256'])||isset($change['to'])||!isset($change['content'])){throw new InvalidArgumentException('Add requires a new path and content only.');}}
            else{if(!array_key_exists($path,$files)||empty($change['before_sha256'])||!hash_equals(hash('sha256',$files[$path]),$change['before_sha256'])){throw new RuntimeException('Patch base hash conflict.');}}
            if(in_array($op,array('add','replace'),true)){
                if(!isset($change['content'])||isset($change['to'])){throw new InvalidArgumentException('Replacement requires content and no destination.');}$files[$path]=MoeVibe_Source::content($change['content']);
            }elseif($op==='delete'){
                if(isset($change['content'])||isset($change['to'])){throw new InvalidArgumentException('Delete cannot contain source or destination.');}unset($files[$path]);
            }elseif($op==='move'){
                if(empty($change['to'])||isset($change['content'])){throw new InvalidArgumentException('Move requires destination and preserves source bytes.');}$to=MoeVibe_Source::path($change['to']);
                if(array_key_exists($to,$files)||isset($touched[strtolower($to)])){throw new RuntimeException('Move destination already exists or overlaps another change.');}$touched[strtolower($to)]=true;$files[$to]=$files[$path];unset($files[$path]);
            }
        }
        self::check_files($files);ksort($files);$w['files']=$files;return $w;
    }
    private static function scaffold($c,$a) {
        if(!preg_match('/^[a-z][a-z0-9-]{2,70}$/D',$a['slug'])){throw new InvalidArgumentException('Slug must be 3 to 71 lowercase letters, digits or hyphens.');}
        $kind=$a['kind']==='plugin'?'plugin':'theme';$target=$kind.':'.$a['slug'];MoeVibe_Source::target($c,$target,true);
        $name=str_replace(array("\r","\n",'*/'),' ',sanitize_text_field($a['name']));
        if($kind==='plugin'){
            $files=array($a['slug'].'.php'=>"<?php\n/**\n * Plugin Name: ".$name."\n * Version: 0.1.0\n */\nif (!defined('ABSPATH')) { exit; }\n\n// Add your plugin hooks here.\n",'README.md'=>"# ".$name."\n\nGenerated in an unexecuted MoeVibe workspace.\n");
        }else{
            if(empty($a['parent'])||!preg_match('/^[a-zA-Z0-9_-]{1,80}$/D',$a['parent'])){throw new InvalidArgumentException('Child theme requires an installed parent slug.');}
            $theme=wp_get_theme($a['parent']);if(!$theme->exists()||$theme->parent()){throw new RuntimeException('Choose an installed parent theme.');}
            $files=array('style.css'=>"/*\nTheme Name: ".$name."\nTemplate: ".$a['parent']."\nVersion: 0.1.0\n*/\n",'functions.php'=>"<?php\nif (!defined('ABSPATH')) { exit; }\nadd_action('wp_enqueue_scripts', function () {\n    wp_enqueue_style('".$a['slug']."-parent', get_template_directory_uri() . '/style.css');\n    wp_enqueue_style('".$a['slug']."-child', get_stylesheet_uri(), array('".$a['slug']."-parent'));\n});\n");
        }
        return self::create($c,$target,$files,true);
    }
    private static function live($c,$w) {
        $target=MoeVibe_Source::target($c,$w['target'],$w['new']);
        $names=array_unique(array_merge(array_keys($w['baseline']),array_keys($w['files'])));
        $actual=MoeVibe_Source::inspect($target['root'],$names);
        foreach($names as $path){if(($actual[$path]??null)!==($w['baseline'][$path]??null)){throw new RuntimeException('Live source has changed since this workspace was created. Pull a new workspace and rebase.');}}
        return $target;
    }
    private static function evidence($c,$w,$kind,$id) {
        $r=self::record($kind,$c,$id);$data=MoeVibe_Store::open($r['data']['sealed']);
        if(!self::evidence_current($w,$kind,$r,$data)){throw new RuntimeException('Fresh passing evidence is required for this exact workspace digest and generation.');}return $data;
    }
    /** Shared by the deployment gate and owner-facing evidence badges. Does not imply deployability. */
    public static function evidence_current($w,$kind,$r,$data) {
        return in_array($kind,array('validation','preview'),true)
            && (int)($data['generation']??0)===(int)($w['generation']??0)
            && ($kind!=='preview'||($data['runner']??'')===MoeVibe_Runner::fingerprint())
            && $r['status']==='passed' && hash_equals($data['package_digest']??'',self::digest($w))
            && ($data['workspace_id']??'')===$w['id'] && (int)$r['created_at']>=time()-DAY_IN_SECONDS;
    }
    public static function prepare($c,$tool,$a) {
        if(in_array($tool,array('trash_code_workspace','restore_code_workspace'),true)){
            $w=self::workspace($c,$a['workspace_id'],true);$expected=$tool==='restore_code_workspace'?'trashed':'active';
            if($w['state']!==$expected){throw new RuntimeException('Workspace status does not match this operation.');}return self::model($w);
        }
        if(in_array($tool,array('create_code_workspace','prepare_vendor_patch'),true)){
            $files=MoeVibe_Source::files($c,$a['target'],$a['paths']??null);$state=array('target'=>$a['target'],'source_hashes'=>MoeVibe_Source::hashes($files));
            if($tool==='prepare_vendor_patch'){self::changes(self::create($c,$a['target'],$files,false,true),$a['changes']);}return $state;
        }
        if($tool==='scaffold_code'){$w=self::scaffold($c,$a);return array('target'=>$w['target'],'files'=>MoeVibe_Source::hashes($w['files']),'exists'=>false);}
        if($tool==='stage_snippet'){MoeVibe_Source::content($a['code']);return array('title'=>sanitize_text_field($a['title']),'language'=>$a['language'],'sha256'=>hash('sha256',$a['code']),'executes'=>false);}
        if($tool==='write_builder_content'){
            $p=MoeVibe_Content::post($c,$a['id'],'edit_post');if($p->post_status==='publish'){MoeVibe_Management::scope($c,'content:write:published');}
            if($a['adapter']!=='gutenberg'||!in_array(MoeVibe_Content::builder($p),array('classic','gutenberg'),true)||!has_blocks($a['content'])){throw new RuntimeException('Use the matching verified builder adapter.');}
            MoeVibe_Content::safe_content($a['content'],$p);return MoeVibe_Content::model($p);
        }
        if($tool==='write_theme_draft'){
            if(!preg_match('/^[a-zA-Z0-9-]{1,80}$/D',$a['slug'])){throw new InvalidArgumentException('Invalid template slug.');}
            $target='theme:'.$a['theme'];$files=MoeVibe_Source::files($c,$target);
            if(!empty($a['draft_id'])){$w=self::workspace($c,$a['draft_id']);if($w['target']!==$target||empty($a['revision'])){throw new RuntimeException('Draft target or revision mismatch.');}return self::model($w);}
            return array('target'=>$target,'source_hashes'=>MoeVibe_Source::hashes($files));
        }
        if($tool==='cancel_code_preview'){return array('preview_id'=>self::record('preview',$c,$a['preview_id'])['id']);}
        if($tool==='rollback_code'){
            $r=self::record('deployment',$c,$a['deployment_id']);$d=MoeVibe_Store::open($r['data']['sealed']);
            if($r['status']!=='deployed'){throw new RuntimeException('Only a completed deployment can be rolled back here.');}
            $target=MoeVibe_Source::target($c,$d['target'],false,!empty($d['new']));$current=MoeVibe_Source::inspect($target['root'],array_keys($d['after']));
            if($current!==$d['after']){throw new RuntimeException('Deployment files changed afterwards; automatic rollback would overwrite another change.');}return self::deployment_model($r,$d);
        }
        $id=$a['workspace_id']??$a['draft_id']??'';$w=self::workspace($c,$id);
        if($tool==='build_code'){
            MoeVibe_Runner::ready();$entry=MoeVibe_Source::path($a['entry']);$output=MoeVibe_Source::path($a['output']);
            if(!isset($w['files'][$entry])||!preg_match('/\.(ts|tsx|jsx|js)$/D',$entry)||!str_ends_with($output,'.js')||$entry===$output){throw new InvalidArgumentException('Build requires a workspace JS/JSX/TS/TSX entry and a distinct .js output.');}
        }
        if($tool==='patch_code_workspace'){self::changes($w,$a['changes']);}
        if(in_array($tool,array('deploy_code','publish_theme_draft'),true)){
            if(!self::model($w)['changes']){throw new InvalidArgumentException('Workspace has no changes to deploy.');}
            self::live($c,$w);self::evidence($c,$w,'validation',$a['validation_id']);self::evidence($c,$w,'preview',$a['preview_id']);
            MoeVibe_Recovery::ready();
        }
        if(in_array($tool,array('preview_code','preview_theme_draft'),true)){MoeVibe_Runner::ready();}
        return self::model($w);
    }
    public static function guard($c,$tool,$a,$state) {
        if(in_array($tool,array('deploy_code','publish_theme_draft'),true)){
            $w=self::workspace($c,$a['workspace_id']??$a['draft_id']);$diff=array();foreach(self::model($w)['changes']as $change){$path=$change['path'];$diff[]=array('path'=>$path,'before'=>$w['original'][$path]??null,'after'=>$w['files'][$path]??null);}
            return array('files'=>$diff,'new_package_is_not_activated'=>true,'runtime_trust'=>'Deployed PHP can access WordPress credentials and database. File rollback does not undo mail, transactions, or database effects.');
        }
        return null;
    }
    private static function built($w) {
        $b=$w['build']??array();return ($b['runner']??'')===MoeVibe_Runner::fingerprint()&&($b['created_at']??0)>time()-DAY_IN_SECONDS&&($b['package_digest']??'')===self::digest($w);
    }
    private static function syntax($w) {
        $files=$w['files'];$built=self::built($w);
        $checks=array();$passed=true;
        foreach($files as $path=>$text){
            $extension=strtolower(pathinfo($path,PATHINFO_EXTENSION));$status='passed';$message='UTF-8 source and path checks passed';
            try{
                if($extension==='php'){token_get_all($text,TOKEN_PARSE);$message='PHP '.PHP_VERSION.' parser passed; source was not executed';}
                elseif($extension==='json'){json_decode($text,true,64,JSON_THROW_ON_ERROR);$message='JSON parsed';}
                elseif(in_array($extension,array('js','mjs','cjs','jsx','ts','tsx'),true)){
                    if(in_array($extension,array('js','jsx','ts','tsx'),true)&&$built){$status='passed';$message='Fixed isolated TypeScript check and browser bundle match this exact workspace.';}
                    else{$result=MoeVibe_Runner::syntax($path,$text);$status=$result['status'];$message=$result['message'];}
                }
                elseif(in_array($extension,array('html','svg','xml'),true)&&preg_match('/<\?(?:php|=)/i',$text)){throw new RuntimeException('Executable PHP must use a .php path.');}
            }catch(Throwable $e){$status='failed';$message='Syntax or structure validation failed; no code was executed.';}
            if($status!=='passed'){$passed=false;}$checks[]=array('path'=>$path,'status'=>$status,'message'=>$message,'sha256'=>hash('sha256',$text));
        }
        return array('passed'=>$passed,'checks'=>$checks,'scope'=>'Syntax and source structure only; runtime verification uses an isolated preview.');
    }
    public static function deployment_model($r,$d) { return array('deployment_id'=>$r['id'],'target'=>$d['target'],'status'=>$r['status'],'package_digest'=>$d['package_digest'],'files'=>$d['after'],'recovery_id'=>$d['recovery_id'],'database_reverted'=>false,'health'=>$d['health']??null,'deployment_accepted'=>$d['deployment_accepted']??true); }
    private static function deploy($c,$w) {
        $target=self::live($c,$w);$model=self::model($w);$files=array();$old=array();$delete=array();$after=array();
        foreach($model['changes']as $change){$path=$change['path'];$old[$path]=$w['original'][$path]??null;$after[$path]=$change['after_sha256'];if(isset($w['files'][$path])){$files[$path]=$w['files'][$path];}else{$delete[]=$path;}}
        $baseline=MoeVibe_Deployment_Health::check();
        if(!$baseline['passed']){throw new RuntimeException('Pre-deployment health check failed. No source was written. Check HTTPS, loopback reachability and site health.');}
        self::live($c,$w); // Hooks and another owner can change files during the HTTP probes.
        $id=MoeVibe_Store::id();$recovery=MoeVibe_Recovery::stage($target,$old,$after,$id);
        $d=array('target'=>$w['target'],'package_digest'=>self::digest($w),'before'=>$old,'after'=>$after,'recovery_id'=>$recovery,'new'=>$w['new'],'vendor'=>$w['vendor'],'health'=>array('before'=>$baseline),'deployment_accepted'=>false);ksort($d['after']);
        MoeVibe_Store::put('deployment',$id,array('sealed'=>MoeVibe_Store::seal($d)),array('status'=>'deploying','connection_id'=>$c['id'],'owner_id'=>$c['owner_id']));
        try{
            MoeVibe_Source::write($target['root'],$files,$delete);MoeVibe_Recovery::finish($recovery,'deployed');
            wp_clean_plugins_cache(false);wp_clean_themes_cache(false);
            $d['health']['after']=MoeVibe_Deployment_Health::check();
            $exact=MoeVibe_Source::inspect($target['root'],array_keys($d['after']))===$d['after'];
            if(!$d['health']['after']['passed']||!$exact){
                $journal=moevibe_recovery_read($recovery);
                if($journal['status']!=='rolled-back'){moevibe_recovery_restore($recovery);}
                $d['health']['recovery']=MoeVibe_Deployment_Health::check();
                $state=$d['health']['recovery']['passed']?'rolled-back':'recovery-required';
            }else{$state='deployed';$d['deployment_accepted']=true;}
            MoeVibe_Store::update('deployment',$id,array('status'=>$state,'data'=>array('sealed'=>MoeVibe_Store::seal($d))));
        }catch(Throwable $e){MoeVibe_Store::update('deployment',$id,array('status'=>'recovery-required'));throw new RuntimeException('Deployment interrupted. Use the independent recovery receipt before another deployment.');}
        return MoeVibe_Management::versioned(self::deployment_model(self::record('deployment',$c,$id),$d));
    }
    private static function save_preview($id,$data) {
        MoeVibe_Store::update('preview',$id,array('status'=>$data['status'],'data'=>array('sealed'=>MoeVibe_Store::seal($data),'workspace_id'=>$data['workspace_id'])));
    }
    public static function refresh_preview($r,$cancel=false) {
        $d=MoeVibe_Store::open($r['data']['sealed']);
        if(!in_array($r['status'],array('submitting','queued','running','unknown'),true)){return $d;}
        if(($d['runner']??'')!==MoeVibe_Runner::fingerprint()){throw new RuntimeException('Runner configuration changed; the old preview cannot be reused.');}
        try{$job=MoeVibe_Runner::job($r['id'],$d['package_digest'],$cancel);$d=array_merge($d,$job);}
        catch(Throwable $e){$d['status']='unknown';$d['message']='Job could not be confirmed. Query this preview again; do not submit a replacement automatically.';}
        self::save_preview($r['id'],$d);return $d;
    }
    public static function run($c,$tool,$a) {
        if($tool==='list_code_workspaces'){
            global $wpdb;$page=MoeVibe_Management::page($a);$status=$a['status']??'active';
            $rows=$wpdb->get_results($wpdb->prepare("SELECT id FROM %i WHERE kind='workspace' AND connection_id=%s AND status=%s ORDER BY created_at DESC,id DESC LIMIT %d OFFSET %d",MoeVibe_Store::table(),$c['id'],$status,$page['number']+1,$page['offset']),ARRAY_A);
            $more=count($rows)>$page['number'];$items=array();foreach(array_slice($rows,0,$page['number'])as $row){try{$w=self::workspace($c,$row['id'],true);$items[]=MoeVibe_Management::versioned(self::model($w));}catch(RuntimeException $e){continue;}}
            return array('items'=>$items,'page'=>$a['page']??1,'has_more'=>$more);
        }
        if($tool==='read_code_diff'){
            $w=self::workspace($c,$a['workspace_id'],true);$file=MoeVibe_Source::path($a['file']);
            if(!array_key_exists($file,$w['original'])&&!array_key_exists($file,$w['files'])){throw new RuntimeException('File is not in this workspace.');}
            return array('workspace_id'=>$w['id'],'revision'=>MoeVibe_Management::revision(self::model($w)),'file'=>$file,'before'=>$w['original'][$file]??null,'after'=>$w['files'][$file]??null,'live_files_changed'=>false);
        }
        if(in_array($tool,array('trash_code_workspace','restore_code_workspace'),true)){return self::transition($c,$a['workspace_id'],$a['revision'],$tool==='restore_code_workspace');}
        if(in_array($tool,array('list_source','read_source','search_source'),true)){
            if($tool==='read_source'){
                $text=MoeVibe_Source::read($c,$a['target'],$a['file']);$lines=explode("\n",$text);$start=$a['offset']??0;$count=$a['lines']??100;
                return array('path'=>$a['file'],'sha256'=>hash('sha256',$text),'offset'=>$start,'total_lines'=>count($lines),'content'=>implode("\n",array_slice($lines,$start,$count)));
            }
            $all=MoeVibe_Source::inventory($c,$a['target']);$offset=(($a['page']??1)-1)*($a['per_page']??50);$selected=array_slice($all,$offset,$a['per_page']??50,true);
            if($tool==='list_source'){return array('target'=>$a['target'],'files'=>array_map(fn($v)=>$v['sha256'],$selected),'metadata'=>$selected,'total'=>count($all),'has_more'=>$offset+count($selected)<count($all),'filtered'=>true,'limits'=>array('workspace_files'=>MoeVibe_Source::MAX_FILES,'total_bytes'=>MoeVibe_Limits::get('workspace_bytes')));}
            $files=array();$excluded=array();foreach($selected as $path=>$info){try{$files[$path]=MoeVibe_Source::read($c,$a['target'],$path);}catch(RuntimeException|InvalidArgumentException $e){$excluded[]=$path;}}
            if($a['text']===''){throw new InvalidArgumentException('Search text cannot be empty.');}$matches=array();$truncated=false;
            foreach($files as $path=>$text){foreach(explode("\n",$text)as $line=>$value){$match=!empty($a['case_sensitive'])?str_contains($value,$a['text']):stripos($value,$a['text'])!==false;if($match){if(count($matches)>=100){$truncated=true;break 2;}$matches[]=array('path'=>$path,'line'=>$line+1,'text'=>mb_substr($value,0,1000));}}}return array('matches'=>$matches,'truncated'=>$truncated,'excluded_files'=>$excluded,'has_more_files'=>$offset+count($selected)<count($all));
        }
        if($tool==='read_code_workspace'){
            $w=self::workspace($c,$a['workspace_id'],true);$out=MoeVibe_Management::versioned(self::model($w));if(isset($a['file'])){MoeVibe_Source::path($a['file']);if(!isset($w['files'][$a['file']])){throw new RuntimeException('Workspace file unavailable.');}$out['file']=array('path'=>$a['file'],'content'=>$w['files'][$a['file']]);}return $out;
        }
        if($tool==='read_code_preview'){
            $w=self::workspace($c,$a['workspace_id']);$r=null;
            if(isset($a['preview_id'])){$r=self::record('preview',$c,$a['preview_id']);if(($r['data']['workspace_id']??'')!==$w['id']){throw new RuntimeException('Preview belongs to another workspace.');}}
            else{$r=MoeVibe_Store::find('preview',array('connection_id'=>$c['id'],'workspace_id'=>$w['id']),1)[0]??null;}
            if(!$r){return array('status'=>'not_run','package_digest'=>self::digest($w));}return self::refresh_preview($r);
        }
        if($tool==='cancel_code_preview'){$r=self::record('preview',$c,$a['preview_id']);return self::refresh_preview($r,true);}
        if($tool==='read_deployment'){$r=self::record('deployment',$c,$a['deployment_id']);return MoeVibe_Management::versioned(self::deployment_model($r,MoeVibe_Store::open($r['data']['sealed'])));}
        self::prepare($c,$tool,$a);
        if(in_array($tool,array('create_code_workspace','prepare_vendor_patch'),true)){$w=self::create($c,$a['target'],MoeVibe_Source::files($c,$a['target'],$a['paths']??null),false,$tool==='prepare_vendor_patch');if($tool==='prepare_vendor_patch'){$w=self::changes($w,$a['changes']);}return MoeVibe_Management::versioned(self::save($c,$w,true));}
        if($tool==='scaffold_code'){return MoeVibe_Management::versioned(self::save($c,self::scaffold($c,$a),true));}
        if($tool==='stage_snippet'){
            $slug='moevibe-snippet-'.substr(str_replace('-','',MoeVibe_Store::id()),0,12);$w=self::scaffold($c,array('kind'=>'plugin','slug'=>$slug,'name'=>$a['title']));$ext=array('php'=>'php','javascript'=>'js','css'=>'css')[$a['language']];
            $code=$a['code'];if($ext==='php'&&!str_starts_with(ltrim($code),'<?php')){$code="<?php\n".$code;}$w['files']['snippet.'.$ext]=$code;
            if($ext==='php'){$w['files'][$slug.'.php'].="require_once __DIR__ . '/snippet.php';\n";}
            else{$fn=$ext==='js'?'wp_enqueue_script':'wp_enqueue_style';$w['files'][$slug.'.php'].="add_action('wp_enqueue_scripts', function () { ".$fn."('".$slug."', plugins_url('snippet.".$ext."', __FILE__), array(), '0.1.0'); });\n";}
            return MoeVibe_Management::versioned(self::save($c,$w,true));
        }
        if($tool==='write_builder_content'){$p=get_post($a['id']);$content=MoeVibe_Content::safe_content($a['content'],$p);MoeVibe_Management::result(wp_update_post(wp_slash(array('ID'=>$a['id'],'post_content'=>$content)),true));return MoeVibe_Management::versioned(MoeVibe_Content::model(get_post($a['id'])));}
        if($tool==='write_theme_draft'){
            $new=empty($a['draft_id']);$w=$new?self::create($c,'theme:'.$a['theme'],MoeVibe_Source::files($c,'theme:'.$a['theme'])):self::workspace($c,$a['draft_id']);
            $path=match($a['template']){'wp_template'=>'templates/'.$a['slug'].'.html','wp_template_part'=>'parts/'.$a['slug'].'.html','wp_global_styles'=>'theme.json'};
            if($path==='theme.json'){json_decode($a['content'],true,64,JSON_THROW_ON_ERROR);}elseif(serialize_blocks(parse_blocks($a['content']))!==$a['content']){throw new InvalidArgumentException('Template blocks must round-trip.');}
            $w['files'][$path]=MoeVibe_Source::content($a['content']);return MoeVibe_Management::versioned(self::save($c,$w,$new));
        }
        if($tool==='rollback_code'){
            $r=self::record('deployment',$c,$a['deployment_id']);$d=MoeVibe_Store::open($r['data']['sealed']);$target=MoeVibe_Source::target($c,$d['target'],false,!empty($d['new']));$files=array();$delete=array();
            foreach($d['before']as $path=>$text){if($text===null){$delete[]=$path;}else{$files[$path]=$text;}}
            MoeVibe_Store::update('deployment',$r['id'],array('status'=>'rolling-back'));MoeVibe_Source::write($target['root'],$files,$delete);MoeVibe_Recovery::finish($d['recovery_id'],'rolled-back');MoeVibe_Store::update('deployment',$r['id'],array('status'=>'rolled-back'));
            return MoeVibe_Management::versioned(self::deployment_model(self::record('deployment',$c,$r['id']),$d));
        }
        $w=self::workspace($c,$a['workspace_id']??$a['draft_id']);
        if($tool==='patch_code_workspace'){return MoeVibe_Management::versioned(self::save($c,self::changes($w,$a['changes'])));}
        if($tool==='build_code'){
            $build=MoeVibe_Runner::build($w,$a['entry'],$a['output']);
            MoeVibe_Operations::assert_current($c,$tool);
            if(!$build['passed']){return array('built'=>false,'diagnostics'=>$build['diagnostics'],'message'=>$build['message'],'workspace'=>MoeVibe_Management::versioned(self::model(self::workspace($c,$w['id']))));}
            if(self::digest(self::workspace($c,$w['id']))!==self::digest($w)){throw new RuntimeException('Workspace changed while compiling. No generated files were applied.');}
            foreach($build['files']as $path=>$text){$w['files'][$path]=MoeVibe_Source::content($text);}unset($build['files']);ksort($w['files']);
            $build['package_digest']=self::digest($w);$w['build']=$build;return MoeVibe_Management::versioned(self::save($c,$w));
        }
        if($tool==='validate_code'){
            $check=self::syntax($w);$id=MoeVibe_Store::id();$data=array('validation_id'=>$id,'workspace_id'=>$w['id'],'generation'=>(int)($w['generation']??0),'package_digest'=>self::digest($w),'result'=>$check);
            MoeVibe_Store::put('validation',$id,array('sealed'=>MoeVibe_Store::seal($data)),array('status'=>$check['passed']?'passed':'failed','connection_id'=>$c['id'],'owner_id'=>$c['owner_id']));$data['outcome']=$check['passed']?'succeeded':'failed';return $data;
        }
        if(in_array($tool,array('preview_code','preview_theme_draft'),true)){
            $id=MoeVibe_Store::id();$data=array('preview_id'=>$id,'workspace_id'=>$w['id'],'generation'=>(int)($w['generation']??0),'package_digest'=>self::digest($w),'runner'=>MoeVibe_Runner::fingerprint(),'status'=>'submitting');
            MoeVibe_Store::put('preview',$id,array('sealed'=>MoeVibe_Store::seal($data),'workspace_id'=>$w['id']),array('status'=>'submitting','connection_id'=>$c['id'],'owner_id'=>$c['owner_id']));
            try{$job=MoeVibe_Runner::enqueue($w,$id);$data=array_merge($data,$job);}catch(Throwable $e){$data['status']='unknown';}
            self::save_preview($id,$data);return $data;
        }
        if(in_array($tool,array('deploy_code','publish_theme_draft'),true)){return self::deploy($c,$w);}
        if($tool==='package_code'){
            require_once ABSPATH.'wp-admin/includes/file.php';
            if(!class_exists('ZipArchive')){throw new RuntimeException('PHP ZIP extension required.');}
            $id=MoeVibe_Store::id();$manifest=array('workspace_id'=>$w['id'],'generation'=>(int)($w['generation']??0),'target'=>$w['target'],'digest'=>self::digest($w),'files'=>MoeVibe_Source::hashes($w['files']),'baseline'=>$w['baseline'],'changes'=>self::model($w)['changes'],'installable'=>$w['new'],'validated'=>false,'deployed'=>false);
            $temp=wp_tempnam('moevibe-export.zip');$zip=new ZipArchive();
            try{
                if($zip->open($temp,ZipArchive::CREATE|ZipArchive::OVERWRITE)!==true){throw new RuntimeException('ZIP staging failed.');}
                $prefix=$w['new']?explode(':',$w['target'],2)[1]:'moevibe-patch';
                foreach($w['files']as $name=>$text){$entry=$prefix.'/'.$name;if(!$zip->addFromString($entry,$text)){throw new RuntimeException('ZIP entry failed.');}if(method_exists($zip,'setMtimeName')){$zip->setMtimeName($entry,315532800);}}
                $zip->addFromString($prefix.'/moevibe-manifest.json',wp_json_encode($manifest,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES));
                if(!$zip->close()){throw new RuntimeException('ZIP finalization failed.');}$bytes=file_get_contents($temp);
            }finally{if(is_file($temp)){unlink($temp);}}
            $manifest['zip_sha256']=hash('sha256',$bytes);$manifest['zip_bytes']=strlen($bytes);
            MoeVibe_Artifacts::put('code-package',$id,array('sealed'=>MoeVibe_Store::seal(array('zip_base64'=>base64_encode($bytes),'manifest'=>$manifest))),array('connection_id'=>$c['id'],'owner_id'=>$c['owner_id'],'expires_at'=>time()+DAY_IN_SECONDS));
            return array('package_id'=>$id,'manifest'=>$manifest,'owner_url'=>admin_url('admin.php?page=moeart-site-bridge&tab=development&package='.rawurlencode($id)));
        }
        throw new InvalidArgumentException('Unknown development action.');
    }
}
