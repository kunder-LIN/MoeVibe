<?php
// Disposable native WordPress only: no production account or credential is used.
require __DIR__.'/management-bootstrap.php';
$root=dirname(__DIR__,2);$source=file_get_contents($root.'/cli/lib/client.mjs');
preg_match('/const WRITES = new Set\((\[[^\n]+\])\);/',$source,$wm);preg_match('/const READS = new Set\((\[[^\n]+\])\);/',$source,$rm);
$writes=json_decode($wm[1],true);$reads=json_decode($rm[1],true);$definitions=MoeVibe_Operations::definitions();
mv_expect(count($writes)+count($reads)===count(array_unique(array_merge($writes,$reads))),'CLI tool classification has no duplicates or read/write overlap');
$actual=array_column($definitions,'name');$listed=array_merge($writes,$reads);sort($actual);sort($listed);
mv_expect($actual===$listed,'CLI classifies exactly every advertised server tool');
foreach($definitions as $tool){if(in_array($tool['name'],$reads,true)!==MoeVibe_Registry::readonly($tool['name'])){throw new RuntimeException('Incorrect read/write classification: '.$tool['name']);}}
mv_expect(true,'Every CLI read/write classification matches Registry::readonly');

$c=mv_connection(null,'ask');$other=mv_connection();$label=$c['data'];$label['label']='Codex · MoeVibe CLI + local MCP';$label['owner_label']='Codex・工作電腦';MoeVibe_Store::update('connection',$c['id'],array('data'=>$label,'created_at'=>time()-500));
$label=$other['data'];$label['label']='Claude Code · MoeVibe CLI + local MCP';$label['owner_label']='Claude・開發協作';MoeVibe_Store::update('connection',$other['id'],array('data'=>$label,'created_at'=>time()+1000));
$foreign_owner=wp_insert_user(array('user_login'=>'synthetic-other-owner-'.substr($c['id'],0,8),'user_pass'=>wp_generate_password(48),'role'=>'administrator'));
if(is_wp_error($foreign_owner)){throw new RuntimeException('Owner fixture unavailable.');}
for($i=0;$i<125;$i++){
    MoeVibe_Store::put('connection','foreign-connection-'.$i,$c['data'],array('owner_id'=>$foreign_owner,'subject_id'=>$c['subject_id'],'created_at'=>time()+$i));
    MoeVibe_Store::put('operation','foreign-operation-'.$i,array(),array('owner_id'=>$foreign_owner,'status'=>'succeeded','created_at'=>time()+$i));
}
$own=MoeVibe_Store::rows_for('connection',1,100);
mv_expect(in_array($c['id'],array_column($own,'id'),true),'Older owner connection is visible after more than 100 newer foreign connections');
mv_expect(count(array_filter($own,fn($r)=>(int)$r['owner_id']!==1))===0,'Owner query never returns another owner record');
$first=MoeVibe_Store::rows_for('connection',$foreign_owner,12);$second=MoeVibe_Store::rows_for('connection',$foreign_owner,12,12);
mv_expect(count($first)===12&&count($second)===12&&!array_intersect(array_column($first,'id'),array_column($second,'id')),'Owner SQL pagination is stable and does not repeat rows');
mv_expect(MoeVibe_Store::count_for('connection',$foreign_owner)===125,'Owner counts include every page');
$indexes=$wpdb->get_results('SHOW INDEX FROM '.MoeVibe_Store::table(),ARRAY_A);
mv_expect(in_array('kind_owner_created',array_column($indexes,'Key_name'),true),'Installed schema includes the owner listing index');

$pending=mv_call($c,'create_draft',array('type'=>'post','title'=>'Synthetic UI approval','content'=>'Synthetic content'));
for($i=0;$i<125;$i++){MoeVibe_Store::put('operation','completed-operation-'.$i,array(),array('owner_id'=>1,'status'=>'succeeded','created_at'=>time()+$i));}
$queue=MoeVibe_Store::rows_for('operation',1,0,0,array('status'=>'pending','live'=>true));
mv_expect(in_array($pending['operation_id'],array_column($queue,'id'),true),'Pending approval survives more than 100 newer completed operations');

$workspace=mv_call($other,'scaffold_code',array('kind'=>'plugin','slug'=>'synthetic-ux-workspace','name'=>'Synthetic UX workspace'))['result'];$wid=$workspace['data']['workspace_id'];$w=MoeVibe_Development::workspace($other,$wid);
$d=array('status'=>'passed','workspace_id'=>$wid,'package_digest'=>MoeVibe_Development::digest($w),'generation'=>$w['generation']??0,'runner'=>MoeVibe_Runner::fingerprint());
$preview=MoeVibe_Store::put('preview',MoeVibe_Store::id(),array('sealed'=>MoeVibe_Store::seal($d),'workspace_id'=>$wid),array('owner_id'=>1,'connection_id'=>$other['id'],'status'=>'passed','created_at'=>time()-500));
for($i=0;$i<210;$i++){MoeVibe_Store::put('preview','noise-preview-'.$i,array('workspace_id'=>'different-workspace','sealed'=>MoeVibe_Store::seal(array('status'=>'failed','workspace_id'=>'different-workspace'))),array('owner_id'=>$foreign_owner,'connection_id'=>$other['id'],'status'=>'failed','created_at'=>time()+$i));}
mv_expect(mv_call($other,'read_code_preview',array('workspace_id'=>$wid))['status']==='passed','Latest preview lookup filters connection and workspace before LIMIT');
mv_expect(MoeVibe_Development::evidence_current($w,'preview',$preview,$d),'Current passing evidence is represented accurately');
$old=$preview;$old['created_at']=time()-DAY_IN_SECONDS-1;mv_expect(!MoeVibe_Development::evidence_current($w,'preview',$old,$d),'Expired passing evidence is never shown as current');
$changed=$d;$changed['generation']++;mv_expect(!MoeVibe_Development::evidence_current($w,'preview',$preview,$changed),'Discarded generation evidence is never shown as current');
$changed=$d;$changed['runner']='changed-runner';mv_expect(!MoeVibe_Development::evidence_current($w,'preview',$preview,$changed),'Changed runner invalidates preview badge and gate equally');
$changed=$d;$changed['package_digest']=str_repeat('0',64);mv_expect(!MoeVibe_Development::evidence_current($w,'preview',$preview,$changed),'Changed source invalidates preview badge and gate equally');

mv_denied(fn()=>MoeVibe_Store::archive_connection($c['id'],1),'Active grants cannot be hidden by archive');
mv_denied(fn()=>MoeVibe_Store::archive_connection($c['id'],$foreign_owner),'Archive rejects another owner');
MoeVibe_Store::update('connection',$c['id'],array('status'=>'revoked'));MoeVibe_Store::cancel_pending($c['id']);
$op=MoeVibe_Store::get('operation',$pending['operation_id']);mv_expect($op['status']==='cancelled'&&$op['data']===array(),'Revocation cancellation durably clears sealed proposal content');
MoeVibe_Store::archive_connection($c['id'],1);$archived=MoeVibe_Store::get('connection',$c['id']);
mv_expect($archived['status']==='revoked'&&!empty($archived['data']['archived_at']),'Archiving preserves revoked state');
MoeVibe_Store::archive_connection($c['id'],1,false);$restored=MoeVibe_Store::get('connection',$c['id']);
mv_expect($restored['status']==='revoked'&&empty($restored['data']['archived_at'])&&MoeVibe_Store::connection($c['id'])===null,'Unarchive cannot revive a grant');
mv_expect(get_user_by('id',$c['subject_id'])!==false&&MoeVibe_Store::get('workspace',$wid)!==null,'Archive preserves service accounts and workspaces');
mv_expect($restored['data']['owner_label']==='Codex・工作電腦','Archive preserves owner naming');
$expired=MoeVibe_Store::put('connection',MoeVibe_Store::id(),$c['data'],array('owner_id'=>1,'subject_id'=>$c['subject_id'],'expires_at'=>time()-5));
mv_expect(MoeVibe_Store::connection_state($expired)==='expired','Expired grants have a distinct status');MoeVibe_Store::archive_connection($expired['id'],1);
$invalid=$other;$invalid['subject_id']=1;mv_expect(MoeVibe_Store::connection_state($invalid)==='account_unavailable','Expanded or invalid service accounts have a distinct status');

function mv_render($tab,$query=array()){$_GET=array_merge(array('page'=>'moeart-site-bridge','tab'=>$tab),$query);ob_start();MoeVibe_Admin::page();return ob_get_clean();}
$html=mv_render('connections');
mv_expect(!str_contains($html,'這項內容目前無法顯示'),'Connections render successfully');
mv_expect(str_contains($html,'<strong>Claude・開發協作</strong>')&&!str_contains($html,'<strong>Codex・工作電腦</strong>'),'Default list shows active grants and hides revoked grants');
mv_expect(!preg_match('/<details[^>]*data-connection[^>]*\sopen\b/',$html),'Connection editors all start collapsed');
mv_expect(str_contains(mv_render('connections',array('view'=>'inactive')),'Codex・工作電腦'),'Inactive grants remain discoverable in their own view');
mv_expect(str_contains(mv_render('connections',array('view'=>'archived')),$expired['id']),'Archived records remain discoverable in their own view');
$html=mv_render('connections',array('view'=>'inactive'));mv_expect(str_contains($html,'封存紀錄')&&str_contains($html,'archive_inactive'),'Inactive view offers single and bulk archive controls');
$html=mv_render('development',array('workspace'=>$wid));mv_expect(str_contains($html,'通過，證據仍有效'),'Workspace UI uses the shared evidence rule');
mv_expect(!str_contains($html,'這項內容目前無法顯示'),'Selected workspace remains directly accessible');
$html=mv_render('environment');mv_expect(!str_contains($html,'這項內容目前無法顯示'),'Environment controls render after disclosure restructuring');
// Keep a second active named grant for visual inspection; this is a fresh synthetic grant, never a revived record.
$visual=mv_connection();$data=$visual['data'];$data['label']='Codex · MoeVibe CLI + local MCP';$data['owner_label']='Codex・工作電腦';MoeVibe_Store::update('connection',$visual['id'],array('data'=>$data,'created_at'=>time()+1001));
file_put_contents(dirname($fixture['wp']).'/admin-ux-fixture.json',wp_json_encode(array('active'=>$visual['id'],'inactive'=>$c['id'],'archived'=>$expired['id'],'workspace'=>$wid,'foreign'=>'foreign-connection-0')));
echo wp_json_encode(array('passed'=>count($checks),'checks'=>$checks,'production_touched'=>false));
