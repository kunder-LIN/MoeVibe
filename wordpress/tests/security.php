<?php
// Isolated contract/security tests; no real WordPress database or site is touched.
define('ABSPATH', __DIR__ . '/');
class WP_Error { public $code; public $message; public $data; function __construct($c='',$m='',$d=array()) { $this->code=$c;$this->message=$m;$this->data=$d; } function add($c,$m){$this->code=$c;$this->message=$m;} }
class WP_REST_Response { public $data; public $status; public $headers=array(); function __construct($d,$s=200){$this->data=$d;$this->status=$s;} function header($k,$v){$this->headers[$k]=$v;} }
class Request implements ArrayAccess {
    private $params; private $body; private $json; private $route; private $headers;
    function __construct($p=array(),$b='',$j=true,$r='/moeart/v1/site',$h=array()){$this->params=$p;$this->body=$b;$this->json=$j;$this->route=$r;$this->headers=$h;}
    function get_header($k){return $this->headers[$k]??'';}
    function get_param($k){return $this->params[$k]??null;} function get_body(){return $this->body;}
    function is_json_content_type(){return $this->json;} function get_json_params(){return json_decode($this->body,true);}
    function get_route(){return $this->route;} function offsetExists($o):bool{return isset($this->params[$o]);}
    function offsetGet($o):mixed{return $this->params[$o]??null;} function offsetSet($o,$v):void{$this->params[$o]=$v;} function offsetUnset($o):void{unset($this->params[$o]);}
}
$GLOBALS['opts']=array();$GLOBALS['posts']=array();$GLOBALS['uid']=7;$GLOBALS['ssl']=true;$GLOBALS['writes']=0;$GLOBALS['routes']=array();
$GLOBALS['user']=(object)array('ID'=>7,'roles'=>array('moeart_bridge'),'allcaps'=>array('read'=>true,'moeart_bridge_access'=>true));
function add_action(...$a){} function add_filter(...$a){} function register_activation_hook(...$a){} function add_role(...$a){}
function register_rest_route($ns,$r,$c){$GLOBALS['routes'][$r]=$c;}
function wp_get_current_user(){return $GLOBALS['user'];}function get_current_user_id(){return $GLOBALS['uid'];}
function is_super_admin($id){return false;}function user_can($u,$cap){return !empty($u->allcaps[$cap]);}
function is_ssl(){return $GLOBALS['ssl'];} function is_wp_error($v){return $v instanceof WP_Error;}
function get_option($k,$d=array()){return $GLOBALS['opts'][$k]??$d;}function update_option($k,$v,$a=false){$GLOBALS['opts'][$k]=$v;return true;}
function get_bloginfo($v){return 'Test Site';}function home_url($s){return 'https://example.test'.$s;}function rest_url($s){return 'https://example.test/wp-json/'.$s;}
function get_permalink($p){return 'https://example.test/?p='.$p->ID;}function get_post($id){return $GLOBALS['posts'][$id]??null;}
function sanitize_text_field($s){return trim(strip_tags($s));}function wp_kses_post($s){return strip_tags($s,'<p><strong><em><a>');}function wp_slash($v){return $v;}
function wp_insert_post($data,$error){$GLOBALS['writes']++;$id=count($GLOBALS['posts'])+1;$GLOBALS['posts'][$id]=(object)array_merge(array('ID'=>$id,'post_excerpt'=>'','post_password'=>'','post_modified_gmt'=>'2026-10-09 00:00:00'),$data);return $id;}
function wp_update_post($data,$error){$GLOBALS['writes']++;$id=$data['ID'];$GLOBALS['posts'][$id]=(object)array_merge((array)$GLOBALS['posts'][$id],$data);if(!empty($GLOBALS['force_publish'])){$GLOBALS['posts'][$id]->post_status='publish';}return $id;}
function get_post_meta(...$args){return '';} function wp_get_attachment_url($id){return 'https://example.test/media/'.$id;}
class WP_Query { public $posts=array();public $found_posts=0;function __construct($args){$GLOBALS['last_query']=$args; foreach($GLOBALS['posts'] as $post){if($post->post_type!==$args['post_type']||$post->post_status!==$args['post_status'])continue;if(isset($args['author'])&&(int)$post->post_author!==$args['author'])continue;if(isset($args['has_password'])&&$post->post_password!=='')continue;$this->posts[]=$post;} $this->found_posts=count($this->posts);}}
function clean_post_cache($id){}
function wp_json_encode($v){return json_encode($v);}
function wp_trash_post($id){$GLOBALS['writes']++;$GLOBALS['posts'][$id]->post_status='trash';return $GLOBALS['posts'][$id];}
class FakeDB {
    public $posts='wp_posts';public $engine='InnoDB';public $queries=array();public $fail_begin=false;public $fail_commit=false;private $snapshot;
    function prepare($q,...$args){return array($q,$args);}
    function get_row($query){if(str_starts_with($query[0],'SHOW TABLE')){return (object)array('Engine'=>$this->engine);}if(!isset($GLOBALS['posts'][$query[1][1]]))return null;$post=clone $GLOBALS['posts'][$query[1][1]];$post->ID=(string)$post->ID;$post->post_author=(string)$post->post_author;return $post;}
    function query($q){$this->queries[]=$q;if(($q==='START TRANSACTION'&&$this->fail_begin)||($q==='COMMIT'&&$this->fail_commit)){return false;}if($q==='START TRANSACTION'){$this->snapshot=unserialize(serialize($GLOBALS['posts']));}if($q==='ROLLBACK'){$GLOBALS['posts']=$this->snapshot;}return 1;}
}
$GLOBALS['wpdb']=new FakeDB();
require dirname(__DIR__).'/moeart-site-bridge.php';
$n=0;
function expect($ok,$label){global $n;if(!$ok){fwrite(STDERR,"FAIL: $label\n");exit(1);} $n++;echo "PASS: $label\n";}
function code($v,$c){return is_wp_error($v)&&$v->code==='moeart_'.$c;}
function req($data,$id=null){$h=array();if($id!==null){$item=MoeArt_Site_Bridge::content_get(new Request(array('id'=>$id)));if(!is_wp_error($item)){$h['if-match']='"'.$item['revision'].'"';}}return new Request($id===null?array():array('id'=>$id),json_encode($data),true,'/moeart/v1/site',$h);}
$context_error=new WP_Error();MoeArt_Site_Bridge::restrict_app_context($context_error,$GLOBALS['user']);expect($context_error->code==='moeart_rest_only','Non-REST Application Password use denied');
define('REST_REQUEST',true);$context_error=new WP_Error();MoeArt_Site_Bridge::restrict_app_context($context_error,$GLOBALS['user']);expect($context_error->code==='','REST Application Password context permitted');
expect(code(MoeArt_Site_Bridge::permit('read',new Request()),'application_password_required'),'Cookie/anonymous auth denied');
MoeArt_Site_Bridge::app_authenticated($GLOBALS['user'],array('password'=>'DO_NOT_RETAIN'));
expect(code(MoeArt_Site_Bridge::permit('read',new Request()),'scope_denied'),'Disabled account denied');
$GLOBALS['opts'][MoeArt_Site_Bridge::ACCESS]=array(7=>array('enabled'=>true,'scopes'=>array('read','content:draft','media:read')));
expect(MoeArt_Site_Bridge::permit('read',new Request())===true,'Enabled Application Password user allowed');
$GLOBALS['ssl']=false;expect(code(MoeArt_Site_Bridge::permit('read',new Request()),'https_required'),'HTTP denied');$GLOBALS['ssl']=true;
$GLOBALS['uid']=8;expect(code(MoeArt_Site_Bridge::permit('read',new Request()),'application_password_required'),'Mismatched authentication identity denied');$GLOBALS['uid']=7;
$GLOBALS['user']->roles[]='administrator';expect(code(MoeArt_Site_Bridge::permit('read',new Request()),'restricted_user_required'),'Mixed privileged roles denied');array_pop($GLOBALS['user']->roles);
$GLOBALS['user']->allcaps['edit_posts']=true;expect(code(MoeArt_Site_Bridge::permit('read',new Request()),'restricted_user_required'),'Expanded individual capability denied');unset($GLOBALS['user']->allcaps['edit_posts']);
expect(code(MoeArt_Site_Bridge::permit('read',new Request(array(),str_repeat('x',262145))),'body_too_large'),'Oversize body denied');
$GLOBALS['opts'][MoeArt_Site_Bridge::ACCESS][7]['scopes']=array('read');expect(code(MoeArt_Site_Bridge::permit('content:draft',new Request()),'scope_denied'),'Read-only scope cannot write');
$GLOBALS['opts'][MoeArt_Site_Bridge::ACCESS][7]['scopes']=MoeArt_Site_Bridge::SCOPES;
expect(code(MoeArt_Site_Bridge::restrict_native_api(null,null,new Request(array(),' ',true,'/wp/v2/users/me/application-passwords')),'route_forbidden'),'Native application-password route denied');
expect(MoeArt_Site_Bridge::restrict_native_api(null,null,new Request())===null,'Bridge namespace allowed');
MoeArt_Site_Bridge::routes();expect(count($GLOBALS['routes'])===7,'Seven routes including scoped trash registered');foreach($GLOBALS['routes'] as $r){expect(is_callable($r['permission_callback']),'Route has callable permission callback');expect(!in_array($r['methods'],array('DELETE','PUT'),true),'No permanent delete or generic replace route');}
expect(code(MoeArt_Site_Bridge::draft_create(req(array('type'=>'post','title'=>'Hello','content'=>'Text','status'=>'publish'))),'unknown_field'),'Publish field rejected');
expect(code(MoeArt_Site_Bridge::draft_create(req(array('type'=>'attachment','title'=>'Hello','content'=>'Text'))),'invalid_draft'),'Custom/attachment type rejected');
expect(code(MoeArt_Site_Bridge::draft_create(req(array('type'=>'post','title'=>array('unsafe'),'content'=>'Text'))),'invalid_field'),'Array field rejected');
expect(code(MoeArt_Site_Bridge::draft_create(new Request(array(),'[]')),'invalid_body'),'JSON array rejected');
expect(code(MoeArt_Site_Bridge::draft_create(new Request(array(),'{}')),'empty_body'),'Empty object rejected');
expect(code(MoeArt_Site_Bridge::draft_create(new Request(array(),'title=x',false)),'json_required'),'Non-JSON body rejected');
expect(code(MoeArt_Site_Bridge::draft_create(req(array('type'=>'post','title'=>'','content'=>'Text'))),'invalid_title'),'Empty title rejected');
expect(code(MoeArt_Site_Bridge::draft_create(req(array('type'=>'post','title'=>'<b></b>','content'=>'Text'))),'invalid_title'),'Markup-only title rejected');
$result=MoeArt_Site_Bridge::draft_create(req(array('type'=>'post','title'=>'<b>Hello</b>','content'=>'<script>alert(1)</script><p>Safe</p>')));
expect($result instanceof WP_REST_Response&&$result->status===201,'Create returns HTTP 201');expect($result->data['status']==='draft','Create forces draft status');expect($result->data['title']==='Hello'&&!str_contains($result->data['content'],'<script>'),'Sanitization functions applied (stubbed, not WP KSES integration)');expect($GLOBALS['posts'][1]->post_author===7,'Author bound to authenticated user');
expect(code(MoeArt_Site_Bridge::draft_update(req(array('post_status'=>'publish'),1)),'unknown_field'),'Update status injection rejected');
expect(code(MoeArt_Site_Bridge::draft_update(req(array('type'=>'page'),1)),'unknown_field'),'Update type mutation rejected');
$GLOBALS['wpdb']->engine='MyISAM';expect(code(MoeArt_Site_Bridge::draft_update(req(array('title'=>'No'),1)),'transaction_required'),'Nontransactional posts storage fails closed');$GLOBALS['wpdb']->engine='InnoDB';
$updated=MoeArt_Site_Bridge::draft_update(req(array('title'=>'Updated'),1));expect($updated['title']==='Updated'&&$updated['status']==='draft','Owned draft update works');expect(in_array('START TRANSACTION',$GLOBALS['wpdb']->queries,true)&&in_array('COMMIT',$GLOBALS['wpdb']->queries,true),'Draft update uses transaction and commit');
$GLOBALS['wpdb']->fail_begin=true;expect(code(MoeArt_Site_Bridge::draft_update(req(array('title'=>'No'),1)),'write_failed'),'Transaction begin failure returns safe error');$GLOBALS['wpdb']->fail_begin=false;
$GLOBALS['wpdb']->fail_commit=true;expect(code(MoeArt_Site_Bridge::draft_update(req(array('title'=>'Uncommitted'),1)),'write_failed')&&$GLOBALS['posts'][1]->post_title==='Updated','Commit failure rolls back draft content');$GLOBALS['wpdb']->fail_commit=false;
$GLOBALS['force_publish']=true;expect(code(MoeArt_Site_Bridge::draft_update(req(array('title'=>'Unexpected publication'),1)),'write_failed')&&$GLOBALS['posts'][1]->post_status==='draft'&&$GLOBALS['posts'][1]->post_title==='Updated','Post-write invariant change rolls back');$GLOBALS['force_publish']=false;
$GLOBALS['posts'][1]->post_status='publish';$writes=$GLOBALS['writes'];expect(code(MoeArt_Site_Bridge::draft_update(req(array('title'=>'No'),1)),'draft_not_found')&&$writes===$GLOBALS['writes'],'Published content cannot be updated');
$GLOBALS['posts'][1]->post_status='draft';$GLOBALS['posts'][1]->post_author=9;expect(code(MoeArt_Site_Bridge::draft_update(req(array('title'=>'No'),1)),'draft_not_found'),'Other author draft cannot be updated');
expect(code(MoeArt_Site_Bridge::content_get(new Request(array('id'=>1))),'not_found'),'Other author draft cannot be read');
$GLOBALS['posts'][1]->post_author=7;$GLOBALS['posts'][1]->post_password='private';expect(code(MoeArt_Site_Bridge::content_get(new Request(array('id'=>1))),'not_found'),'Password-protected content hidden');$GLOBALS['posts'][1]->post_password='';
expect(code(MoeArt_Site_Bridge::content_list(new Request(array('status'=>'private'))),'invalid_filter'),'Private status rejected');
expect(code(MoeArt_Site_Bridge::content_list(new Request(array('per_page'=>1000))),'invalid_pagination'),'Unbounded pagination rejected');
expect(code(MoeArt_Site_Bridge::content_list(new Request(array('page'=>'1x'))),'invalid_pagination'),'Malformed pagination rejected');
$list=MoeArt_Site_Bridge::content_list(new Request(array('status'=>'draft')));expect($GLOBALS['last_query']['author']===7&&count($list['items'])===1,'Draft listing is owner-filtered');
MoeArt_Site_Bridge::media_list(new Request());expect($GLOBALS['last_query']['author']===7,'Media listing is owner-filtered');
$audit=json_encode($GLOBALS['opts'][MoeArt_Site_Bridge::AUDIT]);expect(!str_contains($audit,'DO_NOT_RETAIN')&&!str_contains($audit,'Updated')&&!str_contains($audit,'Safe'),'Audit stores no secret or content');
$response=MoeArt_Site_Bridge::response_headers(new WP_REST_Response(array()),null,new Request());expect(str_contains($response->headers['Cache-Control'],'no-store'),'Responses prohibit shared caching');
expect(code(MoeArt_Site_Bridge::draft_update(new Request(array('id'=>1),'{"title":"Missing revision"}')),'content_changed'),'Missing review revision fails closed');
$old=req(array('title'=>'Stale review'),1);$GLOBALS['posts'][1]->post_content='Changed outside bridge';
expect(code(MoeArt_Site_Bridge::draft_update($old),'content_changed'),'Stale content revision fails closed under transaction');
expect(code(MoeArt_Site_Bridge::draft_trash(req((object)array(),1)),'trash_disabled'),'Disabled WordPress trash cannot turn into permanent deletion');
define('EMPTY_TRASH_DAYS',30);
$GLOBALS['opts'][MoeArt_Site_Bridge::ACCESS][7]['scopes']=array('read','content:draft');
expect(code(MoeArt_Site_Bridge::permit('content:trash',new Request()),'scope_denied'),'Draft scope does not grant trash scope');
$GLOBALS['opts'][MoeArt_Site_Bridge::ACCESS][7]['scopes']=MoeArt_Site_Bridge::SCOPES;
expect(code(MoeArt_Site_Bridge::draft_trash(req(array('force'=>true),1)),'invalid_body'),'Force/permanent deletion arguments rejected');
$GLOBALS['posts'][1]->post_status='publish';expect(code(MoeArt_Site_Bridge::draft_trash(req((object)array(),1)),'draft_not_found'),'Published content cannot be trashed');$GLOBALS['posts'][1]->post_status='draft';
$GLOBALS['posts'][1]->post_author=9;expect(code(MoeArt_Site_Bridge::draft_trash(req((object)array(),1)),'draft_not_found'),'Other author draft cannot be trashed');$GLOBALS['posts'][1]->post_author=7;
$trash=MoeArt_Site_Bridge::draft_trash(req((object)array(),1));expect($trash['status']==='trash'&&$trash['recoverable']===true&&isset($GLOBALS['posts'][1]),'Owned draft moves to trash and retains content');
expect(code(MoeArt_Site_Bridge::draft_trash(req((object)array(),1)),'draft_not_found'),'Trash operation cannot be replayed');
define('XMLRPC_REQUEST',true);$context_error=new WP_Error();MoeArt_Site_Bridge::restrict_app_context($context_error,$GLOBALS['user']);expect($context_error->code==='moeart_rest_only','XML-RPC Application Password use denied even with REST constant');
echo "\n$n tests passed. WordPress core sanitization and database hooks require separate integration testing.\n";
