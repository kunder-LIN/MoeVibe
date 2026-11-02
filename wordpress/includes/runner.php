<?php
if (!defined('ABSPATH')) { exit; }

/** The runner is an owner-configured service, never a caller-selected URL or command. */
final class MoeVibe_Runner {
    public static function configuration() {
        $value=get_option('moevibe_runner_v1');$config=$value?MoeVibe_Store::open($value):array();
        if(defined('MOEVIBE_RUNNER_URL')){$config['url']=MOEVIBE_RUNNER_URL;}
        if(defined('MOEVIBE_RUNNER_KEY')){$config['key']=MOEVIBE_RUNNER_KEY;}
        return $config;
    }
    public static function ready() {
        return self::validate_configuration(self::configuration());
    }
    public static function validate_configuration($config) {
        $parts=wp_parse_url($config['url']??'');
        if(!$parts||!isset($parts['host'])||isset($parts['user'])||isset($parts['pass'])||isset($parts['query'])||isset($parts['fragment'])||!in_array($parts['scheme']??'',array('https','http'),true)
            ||(($parts['scheme']??'')==='http'&&!in_array($parts['host'],array('127.0.0.1','[::1]'),true))||strlen($config['key']??'')<32){throw new RuntimeException('Owner must configure a dedicated HTTPS or loopback isolated runner and a separate service key before executable previews.');}
        return $config;
    }
    public static function fingerprint() { return hash('sha256',wp_json_encode(self::configuration())); }
    public static function status() {
        try{
            $c=self::ready();$probe=get_option('moevibe_runner_probe',array());$runtime=get_option('moevibe_runner_runtime',array());$same=($probe['configuration']??'')===self::fingerprint();
            return array('configured'=>true,'origin'=>wp_parse_url($c['url'],PHP_URL_HOST),'service_verified'=>$same&&($probe['passed']??false)&&($probe['checked_at']??0)>time()-900,
                'checked_at'=>$same?($probe['checked_at']??null):null,'runtime_tested'=>($runtime['configuration']??'')===self::fingerprint()&&($runtime['passed_at']??0)>time()-DAY_IN_SECONDS,'runtime_passed_at'=>($runtime['configuration']??'')===self::fingerprint()?($runtime['passed_at']??null):null);
        }catch(Throwable $e){return array('configured'=>false,'service_verified'=>false,'runtime_tested'=>false);}
    }
    public static function diagnose() {
        $result=self::exchange('health',array('package_digest'=>str_repeat('0',64)));
        $passed=($result['service_ready']??false)===true&&($result['async_protocol']??0)===1;
        update_option('moevibe_runner_probe',array('configuration'=>self::fingerprint(),'passed'=>$passed,'checked_at'=>time()),false);
        return array('passed'=>$passed,'runtime_tested'=>self::status()['runtime_tested']);
    }
    public static function syntax($path,$source) {
        $ext=strtolower(pathinfo($path,PATHINFO_EXTENSION));
        if(in_array($ext,array('jsx','ts','tsx'),true)){return array('status'=>'blocked','message'=>'JSX/TypeScript requires a configured isolated build recipe; raw source cannot be called a validated browser bundle.');}
        if(!function_exists('proc_open')){return array('status'=>'blocked','message'=>'Node syntax checking is unavailable on this host; configure an isolated runner.');}
        $binary=defined('MOEVIBE_NODE_BINARY')?MOEVIBE_NODE_BINARY:'node';
        if(!is_string($binary)||$binary===''||str_contains($binary,"\0")){return array('status'=>'blocked','message'=>'Node binary is unavailable.');}
        $input=tmpfile();if(!$input||fwrite($input,$source)!==strlen($source)){if(is_resource($input)){fclose($input);}return array('status'=>'blocked','message'=>'Private parser input unavailable.');}rewind($input);
        // Windows anonymous pipes do not provide reliable nonblocking IO. Redirect
        // parser output to the null device and pass a seekable private stdin stream.
        $null=PHP_OS_FAMILY==='Windows'?'NUL':'/dev/null';$pipes=array();
        $proc=@proc_open(array($binary,'--check','--input-type='.($ext==='cjs'?'commonjs':'module')),array(0=>$input,1=>array('file',$null,'w'),2=>array('file',$null,'w')),$pipes,null,null,array('bypass_shell'=>true,'suppress_errors'=>true,'create_process_group'=>true));
        if(!is_resource($proc)){fclose($input);return array('status'=>'blocked','message'=>'Node binary is unavailable.');}
        $deadline=microtime(true)+5;$exit=null;
        try{
            while(microtime(true)<$deadline){
                $state=proc_get_status($proc);if(!$state['running']){$exit=$state['exitcode'];break;}usleep(10000);
            }
            if($exit===null){proc_terminate($proc);}
        }finally{fclose($input);$closed=proc_close($proc);if($exit===null&&$closed>=0){$exit=$closed;}}
        return array('status'=>$exit===0?'passed':($exit===null?'blocked':'failed'),'message'=>$exit===0?'Node syntax parser passed; JavaScript was not executed':'JavaScript parser failed or timed out; raw stderr is withheld');
    }
    private static function exchange($action,$payload) {
        $config=self::ready();$nonce=bin2hex(random_bytes(24));$sent=time();
        // Only the site's trusted configuration can extend this wait. The AI
        // tool payload cannot select deadlines or an unbounded execution time.
        $timeout=defined('MOEVIBE_RUNNER_TIMEOUT')?MOEVIBE_RUNNER_TIMEOUT:55;
        if(!is_int($timeout)||$timeout<10||$timeout>180){throw new RuntimeException('Owner runner timeout must be an integer from 10 to 180 seconds.');}
        $body=wp_json_encode(array('protocol'=>'moevibe-runner/1','action'=>$action,'nonce'=>$nonce,'timestamp'=>$sent,'payload'=>$payload),JSON_UNESCAPED_SLASHES);
        $signature=hash_hmac('sha256',$body,$config['key']);
        $route=array('preview'=>'run','submit'=>'jobs','status'=>'status','cancel'=>'cancel','health'=>'health','build'=>'build')[$action]??null;if(!$route){throw new RuntimeException('Unsupported runner action.');}
        $response=wp_remote_post(rtrim($config['url'],'/').'/v1/'.$route,array('timeout'=>in_array($action,array('preview','build'),true)?$timeout:10,'redirection'=>0,'sslverify'=>true,'limit_response_size'=>$action==='build'?2097152:1048576,'headers'=>array('Content-Type'=>'application/json','X-MoeVibe-Signature'=>$signature),'body'=>$body,'cookies'=>array()));
        if(is_wp_error($response)||wp_remote_retrieve_response_code($response)!==200){throw new RuntimeException('Isolated runner did not return a confirmed result.');}
        $raw=wp_remote_retrieve_body($response);$reply=wp_remote_retrieve_header($response,'x-moevibe-signature');
        if(!is_string($reply)||!hash_equals(hash_hmac('sha256',$raw,$config['key']),$reply)){throw new RuntimeException('Runner response signature mismatch.');}
        $value=json_decode($raw,true,32,JSON_THROW_ON_ERROR);
        if(($value['nonce']??'')!==$nonce||($value['protocol']??'')!=='moevibe-runner/1'||abs(time()-($value['timestamp']??0))>120||($value['package_digest']??null)!==($payload['package_digest']??null)){throw new RuntimeException('Runner result is not bound to this package and request.');}
        if(($value['isolation']??'')!=='container-no-network-synthetic-db'){throw new RuntimeException('Runner isolation evidence is incomplete.');}
        if($action==='health'){return array_intersect_key($value,array_flip(array('service_ready','async_protocol','image')));}
        if($action==='build'){return $value;}
        if($action!=='preview'){
            if(($value['job_id']??'')!==($payload['job_id']??null)||!in_array($value['state']??'',array('queued','running','passed','failed','cancelled','interrupted'),true)){throw new RuntimeException('Invalid runner job receipt.');}
            $out=array('job_id'=>$value['job_id'],'status'=>$value['state'],'elapsed_seconds'=>max(0,min(3600,(int)($value['elapsed_seconds']??0))));
            if($value['state']==='passed'||$value['state']==='failed'){$out['result']=isset($value['result'])?self::result($value['result'],$payload['package_digest']):array('passed'=>false,'checks'=>array(),'preview_html'=>'');}
            if($value['state']==='passed'&&empty($out['result']['passed'])){throw new RuntimeException('Passing job has no passing runtime evidence.');}
            return $out;
        }
        return self::result($value,$payload['package_digest']);
    }
    private static function result($value,$digest) {
        if(!is_bool($value['passed']??null)||!is_array($value['checks']??null)||count($value['checks'])>100){throw new RuntimeException('Invalid runner result.');}
        $checks=array();foreach($value['checks']as $check){if(!is_string($check['name']??null)||strlen($check['name'])>120||!in_array($check['status']??'',array('passed','failed','blocked'),true)){throw new RuntimeException('Invalid runner check result.');}$checks[]=array('name'=>sanitize_text_field($check['name']),'status'=>$check['status']);}
        if($value['passed']&&(!$checks||array_filter($checks,fn($v)=>$v['status']!=='passed'))){throw new RuntimeException('Runner success does not match its checks.');}
        if($value['passed']){update_option('moevibe_runner_runtime',array('configuration'=>self::fingerprint(),'passed_at'=>time()),false);}
        return array('passed'=>$value['passed'],'isolation'=>'container-no-network-synthetic-db','package_digest'=>$digest,'checks'=>$checks,'preview_html'=>wp_kses_post(mb_substr($value['preview_html']??'',0,100000)),'real_data_used'=>false);
    }
    public static function enqueue($w,$id) {
        return self::exchange('submit',array('job_id'=>$id,'target'=>$w['target'],'files'=>$w['files'],'baseline'=>$w['baseline'],'new_package'=>$w['new'],'vendor_patch'=>$w['vendor'],'package_digest'=>MoeVibe_Development::digest($w),'synthetic_data_only'=>true));
    }
    public static function build($w,$entry,$output) {
        $payload=array('target'=>$w['target'],'files'=>$w['files'],'baseline'=>$w['baseline'],'new_package'=>$w['new'],'vendor_patch'=>$w['vendor'],'package_digest'=>MoeVibe_Development::digest($w),'synthetic_data_only'=>true,'recipe'=>'wordpress-browser-v1','entry'=>$entry,'output'=>$output);
        $v=self::exchange('build',$payload);
        if(($v['passed']??null)===false){
            $diagnostics=array();foreach(array_slice(is_array($v['diagnostics']??null)?$v['diagnostics']:array(),0,20)as $d){$diagnostics[]=array('path'=>sanitize_text_field(mb_substr($d['path']??'',0,240)),'line'=>max(0,(int)($d['line']??0)),'code'=>max(0,(int)($d['code']??0)),'message'=>sanitize_text_field(mb_substr($d['message']??'Build recipe failed.',0,300)));}
            return array('passed'=>false,'diagnostics'=>$diagnostics,'message'=>'Build rejected; workspace unchanged. Check TypeScript diagnostics, relative imports and the fixed recipe output limit.');
        }
        if(($v['passed']??false)!==true||($v['recipe']??'')!==$payload['recipe']||($v['entry']??'')!==$entry||($v['output']??'')!==$output||($v['compiler']??null)!==array('esbuild'=>'0.28.2','typescript'=>'5.9.3')||!is_array($v['files']??null)||array_keys($v['files'])!==array($output)||!is_string($v['files'][$output])||strlen($v['files'][$output])>262144||!hash_equals(hash('sha256',$v['files'][$output]),$v['sha256']??'')){
            throw new RuntimeException('Fixed JSX/TypeScript build failed or returned invalid evidence. No workspace files were changed. Check types, relative imports and the 256 KiB output limit.');
        }
        $required=array('fixed_compiler_versions','fixed_browser_recipe','typescript_typecheck','browser_bundle','compiled_output_bounds');$checks=$v['checks']??array();
        if(array_column($checks,'name')!==$required||array_filter($checks,fn($c)=>($c['status']??'')!=='passed')){throw new RuntimeException('Build checks are incomplete.');}
        return array('passed'=>true,'files'=>$v['files'],'recipe'=>$v['recipe'],'entry'=>$entry,'output'=>$output,'compiler'=>$v['compiler'],'checks'=>$checks,'runner'=>self::fingerprint(),'created_at'=>time());
    }
    public static function job($id,$digest,$cancel=false) { return self::exchange($cancel?'cancel':'status',array('job_id'=>$id,'package_digest'=>$digest)); }
    public static function preview($w) {
        return self::exchange('preview',array('target'=>$w['target'],'files'=>$w['files'],'baseline'=>$w['baseline'],'new_package'=>$w['new'],'vendor_patch'=>$w['vendor'],'package_digest'=>MoeVibe_Development::digest($w),'synthetic_data_only'=>true));
    }
}
