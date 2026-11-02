<?php
require __DIR__.'/management-bootstrap.php';
$_SERVER['SERVER_NAME']=parse_url($fixture['url'],PHP_URL_HOST);

class SyntheticFrontend extends MoeVibe_Frontend_Inspector {
    public $answers=array(array('8.8.8.8'));
    public $responses=array();public $requests=array();public $ticks=0;public $slow=false;
    protected function now(){return $this->slow?($this->ticks++===0?0:11):0;}
    protected function resolve($host,$depth=0){return count($this->answers)>1?array_shift($this->answers):$this->answers[0];}
    protected function request($url,$ips,$seconds,$max_bytes){$this->requests[]=compact('url','ips','seconds','max_bytes');return array_shift($this->responses);}
}
function frontend_response($body='<html><head><title>合成頁面</title></head><body><h1>標題</h1></body></html>',$status=200,$headers=array(),$peer='8.8.8.8'){
    return array('status'=>$status,'headers'=>$headers+array('content-type'=>array('text/html; charset=UTF-8')),'body'=>$body,'peer'=>$peer);
}
function inspect_synthetic($f,$url='https://public.example.org/page',$authorize=null){return $f->inspect($url,'https://public.example.org/',$authorize??fn($u)=>true);}
$html='<!doctype html><html><head><title>中文合成頁</title><meta name="description" content="簡短說明"><meta property="og:title" content="一"><meta property="og:title" content="二"><link rel="canonical" href="https://public.example.org/page?token=synthetic-secret#private"></head><body><h1>第一標題</h1><img src="/image.png?signature=synthetic-secret" alt="圖片"><img src="/empty.png"><script>synthetic-secret-code</script><input type="hidden" value="synthetic-nonce"></body></html>';
$f=new SyntheticFrontend();$f->responses[]=frontend_response($html);$r=inspect_synthetic($f);
mv_expect($r['evidence']==='server_output'&&!$r['rendered']&&$r['untrusted_content'],'Frontend evidence explicitly excludes rendering and treats page data as untrusted');
mv_expect($r['summary']['title']==='中文合成頁'&&$r['summary']['image_count']===2&&$r['summary']['images_without_alt']===1,'Structured summary retains UTF-8 metadata, headings and image diagnostics');
mv_expect(count($r['summary']['meta'])===3,'Duplicate OG tags remain visible for conflict diagnosis');
mv_expect(!str_contains(wp_json_encode($r),'synthetic-secret')&&!str_contains(wp_json_encode($r),'synthetic-nonce')&&!str_contains(wp_json_encode($r),'<html>'),'Summary excludes raw HTML, script/hidden values and URL query credentials');
mv_expect($f->requests[0]['ips']===array('8.8.8.8')&&$f->requests[0]['seconds']==10,'Transport receives the validated DNS set and remaining budget');
foreach(array('127.0.0.1','10.0.0.1','100.64.0.1','169.254.169.254','172.16.0.1','192.168.1.1','192.0.2.1','198.18.0.1','224.0.0.1','::1','::ffff:8.8.8.8','fc00::1','fe80::1','2001:db8::1','2002:0808:0808::1','3fff::1')as $ip){mv_expect(!MoeVibe_Frontend_Inspector::public_address($ip),'Non-public or transition address rejected: '.$ip);}
mv_expect(MoeVibe_Frontend_Inspector::public_address('8.8.8.8')&&MoeVibe_Frontend_Inspector::public_address('2606:4700:4700::1111'),'Ordinary public IPv4 and IPv6 are accepted');
foreach(array('https://127.0.0.1/','https://public.example.org:8443/page','http://public.example.org/page','https://owner:password@public.example.org/page','https://public.example.org/page?nonce=x','https://public.example.org/wp-admin/','https://public.example.org/%0d%0aHost:x','https://public.example.org/../wp-login.php','file:///page')as $url){$f=new SyntheticFrontend();mv_denied(fn()=>inspect_synthetic($f,$url),'Unsafe origin/path/query rejected before request: '.parse_url($url,PHP_URL_PATH));mv_expect(!$f->requests,'Rejected URL produces no HTTP request');}
$f=new SyntheticFrontend();$f->responses[]=frontend_response('',302,array('location'=>array('/next')));$f->responses[]=frontend_response();$visited=array();
$r=inspect_synthetic($f,'https://public.example.org/page',function($url)use(&$visited){$visited[]=$url;});
mv_expect(count($visited)===2&&count($r['redirects'])===2&&$r['url']==='https://public.example.org/next','Each same-origin redirect is reauthorized and reported');
$f=new SyntheticFrontend();$f->responses[]=frontend_response('',302,array('location'=>array('https://other.example.org/')));mv_denied(fn()=>inspect_synthetic($f),'Cross-origin redirect rejected');mv_expect(count($f->requests)===1,'Cross-origin target is never fetched');
$f=new SyntheticFrontend();$f->responses[]=frontend_response('',302,array('location'=>array('/page')));mv_denied(fn()=>inspect_synthetic($f),'Redirect loop rejected');
$f=new SyntheticFrontend();mv_denied(fn()=>$f->inspect('https://public.example.org/outside?p=1','https://public.example.org/blog/',fn()=>true),'WordPress subdirectory boundary is enforced');
$f=new SyntheticFrontend();mv_denied(fn()=>inspect_synthetic($f,'https://public.example.org/%252e%252e/private'),'Double-encoded path ambiguity is rejected');
$f=new SyntheticFrontend();for($i=0;$i<4;$i++){$f->responses[]=frontend_response('',302,array('location'=>array('/next-'.$i)));}mv_denied(fn()=>inspect_synthetic($f),'Redirect count is bounded');
$f=new SyntheticFrontend();$f->answers=array(array('8.8.8.8','127.0.0.1'));mv_denied(fn()=>inspect_synthetic($f),'Mixed public/private DNS answers fail closed');mv_expect(!$f->requests,'Mixed DNS sends no request');
$f=new SyntheticFrontend();$f->answers=array(array('8.8.8.8'),array('127.0.0.1'));$f->responses[]=frontend_response('',302,array('location'=>array('/next')));mv_denied(fn()=>inspect_synthetic($f),'DNS is revalidated after redirect');mv_expect(count($f->requests)===1,'DNS rebinding target is never fetched');
$f=new SyntheticFrontend();$f->responses[]=frontend_response('body',200,array(),'1.1.1.1');mv_denied(fn()=>inspect_synthetic($f),'Peer differing from the pinned DNS set is rejected');
$f=new SyntheticFrontend();$f->slow=true;mv_denied(fn()=>inspect_synthetic($f),'Expired inspection budget stops before network');
$f=new SyntheticFrontend();$f->responses[]=frontend_response(str_repeat('x',MoeVibe_Frontend_Inspector::MAX_BYTES+1));mv_denied(fn()=>inspect_synthetic($f),'Oversized response is rejected');
$f=new SyntheticFrontend();$f->responses[]=frontend_response('{}',200,array('content-type'=>array('application/json')));mv_denied(fn()=>inspect_synthetic($f),'Non-HTML response is rejected');
$f=new SyntheticFrontend();$f->responses[]=frontend_response('private error text',500);$r=inspect_synthetic($f);mv_expect($r['issue']==='http_status'&&$r['summary']===null&&!str_contains(wp_json_encode($r),'private error text'),'HTTP error reports status without returning error body');
$f=new SyntheticFrontend();$f->responses[]=frontend_response('<html><body>'.str_repeat('<h2>heading</h2><img src="/x">',40).'</body></html>');$r=inspect_synthetic($f);mv_expect(count($r['summary']['images'])===10&&count($r['summary']['headings'])===10,'Summary collections have fixed limits');

$c=mv_connection(null,'ask');$old=$c;$old['data']['permission_snapshot']['actions']=array_values(array_diff($old['data']['permission_snapshot']['actions'],array('inspect_frontend')));
mv_expect(MoeVibe_Registry::allows($c,'inspect_frontend')&&!MoeVibe_Registry::allows($old,'inspect_frontend'),'New frontend action requires a fresh action snapshot even with an existing public-read scope');
$id=wp_insert_post(array('post_title'=>'Synthetic alpha8 public','post_content'=>'Public fixture','post_status'=>'publish','post_author'=>1));
$private=wp_insert_post(array('post_title'=>'Synthetic alpha8 protected','post_status'=>'publish','post_password'=>'synthetic-password','post_author'=>1));
mv_expect(MoeVibe_Frontend::public_post($c,$id)->ID===$id,'Frontend uses the existing public-content and capability checks');
mv_denied(fn()=>MoeVibe_Frontend::public_post($c,$private),'Password-protected content cannot be inspected as a visitor');
$limited=$c;$limited['data']['data_limits']['post_ids']=array($id+10000);mv_denied(fn()=>MoeVibe_Frontend::public_post($limited,$id),'Frontend obeys granted content-ID limits');
mv_denied(fn()=>mv_call($old,'inspect_frontend',array('id'=>$id)),'Frozen old grants cannot call the new tool');
mv_denied(fn()=>mv_call($c,'inspect_frontend',array('id'=>$id)),'Production transport refuses the fixture loopback host without a test bypass');

$args=array('type'=>'post','title'=>'Synthetic private title','content'=>'synthetic-sensitive-body','request_id'=>'alpha8-receipt-one');
$r=mv_call($c,'create_draft',$args);$op=MoeVibe_Store::get('operation',$r['operation_id']);
mv_expect($r['status']==='pending'&&isset($r['summary'],$r['approval_url'],$r['result_lookup'],$r['result_url']),'Pending receipt provides changes, impact, approval and result entry points');
$fields=$r['summary']['changes'];sort($fields);$expected=array('type','標題','內文');sort($expected);
mv_expect($fields===$expected&&!str_contains(wp_json_encode($r),'synthetic-sensitive-body'),'Receipt summarizes field names without exposing proposed content');
mv_expect(is_string($op['data']['summary'])&&!str_contains($op['data']['summary'],'標題'),'Stored summary is encrypted');
mv_expect($r['result_lookup']['arguments']['operation_id']===$r['operation_id'],'Result lookup always uses the original operation ID');
$reduced=$c;$reduced['token_scopes']=array('read');$r=mv_call($reduced,'get_operation',array('operation_id'=>$op['id']));mv_expect(!isset($r['summary'])&&!isset($r['result'])&&isset($r['result_withheld']),'Reduced scope withholds summary as well as execution result');
$reduced=$c;$reduced['data']['policy_revision']++;$r=mv_call($reduced,'get_operation',array('operation_id'=>$op['id']));mv_expect(!isset($r['summary'])&&isset($r['result_withheld']),'Changed data-limit policy also withholds the summary');
$other=mv_connection();mv_denied(fn()=>mv_call($other,'get_operation',array('operation_id'=>$op['id'])),'Another connection cannot inspect receipt summary');
MoeVibe_Operations::review($op['id'],$op['data']['fingerprint'],true);$r=mv_call($c,'get_operation',array('operation_id'=>$op['id']));mv_expect($r['status']==='succeeded'&&isset($r['summary'],$r['result'])&&!isset($r['approval_url']),'Successful receipt preserves summary and replaces approval instruction with result instruction');
foreach(array('executing','unknown','failed','denied','expired','cancelled')as $status){$copy=$op;$copy['status']=$status;$r=MoeVibe_Operations::receipt($copy);mv_expect($r['status']===$status&&$r['next_step']===MoeVibe_Operation_Summary::next_step($status),'Receipt next step matches '.$status);}
$primary=MoeVibe_Profiles::primary(1);mv_expect(array_column($primary,'label')===array('網站管理','進階','最高權限'),'Three primary UI profiles use the requested labels');
mv_expect(in_array('content:draft',MoeVibe_Profiles::scopes('management'),true)||in_array('content:create',MoeVibe_Profiles::scopes('management'),true),'Website management includes actual content writes');
mv_expect(in_array('read',MoeVibe_Profiles::scopes('read-only'),true)&&!in_array('code:deploy',MoeVibe_Profiles::scopes('management'),true),'Legacy explicit read-only remains compatible and management excludes code deployment');
foreach(array('connections','cli','approvals')as $tab){
    $_GET=array('page'=>'moeart-site-bridge','tab'=>$tab);ob_start();MoeVibe_Admin::page();$page=ob_get_clean();
    mv_expect(!str_contains($page,'這項內容目前無法顯示'),'Simplified '.$tab.' page renders');
    if($tab==='connections'){
        mv_expect(str_contains($page,'data-profile="management"')&&str_contains($page,'data-profile="developer"')&&str_contains($page,'data-profile="full-access"')&&!str_contains($page,'data-profile="read-only"')&&!str_contains($page,'data-profile="content"'),'Connection editor exposes all three main profile buttons');
        mv_expect(str_contains($page,'自訂設定與授權明細')&&!preg_match('/<details[^>]*mv-(?:custom|connection)[^>]*\sopen\b/',$page),'Connections and detailed settings remain collapsed initially');
    }
    if($tab==='cli'){mv_expect(str_contains($page,'>進階</option>')&&!str_contains($page,'>基本讀取與外掛清單</option>'),'CLI page defaults to usable management and offers two modes');}
}
mv_expect(str_contains(MoeVibe_CLI::commands()['login'],"--profile 'management'"),'Default copied login command requests website management');

// A small Avada hook double verifies precedence, without installing or rewriting the theme.
class Avada_Head { public function insert_og_meta(){echo '<meta property="og:title" content="Avada synthetic">';} }
function Avada(){return $GLOBALS['synthetic_avada'];}
$setting=new class {public $enabled=true;public function get($key){return $key==='status_opengraph'&&$this->enabled;}};
$GLOBALS['synthetic_avada']=(object)array('settings'=>$setting);$head=new Avada_Head();add_action('wp_head',array($head,'insert_og_meta'),5);
mv_expect(MoeVibe_Site::og_provider()==='Avada'&&MoeVibe_Site::available('seo:read'),'Avada owns only OG; global SEO availability is unchanged');
update_post_meta($id,'_moevibe_seo',array('title'=>'MoeVibe synthetic','description'=>'Native description','noindex'=>true,'canonical_path'=>'/canonical'));
$GLOBALS['wp_query']=new WP_Query(array('p'=>$id));$GLOBALS['post']=get_post($id);
ob_start();do_action('wp_head');$head_html=ob_get_clean();mv_expect(substr_count($head_html,'property="og:title"')===1&&str_contains($head_html,'Avada synthetic')&&!str_contains($head_html,'property="og:description"'),'Avada active hook prevents duplicate MoeVibe OG output');
mv_expect(str_contains($head_html,'name="description" content="Native description"')&&!empty(apply_filters('wp_robots',array())['noindex']),'Description and noindex remain active under Avada OG');
mv_expect(apply_filters('get_canonical_url',get_permalink($id),get_post($id))===home_url('/canonical'),'Canonical behavior remains unchanged');
$setting->enabled=false;remove_action('wp_head',array($head,'insert_og_meta'),5);ob_start();do_action('wp_head');$head_html=ob_get_clean();mv_expect(str_contains($head_html,'property="og:title" content="MoeVibe synthetic"'),'MoeVibe OG resumes when Avada OG is disabled');
$setting->enabled=true;mv_expect(MoeVibe_Site::og_provider()==='MoeVibe','Avada setting without an active output hook does not suppress OG');
define('WPSEO_VERSION','synthetic');mv_expect(!MoeVibe_Site::available('seo:read')&&str_contains(MoeVibe_Site::seo_notice(),'noindex 與轉址設定沒有生效'),'External SEO adapter disablement exposes the noindex/redirect limitation');
ob_start();do_action('wp_head');$head_html=ob_get_clean();mv_expect(!str_contains($head_html,'MoeVibe synthetic')&&!str_contains($head_html,'Native description'),'Existing SEO-plugin suppression remains in effect');
$_GET=array('tab'=>'environment');ob_start();MoeVibe_Admin::page();$page=ob_get_clean();mv_expect(str_contains($page,'noindex 與轉址設定沒有生效'),'Backend displays the SEO limitation');
echo wp_json_encode(array('passed'=>count($checks),'checks'=>$checks,'production_touched'=>false,'rendered_frontend_tested'=>false));
