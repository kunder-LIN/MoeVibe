<?php
// Actual WordPress installer upgrade in a disposable synthetic fixture only.
require __DIR__.'/management-bootstrap.php';
$file=dirname($fixture['wp']).'/upgrade-fixture.json';$phase=$argv[1]??'';
if($phase==='prepare'){
    mv_expect(in_array(MoeVibe_Store::VERSION,array('0.4.0-alpha.3','0.4.0-alpha.4','0.4.0-alpha.5','0.4.0-alpha.6','0.4.0-alpha.11','0.4.0-alpha.13','0.4.0-alpha.14','0.4.0-alpha.15','0.4.0-alpha.16','0.4.0-alpha.17','0.4.0-alpha.18','0.4.0-alpha.19'),true),'Upgrade begins from a preserved prior release: '.MoeVibe_Store::VERSION);
    $settings=MoeVibe_Store::settings();update_option(MoeVibe_Store::SETTINGS,array_merge($settings,array('enabled'=>true)),false);
    $c=mv_connection(array('read','content:draft','media:upload','code:patch','code:workspace'));
    // The shared helper makes a legacy one-hour grant. Releases with persistent
    // authorization already enabled create real OAuth connections without expiry.
    if(get_option('moevibe_persistent_auth_v1')==='1'){
        MoeVibe_Store::update('connection',$c['id'],array('expires_at'=>0));$c['expires_at']=0;
    }
    $c['data']['permission_snapshot']['actions']=array_values(array_diff($c['data']['permission_snapshot']['actions'],array('trash_code_workspace')));
    MoeVibe_Store::update('connection',$c['id'],array('data'=>$c['data']));
    $draft=mv_call($c,'create_draft',array('type'=>'page','title'=>'Synthetic upgrade draft','content'=>'<p>Preserve this draft.</p>'),true)['result'];
    wp_mkdir_p(WP_PLUGIN_DIR.'/synthetic-source');file_put_contents(WP_PLUGIN_DIR.'/synthetic-source/main.php','<?php // Synthetic upgrade source');
    $workspace=mv_call($c,'create_code_workspace',array('target'=>'plugin:synthetic-source'))['result']['data'];
    update_option(MoeVibe_Store::SETTINGS,$settings,false);
    $id=$draft['id'];$data=array('connection_id'=>$c['id'],'subject_id'=>(int)$c['subject_id'],'post_id'=>$id,'workspace'=>$workspace,'snapshot'=>$c['data']['permission_snapshot'],'settings'=>MoeVibe_Store::settings());
    file_put_contents($file,wp_json_encode($data));
    require_once ABSPATH.'wp-admin/includes/file.php';require_once ABSPATH.'wp-admin/includes/plugin.php';require_once ABSPATH.'wp-admin/includes/class-wp-upgrader.php';
    $zip=realpath($argv[2]??'');$root=realpath(dirname(__DIR__,2).'/artifacts');
    if(!$zip||!str_starts_with($zip,$root.DIRECTORY_SEPARATOR)){throw new RuntimeException('Only the local release ZIP is permitted.');}
    ob_start();$upgrader=new Plugin_Upgrader(new Automatic_Upgrader_Skin());$result=$upgrader->install($zip,array('overwrite_package'=>true));ob_end_clean();
    mv_expect($result===true,'Native WordPress Plugin_Upgrader installs the actual candidate ZIP');
}elseif($phase==='verify'){
    $data=json_decode(file_get_contents($file),true);
    preg_match('/^ \* Version: ([^\r\n]+)/m',file_get_contents(dirname(__DIR__).'/moeart-site-bridge.php'),$version);
    mv_expect(MoeVibe_Store::VERSION===$version[1],'Fresh WordPress process loads the expected candidate version after installer upgrade');
    do_action('admin_init');
    mv_expect(get_option('moevibe_schema_version')===MoeVibe_Store::VERSION,'Owner initialization migrates the plugin schema version');
    mv_expect(MoeVibe_Store::settings()===$data['settings'],'Native upgrade preserves the existing MCP settings');
    $c=MoeVibe_Store::connection($data['connection_id']);$c['token_scopes']=$c['data']['scopes'];$c['token_expires']=time()+60;
    mv_expect((int)$c['subject_id']===$data['subject_id']&&$c['data']['permission_snapshot']===$data['snapshot'],'Old connection, service account and frozen permissions remain intact');
    mv_expect((int)$c['expires_at']===0,'Native installer upgrade preserves or migrates valid authorization until revocation');
    $p=mv_call($c,'get_content',array('id'=>$data['post_id']));
    mv_expect($p['content']==='<p>Preserve this draft.</p>'&&(int)get_post($data['post_id'])->post_author===$data['subject_id'],'Old connection retains its original draft and ownership');
    mv_expect(!in_array('trash_code_workspace',$c['data']['permission_snapshot']['actions'],true)&&in_array('build_code',$c['data']['permission_snapshot']['actions'],true),'Existing grants retain compilation but do not silently gain new draft controls');
    $w=mv_call($c,'read_code_workspace',array('workspace_id'=>$data['workspace']['workspace_id']))['data'];
    mv_expect($w['package_digest']===$data['workspace']['package_digest']&&$w['generation']===0&&$w['status']==='active','Existing encrypted workspace and digest survive the upgrade');
    $data['revalidated_version']=MoeVibe_Store::VERSION;file_put_contents($file,wp_json_encode($data));
}else{throw new RuntimeException('Unknown upgrade phase.');}
echo wp_json_encode(array('checks'=>$checks,'version'=>MoeVibe_Store::VERSION));
