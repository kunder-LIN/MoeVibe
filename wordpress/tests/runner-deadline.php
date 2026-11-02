<?php
// Native WordPress transport contract only; the HTTP call is intercepted.
if(PHP_SAPI!=='cli'){exit;}
$case=$argv[1]??'default';
$values=array('custom'=>150,'zero'=>0,'excessive'=>181,'string'=>'150');
if(isset($values[$case])){define('MOEVIBE_RUNNER_TIMEOUT',$values[$case]);}
require __DIR__.'/management-bootstrap.php';
update_option('moevibe_runner_v1',MoeVibe_Store::seal(array('url'=>'http://127.0.0.1:9','key'=>str_repeat('synthetic-only-',4))),false);
$observed=null;
add_filter('pre_http_request',function($pre,$args)use(&$observed){$observed=$args['timeout'];return new WP_Error('synthetic_transport_interception','No real request');},99,2);
$error=null;
try{(new ReflectionMethod(MoeVibe_Runner::class,'exchange'))->invoke(null,'preview',array());}catch(RuntimeException $e){$error=$e->getMessage();}
if(in_array($case,array('default','custom'),true)){
    mv_expect($observed===($case==='default'?55:150)&&$error==='Isolated runner did not return a confirmed result.','Runner HTTP deadline '.$case.' is selected only by owner configuration');
}else{
    mv_expect($observed===null&&$error==='Owner runner timeout must be an integer from 10 to 180 seconds.','Invalid runner deadline '.$case.' is rejected before HTTP');
}
echo wp_json_encode(array('checks'=>$checks,'scope'=>'Native transport contract with intercepted HTTP; no runtime execution claim'));
