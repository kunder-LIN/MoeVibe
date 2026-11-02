<?php
// CLI-only transport probe. The shipped entry point never accepts injected IPs or URLs.
if(PHP_SAPI!=='cli'){exit;}
define('ABSPATH',__DIR__.'/');define('WPINC','wp-includes');
require dirname(__DIR__).'/includes/frontend.php';
class SyntheticTransportProbe extends MoeVibe_Frontend_Inspector {
    public function probe($url,$timeout,$limit){return $this->request($url,array('127.0.0.1'),$timeout,$limit);}
}
$port=(int)($argv[1]??0);$path=$argv[2]??'';
if($port<1024||!in_array($path,array('headers','uppercase','oversized','large-header','redirect','slow'),true)){exit(2);}
$_COOKIE=array('wordpress_logged_in'=>'synthetic-cookie');$_SERVER['HTTP_AUTHORIZATION']='Bearer synthetic-token';$_SERVER['HTTP_X_WP_NONCE']='synthetic-nonce';
try{$url=$path==='uppercase'?'HTTP://PUBLIC.EXAMPLE.ORG:'.$port.'/headers':'http://public.example.org:'.$port.'/'.$path;$result=(new SyntheticTransportProbe())->probe($url,.4,524288);echo json_encode(array('ok'=>true,'status'=>$result['status'],'body'=>$result['body'],'peer'=>$result['peer']));}
catch(RuntimeException $e){echo json_encode(array('ok'=>false,'error'=>$e->getMessage()));}
