<?php
require __DIR__.'/management-bootstrap.php';
if (!str_starts_with($fixture['url'],'https://127.0.0.1:')) { throw new RuntimeException('Disposable loopback fixture required'); }
require_once ABSPATH.'wp-admin/includes/plugin.php';
require_once ABSPATH.'wp-admin/includes/file.php';
MoeVibe_Recovery::setup(dirname($fixture['wp']).'/private-recovery');
$ca=dirname($fixture['wp']).'/ca.pem';
$cert=function($args,$url)use($fixture,$ca){if(str_starts_with($url,$fixture['url'].'/')){$args['sslcertificates']=$ca;}return $args;};
add_filter('http_request_args',$cert,99,2);
$gh_responses=array(); $gh_requests=array(); $gh_effect=null;
function gh_response($body,$status=200,$headers=array()) { return array('response'=>array('code'=>$status,'message'=>'fixture'),'headers'=>$headers,'body'=>is_string($body)?$body:wp_json_encode($body),'cookies'=>array()); }
$mock=function($pre,$args,$url)use(&$gh_responses,&$gh_requests,&$gh_effect){
    if (!preg_match('~^https://(?:api\.github\.com|github\.com|release-assets\.githubusercontent\.com|objects\.githubusercontent\.com)/~',$url)) { return $pre; }
    $gh_requests[]=array('url'=>$url,'args'=>$args);
    if ($gh_effect) { $effect=$gh_effect; $effect($url); }
    return $gh_responses[$url]??new WP_Error('fixture_unmapped','No real GitHub traffic allowed');
};
add_filter('pre_http_request',$mock,999,3);
function gh_zip($files) {
    $path=wp_tempnam('github-fixture.zip'); $z=new ZipArchive(); $z->open($path,ZipArchive::OVERWRITE);
    foreach($files as $name=>$value){$z->addFromString($name,$value);} $z->close(); $bytes=file_get_contents($path);unlink($path);return $bytes;
}
function gh_publish($version,$bytes,$prerelease=false) {
    global $gh_responses;
    $repo='synthetic-owner/moevibe'; $tag='v'.$version; $name='moevibe-wordpress-'.$version.'.zip';
    $sum=wp_json_encode(array(array('file'=>$name,'bytes'=>strlen($bytes),'sha256'=>hash('sha256',$bytes))));
    $assets=array();
    foreach(array($name=>$bytes,'checksums-'.$version.'.json'=>$sum)as $file=>$value){
        $url='https://github.com/'.$repo.'/releases/download/'.$tag.'/'.$file;
        $assets[]=array('name'=>$file,'size'=>strlen($value),'state'=>'uploaded','browser_download_url'=>$url,'digest'=>'sha256:'.hash('sha256',$value));
        $gh_responses[$url]=gh_response($value);
    }
    $release=array('tag_name'=>$tag,'draft'=>false,'prerelease'=>$prerelease,'assets'=>$assets);
    $gh_responses['https://api.github.com/repos/'.$repo.'/releases?per_page=20']=gh_response(array($release));
    return $release;
}
function gh_expire() { $s=MoeVibe_Updater::state();$s['checked_at']=time()-MoeVibe_Updater::INTERVAL-1;update_option(MoeVibe_Updater::STATE,$s,false); }
function gh_candidate($bytes,$version='0.5.0',$automatic=false) {
    gh_publish($version,$bytes);
    MoeVibe_Updater::save('synthetic-owner/moevibe','prerelease',$automatic);
    $state=MoeVibe_Updater::check(true);
    if(empty($state['candidate'])){throw new RuntimeException('Synthetic release missing: '.($state['error']??''));}
    return $state['candidate'];
}
mv_expect(MoeVibe_Updater::policy()['repository']===''&&!MoeVibe_Updater::policy()['automatic']&&!wp_next_scheduled(MoeVibe_Updater::HOOK),'Fresh or upgraded installations never opt into GitHub updates');
mv_denied(fn()=>MoeVibe_Updater::save('','stable',true),'Automatic installation cannot be enabled without a publisher');
foreach(array('https://github.com/x/y','x/y?token=synthetic','x/../y','x/y#fragment','x@evil/y','x/y/z') as $bad) {
    mv_denied(fn()=>MoeVibe_Updater::save($bad,'stable',false),'Repository rejects URL or path injection: '.$bad);
}
wp_set_current_user(get_user_by('login','test_editor')->ID);
mv_denied(fn()=>MoeVibe_Updater::save('synthetic-owner/moevibe','stable',true),'Editor cannot configure automatic installation');wp_set_current_user(1);
$policy=MoeVibe_Updater::save('Synthetic-Owner/MoeVibe','stable',false);
MoeVibe_Updater::schedule();MoeVibe_Updater::schedule();$events=0;
foreach(_get_cron_array()as $hooks){$events+=count($hooks[MoeVibe_Updater::HOOK]??array());}
mv_expect($events===1&&wp_get_scheduled_event(MoeVibe_Updater::HOOK)->schedule==='twicedaily','Repeated startup schedules exactly one twice-daily check');
mv_expect(apply_filters('auto_update_plugin',true,(object)array('plugin'=>'other/main.php'))===true&&apply_filters('auto_update_plugin',true,(object)array('plugin'=>'moeart-site-bridge/moeart-site-bridge.php'))===false,'Only MoeVibe is routed through its recovery installer; other plugin policies are preserved');

$bridgeRoot=WP_PLUGIN_DIR.'/moeart-site-bridge';$original=array();$original_manifest=MoeVibe_Backup::file_manifest($bridgeRoot);
$walk=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($bridgeRoot,FilesystemIterator::SKIP_DOTS));
foreach($walk as $f){if($f->isFile()){$relative=substr(wp_normalize_path($f->getPathname()),strlen(wp_normalize_path($bridgeRoot))+1);$original['moeart-site-bridge/'.$relative]=file_get_contents($f->getPathname());}}
function gh_package($version,$broken=false) {
    global $original;
    $files=$original;
    $files['moeart-site-bridge/moeart-site-bridge.php']=str_replace('Version: '.MoeVibe_Store::VERSION,'Version: '.$version,$files['moeart-site-bridge/moeart-site-bridge.php']);
    $files['moeart-site-bridge/includes/store.php']=str_replace("const VERSION = '".MoeVibe_Store::VERSION."'","const VERSION = '".$version."'",$files['moeart-site-bridge/includes/store.php']);
    $files['moeart-site-bridge/moeart-site-bridge.php'].=$broken?"\nthrow new RuntimeException('Synthetic GitHub release startup failure');\n":"\nupdate_option('synthetic_github_release_loaded','".$version."');\n";
    return gh_zip($files);
}
$zip=gh_package('0.5.0');$stable=gh_publish('0.5.0',$zip);$alpha=gh_publish('0.6.0-alpha.1','synthetic-alpha',true);
$api='https://api.github.com/repos/synthetic-owner/moevibe/releases?per_page=20';
$draft=$stable;$draft['draft']=true;$draft['tag_name']='v9.0.0';
$gh_responses[$api]=gh_response(array($draft,$alpha,$stable));
mv_expect(MoeVibe_GitHub_Releases::latest('synthetic-owner/moevibe','stable',MoeVibe_Store::VERSION)['version']==='0.5.0','Stable channel skips drafts and prereleases regardless of API order');
mv_expect(MoeVibe_GitHub_Releases::latest('synthetic-owner/moevibe','prerelease',MoeVibe_Store::VERSION)['version']==='0.6.0-alpha.1','Prerelease channel chooses the highest newer supported version');
mv_expect(MoeVibe_GitHub_Releases::latest('synthetic-owner/moevibe','prerelease','1.0.0')===null,'Release discovery never proposes equal versions or downgrades');
$wrong=$stable;$wrong['assets'][0]['browser_download_url']='https://127.0.0.1/private.zip';$gh_responses[$api]=gh_response(array($wrong));
mv_denied(fn()=>MoeVibe_GitHub_Releases::latest('synthetic-owner/moevibe','stable',MoeVibe_Store::VERSION),'Foreign and loopback asset URLs are rejected before download');
$wrong=$stable;$wrong['assets'][0]['size']=MoeVibe_Plugin_Update::MAX_ZIP+1;$gh_responses[$api]=gh_response(array($wrong));
mv_denied(fn()=>MoeVibe_GitHub_Releases::latest('synthetic-owner/moevibe','stable',MoeVibe_Store::VERSION),'Oversized release ZIPs are rejected before downloading');
$wrong=$stable;$wrong['assets'][0]['digest']='sha256:'.str_repeat('0',64);$gh_responses[$api]=gh_response(array($wrong));
mv_denied(fn()=>MoeVibe_GitHub_Releases::latest('synthetic-owner/moevibe','stable',MoeVibe_Store::VERSION),'API asset digest must agree with the checksum release asset');
$gh_responses[$api]=gh_response('',302,array('location'=>'https://example.invalid/redirect'));
mv_denied(fn()=>MoeVibe_GitHub_Releases::latest('synthetic-owner/moevibe','stable',MoeVibe_Store::VERSION),'API redirects are not followed');
$gh_responses[$api]=gh_response(str_repeat('a',MoeVibe_GitHub_Releases::JSON_LIMIT+1));
mv_denied(fn()=>MoeVibe_GitHub_Releases::latest('synthetic-owner/moevibe','stable',MoeVibe_Store::VERSION),'Oversized API responses fail closed');
$release=gh_candidate($zip);
$count=count($gh_requests);MoeVibe_Updater::check(true);MoeVibe_Updater::check();
mv_expect(count($gh_requests)===$count,'Manual and scheduled checks reuse a recent result instead of exhausting GitHub requests');
$gh_responses[$release['url']]=gh_response('',302,array('location'=>'https://127.0.0.1/private'));
mv_denied(fn()=>MoeVibe_GitHub_Releases::download($release),'Asset redirects to private addresses are rejected');
$gh_responses[$release['url']]=gh_response('',302,array('location'=>'http://release-assets.githubusercontent.com/insecure'));
mv_denied(fn()=>MoeVibe_GitHub_Releases::download($release),'Asset redirects cannot downgrade TLS');
$cdn='https://release-assets.githubusercontent.com/synthetic-asset?signature=synthetic-only';
$gh_responses[$release['url']]=gh_response('',302,array('location'=>$cdn));$gh_responses[$cdn]=gh_response($zip);
mv_expect(hash_equals($release['sha256'],hash('sha256',MoeVibe_GitHub_Releases::download($release))),'Allowed GitHub CDN redirect preserves exact package bytes');
mv_expect(!str_contains(wp_json_encode(MoeVibe_Updater::state()),'signature='),'Temporary signed CDN URLs are not retained in update state');
$canonical=str_replace('/synthetic-owner/moevibe/','/Synthetic-Owner/MoeVibe/',$release['url']);
$gh_responses[$release['url']]=gh_response('',302,array('location'=>$canonical));$gh_responses[$canonical]=gh_response($zip);
mv_expect(hash_equals($release['sha256'],hash('sha256',MoeVibe_GitHub_Releases::download($release))),'GitHub repository casing redirects remain within the selected asset');
$gh_responses[$release['url']]=gh_response('',302,array('location'=>str_replace('/synthetic-owner/moevibe/','/other/publisher/',$release['url'])));
mv_denied(fn()=>MoeVibe_GitHub_Releases::download($release),'Even a GitHub redirect cannot switch to another repository');
$unsafe=array_filter($gh_requests,fn($request)=>($request['args']['sslverify']??null)!==true||($request['args']['redirection']??null)!==0||!empty($request['args']['cookies'])||isset($request['args']['headers']['Authorization']));
mv_expect(!$unsafe,'All release requests require TLS, bounded manual redirects and no credentials');
$gh_responses[$release['url']]=gh_response($zip.'corrupt');$result=MoeVibe_Updater::install($release['key']);
mv_expect($result['status']==='failed'&&get_plugins()['moeart-site-bridge/moeart-site-bridge.php']['Version']===MoeVibe_Store::VERSION,'Checksum mismatch prevents all plugin writes');
$count=count($gh_requests);mv_denied(fn()=>MoeVibe_Updater::install($release['key']),'A failed package is not silently retried');
mv_expect(count($gh_requests)===$count,'Suppressed retry does not fetch the package again');
$retry=MoeVibe_Updater::install($release['key'],false,true);
mv_expect($retry['status']==='failed'&&count($gh_requests)===$count+1,'Explicit manual retry downloads again but still enforces the failed checksum');
$release=gh_candidate($zip);gh_expire();$gh_responses[$api]=gh_response('synthetic rate limit',429);
$unavailable=MoeVibe_Updater::check(true);$count=count($gh_requests);MoeVibe_Updater::check(true);
mv_expect($unavailable['candidate']===null&&!empty($unavailable['error'])&&count($gh_requests)===$count,'A failed release refresh clears stale candidates and applies the same request backoff');

$release=gh_candidate($zip);$stale=MoeVibe_Updater::policy();MoeVibe_Updater::save('synthetic-owner/moevibe','stable',false);
mv_denied(fn()=>MoeVibe_Updater::assert_policy($stale,false),'A saved policy revision change cancels stale installation authority');
$release=gh_candidate($zip);$gh_effect=function($url)use(&$gh_effect,$release){if($url===$release['url']){$gh_effect=null;MoeVibe_Updater::save('synthetic-owner/moevibe','stable',false);}};
$result=MoeVibe_Updater::install($release['key']);
mv_expect($result['status']==='failed'&&get_plugins()['moeart-site-bridge/moeart-site-bridge.php']['Version']===MoeVibe_Store::VERSION,'Changing settings during download aborts before file mutation');
$release=gh_candidate($zip);$policy=MoeVibe_Updater::policy();$user=get_user_by('id',1);$user->remove_cap('update_plugins');
// Explicit false overrides the role capability without changing the role.
$user->add_cap('update_plugins',false);
mv_denied(fn()=>MoeVibe_Updater::assert_policy($policy,false),'Removing the saved owner update capability revokes installation authority');$user->remove_cap('update_plugins');wp_set_current_user(0);wp_set_current_user(1);
$policy=MoeVibe_Updater::policy();$changed=$policy;$changed['site']=str_repeat('0',64);update_option(MoeVibe_Updater::OPTION,$changed,false);
mv_denied(fn()=>MoeVibe_Updater::assert_policy($changed,false),'A cloned or moved site does not inherit background update authority');update_option(MoeVibe_Updater::OPTION,$policy,false);
$invalid=gh_zip(array('wrong-folder/main.php'=>'<?php /* Plugin Name: MoeVibe */'));$release=gh_candidate($invalid);
mv_expect(MoeVibe_Updater::install($release['key'])['status']==='failed','A hash-valid ZIP with the wrong plugin identity is rejected');
$files=$original;$files['moeart-site-bridge/moeart-site-bridge.php']=str_replace(array('Version: '.MoeVibe_Store::VERSION,'Requires PHP: 8.2'),array('Version: 0.5.0','Requires PHP: 99.0'),$files['moeart-site-bridge/moeart-site-bridge.php']);
$release=gh_candidate(gh_zip($files));mv_expect(MoeVibe_Updater::install($release['key'])['status']==='failed','A release requiring an unavailable PHP version is rejected');
$files=$original;$files['moeart-site-bridge/moeart-site-bridge.php']=str_replace(array('Version: '.MoeVibe_Store::VERSION,'Requires at least: 6.5'),array('Version: 0.5.0','Requires at least: 99.0'),$files['moeart-site-bridge/moeart-site-bridge.php']);
$release=gh_candidate(gh_zip($files));mv_expect(MoeVibe_Updater::install($release['key'])['status']==='failed','A release requiring an unavailable WordPress version is rejected');
$release=gh_candidate(gh_zip($original));mv_expect(MoeVibe_Updater::install($release['key'])['status']==='failed','A hash-valid package whose header disagrees with the release version is rejected');
$release=gh_candidate($zip);mv_denied(fn()=>MoeVibe_Updater::install(str_repeat('0',64)),'A stale UI release key cannot install a different candidate');

$db=new mysqli('127.0.0.1','root','','moevibe_test',$fixture['db_port']);
$lock='moevibe_'.substr(hash('sha256',$GLOBALS['wpdb']->prefix.DB_NAME.':plugin-package-update'),0,40);
$db->query("SELECT GET_LOCK('".$lock."',0)");$result=MoeVibe_Updater::install($release['key']);$db->query("SELECT RELEASE_LOCK('".$lock."')");$db->close();
mv_expect($result['status']==='failed'&&get_plugins()['moeart-site-bridge/moeart-site-bridge.php']['Version']===MoeVibe_Store::VERSION,'Concurrent local-package and GitHub installs share the same exclusive update lock');

$release=gh_candidate($zip,'0.5.0',true);$count=count($gh_requests);wp_set_current_user(0);do_action(MoeVibe_Updater::HOOK);
mv_expect(get_current_user_id()===0&&count($gh_requests)===$count&&str_contains(MoeVibe_Updater::state()['error'],'關閉'),'WordPress global automatic-update disable is respected and cron restores the original user');wp_set_current_user(1);
$allow_auto=fn()=>false;add_filter('automatic_updater_disabled',$allow_auto,99);
$c=mv_connection(null,'autonomous');$saved=MoeVibe_Store::get('connection',$c['id']);
// Resume the same candidate after the global block, retaining the prior error.
wp_set_current_user(0);do_action(MoeVibe_Updater::HOOK);wp_set_current_user(1);
$last=MoeVibe_Updater::state()['last_attempt']??array();
mv_expect(($last['status']??'')==='updated','Scheduled opt-in GitHub installation writes the actual MoeVibe package and passes fresh HTTPS health checks');
mv_expect(MoeVibe_Updater::state()['error']==='','A successful resumed update clears the obsolete background failure message');
wp_cache_delete('synthetic_github_release_loaded','options');wp_cache_delete('alloptions','options');wp_cache_delete('notoptions','options');
mv_expect(get_option('synthetic_github_release_loaded')==='0.5.0'&&get_plugins()['moeart-site-bridge/moeart-site-bridge.php']['Version']==='0.5.0','A fresh WordPress request executes the installed release, not just the old process');
mv_expect(MoeVibe_Store::get('connection',$c['id'])['data']===$saved['data'],'Automatic update preserves existing AI connection scopes and permission snapshots');
mv_expect($last['receipt']['database_reverted']===false&&!file_exists(ABSPATH.'.maintenance'),'Successful update exits maintenance and reports the file-only recovery boundary');
moevibe_recovery_restore($last['receipt']['recovery_id']);wp_clean_plugins_cache(true);
mv_expect(MoeVibe_Backup::file_manifest($bridgeRoot)===$original_manifest,'Independent recovery returns the exact original package manifest');

$broken=gh_package('0.6.0',true);$release=gh_candidate($broken,'0.6.0',true);do_action(MoeVibe_Updater::HOOK);$last=MoeVibe_Updater::state()['last_attempt'];
mv_expect($last['status']==='rolled-back','A runtime-broken GitHub release is automatically rolled back after real HTTPS probes');
$intact=true;foreach($original as $name=>$value){if(file_get_contents(WP_PLUGIN_DIR.'/'.$name)!==$value){$intact=false;break;}}
mv_expect($intact&&is_plugin_active('moeart-site-bridge/moeart-site-bridge.php')&&!file_exists(ABSPATH.'.maintenance'),'Failed release restores exact original files and preserves activation');
$count=count($gh_requests);do_action(MoeVibe_Updater::HOOK);mv_expect(count($gh_requests)===$count,'A rolled-back release is held for manual review instead of an automatic retry loop');

// Pausing MCP does not stop owner-authorized maintenance of the WordPress plugin.
$settings=MoeVibe_Store::settings();$paused=$settings;$paused['enabled']=false;update_option(MoeVibe_Store::SETTINGS,$paused,false);
$release=gh_candidate($zip);$result=MoeVibe_Updater::install($release['key']);
mv_expect($result['status']==='updated'&&!MoeVibe_Store::settings()['enabled'],'Release health checks preserve an intentionally paused MCP service');
moevibe_recovery_restore($result['receipt']['recovery_id']);wp_clean_plugins_cache(true);update_option(MoeVibe_Store::SETTINGS,$settings,false);
MoeVibe_Updater::deactivate();mv_expect(!wp_next_scheduled(MoeVibe_Updater::HOOK),'Plugin deactivation removes the release check schedule');
MoeVibe_Updater::save('','stable',false);mv_expect(MoeVibe_Updater::state()===array()&&!wp_next_scheduled(MoeVibe_Updater::HOOK),'Removing the publisher clears candidates and scheduled checks');
remove_filter('pre_http_request',$mock,999);remove_filter('http_request_args',$cert,99);remove_filter('automatic_updater_disabled',$allow_auto,99);
delete_option(MoeVibe_Updater::OPTION);delete_option(MoeVibe_Updater::STATE);delete_option('synthetic_github_release_loaded');
echo wp_json_encode(array('checks'=>$checks,'count'=>count($checks),'release_transport'=>'Synthetic GitHub responses; outbound traffic blocked','health_transport'=>'Real loopback HTTPS with fixture CA','production_touched'=>false));
